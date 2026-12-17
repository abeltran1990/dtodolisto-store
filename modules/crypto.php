<?php
// Version 1.0.0
//
// Generic cryptography and random-generation helpers.
//
// This module has NO dependencies - no config constants, no database, no
// request globals. Every key or secret it needs is passed in by the caller.
// That is deliberate: it is the bottom tier of the security stack and should
// drop into any project unchanged.
//
// Extracted from tokens.php, which had grown to hold three unrelated concerns
// (this, the auth runtime, and the SSO protocol).

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

/* ************************************************************************
*
*     Password hashing
*
************************************************************************* */

/**
 * Hash a password for storage.
 *
 * @param  string $password
 * @return string bcrypt hash
 */
function passwordHash($password) {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 11]);
}

/**
 * Legacy name for passwordHash().
 *
 * Kept because functions.php calls encrypt() in two places. The old body read
 * $_ENV['APP_KEY'] into a $secret variable and then never used it, which made
 * it look like keyed encryption when it was only ever a bcrypt hash - hence
 * the clearer name above.
 *
 * @deprecated Use passwordHash().
 */
function encrypt($passwd) {
    return passwordHash($passwd);
}

/* ************************************************************************
*
*     Random generation
*
************************************************************************* */

/**
 * Dispatcher for the generators below.
 *
 * @param  string $type   key|b64key|id|token|uuid|password
 * @param  int    $length Ignored by types with a fixed width
 * @param  string $prefix Only meaningful for 'id'
 * @return string|null
 */
function generateRandom($type, $length = 0, $prefix = "") {
    switch ($type) {
        case 'key':
            return generateRandomKey();
        case 'b64key':
            return generateRandomB64Key();
        case 'id':
            if ($length && $prefix) {
                return generateRandomID($prefix, $length);
            } elseif ($prefix) {
                return generateRandomID($prefix);
            } elseif ($length) {
                return generateRandomID("", $length);
            }
            return generateRandomID();
        case 'token':
            return $length ? generateRandomToken($length) : generateRandomToken();
        case 'uuid':
            return generateRandomUUID();
        case 'password':
            return $length ? generateRandomPassword($length) : generateRandomPassword();
    }
    return null;
}

/**
 * Uniformly distributed secure random integer in [$min, $max).
 */
function crypto_rand_secure($min, $max) {
    $range = $max - $min;
    if ($range < 1) return $min; // not so random...
    $log = ceil(log($range, 2));
    $bytes = (int)($log / 8) + 1; // length in bytes
    $bits = (int)$log + 1; // length in bits
    $filter = (int)(1 << $bits) - 1; // set all lower bits to 1
    do {
        $rnd = hexdec(bin2hex(openssl_random_pseudo_bytes($bytes)));
        $rnd = $rnd & $filter; // discard irrelevant bits
    } while ($rnd >= $range);
    return $min + $rnd;
}

/**
 * Alphanumeric token. Used for short URL keys and OTS keys.
 */
function generateRandomToken($length = 15) {
    $token = "";
    $codeAlphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
    $codeAlphabet .= "abcdefghijklmnopqrstuvwxyz";
    $codeAlphabet .= "0123456789";
    $max = strlen($codeAlphabet) - 1;
    for ($i = 0; $i < $length; $i++) {
        $token .= $codeAlphabet[crypto_rand_secure(0, $max)];
    }
    return $token;
}

/**
 * Token including punctuation, for human-facing passwords.
 */
function generateRandomPassword($length = 20) {
    $token = "";
    $codeAlphabet = "abcdefghijklmnopqrstuvwxyz";
    $codeAlphabet .= "0123456789";
    $codeAlphabet .= "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
    $codeAlphabet .= "-=~!@#%^&*()_+,.<>?;:[]{}|";
    $max = strlen($codeAlphabet) - 1;
    for ($i = 0; $i < $length; $i++) {
        $token .= $codeAlphabet[crypto_rand_secure(0, $max)];
    }
    return $token;
}

/**
 * RFC 4122-shaped v4 UUID. Used as the public half of an API key.
 */
