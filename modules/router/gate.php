<?php
// Version 1.0.0
//
// ROUTER GATES - a password in front of public routes (router 3.5.0).
//
// Light protection: it keeps crawlers out, and pages unseen until they are
// ready. The password is not a secret worth more than that, so it is written
// in routes.php, in the public class, password => the routes it opens:
//
//   'public' => [
//       'gates'  => ['docs-2026' => ['GET::instructions', 'GET::help']],
//       'routes' => [...],
//   ]
//
// The router answers a gated route with the form (errors/gate.php, 401)
// until the browser holds the gate's cookie. The form posts back to the
// page's own URL with FIELD set; a right password sets the cookie and
// redirects (303) to the same URL. Wrong ones count as failed attempts
// (modules/attempts.php), and enough of them answer 429.
//
// The password never shows: not in a URL, a field name or the cookie's name.
// The cookie's name and value are derived from it (HMAC), so changing the
// password in routes.php ends every cookie, with nothing stored anywhere.

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

class RouterGate {

    /** The form's hidden field: a POST carrying it is an attempt at the gate. */
    const FIELD = '_gate';

    /** How long a right password lasts in this browser. */
    const TTL = 43200;

    public static function isAttempt() {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST[self::FIELD]);
    }

    /** Whether anything was typed. An empty password is not counted as an attempt. */
    public static function entered() {
        return (string)($_POST['password'] ?? '') !== '';
    }

    public static function matches($password) {
        return hash_equals((string)$password, (string)($_POST['password'] ?? ''));
    }

    /** Whether this browser holds a current cookie for this password. */
    public static function unlocked($password) {
        $value = (string)($_COOKIE[self::cookieName($password)] ?? '');
        $parts = explode('.', $value, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < time()) {
            return false;
        }
        return hash_equals(self::sign($password, $parts[0]), $parts[1]);
    }

    public static function unlock($password) {
        $expires = time() + self::TTL;
        setcookie(self::cookieName($password), $expires . '.' . self::sign($password, (string)$expires), [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => self::secure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function cookieName($password) {
        return (defined('_CFG_COOKIE_PREFIX') ? _CFG_COOKIE_PREFIX : '') . 'gate_' . substr(self::mac('name', $password), 0, 12);
    }

    private static function sign($password, $expires) {
        return self::mac('cookie|' . $expires, $password);
    }

    /** Keyed with the project's JWT key, so one project's cookie means nothing to another. */
    private static function mac($purpose, $password) {
        $secret = defined('_ENV_JWT_KEY') ? (string)_ENV_JWT_KEY : '';
        return hash_hmac('sha256', $purpose . '|' . $password, 'router-gate|' . $secret);
    }

    /** The same rule as Auth's cookies (Secure except in development), whatever terminates TLS. */
    private static function secure() {
        if (class_exists('Auth') && method_exists('Auth', 'cookiesAreSecure')) {
            return Auth::cookiesAreSecure();
        }
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }
}
