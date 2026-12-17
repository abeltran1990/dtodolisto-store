<?php
// Version 1.0.0
//
// Staff sign-in for the store-staff CMS ("Gestion"), ported from api/_auth.php and the auth actions of
// api/cms.php (the live prototype). Business rules, messages and JSON keys are the prototype's.
//
// Sessions use the framework token store: Auth::issue(Auth::TYPE_LOCAL) and Auth::openSession (table
// sec_sessions), revoked with Auth::revokeSession / Auth::revokeSessions. The token goes only in an HttpOnly
// cookie, never in the body. sec_staff_sessions is no longer used.
//
// Routes (routes.php, class 'public' unless noted), replacing ?action= on the old file:
//   POST::cms/auth/login      login()     old POST ?action=login   (email, password in the body)
//   POST::cms/auth/logout     logout()    old POST ?action=logout  (works without a session)
//   GET::cms/auth/me          me()        old GET ?action=me       (private: needs routePolicy)
//   POST::cms/auth/recover    recover()   old POST ?action=recover (email in the body)
//   POST::cms/auth/reset      reset()     old POST ?action=reset   (token, password, confirmPassword)
//
// Failures: CmsError from cms-base.php, turned into AppResponse(false, ['error' => msg], status) by respond().
// Database: controllers/sql.php (DtlSql). Shared helpers: cms-base.php (CmsBase).

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';

class CmsAuthController extends CmsBase
{
    /** Sign-in lasts this many hours (cookie and token). */
    const TTL_HOURS = 12;

    /** Reset links are valid for this many hours. */
    const RESET_TTL_HOURS = 1;

    /** Only these roles may use the CMS. */
    const ROLES = ['admin', 'store_manager'];

    /** Bcrypt hash checked when the email is unknown, so the answer does not reveal which emails exist. */
    /** The same dummy hash as the prototype: '$2y$10$' followed by 53 dots (never matches). */
    private static function dummyHash(): string
    {
        return '$2y$10$' . str_repeat('.', 53);
    }

    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** POST cms/auth/login: checks email and password, sets the HttpOnly cookie, returns the staff payload. */
    public function login()
    {
        return $this->respond(function () {
            $body = self::input();
            $email = strtolower(trim((string) ($body['email'] ?? '')));
            $password = (string) ($body['password'] ?? '');
            if ($email === '' || $password === '') {
                throw new CmsError(400, 'Escribe tu correo y tu contraseña.');
            }
            $db = self::db();
            $u = $db->one('SELECT * FROM sec_staff_users WHERE stf_Email = ?', [$email]);
            // Verify even when the user does not exist, so the answer does not reveal which emails exist.
            $hash = (string) ($u['stf_PasswordHash'] ?? '');
            $hash = $hash !== '' ? $hash : self::dummyHash();
            $passOk = password_verify($password, $hash);
            if (!$u || !$passOk || !(int) ($u['stf_IsActive'] ?? 0)) {
                usleep(400000); // slows down password guessing
                throw new CmsError(401, 'Correo o contraseña incorrectos.');
            }
            if (!in_array($u['stf_Role'], self::ROLES, true)) {
                throw new CmsError(403, 'Tu usuario no tiene acceso a la gestión de tiendas.');
            }
            $sid = (int) $u['stf_ID'];
            $storeIds = self::storeIdsOf($db, $sid);
            if (!$storeIds) {
                throw new CmsError(403, 'Tu usuario no tiene tiendas asignadas. Pide a gerencia que te asigne una.');
            }

            if (password_needs_rehash($u['stf_PasswordHash'], PASSWORD_DEFAULT)) {
                $db->exec('UPDATE sec_staff_users SET stf_PasswordHash = ? WHERE stf_ID = ?', [password_hash($password, PASSWORD_DEFAULT), $sid]);
            }
            $db->exec('UPDATE sec_staff_users SET stf_DateLastLogin = NOW() WHERE stf_ID = ?', [$sid]);

            $name = trim(($u['stf_FirstName'] ?? '') . ' ' . ($u['stf_LastName'] ?? ''));
            $role = (string) $u['stf_Role'];
            $issued = Auth::issue(Auth::TYPE_LOCAL, [
                'duration' => '+' . self::TTL_HOURS . ' hours', 'id' => $sid, 'name' => $name,
                'roles' => [['id' => $sid, 'name' => $role]], 'permissions' => [], 'data' => [],
            ]);
            Auth::openSession($issued['claims'], 'staff:' . $sid, 'cms');
            self::setSessionCookie($issued['jwt'], time() + self::TTL_HOURS * 3600);

            return new AppResponse(true, [
                'ok' => true,
                'staff' => ['id' => $sid, 'name' => $name, 'role' => $role],
                'storeIds' => array_values($storeIds),
            ]);
        });
    }

    /** POST cms/auth/logout: revokes the token of this request (when it is a local staff token) and clears the cookie. */
    public function logout()
    {
        return $this->respond(function () {
            global $auth;
            if (isset($auth) && $auth instanceof Auth && $auth->type === Auth::TYPE_LOCAL && $auth->jti) {
                Auth::revokeSession($auth->jti, 'staff:' . (int) $auth->userId);
            }
            self::setSessionCookie('', time() - 3600);
            return new AppResponse(true, ['ok' => true]);
        });
    }

    /** GET cms/auth/me (private): the signed-in staff member and their store ids, read from the database. */
    public function me()
    {
        return $this->respond(function () {
            return new AppResponse(true, ['ok' => true] + self::staff());
        });
    }