function generateRandomUUID() {
    $uuid = array(
        'time_low' => 0,
        'time_mid' => 0,
        'time_hi' => 0,
        'clock_seq_hi' => 0,
        'clock_seq_low' => 0,
        'node' => array()
    );

    $uuid['time_low'] = mt_rand(0, 0xffff) + (mt_rand(0, 0xffff) << 16);
    $uuid['time_mid'] = mt_rand(0, 0xffff);
    $uuid['time_hi'] = (4 << 12) | (mt_rand(0, 0x1000));
    $uuid['clock_seq_hi'] = (1 << 7) | (mt_rand(0, 128));
    $uuid['clock_seq_low'] = mt_rand(0, 255);

    for ($i = 0; $i < 6; $i++) {
        $uuid['node'][$i] = mt_rand(0, 255);
    }

    return sprintf(
        '%08x-%04x-%04x-%02x%02x-%02x%02x%02x%02x%02x%02x',
        $uuid['time_low'],
        $uuid['time_mid'],
        $uuid['time_hi'],
        $uuid['clock_seq_hi'],
        $uuid['clock_seq_low'],
        $uuid['node'][0],
        $uuid['node'][1],
        $uuid['node'][2],
        $uuid['node'][3],
        $uuid['node'][4],
        $uuid['node'][5]
    );
}

/**
 * Long opaque string, used as the secret half of an API key.
 *
 * 256 bits from the OS CSPRNG, hex-encoded: 64 characters, safe in URLs,
 * headers and JSON without escaping.
 *
 * Was the tail of a bcrypt hash of a fixed word. Its only randomness was the
 * 128-bit salt bcrypt generates, the rest being derived from it, and producing
 * it cost ~0.25 s of CPU at cost 12 - on a route (apikey/key) anyone on an
 * allowed address can call in a loop. random_bytes() is the direct way to ask
 * for what that was emulating.
 */
function generateRandomKey() {
    return bin2hex(random_bytes(32));
}

/**
 * Base64 key suitable for the AES helpers below.
 */
function generateRandomB64Key() {
    return base64_encode(random_bytes(32));
}

/**
 * Hex identifier of a fixed width, optionally prefixed.
 */
function generateRandomID($prefix = "", $length = 16) {
    $new_length = $prefix ? $length - strlen($prefix) : $length;

    if (function_exists("random_bytes")) {
        $bytes = random_bytes(ceil($new_length / 2));
    } else if (function_exists("openssl_random_pseudo_bytes")) {
        $bytes = openssl_random_pseudo_bytes(ceil($new_length / 2));
    } else {
        throw new Exception("no cryptographically secure random function available");
    }
    return $prefix . substr(bin2hex($bytes), 0, $new_length);
}

/* ************************************************************************
*
*     Symmetric encryption
*
*     Encrypt-then-MAC with AES-256-CBC + HMAC-SHA256. The MAC covers the
*     ciphertext and is verified with hash_equals() before decryption is
*     trusted.
*
************************************************************************* */

function AESEncrypt($plaintext, $b64Key) {
    $cipher = "aes-256-cbc";
    $encryption_key = base64_decode($b64Key);

    // Generate an initialization vector
    $iv_size = openssl_cipher_iv_length($cipher);
    $iv = openssl_random_pseudo_bytes($iv_size);

    $ciphertext_raw = openssl_encrypt($plaintext, $cipher, $encryption_key, OPENSSL_RAW_DATA, $iv);
    $hmac = hash_hmac('sha256', $ciphertext_raw, $encryption_key, true);

    return base64_encode($iv . $hmac . $ciphertext_raw);
}

function AESDecrypt($ciphertext, $b64Key) {
    $cipher = "aes-256-cbc";
    $sha2len = 32;
    $encryption_key = base64_decode($b64Key);

    if (is_null($ciphertext) || $ciphertext === "") {
        return "";
    }

    $c = base64_decode($ciphertext);
    if ($c === false) {
        error_log("AESDecrypt - Error decoding base64 ciphertext.");
        return null;
    }

    $iv_size = openssl_cipher_iv_length($cipher);
    $iv = substr($c, 0, $iv_size);
    $hmac = substr($c, $iv_size, $sha2len);
    if ( (strlen($iv) < $iv_size) || (strlen($hmac) < $sha2len) ) {
        error_log("AESDecrypt - Invalid ciphertext.");
        return null;
    }
    $ciphertext_raw = substr($c, $iv_size + $sha2len);

    $plaintext = openssl_decrypt($ciphertext_raw, $cipher, $encryption_key, OPENSSL_RAW_DATA, $iv);
    if ($plaintext === false) {
        error_log("AESDecrypt - Error decrypting text.");
        return null;
    }

    $calcmac = hash_hmac('sha256', $ciphertext_raw, $encryption_key, true);
    if (hash_equals($hmac, $calcmac)) {
        return $plaintext;
    }

    error_log("AESDecrypt - HMAC verification failed.");
    return null;
}
