<?php
// Version 2.3.0 - authenticateRoute(): the router (3.5.0) authenticates once the route is matched, NO_BOOTSTRAP_ROUTES by route key; 2.2.1 JWT_LOCAL_KEY needs 64 characters (php-jwt 7's HS512 minimum); 2.2.0 cookie credentials need an allowed Origin on non-GET requests; 2.1.0 endpoint responses use the app format
//
// AUTHENTICATION - "who is calling?"
//
// One validator, one claim envelope, three token types:
//
//   sso   Minted by the SSO provider. Carries a real person: id, uuid, email,
//         name, image, applicationId, and the roles the SSO assigns them.
//   api   Minted here by getApiToken() against a key/secret pair. Acts as an
//         application, not a person - no ssoUserID.
//   bff   Minted here and injected into a rendered page. Proves the caller
//         loaded one of our own pages in this browser session.
//
// The type is carried in the `typ` claim. Tokens minted before `typ` existed -
// notably every SSO token, which this app does not mint - fall back to reading
// the first role name. See resolveType().
//
// TRANSPORT IS NOT A TYPE DISCRIMINATOR. A token is read from the first source
// that has one (Authorization header, then cookie, then X-BFF-Token), and its
// type comes from the SIGNED claim - never from where it arrived. Keying type
// off transport would give the caller a choice of how their token is read.
//
// Was tokens.php, which also held the crypto helpers (now modules/crypto.php)
// and a pile of dead code (JWTGenerate/JWTDecode used a different secret than
// everything else and could not decode a token this app issued).

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

// Absolute, via _CFG_BASEDIR. tokens.php used the relative 'lib/vendor/autoload.php',
// which only resolved because that file sat in the source root - PHP falls back to
// the calling file's own directory. From modules/ the same relative path misses.
require_once _CFG_BASEDIR . '/lib/vendor/autoload.php';
// generateRandomUUID() / generateRandomKey(), used when issuing API keys.
require_once _CFG_BASEDIR . '/modules/crypto.php';
// Proof-of-possession binding for the tokens this app mints - see enforceDpop().
require_once _CFG_BASEDIR . '/modules/dpop.php';

class Auth {

    /* ---- Token types ---------------------------------------------------- */
    const TYPE_SSO   = 'sso';
    const TYPE_API   = 'api';
    const TYPE_LOCAL = 'local'; // Issued by an app's own login, not the SSO
    const TYPE_BFF   = 'bff';
    /**
     * A registered third-party application calling from its own SERVER.
     *
     * Minted by controllers/spaces-app.php against sdk_apps.sdk_ApiSecret, and
     * confined to the `application` route class - see
     * Authorization::authorizeRoute(). It is NOT an `api` token with a
     * narrower scope, and the distinction is the point of having a second
     * type at all:
     *
     *   api   authenticates an integration of THIS system. Its permissions
     *         are whatever the routes it reaches decide.
     *   app   authenticates a CUSTOMER'S system. It carries a bucket and a
     *         path prefix in its claims and may not act outside them, nor on
     *         anything it did not itself create.
     *
     * Because they are separate types, neither can be presented where the
     * other is expected: `app` is absent from TYPES_PRIVILEGED so it cannot
     * reach a private route, and the application route class admits `app`
     * alone so an `api` token cannot reach a customer's endpoints either.
     * Scoping by claim inside one shared type would have made that a matter
     * of every handler remembering to check.
     */
    const TYPE_APP   = 'app';

    /**
     * A short-lived grant for ONE browser to upload, minted by a registered
     * app's SERVER for one of its own users.
     *
     * Issued by SpacesApp::issueUploadSession() (POST sdk/:appID/api/
     * upload-session, an `application` route, so only a holder of an app
     * token can mint one) and accepted ONLY by the `sdk` route class - see
     * AppAuthorization::authorizeSdkRoute(). Its claims carry the folder it
     * may write into, a size and type allowance and a file count, all already
     * narrowed by the app's server; the browser can use them, never widen them.
     *
     * It exists because the browser key (sdk_ApiKey) cannot be kept secret:
     * anything a web page holds, its visitor holds. A key copied out of a page
     * uploads anywhere under the app's prefix, forever. An upload token copied
     * out of a page uploads into one user's folder, within its limits, for
     * minutes.
     *
     * Not privileged and not an app token: it reaches no private, restricted
     * or application route.
     */
    const TYPE_UPLOAD = 'upload';

    /**
     * Types that authenticate a PRINCIPAL and may therefore reach a private
     * route: a person via the SSO, a person via an app's own login, or an
     * application via an API key.
     *
     * An ALLOWLIST, deliberately - not "everything except bff". A denylist puts
     * the burden on whoever adds the next token type to remember to exclude it,
     * and the failure mode is silent privilege escalation. With an allowlist a
     * new type is locked out until it is explicitly admitted.
     *
     * TYPE_LOCAL is listed before its issuing side exists. That grants nothing
     * today: minting one needs _ENV_JWT_LOCAL_KEY, and nothing produces `typ: local`
     * yet. It is here so the gate does not have to be revisited - and so the
     * check reads as a complete policy rather than a patch.
     *
     * TYPE_APP is deliberately NOT here. A third-party app token authenticates
     * a principal - the app - but that principal has no standing on this
     * system's own API; it acts only on the routes written for it. Listing it
     * would hand every customer's server the dashboard's private routes.
     * TYPE_UPLOAD even less so: it is held by a customer's VISITOR.
     */
    const TYPES_PRIVILEGED = [self::TYPE_SSO, self::TYPE_API, self::TYPE_LOCAL];

    /** Every type this system recognises, privileged or not. */
    const TYPES_ALL = [self::TYPE_SSO, self::TYPE_API, self::TYPE_LOCAL, self::TYPE_BFF, self::TYPE_APP, self::TYPE_UPLOAD];

    /**
     * Types THIS system mints, signed with _ENV_JWT_LOCAL_KEY. Every other type
     * (sso) is minted by the SSO and verified with the shared _ENV_JWT_KEY.
     *
     * Until 2026-10-14 every type used the shared key, and the type came from
     * the token's own `typ` claim - so anything holding the SSO's key (the SSO
     * itself, or whoever stole it from there) could mint an `api` or `app`
     * token for this system. Now each type verifies ONLY under its own key: an
     * SSO-signed token that claims `typ: api` fails its signature check.
     */
    const TYPES_LOCALLY_MINTED = [self::TYPE_API, self::TYPE_APP, self::TYPE_BFF, self::TYPE_LOCAL, self::TYPE_UPLOAD];

    /** Shortest local key accepted: 64 bytes, the HS512 minimum php-jwt 7 enforces. */
    const LOCAL_KEY_MIN_LENGTH = 64;

    /**
     * The HS512 key a token of $type is signed and verified with, or null when
     * none is usable - callers then refuse (fail closed).
     *
     * The local key is refused, rather than quietly replaced by the shared one,
     * when it is missing, short, or equal to _ENV_JWT_KEY: any of those would
     * reopen exactly the hole the separation closes, and do it silently.
     *
     * @param  string|null $type
     * @return string|null
     */
    public static function signingKeyFor($type) {
        if (!in_array($type, self::TYPES_LOCALLY_MINTED, true)) {
            return (defined('_ENV_JWT_KEY') && (string)_ENV_JWT_KEY !== '') ? (string)_ENV_JWT_KEY : null;
        }

        $local   = defined('_ENV_JWT_LOCAL_KEY') ? (string)_ENV_JWT_LOCAL_KEY : '';
        $problem = self::localKeyProblem($local, defined('_ENV_JWT_KEY') ? (string)_ENV_JWT_KEY : '');
        if ($problem !== null) {
            error_log("Auth: {$problem} - {$type} tokens can be neither issued nor accepted");
            return null;
        }
        return $local;
    }

    /**
     * Why a local key is unusable, or null if it is fine. Pure, for testing.
     *
     * @return string|null
     */
    public static function localKeyProblem($local, $shared) {
        $local = (string)$local;
        if ($local === '') {
            return 'JWT_LOCAL_KEY is not set';
        }
        if (strlen($local) < self::LOCAL_KEY_MIN_LENGTH) {
            return 'JWT_LOCAL_KEY is shorter than ' . self::LOCAL_KEY_MIN_LENGTH . ' characters';
        }
        if ((string)$shared !== '' && hash_equals((string)$shared, $local)) {
            return "JWT_LOCAL_KEY equals JWT_KEY (the SSO's key); the two must differ";
        }
        return null;
    }

    /**
     * Whether a token type may reach a private route.
     *
     * The single place this question is answered. Both the authorization layer
     * and the router's standalone fallback call it, so the two cannot drift.
     *
     * @param  string|null $type
     * @return bool
     */
    public static function typeIsPrivileged($type) {
        return $type !== null && in_array($type, self::TYPES_PRIVILEGED, true);
    }

    /* ---- Transport names ------------------------------------------------ */
    const HEADER_BFF = 'x-bff-token';

    /**
     * Whether auth cookies get the Secure attribute.
     */
    public static function cookiesAreSecure() {
        return !(defined('_CFG_ENVIRONMENT') && _CFG_ENVIRONMENT == 'development');
    }