    /**
     * POST cms/auth/recover: the same answer for every email, so the screen cannot tell which emails exist.
     * Only an active admin or store manager gets a token (valid one hour; only its SHA-256 is stored).
     */
    public function recover()
    {
        return $this->respond(function () {
            $body = self::input();
            $email = strtolower(trim((string) ($body['email'] ?? '')));
            if ($email === '') {
                throw new CmsError(400, 'Escribe tu correo.');
            }
            $db = self::db();
            $u = $db->one('SELECT * FROM sec_staff_users WHERE stf_Email = ?', [$email]);
            if ($u && (int) $u['stf_IsActive'] && in_array($u['stf_Role'], self::ROLES, true)) {
                $sid = (int) $u['stf_ID'];
                $token = bin2hex(random_bytes(24));
                $db->exec('INSERT INTO sec_password_resets (pwr_StaffID, pwr_Token, pwr_DateExpires)
                    VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))', [$sid, hash('sha256', $token)]);
                $link = self::resetLink($token);
                $name = trim(($u['stf_FirstName'] ?? '') . ' ' . ($u['stf_LastName'] ?? ''));
                self::sendRecoveryEmail($email, $name, $link);
                self::devLogResetLink($sid, $link);
            }
            return new AppResponse(true, [
                'ok' => true,
                'message' => 'Si el correo existe, te enviamos un enlace para restablecer tu contraseña.',
            ]);
        });
    }

    /**
     * POST cms/auth/reset: a valid, unused, unexpired token sets the new password once and revokes
     * the staff member's sessions.
     */
    public function reset()
    {
        return $this->respond(function () {
            $body = self::input();
            $token = trim((string) ($body['token'] ?? ''));
            $password = (string) ($body['password'] ?? '');
            $confirm = (string) ($body['confirmPassword'] ?? '');
            if ($token === '' || $password === '' || $confirm === '') {
                throw new CmsError(400, 'Escribe la nueva contraseña y su confirmación.');
            }
            if ($password !== $confirm) {
                throw new CmsError(400, 'Las contraseñas no coinciden.');
            }
            if (strlen($password) < 8) {
                throw new CmsError(400, 'La contraseña debe tener al menos 8 caracteres.');
            }
            $invalid = 'El enlace no es válido o ya venció. Pide uno nuevo.';
            if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
                throw new CmsError(400, $invalid);
            }
            $db = self::db();
            self::tx($db, function () use ($db, $token, $password, $invalid) {
                $r = $db->one('SELECT r.pwr_ID, r.pwr_StaffID FROM sec_password_resets r
                    JOIN sec_staff_users u ON u.stf_ID = r.pwr_StaffID
                    WHERE r.pwr_Token = ? AND r.pwr_DateUsed IS NULL AND r.pwr_DateExpires > NOW() AND u.stf_IsActive = 1
                    FOR UPDATE', [hash('sha256', $token)]);
                if (!$r) {
                    throw new CmsError(400, $invalid);
                }
                $sid = (int) $r['pwr_StaffID'];
                $db->exec('UPDATE sec_staff_users SET stf_PasswordHash = ? WHERE stf_ID = ?', [password_hash($password, PASSWORD_DEFAULT), $sid]);
                $db->exec('UPDATE sec_password_resets SET pwr_DateUsed = NOW() WHERE pwr_ID = ?', [(int) $r['pwr_ID']]);
                Auth::revokeSessions('staff:' . $sid);
                $db->exec("INSERT INTO sec_audit_logs (aud_StaffID, aud_StoreID, aud_Entity, aud_EntityRef, aud_Action, aud_Note)
                    VALUES (?, NULL, 'sec_staff_users', ?, 'password_reset', 'Contraseña restablecida; sesiones cerradas')", [$sid, $sid]);
            });
            return new AppResponse(true, ['ok' => true, 'message' => 'Contraseña actualizada. Ya puedes entrar.']);
        });
    }

    /* ====================================================================
     * Helpers
     * ==================================================================== */

    /** Sets (or clears, with '' and a past expiry) the HttpOnly access cookie. Same name and options at login and logout. */
    private static function setSessionCookie(string $value, int $expires): void
    {
        setcookie(Auth::cookieAccessName(), $value, [
            'expires' => $expires,
            'path' => '/',
            'samesite' => 'Lax',
            'secure' => Auth::cookiesAreSecure(),
            'httponly' => true,
        ]);
    }

    /** Reset link: the CMS admin page with the token. */
    private static function resetLink(string $token): string
    {
        $base = defined('_CFG_CMS_ADMIN_URL') ? (string) _CFG_CMS_ADMIN_URL : '';
        return $base . '?mode=reset&token=' . rawurlencode($token);
    }

    /**
     * Stub: no email is sent (same as the Piensaenarroz CMS, whose sendRecoveryEmail returns true).
     * Replace with the mail service when one exists.
     */
    private static function sendRecoveryEmail(string $email, string $name, string $link): bool
    {
        return true;
    }

    /**
     * DEV ONLY: appends the reset link to a log in the system temp dir (outside the web root), and only when
     * _CFG_CMS_DEV_RESET_LOG is on and the request came to localhost. Off by default in configuration.php.
     */
    private static function devLogResetLink(int $sid, string $link): void
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (defined('_CFG_CMS_DEV_RESET_LOG') && _CFG_CMS_DEV_RESET_LOG
            && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host)) {
            @file_put_contents(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dtodo_reset_links.log',
                date('Y-m-d H:i:s') . ' staff=' . $sid . ' ' . $link . "\n", FILE_APPEND);
        }
    }
}
