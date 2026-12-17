<?php
// Version 1.2.0 - newKey() finds an openssl.cnf on Windows; 1.1.0 client side; 1.0.0 verifier
//
// DPoP - Demonstrating Proof of Possession (RFC 9449)
//
// Binds a token to a key pair the CLIENT holds. The token carries a thumbprint
// of the client's public key (`cnf.jkt`, inside the signature); every request
// that presents the token must also present a fresh "proof" - a small JWT
// signed with the matching private key, covering the HTTP method, the URL, the
// moment it was made and a hash of the token itself. A token copied out of a
// log, a proxy or a database is useless without the private key, which never
// leaves the client.
//
// REPLACES THE IP PIN. Tokens used to carry the client's IP and isValid() was
// meant to refuse them from anywhere else. That check never worked - clients
// behind NAT, rotating egress pools and proxies all broke it - so it was
// commented out, leaving tokens pure bearer credentials while the docs said
// otherwise. A key cannot change underneath a client the way an IP can.
//
// SCOPE: only tokens THIS app mints (`api`, `app`) can be bound. A bound token
// needs `cnf.jkt` inside its signature, and SSO tokens are signed by the SSO.
//
// SERVER SIDE: verify(). Auth decides WHEN a proof is required
// (Auth::enforceDpop); the token endpoints decide whether to bind
// (Auth::getApiToken, SpacesApp::issueToken).
//
// CLIENT SIDE: newKey(), clientKey() and proof(), for this app calling another
// one (AuthAPICall() in modules/http.php, and each project's Spaces client).
// One implementation, so every caller makes keys and proofs the verifier
// above accepts.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

use Firebase\JWT\JWT;
use Firebase\JWT\JWK;

require_once _CFG_BASEDIR . '/lib/vendor/autoload.php';

class Dpop {

    /** Request header carrying the proof. */
    const HEADER = 'HTTP_DPOP';

    /** The `typ` every proof must declare (RFC 9449 §4.2). */
    const PROOF_TYP = 'dpop+jwt';

    /**
     * Signature algorithms accepted on a proof, and the curve each EC one
     * requires. Asymmetric only: a proof signed with a shared secret proves
     * nothing about possession. Limited to what firebase/php-jwt verifies
     * without extra extensions (EdDSA needs sodium, absent here).
     */
    const ALGS = [
        'ES256' => 'P-256',
        'ES384' => 'P-384',
        'RS256' => null,
    ];

    /**
     * Length in bytes of an EC public key coordinate (x, y) per curve. RFC 7518
     * §6.2.1.2 requires the full length, leading zero bytes included. A short
     * one is refused up front: OpenSSL would only fail later with a warning
     * ("cannot be coerced into a public key"), and the thumbprint of a short
     * encoding would not match a conforming client's for the same key.
     */
    const EC_COORD_BYTES = [
        'P-256' => 32,
        'P-384' => 48,
    ];

    /** JWK members that only a PRIVATE key has. Their presence is refused. */
    const PRIVATE_MEMBERS = ['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth', 'k'];

    /**
     * Seconds a proof stays acceptable after its `iat`. Short, because a proof
     * is made for one request; the replay store has to remember each jti for
     * this long, so it also bounds that table's size.
     */
    public static function maxAge() {
        return defined('_CFG_DPOP_PROOF_MAX_AGE') ? (int)_CFG_DPOP_PROOF_MAX_AGE : 120;
    }

    /**
     * Token types that MUST be DPoP-bound. Empty means binding is opt-in: a
     * client that sends a proof to the token endpoint gets a bound token, one
     * that does not gets a plain bearer token.
     *
     * @return array
     */
    public static function requiredTypes() {
        return defined('_CFG_DPOP_REQUIRED_TYPES') ? (array)_CFG_DPOP_REQUIRED_TYPES : [];
    }

    public static function isRequiredFor($type) {
        return $type !== null && in_array($type, self::requiredTypes(), true);
    }

    /** Value for WWW-Authenticate / error bodies: the algorithms we accept. */
    public static function algList() {
        return implode(' ', array_keys(self::ALGS));
    }