    /**
     * Name of the access-token cookie.
     *
     * Namespaced by _CFG_COOKIE_PREFIX so two apps on sibling subdomains cannot
     * overwrite each other. Was 'authorization' - unnamespaced, and named after
     * an HTTP request header rather than reading as a cookie.
     *
     * Deliberately NOT __Host- prefixed: the dashboard SPA reads this cookie by
     * name (services/api.js), and a name that changed between development and
     * production would be a trap. Its Domain attribute is dropped instead,
     * which is where the actual protection comes from.
     */
    public static function cookieAccessName() {
        return (defined('_CFG_COOKIE_PREFIX') ? _CFG_COOKIE_PREFIX : '') . 'at';
    }

    /**
     * Name of the refresh-token cookie.
     *
     * __Host- prefixed wherever Secure is available. That prefix is enforced by
     * the BROWSER: it refuses to store the cookie unless it is Secure, path=/
     * and carries no Domain attribute - which makes it impossible for any
     * subdomain to overwrite. Script never reads this cookie, so the name
     * varying between environments costs nothing.
     */
    public static function cookieRefreshName() {
        $name = (defined('_CFG_COOKIE_PREFIX') ? _CFG_COOKIE_PREFIX : '') . 'rt';
        return self::cookiesAreSecure() ? '__Host-' . $name : $name;
    }

    /** Order in which transports are consulted. First match wins. */
    const SOURCES_ALL    = ['header', 'cookie', 'bff'];
    const SOURCES_BEARER = ['header'];

    /**
     * Routes that must not bootstrap a session from the refresh cookie (see
     * $bootstrapRefresh), keyed as routes.php writes them. Shared base routes,
     * so the list lives here rather than in each project.
     */
    const NO_BOOTSTRAP_ROUTES = ['POST::auth/logout', 'GET::token-exchange'];

    /**
     * The credentials authenticateRoute() reads: SOURCES_ALL for a website,
     * SOURCES_BEARER for an API. Set by public/index.php. null (the default)
     * means the project still authenticates in public/index.php itself, and
     * authenticateRoute() does nothing.
     */
    public $sources = null;

    /** Whether authenticateRoute() has already run for this request. */
    private $routeAuthenticated = false;

    public $access_token = null;
    public $refresh_token = null;
    public $id = null;
    public $uuid = null;
    public $name = null;
    public $email = null;
    public $image = null;
    public $roles = null;
    public $permissions = [];
    public $jti = null;
    public $exp = 0;
    public $duration = 0;
    public $jwt_data = null;
    public $valid = false;      // Token parsed and its signature verified
    public $expired = false;    // Parsed, signature good, but past exp
    public $refresh = false;    // Not expired, but past the refresh threshold
    public $type = null;        // sso | api | bff - from the signed `typ` claim
    public $source = null;      // BC alias of $type
    public $token_source = null;// Which transport the token arrived on
    public $refresh_source = null;// 'header' (client manages its own) or 'cookie'
    public $sso = false;        // SSO is enabled AND this is an SSO token
    public $ssoAppID = null;
    /**
     * The application's OWN user id, and the only identity authorization reads.
     *
     * Every ownership and permission decision goes through this - see
     * Authorization::currentUserId(). It is populated per token type:
     *
     *   local  the `id` claim, authoritative
     *   sso    the SSO user id, PROVISIONAL until resolveUserId() maps it
     *   api    null - an API key is an application, not a person
     *   bff    null
     *
     * $ssoUserID below is now informational: kept for SSO-specific work
     * (matching applicationId, syncing a local user row) but no longer the
     * basis of any access decision. A user generally has BOTH - a local
     * usr_ID for referential integrity and a usr_SSOUserID for the SSO - and
     * keeping the two apart is what lets a project outlive its identity
     * provider.
     */
    public $userId = null;

    /** Whether a project lookup has confirmed $userId. */
    public $userIdResolved = true;

    /**
     * Whether authenticate() may bootstrap a session from the refresh cookie
     * when no access token was sent.
     *
     * Off for NO_BOOTSTRAP_ROUTES (authenticateRoute(); before 2.3.0,
     * public/index.php matched the path itself). Logout used to rotate the refresh token at the SSO a
     * moment before clearing it - a pointless SSO call that left a freshly
     * minted refresh token alive there. Token-exchange is about to replace
     * the session with a new one anyway.
     */
    public $bootstrapRefresh = true;

    /**
     * The result of this request's refresh, if one has run: null, or
     * performRefresh()'s {success, ...} array.
     *
     * A refresh token can be spent exactly once, so a request must never
     * exchange twice. On POST token-refresh the SPA sends only the cookie, so
     * authenticate() has ALREADY refreshed by the time the route handler runs;
     * refreshSSOToken() answers with this rather than spending the rotated
     * token a second time.
     */
    public $refreshResult = null;

    public $ssoUserID = null;
    public $redirect = null;
    public $bff_sid = null;    // Session this BFF token is bound to
    public $scope = null;       // Optional scope carried by a BFF token

    /** DPoP: thumbprint of the key this token is bound to (`cnf.jkt`), or null. */
    public $cnf_jkt = null;
    /** Authorization scheme the token arrived with: 'bearer' or 'dpop'. */
    public $auth_scheme = null;
    /** Whether a valid DPoP proof accompanied this request's bound token. */
    public $dpop_verified = false;
    /** Why DPoP enforcement refused the token, for the 401 message. */
    public $dpop_error = null;

    private $headerCache = null;

    /* ************************************************************************
    *     Entry points
    ************************************************************************* */

    /**
     * Read a token off the request, validate it, and refresh if due.
     *
     * @param array $sources Transports to consult, in order.
     */
    public function authenticate($sources = self::SOURCES_ALL) {
        $this->access_token  = $this->readAccessToken($sources);
        $this->refresh_token = $this->readRefreshToken();

        // A credential the browser attached by itself (a cookie) does not
        // authenticate a state-changing request from another origin. See
        // cookieCredentialAllowed().
        $cookieAllowed = self::cookieCredentialAllowed();
        if ($this->access_token && $this->token_source === 'cookie' && !$cookieAllowed) {
            error_log("Auth: access cookie ignored on {$_SERVER['REQUEST_METHOD']} from origin "
                    . ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? 'none'));
            $this->access_token = null;
            $this->token_source = null;
        }

        if ($this->access_token) {
            $this->isValid($this->access_token);
            $this->enforceDpop();
            $this->handleTokenRefresh();
            return;
        }