    /**
     * The proof sent with this request, or null.
     *
     * Exactly one is allowed (RFC 9449 §4.3 check 1). A JWT contains no commas
     * or spaces, so either in the value means the header was sent more than
     * once and folded together - refused rather than guessed at.
     *
     * @return string|null|false null if absent, false if malformed
     */
    public static function proofFromRequest() {
        if (!isset($_SERVER[self::HEADER])) {
            return null;
        }
        $value = trim((string)$_SERVER[self::HEADER]);
        if ($value === '') {
            return null;
        }
        if (strpbrk($value, ", \t") !== false) {
            return false;
        }
        return $value;
    }

    /**
     * The URL this request was made to, as the client should have written it
     * in `htu`.
     *
     * The ORIGIN comes from _CFG_BASE, never from the Host header: behind a
     * TLS-terminating proxy PHP sees http:// and an internal host, while the
     * client signed the public https:// URL. Taking it from configuration is
     * also what stops a client choosing the origin it is checked against.
     * The PATH comes from the request.
     *
     * @return string|null
     */
    public static function requestUrl() {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if ($path === null || $path === false || $path === '') {
            $path = '/';
        }

        if (defined('_CFG_BASE') && _CFG_BASE) {
            $base = parse_url(_CFG_BASE);
            if (!empty($base['scheme']) && !empty($base['host'])) {
                $origin = $base['scheme'] . '://' . $base['host']
                        . (isset($base['port']) ? ':' . $base['port'] : '');
                return self::normalizeUrl($origin . $path);
            }
        }

        // No configured base (tests, CLI). Not used in a deployed app.
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return self::normalizeUrl($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $path);
    }

    /**
     * Normalise a URL for htu comparison: lowercase scheme and host, default
     * port dropped, query and fragment dropped (RFC 9449 §4.3 check 9). The
     * path is compared exactly.
     *
     * @return string|null
     */
    public static function normalizeUrl($url) {
        $p = parse_url((string)$url);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return null;
        }

        $scheme = strtolower($p['scheme']);
        $host   = strtolower($p['host']);
        $port   = isset($p['port']) ? (int)$p['port'] : null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        $path = isset($p['path']) && $p['path'] !== '' ? $p['path'] : '/';

        return $scheme . '://' . $host . ($port ? ':' . $port : '') . $path;
    }

    /**
     * JWK thumbprint (RFC 7638): SHA-256 over the REQUIRED members only, in
     * lexicographic order, with no whitespace - base64url-encoded. This is the
     * value a bound token carries as `cnf.jkt`.
     *
     * @return string|null
     */
    public static function thumbprint(array $jwk) {
        $kty = $jwk['kty'] ?? null;

        if ($kty === 'EC') {
            $members = ['crv', 'kty', 'x', 'y'];
        } elseif ($kty === 'RSA') {
            $members = ['e', 'kty', 'n'];
        } else {
            return null;
        }

        $canonical = [];
        foreach ($members as $m) {
            if (!isset($jwk[$m]) || !is_string($jwk[$m]) || $jwk[$m] === '') {
                return null;
            }
            $canonical[$m] = $jwk[$m];
        }

        return self::b64url(hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES), true));
    }

    /** `ath`: base64url(SHA-256(access token)). */
    public static function accessTokenHash($accessToken) {
        return self::b64url(hash('sha256', (string)$accessToken, true));
    }

    private static function b64url($bin) {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function fail($error, $message) {
        return (object)['ok' => false, 'jkt' => null, 'error' => $error, 'message' => $message];
    }

    /**
     * Verify a DPoP proof (RFC 9449 §4.3).
     *
     * @param  string      $proof       The DPoP header value
     * @param  string      $method      HTTP method of this request
     * @param  string      $url         Normalised URL of this request
     * @param  string|null $accessToken When presented WITH a token: its value,
     *                                  which the proof must hash in `ath`.
     *                                  Null at a token endpoint.
     * @param  string|null $expectedJkt When the token is bound: its cnf.jkt.
     * @return object {ok, jkt, error, message}
     */
    public static function verify($proof, $method, $url, $accessToken = null, $expectedJkt = null) {
        $parts = explode('.', (string)$proof);
        if (count($parts) !== 3) {
            return self::fail('invalid_dpop_proof', 'DPoP proof is not a compact JWT.');
        }

        $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true);
        if (!is_array($header)) {
            return self::fail('invalid_dpop_proof', 'DPoP proof header is not valid JSON.');
        }

        // typ, alg, jwk - checked BEFORE the signature, because the key the
        // signature is verified with comes from the proof itself.
        if (($header['typ'] ?? null) !== self::PROOF_TYP) {
            return self::fail('invalid_dpop_proof', "DPoP proof typ must be '" . self::PROOF_TYP . "'.");
        }

        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !array_key_exists($alg, self::ALGS)) {
            return self::fail('invalid_dpop_proof', 'DPoP proof alg must be one of: ' . self::algList() . '.');
        }

        $jwk = $header['jwk'] ?? null;
        if (!is_array($jwk)) {
            return self::fail('invalid_dpop_proof', 'DPoP proof header must carry the public key as jwk.');
        }
        foreach (self::PRIVATE_MEMBERS as $member) {
            if (array_key_exists($member, $jwk)) {
                return self::fail('invalid_dpop_proof', 'DPoP proof jwk must be a PUBLIC key.');
            }
        }

        $kty = $jwk['kty'] ?? null;
        $wantCurve = self::ALGS[$alg];
        if ($wantCurve !== null) {
            if ($kty !== 'EC' || ($jwk['crv'] ?? null) !== $wantCurve) {
                return self::fail('invalid_dpop_proof', "DPoP proof alg {$alg} requires an EC {$wantCurve} key.");
            }
        } elseif ($kty !== 'RSA') {
            return self::fail('invalid_dpop_proof', "DPoP proof alg {$alg} requires an RSA key.");
        }

        $jkt = self::thumbprint($jwk);
        if ($jkt === null) {
            return self::fail('invalid_dpop_proof', 'DPoP proof jwk is incomplete.');
        }

        if ($wantCurve !== null) {
            $bytes = self::EC_COORD_BYTES[$wantCurve];
            foreach (['x', 'y'] as $c) {
                if (strlen(JWT::urlsafeB64Decode($jwk[$c])) !== $bytes) {
                    return self::fail('invalid_dpop_proof', "DPoP proof jwk {$c} must be {$bytes} bytes for {$wantCurve}, leading zeros included (RFC 7518 §6.2.1.2).");
                }
            }
        }

        // Signature. JWT::decode also enforces that the header alg matches the
        // key's, so a proof cannot downgrade itself to an algorithm we did not
        // pick here.
        try {
            $key = JWK::parseKey($jwk, $alg);
            if ($key === null) {
                return self::fail('invalid_dpop_proof', 'DPoP proof jwk could not be used.');
            }
            JWT::$leeway = Auth::CLOCK_SKEW_LEEWAY;
            $claims = (array)JWT::decode($proof, $key);
        } catch (Throwable $e) {
            return self::fail('invalid_dpop_proof', 'DPoP proof signature is invalid: ' . $e->getMessage());
        }

        // htm / htu
        if (($claims['htm'] ?? null) !== strtoupper((string)$method)) {
            return self::fail('invalid_dpop_proof', 'DPoP proof htm does not match the request method.');
        }
        $htu = isset($claims['htu']) && is_string($claims['htu']) ? self::normalizeUrl($claims['htu']) : null;
        if ($htu === null || $url === null || $htu !== $url) {
            return self::fail('invalid_dpop_proof', 'DPoP proof htu does not match the request URL.');
        }

        // iat - fresh, and not from the future beyond the clock-skew leeway.
        $iat = $claims['iat'] ?? null;
        $now = time();
        if (!is_int($iat) && !(is_float($iat) && floor($iat) == $iat)) {
            return self::fail('invalid_dpop_proof', 'DPoP proof must carry a numeric iat.');
        }
        $iat = (int)$iat;
        if ($iat > $now + Auth::CLOCK_SKEW_LEEWAY || $iat < $now - self::maxAge()) {
            return self::fail('invalid_dpop_proof', 'DPoP proof is stale or not yet valid.');
        }

        // jti
        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '' || strlen($jti) > 256) {
            return self::fail('invalid_dpop_proof', 'DPoP proof must carry a jti.');
        }

        // ath + key binding - only when a token was presented with the proof.
        if ($accessToken !== null) {
            $ath = $claims['ath'] ?? null;
            if (!is_string($ath) || !hash_equals(self::accessTokenHash($accessToken), $ath)) {
                return self::fail('invalid_dpop_proof', 'DPoP proof ath does not match the access token.');
            }
        }
        if ($expectedJkt !== null && !hash_equals((string)$expectedJkt, $jkt)) {
            return self::fail('invalid_token', 'DPoP proof was signed by a key the token is not bound to.');
        }

        // Replay - LAST, so a proof that fails any other check does not use up
        // its jti.
        $fresh = self::consumeJti($jkt, $jti, $iat);
        if ($fresh === null) {
            return self::fail('invalid_dpop_proof', 'DPoP replay protection is unavailable; the proof cannot be accepted.');
        }
        if (!$fresh) {
            return self::fail('invalid_dpop_proof', 'DPoP proof has already been used.');
        }

        return (object)['ok' => true, 'jkt' => $jkt, 'error' => null, 'message' => ''];
    }

    /**
     * Record a proof's jti, refusing one already seen.
     *
     * Keyed on the key thumbprint AND the jti, hashed: two clients may pick
     * the same jti, and the hash keeps the column fixed-width whatever a
     * client sends. INSERT IGNORE + affected_rows makes "seen before?" and
     * "remember it" one atomic statement, so two concurrent replays cannot
     * both pass.
     *
     * Fails CLOSED: if the table is missing (migration not run) the insert
     * fails and every proof is refused. A replay store that silently accepts
     * everything when it is broken is not a replay store.
     *
     * @return bool|null true if this is the first use, false for a replay,
     *                   null if the store could not be consulted
     */
    private static function consumeJti($jkt, $jti, $iat) {
        global $connObj;

        if (!$connObj) {
            error_log("DPoP: no database connection for the replay store");
            return null;
        }

        $hash    = hash('sha256', $jkt . '|' . $jti);
        $expires = $iat + self::maxAge() + Auth::CLOCK_SKEW_LEEWAY;

        try {
            // The return value is checked BEFORE affected_rows: Database::
            // prepared() reports a failed statement by returning false (its
            // finally swallows the exception), and leaves affected_rows holding
            // whatever the PREVIOUS statement set - which could read as 1.
            $ok = $connObj->prepared(
                "INSERT IGNORE INTO sec_dpop_proofs (dpp_Hash, dpp_Expiration) VALUES (?, ?)",
                "si", [$hash, $expires]
            );
            $fresh = ($ok === true) && ((int)$connObj->affected_rows() === 1);
            if ($ok !== true) {
                error_log("DPoP: replay store insert failed - has the 2026-10-06_dpop migration run?");
                return null;
            }
        } catch (Throwable $e) {
            error_log("DPoP: replay store unavailable - " . $e->getMessage());
            return null;
        }

        // Prune expired rows now and then, rather than on every request.
        if (mt_rand(1, 100) === 1) {
            try {
                $connObj->prepared("DELETE FROM sec_dpop_proofs WHERE dpp_Expiration < ?", "i", [time()]);
            } catch (Throwable $e) {
                error_log("DPoP: replay store prune failed - " . $e->getMessage());
            }
        }

        return $fresh;
    }

    /* ************************************************************************
    *     Client side - proofs this app sends when it calls another one
    ************************************************************************* */

    /**
     * This process's key, made on first use. See clientKey().
     *
     * @var array|false|null
     */
    private static $clientKey = null;

    /**
     * A new EC P-256 key pair: {pem: private key, jwk: public key}.
     *
     * Plain strings and arrays, so a caller that caches a bound token can
     * store the key with it (encrypted - see the Media Spaces client).
     *
     * The public coordinates are left-padded to 32 bytes: OpenSSL drops
     * leading zero bytes, and verify() refuses a short coordinate (RFC 7518
     * §6.2.1.2) - about one key in 128 would otherwise fail.
     *
     * OpenSSL needs a config file to make keys. Linux builds find their own;
     * Windows PHP has none unless OPENSSL_CONF is set, so when the default
     * fails each of opensslConfigs() is tried in turn.
     *
     * Null when no key can be made at all. No bound token can be had without
     * one.
     *
     * @return array|null
     */
    public static function newKey() {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $configs = array_merge([null], self::opensslConfigs());

        foreach ($configs as $config) {
            $opts = $config === null ? $options : $options + ['config' => $config];
            $pair = @openssl_pkey_new($opts);
            $details = $pair ? openssl_pkey_get_details($pair) : false;
            $pem = '';
            if ($details && !empty($details['ec']['x']) && !empty($details['ec']['y'])
                && @openssl_pkey_export($pair, $pem, null, $opts)) {
                break;
            }
            $details = false;
        }

        if (!$details) {
            $errors = [];
            while ($e = openssl_error_string()) { $errors[] = $e; }
            error_log('DPoP: could not make a key (' . ($errors ? end($errors) : 'no OpenSSL EC support')
                    . '); tried the default config and: ' . (implode(', ', self::opensslConfigs()) ?: 'none found')
                    . '. Set OPENSSL_CONF or _CFG_OPENSSL_CONF to an openssl.cnf.');
            return null;
        }

        $bytes = self::EC_COORD_BYTES['P-256'];
        $coord = static function ($b) use ($bytes) {
            return self::b64url(str_pad($b, $bytes, "\0", STR_PAD_LEFT));
        };

        return ['pem' => $pem,
                'jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => $coord($details['ec']['x']), 'y' => $coord($details['ec']['y'])]];
    }

    /**
     * openssl.cnf files to fall back on, existing ones only: _CFG_OPENSSL_CONF
     * if set, then the copy PHP ships with (php/extras/ssl, found from the
     * loaded php.ini or the PHP binary) and Apache's (apache/conf, for
     * mod_php, where the binary is httpd). Covers XAMPP without setup.
     *
     * @return string[]
     */
    private static function opensslConfigs() {
        $candidates = [];
        if (defined('_CFG_OPENSSL_CONF') && _CFG_OPENSSL_CONF) {
            $candidates[] = _CFG_OPENSSL_CONF;
        }
        $ini = php_ini_loaded_file();
        if ($ini) {
            $candidates[] = dirname($ini) . '/extras/ssl/openssl.cnf';
        }
        if (PHP_BINARY) {
            $candidates[] = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
            $candidates[] = dirname(PHP_BINARY, 2) . '/conf/openssl.cnf';
        }

        $found = [];
        foreach ($candidates as $c) {
            $real = realpath($c);
            if ($real && is_file($real) && !in_array($real, $found, true)) {
                $found[] = $real;
            }
        }
        return $found;
    }

    /**
     * One key for the whole of this request or CLI run, made on first use and
     * never written anywhere. A caller that does not cache its tokens across
     * requests exchanges for a new one each time anyway, so a new key per
     * process costs nothing and leaves no private key at rest.
     *
     * @return array|null newKey()'s result
     */
    public static function clientKey() {
        if (self::$clientKey === null) {
            self::$clientKey = self::newKey() ?? false;
        }
        return self::$clientKey ?: null;
    }

    /**
     * A proof for one outgoing call (RFC 9449 §4.2): ES256, carrying the
     * public key as `jwk`. The receiving app checks htm and htu against its
     * request, iat for freshness, jti against its replay store, and - when a
     * token is sent with it - ath against that token.
     *
     * @param  array       $key         newKey()'s result
     * @param  string      $method
     * @param  string      $url         Query string, if any, is left out of htu
     * @param  string|null $accessToken The bound token, for ath; null at a token endpoint
     * @return string
     */
    public static function proof(array $key, $method, $url, $accessToken = null) {
        $claims = [
            'jti' => bin2hex(random_bytes(16)),
            'htm' => strtoupper((string)$method),
            'htu' => strtok((string)$url, '?#'),
            'iat' => time(),
        ];
        if ($accessToken !== null) {
            $claims['ath'] = self::accessTokenHash($accessToken);
        }

        return JWT::encode($claims, $key['pem'], 'ES256', null,
                           ['typ' => self::PROOF_TYP, 'jwk' => $key['jwk']]);
    }

    /**
     * The `cnf.jkt` a token carries, read WITHOUT verifying it - for a client
     * deciding whether to present a token it was just issued as DPoP or
     * Bearer. Never use this to trust a token.
     *
     * @return string|null
     */
    public static function boundThumbprint($token) {
        $parts = explode('.', (string)$token);
        if (count($parts) !== 3) {
            return null;
        }
        try {
            $claims = json_decode(JWT::urlsafeB64Decode($parts[1]), true);
        } catch (Throwable $e) {
            return null;
        }
        $jkt = is_array($claims) ? ($claims['cnf']['jkt'] ?? null) : null;
        return (is_string($jkt) && $jkt !== '') ? $jkt : null;
    }
}