        // No access token, but we hold a refresh token: bootstrap a session
        // from it.
        //
        // REQUIRED now that the access token is no longer stored in a cookie.
        // It lives in memory in the browser, so every fresh page load arrives
        // with no access token at all - without this the router would see an
        // unauthenticated request and bounce a perfectly valid session out to
        // the SSO login on every single navigation.
        //
        // This is the cost of keeping the access token out of cookies: one
        // refresh call per page load. There is no way around it, because
        // anything the browser sends automatically IS a cookie.
        //
        // Skipped where a refresh would be wrong - see $bootstrapRefresh.
        if ($this->refresh_token && $this->bootstrapRefresh
            && ($this->refresh_source !== 'cookie' || $cookieAllowed)) {
            $this->performRefresh();
        }
    }

    /**
     * Whether a credential read from a COOKIE may authenticate this request.
     *
     * Cookies are where CSRF lives: the browser attaches them to requests
     * another page triggers. SameSite=Lax keeps them off cross-SITE POSTs, but
     * every *.debrain.cloud host counts as the same site, so a page on any
     * sibling subdomain could still post with them. So for any method other
     * than GET/HEAD/OPTIONS, a cookie credential also needs the request's
     * Origin (or Referer) on _CFG_ALLOWED_ORIGINS. Browsers send Origin on
     * every cross-origin POST; a request with neither header is not from a
     * browser page, and could have sent any cookie it liked anyway.
     *
     * Safe methods are not checked: routes do not change state on GET, and a
     * cross-origin page cannot read the answer (CORS).
     *
     * Covers both a cookie access token (debrain-media's own login) and the
     * refresh cookie bootstrapping a session when no access token was sent.
     */
    public static function cookieCredentialAllowed() {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        return self::originAllowed();
    }

    /**
     * Router entry point (router 3.5.0): authenticate once the route is
     * matched, so the route decides whether a refresh may bootstrap the
     * session. Reads $sources; does nothing while it is null, for a project
     * whose public/index.php still calls checkAuthentication() or
     * checkBearerToken() itself. Runs once per request.
     *
     * @param string $routeKey the matched route as routes.php writes it ('' for none)
     */
    public function authenticateRoute($routeKey) {
        if ($this->sources === null || $this->routeAuthenticated) {
            return;
        }
        $this->routeAuthenticated = true;
        $this->bootstrapRefresh = !in_array((string)$routeKey, self::NO_BOOTSTRAP_ROUTES, true);
        $this->authenticate($this->sources);
    }

    /**
     * Website entry point: header, then cookie, then X-BFF-Token.
     */
    public function checkAuthentication() {
        $this->authenticate(self::SOURCES_ALL);
    }

    /**
     * API entry point: Authorization header only.
     */
    public function checkBearerToken() {
        $this->authenticate(self::SOURCES_BEARER);
    }

    /* ************************************************************************
    *     Transport
    *
    *     The old code repeated the apache_request_headers() case-folding dance
    *     three times and had six near-identical getters. This is that, once.
    ************************************************************************* */

    /**
     * All request headers, keys lowercased.
     */
    private function requestHeaders() {
        if ($this->headerCache !== null) {
            return $this->headerCache;
        }

        $headers = [];

        if (function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $name => $value) {
                $headers[strtolower($name)] = trim($value);
            }
        }

        // Nginx / FastCGI, and anything apache_request_headers() missed.
        foreach ($_SERVER as $name => $value) {
            if (strpos($name, 'HTTP_') === 0) {
                $header = strtolower(str_replace('_', '-', substr($name, 5)));
                if (!isset($headers[$header])) {
                    $headers[$header] = trim($value);
                }
            }
        }

        // Some SAPI configurations expose Authorization outside the HTTP_ prefix,
        // or move it aside during a rewrite.
        if (!isset($headers['authorization'])) {
            if (isset($_SERVER['Authorization'])) {
                $headers['authorization'] = trim($_SERVER['Authorization']);
            } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $headers['authorization'] = trim($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
            }
        }

        $this->headerCache = $headers;
        return $headers;
    }

    private function header($name) {
        $headers = $this->requestHeaders();
        return $headers[strtolower($name)] ?? null;
    }

    /**
     * Strip an optional "Bearer " prefix.
     */
    private static function stripBearer($value) {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', $value, $matches)) {
            return $matches[1];
        }
        // Tolerate a bare token with no prefix.
        return strpos($value, ' ') === false ? $value : null;
    }

    /**
     * Read the Authorization header as [scheme, token].
     *
     * `DPoP <token>` is the scheme RFC 9449 requires for a bound token; it is
     * recorded so enforceDpop() can refuse a bound token sent as Bearer (which
     * is what a thief who copied the token without the key would send) and an
     * unbound token sent as DPoP.
     *
     * @return array|null ['scheme' => 'bearer'|'dpop', 'token' => string]
     */
    private static function parseAuthorization($value) {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^DPoP\s+(\S+)$/i', $value, $matches)) {
            return ['scheme' => 'dpop', 'token' => $matches[1]];
        }
        $token = self::stripBearer($value);
        return $token ? ['scheme' => 'bearer', 'token' => $token] : null;
    }

    /**
     * First access token found across the given transports.
     *
     * Sets $this->token_source to the transport that produced it. That is for
     * logging and debugging only - authorization decisions read $this->type,
     * which comes from inside the signature.
     */
    public function readAccessToken($sources = self::SOURCES_ALL) {
        foreach ($sources as $source) {
            $token = null;
            $this->auth_scheme = 'bearer';

            if ($source === 'header') {
                $parsed = self::parseAuthorization($this->header('authorization'));
                if ($parsed) {
                    $token = $parsed['token'];
                    $this->auth_scheme = $parsed['scheme'];
                }
            } elseif ($source === 'cookie') {
                $name  = self::cookieAccessName();
                $token = isset($_COOKIE[$name]) ? self::stripBearer($_COOKIE[$name]) : null;
            } elseif ($source === 'bff') {
                $token = self::stripBearer($this->header(self::HEADER_BFF));
            }

            if ($token) {
                $this->token_source = $source;
                return $token;
            }
        }

        return null;
    }

    public function readRefreshToken() {
        $header = $this->header('authorization-refresh');
        if ($header) {
            $this->refresh_source = 'header';
            return trim($header);
        }
        $name = self::cookieRefreshName();
        if (!empty($_COOKIE[$name])) {
            $this->refresh_source = 'cookie';
            return trim($_COOKIE[$name]);
        }
        return null;
    }

    /* ************************************************************************
    *     Validation - the single path all three token types run through
    ************************************************************************* */

    /**
     * Verify signature, issuer and time window, then populate this object.
     *
     * Contract preserved from the original: an expired-but-authentic token
     * returns false while setting valid = true and expired = true, because the
     * router distinguishes "bad token" (401) from "expired token" (401-EXP).
     */
    public function isValid($jwt) {
        $this->valid   = false;
        $this->expired = false;
        $this->refresh = false;

        if (!$jwt) {
            return false;
        }

        // Which key to verify with is chosen from the token's own UNVERIFIED
        // type - and that is safe: the signature check below then succeeds only
        // if the token really was signed with that type's key. A token that
        // claims `api` but was signed with the SSO's key is checked against the
        // LOCAL key and fails; claiming `sso` while signed locally fails the
        // other way. The verified claims are the same claims, so the type
        // populateFrom() resolves is the one the key was chosen for.
        $key = self::signingKeyFor(self::resolveType(self::decodeJWT($jwt)['payload'] ?? []));
        if ($key === null) {
            error_log("Invalid JWT Token: no usable verification key for its type");
            return false;
        }

        try {
            // Tolerate small clock differences with the SSO on nbf/iat/exp.
            JWT::$leeway = self::CLOCK_SKEW_LEEWAY;
            $decoded = JWT::decode($jwt, new Key($key, 'HS512'));
            // Normalise to a nested array so the happy path and the expired
            // path below populate through exactly the same code.
            $claims = json_decode(json_encode($decoded), true);
        } catch (Exception $e) {
            if ($e->getMessage() === 'Expired token') {
                // Expired tokens are routine and carry usable claims. Populate
                // from them so the caller knows WHAT expired - an expired API
                // token must not trigger an SSO login redirect.
                $segments = self::decodeJWT($jwt);
                $this->populateFrom($segments['payload'] ?? []);
                $this->valid   = true;
                $this->expired = true;
                return false;
            }

            error_log("Invalid JWT Token: " . $e->getMessage());
            return false;
        }

        $now = (new DateTimeImmutable())->getTimestamp();

        if (($claims['iss'] ?? null) !== _ENV_JWT_APP) {
            error_log("Invalid JWT Issuer: " . ($claims['iss'] ?? 'none') . " vs. " . _ENV_JWT_APP);
            return false;
        }

        // Same leeway as the library's own checks above - without it this manual
        // check would reject a token JWT::decode() had just accepted.
        if (($claims['nbf'] ?? 0) > ($now + self::CLOCK_SKEW_LEEWAY)) {
            error_log("Invalid NBF Date");
            return false;
        }

        $this->populateFrom($claims);

        // NO IP PIN. Tokens still carry the requesting client's `ip`, but only
        // as an audit record. Refusing a token used from a different address
        // never worked - NAT, rotating egress pools and proxies all broke it -
        // and it sat commented out while the docs claimed it was enforced.
        // Token theft is answered instead by DPoP, which binds a token to a
        // key rather than an address: see enforceDpop(), which runs after
        // this, because it needs the request as well as the token.

        $this->valid = true;

        // Into the final slice of its life but not yet expired - due for refresh.
        $fraction = defined('_CFG_TOKEN_REFRESH_THRESHOLD') ? _CFG_TOKEN_REFRESH_THRESHOLD : 0.25;
        if (($this->exp - ($this->duration * $fraction)) < $now) {
            $this->refresh = true;
        }

        return true;
    }

    /**
     * Copy claims onto this object. Shared by the valid and expired paths.
     *
     * @param array $c Claim array
     */
    private function populateFrom(array $c) {
        $this->id          = $c['id'] ?? null;
        $this->uuid        = $c['uuid'] ?? null;
        $this->name        = $c['name'] ?? null;
        $this->email       = $c['email'] ?? null;
        $this->image       = $c['image'] ?? null;
        $this->permissions = $c['permissions'] ?? [];
        $this->jti         = $c['jti'] ?? null;
        $this->exp         = (int)($c['exp'] ?? 0);
        $this->duration    = $this->exp - (int)($c['nbf'] ?? 0);
        $this->bff_sid    = $c['sid'] ?? null;
        $this->scope       = $c['scope'] ?? null;
        $this->cnf_jkt     = (isset($c['cnf']['jkt']) && is_string($c['cnf']['jkt']) && $c['cnf']['jkt'] !== '')
                           ? $c['cnf']['jkt'] : null;

        // Roles and data are handed on as objects, which is the shape the rest
        // of the codebase already reads (roles[0]->name, jwt_data->key).
        $this->roles    = isset($c['roles']) ? json_decode(json_encode($c['roles'])) : null;
        $this->jwt_data = isset($c['data'])  ? json_decode(json_encode($c['data']))  : null;

        $this->type   = self::resolveType($c);
        $this->source = $this->type; // BC: callers read ->source

        if ($this->type === self::TYPE_SSO) {
            $this->ssoAppID  = $c['applicationId'] ?? null;
            $this->ssoUserID = $c['id'] ?? null;

            // PROVISIONAL. An SSO token knows nothing about this application's
            // own user table, so the SSO id stands in until the project maps it
            // to a local one - see Authorization::resolveUserId(). Projects
            // whose owner columns already hold SSO ids never need to.
            $this->userId         = $this->ssoUserID;
            $this->userIdResolved = false;
        } elseif ($this->type === self::TYPE_LOCAL) {
            // A local token was minted against this application's own user
            // table, so its `id` claim IS the local user id - authoritative,
            // nothing to resolve.
            $this->ssoAppID       = null;
            $this->ssoUserID      = $c['ssoUserId'] ?? null; // informational only
            $this->userId         = $c['id'] ?? null;
            $this->userIdResolved = true;
            $this->sso            = false;
        } else {
            // An API or BFF token is not a person. Clearing the SSO flag is what
            // stops the router bouncing an API caller to an SSO login page.
            $this->sso            = false;
            $this->ssoAppID       = null;
            $this->ssoUserID      = null;
            $this->userId         = null;
            $this->userIdResolved = true;
        }
    }

    /**
     * Replace the provisional user id with the application's own.
     *
     * Called by the project's Authorization::resolveUserId() once it has looked
     * the principal up in its user table. Marks the identity settled so the
     * lookup runs at most once per request.
     *
     * @param mixed $userId
     */
    public function reidentify($userId) {
        $this->userId         = ($userId === null || $userId === '') ? null : (string)$userId;
        $this->userIdResolved = true;
    }

    /**
     * The token's type, from the signed claims.
     *
     * Prefers the explicit `typ` claim. Falls back to the first role name,
     * which is how the original code inferred this - necessary because SSO
     * tokens are minted elsewhere and will not carry `typ` until that service
     * adds it. Anything unrecognised is treated as SSO, matching the old
     * default.
     */
    private static function resolveType(array $c) {
        if (!empty($c['typ'])) {
            $typ = strtolower((string)$c['typ']);
            if (in_array($typ, self::TYPES_ALL, true)) {
                return $typ;
            }
            // An unrecognised typ falls through to the role-name inference
            // below rather than being trusted. A signed token carrying a type
            // this build does not know about must not become privileged by
            // default.
            error_log("Auth: unrecognised token typ '{$typ}'");
        }

        $name = '';
        if (isset($c['roles'][0])) {
            $role = $c['roles'][0];
            if (is_array($role) && isset($role['name'])) {
                $name = strtolower((string)$role['name']);
            } elseif (is_object($role) && isset($role->name)) {
                $name = strtolower((string)$role->name);
            } elseif (is_string($role)) {
                $name = strtolower($role);
            }
        }

        if ($name === 'api') return self::TYPE_API;
        if ($name === 'app') return self::TYPE_APP;
        if ($name === 'upload') return self::TYPE_UPLOAD;

        // 'csrf' is the pre-rename spelling of the BFF role. Accepted so a
        // token minted before the rename keeps resolving until its TTL runs out.
        if ($name === 'bff' || $name === 'csrf') return self::TYPE_BFF;

        return self::TYPE_SSO;
    }

    /**
     * Split a JWT without verifying it.
     *
     * ONLY safe for reading claims off a token whose signature has already been
     * checked - which is why the single caller is the expired branch of
     * isValid(), where JWT::decode has verified the signature and rejected the
     * token purely on time.
     */
    public static function decodeJWT($jwt) {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return ['header' => [], 'payload' => []];
        }

        return [
            'header'  => json_decode(JWT::urlsafeB64Decode($parts[0]), true) ?: [],
            'payload' => json_decode(JWT::urlsafeB64Decode($parts[1]), true) ?: [],
        ];
    }

    /* ************************************************************************
    *     DPoP - proof of possession (RFC 9449). See modules/dpop.php.
    ************************************************************************* */

    /**
     * Enforce the DPoP binding of the token on this request.
     *
     * Runs inside authenticate(), so a failure lands as $valid = false BEFORE
     * anything reads the token - every route class and every handler that
     * reaches for $auth sees an invalid token, rather than each having to
     * remember to check a binding. This is the same reason the check is not
     * in the router: protected and public handlers read $auth too.
     *
     *   bound token (carries cnf.jkt)
     *     must arrive as `Authorization: DPoP <token>` with a DPoP proof that
     *     is valid for this request, hashes this token in `ath`, and is signed
     *     by the bound key.
     *   unbound token
     *     must NOT arrive with the DPoP scheme (RFC 9449 §7.1), and is refused
     *     outright if its type is in _CFG_DPOP_REQUIRED_TYPES.
     *
     * Expired tokens are left alone: the router refuses them anyway, and an
     * expired token's proof would only burn a jti for nothing.
     */
    private function enforceDpop() {
        $this->dpop_verified = false;
        $this->dpop_error    = null;

        if (!$this->valid || $this->expired) {
            return;
        }

        if ($this->cnf_jkt === null) {
            if ($this->auth_scheme === 'dpop') {
                $this->rejectDpop('invalid_token', 'This token is not DPoP-bound and must be sent with the Bearer scheme.');
                return;
            }
            if (Dpop::isRequiredFor($this->type)) {
                $this->rejectDpop('invalid_token', "A DPoP-bound token is required for {$this->type} callers.");
            }
            return;
        }

        // A bound token presented as Bearer is exactly what someone who copied
        // the token but not the key would send.
        if ($this->auth_scheme !== 'dpop') {
            $this->rejectDpop('invalid_token', 'This token is DPoP-bound and must be sent with the DPoP scheme and a DPoP proof.');
            return;
        }

        $proof = Dpop::proofFromRequest();
        if (!$proof) {
            $this->rejectDpop('invalid_dpop_proof', $proof === false
                ? 'Exactly one DPoP proof header is required.'
                : 'A DPoP proof header is required with a DPoP-bound token.');
            return;
        }

        $result = Dpop::verify($proof, $_SERVER['REQUEST_METHOD'] ?? 'GET', Dpop::requestUrl(),
                               $this->access_token, $this->cnf_jkt);
        if (!$result->ok) {
            $this->rejectDpop($result->error, $result->message);
            return;
        }

        $this->dpop_verified = true;
    }

    /**
     * Invalidate the token and tell the client why, in the shape RFC 9449 §7.1
     * defines for a DPoP challenge.
     */
    private function rejectDpop($error, $message) {
        $this->valid      = false;
        $this->dpop_error = $message;

        error_log("DPoP refused ({$this->type} token, jti {$this->jti}): {$message}");

        if (!headers_sent()) {
            header('WWW-Authenticate: DPoP error="' . $error . '", error_description="'
                 . str_replace('"', "'", $message) . '", algs="' . Dpop::algList() . '"');
        }
    }

    /**
     * Decide the binding for a token about to be minted at a token endpoint.
     *
     * A proof sent to the endpoint binds the new token to the proof's key; no
     * proof mints a plain bearer token, unless the type is one that
     * _CFG_DPOP_REQUIRED_TYPES says must be bound. The proof has no token to
     * hash yet, so `ath` is not checked here.
     *
     * Static because both token endpoints call it, and SpacesApp::issueToken
     * runs on a controller with no Auth instance of its own.
     *
     * @param  string $type The type about to be minted
     * @return object {ok, jkt|null, error, message}
     */
    public static function dpopForTokenRequest($type) {
        $proof = Dpop::proofFromRequest();

        if ($proof === false) {
            return (object)['ok' => false, 'jkt' => null, 'error' => 'invalid_dpop_proof',
                            'message' => 'Exactly one DPoP proof header is allowed.'];
        }

        if ($proof === null) {
            if (Dpop::isRequiredFor($type)) {
                return (object)['ok' => false, 'jkt' => null, 'error' => 'invalid_dpop_proof',
                                'message' => 'A DPoP proof is required to obtain this token.'];
            }
            return (object)['ok' => true, 'jkt' => null, 'error' => null, 'message' => ''];
        }

        return Dpop::verify($proof, $_SERVER['REQUEST_METHOD'] ?? 'POST', Dpop::requestUrl());
    }

    /* ************************************************************************
    *     Issuing - one envelope for every type this app mints
    ************************************************************************* */

    /**
     * Build the shared claim envelope.
     *
     * Every token this app issues carries the same base claims; the caller adds
     * the type-specific ones. Previously the API and BFF envelopes were built
     * independently and had drifted - the API token put the client IP in `ip`
     * while the BFF token put the SERVER ip there and the client in
     * `alternateIp`. `ip` is the client address for both now.
     *
     * @param string $type sso|api|bff
     * @param array  $opts duration, roles, permissions, id, name, sid, scope, data, jti
     */
    /**
     * Resolve a strtotime-style duration to an absolute expiry timestamp.
     *
     * Durations reach this system as free text - from _CFG_TOKEN_* constants and
     * from sec_apikeys.apk_Duration, a varchar nothing validated on the way in.
     * An unparseable string made DateTimeImmutable::modify() return false, and
     * false->format('U') is a fatal - so a typo in an admin call surfaced as a
     * 500 at mint time rather than an error at key-creation time.
     *
     * A duration that resolves to the past or present is rejected too: it would
     * mint a token that is already expired.
     *
     * Computed in UTC. modify() works on the wall clock of the base's timezone,
     * so in Europe/Berlin '+60 minutes' at 02:14 CEST on the night the clocks
     * go back landed on 02:14 CET - 7200 seconds later. Every token and upload
     * session minted in that hour lived twice as long as configured, and the
     * upload-session cap admitted durations past it. UTC has no repeated or
     * skipped hour. Same instant, so callers comparing against $from's
     * timestamp are unaffected.
     *
     * @param  string                 $duration strtotime-style, e.g. '+60 minutes'
     * @param  DateTimeImmutable|null $from     Base instant (defaults to now)
     * @return int|null Unix timestamp, or null if the string is unusable
     */
    public static function validateDuration($duration, $from = null) {
        if (!is_string($duration) || trim($duration) === '') {
            return null;
        }

        $base = ($from instanceof DateTimeImmutable ? $from : new DateTimeImmutable())
            ->setTimezone(new DateTimeZone('UTC'));

        try {
            // PHP 8.2 warns and returns false; 8.3+ throws. Handle both.
            $modified = @$base->modify($duration);
        } catch (Throwable $e) {
            return null;
        }

        if ($modified === false) {
            return null;
        }

        $timestamp = (int) $modified->format('U');

        return $timestamp > $base->getTimestamp() ? $timestamp : null;
    }

    public static function buildClaims($type, array $opts = []) {
        $issuedAt = new DateTimeImmutable();
        $duration = $opts['duration'] ?? '+30 minutes';

        $expire = self::validateDuration($duration, $issuedAt);
        if ($expire === null) {
            // Last line of defence. Creation-time validation should already have
            // rejected this, so it means a bad value reached storage.
            error_log("Auth: unusable token duration '" . (is_string($duration) ? $duration : gettype($duration)) . "' - falling back to +30 minutes");
            $expire = $issuedAt->getTimestamp() + 1800; // +30 minutes, immune to DST like validateDuration()
        }

        $claims = [
            'iat'         => $issuedAt->getTimestamp(),
            'jti'         => $opts['jti'] ?? base64_encode(random_bytes(16)),
            'iss'         => _ENV_JWT_APP,
            'nbf'         => $issuedAt->getTimestamp(),
            'exp'         => $expire,
            'ip'          => getIp(),
            'typ'         => $type,
            'roles'       => $opts['roles'] ?? [],
            'permissions' => $opts['permissions'] ?? [],
            'data'        => $opts['data'] ?? [],
        ];

        // `ssoUserId` lets a LOCAL token record which SSO identity the same
        // person also holds. A user generally has both - a local id for
        // referential integrity and an SSO id for the provider - and carrying
        // the link means a locally issued token can still be reconciled against
        // the SSO without a second lookup. Informational: authorization reads
        // `id` (and only `id`) as the identity.
        foreach (['id', 'name', 'sid', 'scope', 'applicationId', 'ssoUserId'] as $optional) {
            if (isset($opts[$optional])) {
                $claims[$optional] = $opts[$optional];
            }
        }

        // DPoP binding (RFC 9449 §6): the thumbprint of the client's public
        // key, inside the signature. Present only when the token endpoint
        // received a valid proof - see dpopForTokenRequest().
        if (!empty($opts['jkt'])) {
            $claims['cnf'] = ['jkt' => $opts['jkt']];
        }

        return $claims;
    }

    /**
     * @return array {jwt, claims}
     */
    public static function issue($type, array $opts = []) {
        $claims = self::buildClaims($type, $opts);

        // api/app/bff/local on the local key, sso on the shared one - see
        // TYPES_LOCALLY_MINTED. Fails closed: no usable key, no token.
        $key = self::signingKeyFor($type);
        if ($key === null) {
            throw new RuntimeException("No usable signing key for '{$type}' tokens - check JWT_LOCAL_KEY / JWT_KEY.");
        }

        return [
            'jwt'    => JWT::encode($claims, $key, 'HS512'),
            'claims' => $claims,
        ];
    }

    /* ************************************************************************
    *     BFF - Backend for Frontend
    ************************************************************************* */

    /**
     * Mint a BFF token bound to the current session.
     *
     * Returned to the caller so it can be embedded in a page the backend is
     * already rendering. It is deliberately NOT written to a cookie: the old
     * implementation set the `authorization` cookie, which overwrote the signed
     * in user's SSO session with an anonymous BFF token.
     *
     * Delivery matters more than the token here. Injected into a page body, the
     * token is readable only by same-origin script, so holding it is evidence
     * the caller loaded one of our pages. Handed out by a public mint endpoint
     * it would prove nothing, since any origin could ask for one.
     *
     * @param  string|null $duration strtotime-style, e.g. '+2 hours'
     * @param  string|null $scope    Optional label narrowing what it may call
     * @return string JWT
     */
    public function issueBffToken($duration = null, $scope = null) {
        if (session_id() === '') {
            session_start();
        }

        if (!$duration) {
            $duration = defined('_CFG_TOKEN_BFF_DURATION') ? _CFG_TOKEN_BFF_DURATION : '+120 minutes';
        }

        $role = new stdClass();
        $role->id   = 0;
        $role->name = 'BFF';

        $issued = self::issue(self::TYPE_BFF, [
            'duration' => $duration,
            'roles'    => [$role],
            'sid'      => session_id(),
            'scope'    => $scope,
            'name'     => 'Anonymous',
            'data'     => ['key' => 'Anonymous'],
        ]);

        return $issued['jwt'];
    }

    /**
     * Check the bindings that make a BFF token meaningful.
     *
     * isValid() has already proven the token is authentic and in date. This
     * adds the two checks that tie it to THIS browser session and THIS origin.
     *
     * @return bool
     */
    public function verifyBffBinding() {
        if ($this->type !== self::TYPE_BFF) {
            return false;
        }

        if (session_id() === '') {
            session_start();
        }

        if (!$this->bff_sid || !hash_equals((string)$this->bff_sid, (string)session_id())) {
            error_log("BFF: token is not bound to this session");
            return false;
        }

        if (!self::originAllowed()) {
            error_log("BFF: origin not allowed - " . ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? 'none'));
            return false;
        }

        return true;
    }

    /**
     * Origins permitted to make credentialed calls.
     *
     * Single source of truth, shared with the CORS headers in public/index.php.
     * Those had drifted apart: .htaccess advertised "*" while index.php kept an
     * allowlist.
     */
    public static function allowedOrigins() {
        return defined('_CFG_ALLOWED_ORIGINS') ? _CFG_ALLOWED_ORIGINS : [];
    }

    /**
     * Whether the request's origin is on the allowlist.
     *
     * A request carrying neither Origin nor Referer is allowed. That is not a
     * gap: X-BFF-Token is a custom header, and a cross-origin page cannot set
     * one without passing a CORS preflight this server refuses. The origin
     * check is defence in depth on top of that and the session binding.
     */
    public static function originAllowed() {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

        if (!$origin && !empty($_SERVER['HTTP_REFERER'])) {
            $parts = parse_url($_SERVER['HTTP_REFERER']);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host']
                        . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }

        if (!$origin) {
            return true;
        }

        return in_array($origin, self::allowedOrigins(), true);
    }

    /* ************************************************************************
    *     SSO
    *
    *     exchange and refresh previously duplicated their entire tail and used
    *     two different HTTP clients (APICall() and hand-rolled curl), with the
    *     development nbf delay set to 5 seconds in one and 3 in the other.
    ************************************************************************* */

    /**
     * POST JSON to an SSO endpoint.
     *
     * @return object|null Decoded response, or null if the call itself failed
     */
    /**
     * POST JSON to the SSO; the decoded reply, or null on a transport failure.
     *
     * Protected rather than private so tests can stand in for the SSO.
     */
    protected function ssoPost($url, $payload, $timeout = 30) {
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => array(
                'Accept: application/json',
                'Content-Type: application/json'
            ),
        ));

        $raw   = curl_exec($curl);
        $error = curl_error($curl);

        if ($raw === false) {
            error_log("SSO call failed: {$url} - {$error}");
            return null;
        }

        return json_decode($raw);
    }

    /**
     * Tolerance, in seconds, for clock skew between this server and the SSO.
     *
     * The SSO signs a token a moment before we receive it, and a small clock
     * difference puts `nbf` in our future - so a perfectly good token looks
     * not-yet-valid. The original code handled this by SLEEPING (3 seconds in
     * one path, 5 in another) until the clock caught up.
     *
     * That became untenable once the access token left the cookie: the session
     * is now bootstrapped from the refresh token on every page load, so a sleep
     * would have added 3 seconds to every single navigation in development.
     *
     * Leeway is the correct fix regardless - it costs nothing, applies in every
     * environment, and is what the JWT spec allows for exactly this reason.
     */
    const CLOCK_SKEW_LEEWAY = 10;

    /**
     * Take a freshly issued {accessToken, refreshToken} pair, validate it and
     * install it. Shared by exchange and refresh.
     *
     * @return bool
     */
    private function acceptTokenPair($tokens) {
        if (!isset($tokens->accessToken)) {
            return false;
        }

        $this->access_token  = $tokens->accessToken;
        $this->refresh_token = $tokens->refreshToken ?? null;


        if (!$this->isValid($this->access_token) || $this->expired) {
            return false;
        }

        $this->setAuthCookies();
        return true;
    }

    /**
     * Redirect to the SSO login screen.
     */
    public function requestSSOLogin() {
        global $router;

        $redirect = "/"; // Route originally asked for, returned to after login

        if ($router->page) {
            $redirect = $router->page;
            if (substr($router->page, 0, 15) == "/token-exchange") {
                $this->clearAuthCookies();
                error_log("SSO - Circular re-routing");
                if ($router->debug) {
                    header("Error-Log: Circular re-routing");
                }
                $router->redirected = true;
                $router->go('401');
            }
        }

        $redirecturl = urlencode(_CFG_BASE . "token-exchange");
        $location = _CFG_SSO_LOGIN_URL
                  . "?appId="       . _ENV_SSO_APPID
                  . "&apiKey="      . _ENV_SSO_SECRET
                  . "&state="       . base64_encode($redirect)
                  . "&redirecturl=" . $redirecturl;

        $this->clearAuthCookies();
        header("Location: " . $location);
        die();
    }

    /**
     * Exchange the short-lived SSO exchange token for a real token pair.
     */
    public function exchangeSSOToken() {
        global $router;

        $data = json_decode(file_get_contents('php://input'), true);
        if (is_array($data)) {
            $_REQUEST = $data;
        }

        $exchange_token = $_REQUEST['token'] ?? '';
        $this->redirect = base64_decode($_REQUEST['state'] ?? '');

        $payload = new stdClass();
        $payload->token = $exchange_token;

        $response = $this->ssoPost(_CFG_SSO_EXCHANGE_TOKEN_URL, $payload);

        if (isset($response->success) && $response->success == true
            && $this->acceptTokenPair($response->data)) {

            // $this IS the request's Auth now (modules/router/router.php no longer builds
            // a fresh one), so both of these already point here. Kept
            // explicit so the global can never be left on a stale object
            // again - Authorization::auth() reads the global.
            $GLOBALS['auth']    = $this;
            $router->auth       = $this;
            $router->redirected = true;
            header("Location: " . rtrim(_CFG_BASE, '/') . $this->redirect);
            die();
        }

        $err_msg = json_encode($response);
        error_log('Error while exchanging token: ' . $err_msg);
        $router->redirected = true;
        if ($router->debug) {
            header("Error-Log: Error while exchanging token: " . $err_msg);
        }
        $router->go('401');
    }

    /**
     * Trade the refresh token for a new pair.
     *
     * Pure: performs the exchange and reports what happened. The route handler
     * below adds the response headers. Splitting these is what let the internal
     * auto-refresh stop depending on $router.
     *
     * Every outcome is kept in $refreshResult - see there.
     *
     * @return array {success, ...}
     */
    private function performRefresh($old_refresh_token = null) {
        return $this->refreshResult = $this->exchangeRefreshToken($old_refresh_token);
    }

    /** The exchange itself, for performRefresh(). */
    private function exchangeRefreshToken($old_refresh_token = null) {
        try {
            $refresh = $old_refresh_token ?? $this->refresh_token;

            if (!$refresh) {
                return array("success" => false, "msg" => "No refresh token available", "code" => "NO_REFRESH_TOKEN");
            }

            $payload = new stdClass();
            $payload->applicationId = _ENV_SSO_APPID;
            $payload->refreshToken  = $refresh;

            $response = $this->ssoPost(_CFG_SSO_REFRESH_TOKEN_URL, $payload);

            if (isset($response->success) && $response->success == true) {
                if ($this->acceptTokenPair($response->data)) {
                    // The access token goes back on a header so the SPA can pick
                    // up a mid-session rotation without a call of its own.
                    header("Bearer-Token: " . $this->access_token);

                    $result = array(
                        "success"      => true,
                        "access_token" => $this->access_token,
                        "expiration"   => $this->exp,
                        "duration"     => $this->duration,
                    );

                    // THE REFRESH TOKEN IS ONLY RETURNED TO A CALLER THAT
                    // SUPPLIED ONE ITSELF.
                    //
                    // It used to be returned unconditionally, in both the body
                    // and a Refresh-Token header - which handed the credential
                    // that HttpOnly exists to protect to any script that called
                    // /token-refresh, defeating the point of the cookie.
                    //
                    // A client that sent it in the Authorization-Refresh header
                    // is managing its own tokens and has nowhere else to get the
                    // replacement, so it still gets one. A browser gets nothing:
                    // its copy was rotated in the HttpOnly cookie, which is the
                    // only place it belongs.
                    if ($this->refresh_source === 'header' || $old_refresh_token !== null) {
                        header("Refresh-Token: " . $this->refresh_token);
                        $result['refresh_token'] = $this->refresh_token;
                    }

                    return $result;
                }

                // A token the SSO just minted failed validation. Do not keep a
                // half-broken session around.
                $this->clearAuthCookies();
                error_log("Invalid Refresh Token");
                return array("success" => false, "msg" => "Invalid Refresh Token", "code" => "INVALID_REFRESH_TOKEN");
            }

            if (isset($response->error) && $response->error === 'invalid_grant') {
                // The refresh token was already spent, which can mean it was
                // stolen and replayed. End the session rather than reissuing.
                $this->clearAuthCookies();
                error_log('Refresh token reuse detected. Forcing logout.');
                return array("success" => false, "msg" => "Invalid grant. Possible token theft.", "code" => "INVALID_GRANT");
            }

            $err_msg = json_encode($response);
            error_log('Error while refreshing token: ' . $err_msg);
            return array("success" => false, "msg" => "Error while refreshing token: " . $err_msg, "code" => "REFRESH_FAILED");

        } catch (Exception $e) {
            $err_msg = $e->getMessage();
            error_log('Caught exception while refreshing token: ' . $err_msg);
            return array("success" => false, "msg" => "Caught exception while refreshing token: " . $err_msg, "code" => "REFRESH_FAILED");
        }
    }

    /**
     * Route handler for POST /token-refresh.
     *
     * STATUS CODE, not just a body flag. performRefresh() reports failure as
     * `['success' => false, 'msg' => ...]`, and this handler used to return
     * that array as-is - which the router serialises with a 200. So "your
     * session is over" and "here is your new token" arrived with the same
     * status, and a client could only tell them apart by parsing the body.
     *
     * That is survivable for a hand-written caller and not survivable for an
     * interceptor: ApiService retries on 401, and a refresh that answers 200
     * on failure makes the retry fire against a token that was never issued.
     *
     * 401, specifically, and not 403: the refresh cookie is missing, expired
     * or already spent. That is an authentication state the caller can fix by
     * signing in, which is what 401 means. 403 would say the credential was
     * understood and refused, and invite a client to stop retrying forever.
     *
     * Since 2.1.0 the body is in the app's response format: on success the
     * token payload ({access_token, expiration, duration[, refresh_token]}),
     * on failure {message, code} - NO_REFRESH_TOKEN, INVALID_REFRESH_TOKEN,
     * INVALID_GRANT or REFRESH_FAILED. The `success` and `msg` keys are gone;
     * performRefresh()'s internal array still carries them.
     */
    public function refreshSSOToken($old_refresh_token = null) {
        // Runs on the request's own Auth (modules/router/router.php), which has usually
        // refreshed already: the SPA sends only the cookie, so authenticate()
        // bootstrapped from it before routing. Report THAT result - success
        // or failure - instead of exchanging again with the token it just
        // rotated (or, on failure, the one the SSO just refused).
        //
        // An explicit token in the call is a deliberate new exchange.
        $result = ($old_refresh_token === null && $this->refreshResult !== null)
                ? $this->refreshResult
                : $this->performRefresh($old_refresh_token);

        if (!empty($result['success'])) {
            unset($result['success']);
            return new AppResponse(true, $result);
        }

        return new AppResponse(false, [
            'message' => $result['msg'] ?? 'Could not refresh the session.',
            'code'    => $result['code'] ?? 'REFRESH_FAILED',
        ], 401);
    }

    /**
     * Refresh automatically when the current token is due.
     *
     * Only SSO tokens refresh. An API caller re-authenticates against
     * /apikey/token with its key and secret; a BFF token is reissued with the
     * next page render.
     */
    private function handleTokenRefresh() {
        if (!$this->valid || !$this->refresh_token) {
            return;
        }
        if (!$this->expired && !$this->refresh) {
            return;
        }
        if ($this->type !== self::TYPE_SSO) {
            return;
        }

        // acceptTokenPair() re-runs isValid(), so this object already reflects
        // the new token when the refresh succeeds.
        $this->performRefresh();
    }

    /* ************************************************************************
    *     Cookies
    ************************************************************************* */

    /**
     * When the auth cookies themselves should fall out of the browser.
     *
     * Both use this, and it is the REFRESH window rather than the access
     * token's exp. The access cookie used to expire at exactly the token's exp,
     * which meant that the moment a session lapsed the cookie vanished too - so
     * the SPA could no longer tell "your session expired" from "you were never
     * signed in" and reported the second for both (see api.js).
     *
     * Keeping the container alive past the token inside it is safe: expiry is
     * enforced from the SIGNED exp claim on every request, never from how long
     * the browser happened to keep the cookie. An outdated cookie authenticates
     * nobody - it just lets the client see that it once had a session and reach
     * for the refresh flow.
     */
    private static function cookieExpiry() {
        $window = defined('_CFG_TOKEN_REFRESH_COOKIE_LIFETIME') ? _CFG_TOKEN_REFRESH_COOKIE_LIFETIME : '+30 days';
        $expiry = self::validateDuration($window);

        // Falls back to 30 days rather than 0, which setcookie() reads as a
        // session cookie and would silently log everyone out on browser close.
        return $expiry ?: (time() + (30 * 24 * 60 * 60));
    }

    /**
     * Shared cookie attributes.
     *
     * NOTE: no Domain attribute. The previous code set "." . $host to share the
     * cookies with every sibling subdomain, but nothing uses that - the SPA
     * resolves its API base to the SAME origin as the page it was served from
     * (applications/dashboard/src/services/config.js). Meanwhile the shared
     * scope let any subdomain write these cookies, so a compromised or
     * forgotten sibling host could overwrite a user's session or BFF token.
     * Omitting Domain makes them host-only, readable and writable by exactly
     * the host that set them.
     */
    private static function cookieOptions() {
        return [
            'path'     => '/',
            'samesite' => 'Lax',
            'secure'   => self::cookiesAreSecure(),
        ];
    }

    /**
     * Write the refresh cookie.
     *
     * THE ACCESS TOKEN IS DELIBERATELY NOT STORED IN A COOKIE.
     *
     * CSRF exists for exactly one reason: browsers attach cookies to
     * cross-site requests automatically. A credential that is never in a
     * cookie cannot be made to ride along on a request the user did not
     * initiate - an attacker's page can fire requests at this API, but they
     * arrive with no Authorization header, because setting one requires script
     * running on our own origin. That makes CSRF structurally impossible
     * against these routes rather than merely mitigated, which is why no CSRF
     * token is needed to protect them.
     *
     * The access token is instead injected into the rendered page (see
     * pages/dashboard.php) and held in memory by the SPA.
     *
     * The refresh token MUST remain a cookie - it is what bootstraps a session
     * when the browser's memory is empty - and it is HttpOnly, so script never
     * touches it. That is not a CSRF hole: SameSite=Lax keeps it off cross-site
     * POST and fetch, and /token-refresh is POST-only, so a cross-site request
     * cannot drive it. The worst an attacker achieves is a token rotation they
     * are unable to read.
     */
    private function setAuthCookies($host = null) {
        setcookie(self::cookieRefreshName(), $this->refresh_token,
            self::cookieOptions() + ['expires' => self::cookieExpiry(), 'httponly' => true]);

        // Clear any access cookie left over from before this change, so a
        // browser does not keep presenting a stale token alongside the header.
        $this->clearAccessCookie();
    }

    /**
     * Expire the access cookie, including its pre-rename name.
     */
    private function clearAccessCookie() {
        $expired = self::cookieOptions() + ['expires' => time() - 3600, 'httponly' => false];
        setcookie(self::cookieAccessName(), '', $expired);
        setcookie('authorization', '', ['path' => '/', 'expires' => time() - 3600]);
    }

    /**
     * POST /auth/logout - end the session.
     *
     * Needed on the server because the refresh cookie is HttpOnly: script
     * cannot clear it. The old client-side logout only deleted the access
     * cookie, which meant the refresh token survived and the very next page
     * load silently signed the user back in.
     *
     * Runs on the request's own Auth, which read the refresh cookie but did
     * NOT refresh from it (public/index.php turns $bootstrapRefresh off for
     * this route) - so the token revoked below is the one the browser holds,
     * not a replacement minted a moment earlier.
     *
     * @return array
     */
    public function logout() {
        $revoked = $this->revokeAtSso($this->refresh_token);

        $this->clearAuthCookies();

        $this->access_token  = null;
        $this->refresh_token = null;
        $this->valid         = false;

        if (session_id() !== '') {
            session_destroy();
        }

        return ['message' => 'Signed out', 'ssoRevoked' => $revoked];
    }

    /**
     * Ask the SSO to revoke a refresh token. Best effort.
     *
     * Without this, clearing the cookie ends the session only in THIS browser:
     * a refresh token copied before logout keeps minting access tokens until
     * it expires. Optional, because it needs a revoke endpoint on the SSO -
     * see _CFG_SSO_REVOKE_TOKEN_URL in configuration.php. Never blocks a
     * logout: short timeout, and any failure is logged, not returned.
     *
     * @return bool|null true revoked, false refused/failed, null not configured
     *                   or nothing to revoke
     */
    private function revokeAtSso($refreshToken) {
        if (!defined('_CFG_SSO_REVOKE_TOKEN_URL') || !_CFG_SSO_REVOKE_TOKEN_URL || !$refreshToken) {
            return null;
        }

        $payload = new stdClass();
        $payload->applicationId = _ENV_SSO_APPID;
        $payload->refreshToken  = $refreshToken;

        try {
            $response = $this->ssoPost(_CFG_SSO_REVOKE_TOKEN_URL, $payload, 5);
        } catch (Throwable $e) {
            error_log('SSO revoke failed: ' . $e->getMessage());
            return false;
        }

        if (isset($response->success) && $response->success == true) {
            return true;
        }
        error_log('SSO revoke refused: ' . json_encode($response));
        return false;
    }

    private function clearAuthCookies($host = null) {
        $options = self::cookieOptions() + ['expires' => time() - 3600];

        setcookie(self::cookieAccessName(),  '', $options + ['httponly' => false]);
        setcookie(self::cookieRefreshName(), '', $options + ['httponly' => true]);

        // Also clear the pre-rename cookies, so a browser holding a session from
        // before this change does not keep presenting it alongside the new ones.
        $legacy = ['path' => '/', 'expires' => time() - 3600];
        setcookie('authorization', '', $legacy);
        setcookie('authorization-refresh', '', $legacy);
    }

    /* ************************************************************************
    *     API KEYS
    *
    *     Merged in from modules/api_keys.php so that all three token types are
    *     issued, validated and documented in one file. Keeping keys separate
    *     was how the claim envelope drifted in the first place: that file built
    *     its own claim array by hand, with the client IP in `ip` where the BFF
    *     minter put the SERVER ip.
    ************************************************************************* */

    /**
     * The request BODY's fields: a JSON object, else form fields. Never the
     * query string.
     *
     * These handlers used to read $_REQUEST, which PHP fills from the query
     * string too - so `GET apikey/token?key=...&secret=...` minted a token, and
     * the key and SECRET landed in the web server's access log, proxy logs and
     * browser history. Credentials travel in the body only; the routes are
     * also POST-only now (routes.php).
     *
     * @return array
     */
    private static function requestBody() {
        $raw  = file_get_contents('php://input');
        $json = ($raw !== '' && $raw !== false) ? json_decode($raw, true) : null;
        return is_array($json) ? $json : $_POST;
    }

    /**
     * Issue a new API key/secret pair.
     *
     * The secret is returned exactly once - only its bcrypt hash is stored.
     *
     * @return AppResponse 201 {key, secret, duration}
     */
    public function createApiKey() {
        global $connObj;

        $in = self::requestBody();

        $name     = $in['name'] ?? '';
        $duration = $in['duration'] ?? null;

        // Validated HERE, at creation, rather than discovered at mint time. The
        // column is a free-text varchar and nothing checked it, so a typo used
        // to be stored happily and then fatal every time the key was used.
        if ($duration === null || trim((string)$duration) === '') {
            $duration = defined('_CFG_TOKEN_API_DURATION') ? _CFG_TOKEN_API_DURATION : '+60 minutes';
        } elseif (self::validateDuration($duration) === null) {
            $msg = "Invalid duration '{$duration}'. Expected a future offset such as '+60 minutes'.";
            return new AppResponse(false, ["message" => $msg, "code" => "INVALID_DURATION"], 400);
        }

        $key    = generateRandomUUID();
        $secret = generateRandomKey();
        $hash   = password_hash($secret, PASSWORD_BCRYPT);

        $sSQL = "INSERT INTO sec_apikeys (
                        apk_IP,
                        apk_Type,
                        apk_Name,
                        apk_Key,
                        apk_Secret,
                        apk_Duration,
                        apk_Status,
                        apk_CreatedDate )
                    VALUES ( '*', 'API', ?, ?, ?, ?, 'active', ? )";

        $connObj->prepared($sSQL, "sssss", [$name, $key, $hash, $duration, date("Y-m-d H:i:s")]);

        return new AppResponse(true, [
            "key"      => $key,
            "secret"   => $secret,
            "duration" => $duration,
        ], 201);
    }

    /**
     * Rotate the secret on an existing key.
     */
    public function resetApiKey() {
        global $connObj;

        $in = self::requestBody();

        $key    = $in['key'] ?? '';
        $secret = generateRandomKey();
        $hash   = password_hash($secret, PASSWORD_BCRYPT);

        $sSQL = "SELECT apk_ID, apk_Duration FROM sec_apikeys WHERE apk_Key = ? LIMIT 1";
        $rows = $connObj->preparedQuery($sSQL, "s", [$key]);

        if (!count($rows)) {
            return new AppResponse(false, ["message" => 'Invalid key', "code" => "KEY_NOT_FOUND"], 404);
        }

        // This read $rows[0]->id before, which does not exist - the SELECT
        // aliases nothing, so the property is apk_ID. $id came back null, the
        // UPDATE matched nothing via `WHERE apk_ID = NULL`, and the caller was
        // handed a new secret plus a success response while the stored hash
        // never changed. The key silently stopped working.
        $id = $rows[0]->apk_ID;

        $sSQL = "UPDATE sec_apikeys SET apk_Secret = ? WHERE apk_ID = ?";
        $connObj->prepared($sSQL, "si", [$hash, $id]);

        if ($connObj->affected_rows() < 1) {
            error_log("resetApiKey: no row updated for apk_ID {$id}");
            return new AppResponse(false, ["message" => 'Could not update key', "code" => "KEY_UPDATE_FAILED"], 500);
        }

        // Rotating a secret is the response to a leak, so the tokens minted
        // from the old one end now rather than at their exp.
        $revoked = self::revokeSessions(self::apiKeySessionKey($id));

        return array("key" => $key, "secret" => $secret, "revokedTokens" => $revoked);
    }

    /**
     * Exchange a key/secret pair for an API token.
     *
     * Lifetime comes from the key's own apk_Duration, so integrations can be
     * issued short- or long-lived tokens independently.
     */
    public function getApiToken() {
        global $connObj;

        $in = self::requestBody();

        $key    = $in['key'] ?? '';
        $secret = $in['secret'] ?? '';
        $ip     = getIp();

        $sSQL = "SELECT apk_ID, apk_Name, apk_Secret, apk_Duration FROM sec_apikeys WHERE apk_Key = ? AND apk_Status = 'active' LIMIT 1";
        $rows = $connObj->preparedQuery($sSQL, "s", [$key]);

        if (!count($rows) || !password_verify($secret, $rows[0]->apk_Secret)) {
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'N/D';
            $referer   = $_SERVER['HTTP_REFERER'] ?? '';
            // Deliberately the same message and status for an unknown key and a
            // bad secret, so this cannot be used to enumerate keys.
            error_log("Invalid API credentials: " . $ip . "-" . $key . "-" . $referer . "-" . $userAgent);
            // AppResponse, NOT header('HTTP/1.1 401'): the router calls
            // http_response_code() with its own code after the handler
            // returns, so a status set with header() was silently replaced by
            // 200 - every refusal in this class answered "200 OK" with an
            // error body. tests/e2e-dpop.php is what caught it.
            return new AppResponse(false, ["message" => 'Invalid key', "code" => "INVALID_CREDENTIALS"], 401);
        }

        // A key stored before durations were validated may still hold junk.
        $duration = $rows[0]->apk_Duration;
        if (self::validateDuration($duration) === null) {
            $fallback = defined('_CFG_TOKEN_API_DURATION') ? _CFG_TOKEN_API_DURATION : '+60 minutes';
            error_log("API key {$rows[0]->apk_ID} has unusable duration '{$duration}' - using {$fallback}");
            $duration = $fallback;
        }

        // DPoP: a proof sent with this request binds the token to the
        // caller's key. Checked after the credentials, so an unauthenticated
        // caller cannot use this endpoint to burn proof jtis.
        $binding = self::dpopForTokenRequest(self::TYPE_API);
        if (!$binding->ok) {
            // `error` keeps the RFC 9449 error string (invalid_dpop_proof)
            // for DPoP client libraries that look for it.
            return new AppResponse(false, [
                "message" => $binding->message,
                "code"    => "INVALID_DPOP_PROOF",
                "error"   => $binding->error,
            ], 400);
        }

        // After the credentials, so only a genuine key holder learns this.
        if (self::signingKeyFor(self::TYPE_API) === null) {
            return new AppResponse(false, ["message" => 'Token issuing is not configured on this server.',
                                           "code"    => 'TOKEN_ISSUING_UNAVAILABLE'], 503);
        }

        $role = new stdClass();
        $role->id   = $rows[0]->apk_ID;
        $role->name = 'API';

        $issued = self::issue(self::TYPE_API, [
            'duration'    => $duration,
            'id'          => $rows[0]->apk_ID,
            'name'        => $rows[0]->apk_Name,
            'roles'       => [$role],
            'permissions' => [],
            'data'        => ['key' => $rows[0]->apk_Name],
            'jkt'         => $binding->jkt,
        ]);

        // Grouped by key, so rotating or revoking the key can end every token
        // minted from it in one statement - see resetApiKey()/revokeApiKey().
        // AppAuthorization::tokenIsRevoked() checks this row on every request.
        self::openSession($issued['claims'], self::apiKeySessionKey($rows[0]->apk_ID), $rows[0]->apk_Name);

        return $issued['jwt'];
    }

    /** Revocation group for the tokens minted from one API key. */
    public static function apiKeySessionKey($apkID) {
        return 'apikey:' . (int)$apkID;
    }

    /**
     * POST /apikey/revoke - disable a key and end every token minted from it.
     *
     * The key stops minting (apk_Status) and its outstanding tokens stop
     * working (sec_sessions) in the same call. Doing only the first would
     * leave a leaked token usable for the rest of its lifetime.
     */
    public function revokeApiKey() {
        global $connObj;

        $in = self::requestBody();

        $key  = $in['key'] ?? '';
        $rows = $connObj->preparedQuery("SELECT apk_ID FROM sec_apikeys WHERE apk_Key = ? LIMIT 1", "s", [$key]);

        if (!count($rows)) {
            return new AppResponse(false, ["message" => 'Invalid key', "code" => "KEY_NOT_FOUND"], 404);
        }

        $id = $rows[0]->apk_ID;
        $connObj->prepared("UPDATE sec_apikeys SET apk_Status = 'revoked' WHERE apk_ID = ?", "i", [$id]);
        $revoked = self::revokeSessions(self::apiKeySessionKey($id));

        return array("key" => $key, "revokedTokens" => $revoked);
    }

    /* ************************************************************************
    *     Token sessions
    *
    *     sec_sessions holds one row per issued token so that a token can stop
    *     working before its exp. A JWT is self-contained by design, which is
    *     what makes it fast and what makes it impossible to withdraw - this
    *     table buys the withdrawal back at the cost of a lookup.
    ************************************************************************* */

    /**
     * Record an issued token so it can be revoked later.
     *
     * ses_Token holds the jti, NEVER the JWT: the row is a revocation record,
     * not a credential store, and a table that held live bearer tokens would
     * turn one SQL read into a full compromise.
     *
     * $sessionKey groups tokens that should die together. An API key passes
     * 'apikey:<apk_ID>' and a third-party app passes 'app:<sdk_ID>', so
     * rotating either credential can revoke every token
     * minted from the old one in a single UPDATE, which is the only behaviour
     * that makes rotation an answer to a leak rather than a delayed one.
     *
     * @param  array       $claims     The claim set that was just signed
     * @param  string|null $sessionKey Revocation group, or null for none
     * @param  string|null $tokenName  Human label, for reading the table later
     * @return bool
     */
    public static function openSession(array $claims, $sessionKey = null, $tokenName = null) {
        global $connObj;

        $sSQL = "INSERT INTO sec_sessions
                    (ses_Session, ses_IP, ses_TokenName, ses_Token, ses_TokenDate, ses_TokenExpiration, ses_Status)
                 VALUES (?, ?, ?, ?, ?, ?, 'active')";

        return $connObj->prepared($sSQL, "ssssii", [
            $sessionKey,
            getIp(),
            $tokenName,
            $claims['jti'],
            $claims['nbf'],
            $claims['exp'],
        ]);
    }

    /**
     * Revoke every still-active token in a revocation group.
     *
     * Only rows that are currently 'active' are touched, so re-running this is
     * harmless and the affected-row count is a truthful answer to "how many
     * live tokens did that rotation kill?" rather than a count of rows that
     * were already dead.
     *
     * @param  string $sessionKey e.g. 'app:17'
     * @return int Number of tokens revoked
     */
    public static function revokeSessions($sessionKey) {
        global $connObj;

        if (!$sessionKey) {
            return 0;
        }

        $sSQL = "UPDATE sec_sessions SET ses_Status = 'revoked'
                  WHERE ses_Session = ? AND ses_Status = 'active'";
        $connObj->prepared($sSQL, "s", [$sessionKey]);

        return (int)$connObj->affected_rows();
    }

    /**
     * Revoke ONE token, and only if it belongs to $sessionKey.
     *
     * The group is part of the WHERE clause rather than checked beforehand, so
     * a caller naming a jti from another group revokes nothing and cannot tell
     * from the answer whether that jti exists.
     *
     * @param  string $jti
     * @param  string $sessionKey e.g. 'upload:17'
     * @return bool   Whether an active token was revoked
     */
    public static function revokeSession($jti, $sessionKey) {
        global $connObj;

        if (!$jti || !$sessionKey) {
            return false;
        }

        $sSQL = "UPDATE sec_sessions SET ses_Status = 'revoked'
                  WHERE ses_Token = ? AND ses_Session = ? AND ses_Status = 'active'";
        $connObj->prepared($sSQL, "ss", [(string)$jti, (string)$sessionKey]);

        return (int)$connObj->affected_rows() > 0;
    }

    /**
     * Whether the session row behind a token is still active.
     *
     * getApiToken() and SpacesApp::issueToken() write a sec_sessions row per
     * issued token, which is what makes revocation possible - flip ses_Status
     * and the token stops working before its exp.
     *
     * Wired in through AppAuthorization::tokenIsRevoked(), unconditionally for
     * `api` and `app` tokens. A token with no row is refused.
     */
    public static function isSessionActive($jti) {
        global $connObj;

        if (!$jti) {
            return false;
        }

        $sSQL = "SELECT ses_IP, ses_Status FROM sec_sessions WHERE ses_Token = ? LIMIT 1";
        $rows = $connObj->preparedQuery($sSQL, "s", [$jti]);

        if (!count($rows)) {
            error_log("Token session not found: {$jti}");
            return false;
        }

        if ($rows[0]->ses_Status !== 'active') {
            error_log("Token session revoked: {$jti}");
            return false;
        }

        return true;
    }

    /**
     * POST /apikey/check-token - report on a token supplied in the body.
     *
     * Runs the same validator as every other entry point, rather than the
     * separate weaker rule set api_keys.php used to carry.
     */
    public function checkValidToken() {
        $in = self::requestBody();

        $jwt = $in['jwt'] ?? '';

        if (!$jwt) {
            return new AppResponse(false, ["message" => "No token supplied", "code" => "NO_TOKEN"], 400);
        }

        // A throwaway Auth so the request's own $auth is left untouched.
        $probe = new Auth();
        $valid = $probe->isValid($jwt);

        if (!$valid && !$probe->expired) {
            return new AppResponse(false, ["message" => "Invalid token", "code" => "INVALID_TOKEN"], 400);
        }

        // The old version compared its helper's result against `true`, but that
        // helper returned a token object or an error string and never `true` -
        // so this endpoint could not report a valid token at all.
        return array(
            "valid"      => $valid,
            "expired"    => $probe->expired,
            "type"       => $probe->type,
            "expires_in" => $probe->exp - time(),
            "roles"      => $probe->roles,
            "message"    => $valid ? "Valid" : "Expired token",
        );
    }
}
