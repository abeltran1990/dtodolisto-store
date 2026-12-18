<?php
// Version 1.1.0
//
// Staff sign-in for the store-staff CMS ("Gestion"), ported from api/_auth.php and the auth actions of
// api/cms.php (the live prototype). Business rules, messages and JSON keys are the prototype's, except the
// sign-in rules below (username and PIN for non-admins, device approval).
//
// Sessions use the framework token store: Auth::issue(Auth::TYPE_LOCAL) and Auth::openSession (table
// sec_sessions), revoked with Auth::revokeSession / Auth::revokeSessions. The token goes only in an HttpOnly
// cookie, never in the body. sec_staff_sessions is no longer used.
//
// Routes (routes.php, class 'public' unless noted), replacing ?action= on the old file:
//   POST::cms/auth/login          login()         identifier + secret in the body (see login())
//   POST::cms/auth/verify-device  verifyDevice()  second step on a device that is not trusted: challenge + code
//   POST::cms/auth/logout         logout()        old POST ?action=logout  (works without a session)
//   GET::cms/auth/me              me()            old GET ?action=me       (private: needs routePolicy)
//   POST::cms/auth/recover        recover()       old POST ?action=recover (email in the body; admins only)
//   POST::cms/auth/reset          reset()         old POST ?action=reset   (token, password, confirmPassword)
//
// Who signs in how: an admin with the email and a password; everyone else (store_manager, driver) with a
// username and a 6-digit PIN, no email. The screen decides by the identifier (it has an '@' or not) and the
// server checks the same rule. A device that is not trusted for that person (controllers/cms-security.php)
// must pass a code first: emailed to an admin, or shown to the admins in the CMS for a non-admin.
//
// Failures: CmsError from cms-base.php, turned into AppResponse(false, ['error' => msg], status) by respond().
// Database: controllers/sql.php (DtlSql). Shared helpers: cms-base.php (CmsBase).

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-security.php';

class CmsAuthController extends CmsBase
{
    /** Sign-in lasts this many hours (cookie and token). */
    const TTL_HOURS = 12;

    /** Reset links are valid for this many hours. */
    const RESET_TTL_HOURS = 1;

    /** Only these roles may use the CMS. */
    const ROLES = ['admin', 'store_manager'];

    /** Bcrypt hash checked when the user is unknown, so the answer does not reveal which users exist. */
    /** The same dummy hash as the prototype: '$2y$10$' followed by 53 dots (never matches). */
    private static function dummyHash(): string
    {
        return '$2y$10$' . str_repeat('.', 53);
    }

    /* ====================================================================
     * Routes
     * ==================================================================== */

    /**
     * POST cms/auth/login. Body: identifier, secret (the old keys email and password still work).
     *   identifier with '@'     an admin: email and password.
     *   identifier without '@'  a non-admin: username and a 6-digit PIN.
     * A right pair from a trusted device opens the session at once. From any other device it answers
     * {ok, deviceCheck: {challenge, method, minutes}} and opens nothing until cms/auth/verify-device.
     * Every failure to identify answers 401 with the same text for an unknown user and a wrong secret.
     */
    public function login()
    {
        return $this->respond(function () {
            $body = self::input();
            $ident = strtolower(trim((string) ($body['identifier'] ?? $body['email'] ?? '')));
            $secret = (string) ($body['secret'] ?? $body['password'] ?? '');
            if ($ident === '' || $secret === '') {
                throw new CmsError(400, 'Escribe tu usuario o correo y tu contraseña o PIN.');
            }
            $byEmail = strpos($ident, '@') !== false;
            if (!$byEmail && !preg_match('/^\d{6}$/', $secret)) {
                throw new CmsError(400, 'El PIN tiene 6 números.');
            }
            $db = self::db();
            $u = $db->one('SELECT * FROM sec_staff_users WHERE ' . ($byEmail ? 'stf_Email' : 'stf_Username') . ' = ?', [$ident]);
            // Verify even when the user does not exist, so the answer does not reveal which users exist.
            $hash = (string) ($u['stf_PasswordHash'] ?? '');
            $hash = $hash !== '' ? $hash : self::dummyHash();
            $passOk = password_verify($secret, $hash);
            // An admin signs in by email, everyone else by username: the other way round is just "wrong".
            $kindOk = $u && ($byEmail === ($u['stf_Role'] === 'admin'));
            if (!$u || !$kindOk || !$passOk || !(int) ($u['stf_IsActive'] ?? 0)) {
                usleep(400000); // slows down guessing
                throw new CmsError(401, $byEmail ? 'Correo o contraseña incorrectos.' : 'Usuario o PIN incorrectos.');
            }
            self::assertCanUseCms($db, $u);

            $dev = CmsSecurity::ensureDeviceToken();
            CmsSecurity::setDeviceCookie($dev);
            $devHash = CmsSecurity::deviceHash($dev);
            if (CmsSecurity::isTrusted($db, (int) $u['stf_ID'], $devHash)) {
                return self::startSession($db, $u, $secret, $devHash);
            }
            $c = CmsSecurity::openChallenge($db, $u, $devHash);
            return new AppResponse(true, [
                'ok' => true,
                'deviceCheck' => ['challenge' => $c['token'], 'method' => $c['method'], 'minutes' => $c['minutes']]
                    + ($c['method'] === 'email' ? ['sentTo' => self::maskEmail((string) $u['stf_Email'])] : []),
            ]);
        });
    }

    /**
     * POST cms/auth/verify-device. Body: challenge, code. A right code trusts this device for the person and
     * opens the session, answering like login. A wrong code is 401 (counted by the router's limits).
     */
    public function verifyDevice()
    {
        return $this->respond(function () {
            $body = self::input();
            $db = self::db();
            $dev = CmsSecurity::deviceToken();
            $devHash = $dev !== '' ? CmsSecurity::deviceHash($dev) : '';
            $ch = CmsSecurity::verifyChallenge($db, trim((string) ($body['challenge'] ?? '')), trim((string) ($body['code'] ?? '')));
            // The code only works on the browser that asked for it.
            if ($devHash === '' || !hash_equals((string) $ch['dch_DeviceHash'], $devHash)) {
                throw new CmsError(400, 'El código venció o ya no es válido. Vuelve a entrar.');
            }
            $u = $db->one('SELECT * FROM sec_staff_users WHERE stf_ID = ? AND stf_IsActive = 1', [(int) $ch['dch_StaffID']]);
            if (!$u) {
                throw new CmsError(401, 'Tu usuario no está activo.');
            }
            self::assertCanUseCms($db, $u);
            CmsSecurity::trust($db, (int) $u['stf_ID'], $devHash);
            self::systemAudit($db, (int) $u['stf_ID'], 'device_trusted',
                'Dispositivo aprobado: ' . CmsSecurity::deviceLabel((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
            return self::startSession($db, $u, null, $devHash);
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
     * Only an active admin gets a token (valid one hour; only its SHA-256 is stored). Everyone else has no email
     * and gets a new PIN from an admin (cms/users/:id/reset-secret).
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
            if ($u && (int) $u['stf_IsActive'] && $u['stf_Role'] === 'admin') {
                $sid = (int) $u['stf_ID'];
                $token = bin2hex(random_bytes(24));
                $db->exec('INSERT INTO sec_password_resets (pwr_StaffID, pwr_Token, pwr_DateExpires)
                    VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))', [$sid, hash('sha256', $token)]);
                $link = self::resetLink($token);
                $name = trim(($u['stf_FirstName'] ?? '') . ' ' . ($u['stf_LastName'] ?? ''));
                self::sendRecoveryEmail($email, $name, $link);
                CmsSecurity::devLog('staff=' . $sid . ' ' . $link);
            }
            return new AppResponse(true, [
                'ok' => true,
                'message' => 'Si el correo existe, te enviamos un enlace para restablecer tu contraseña.',
            ]);
        });
    }

    /**
     * POST cms/auth/reset: a valid, unused, unexpired token sets the new password once, revokes the staff
     * member's sessions and forgets their trusted devices.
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
                $r = $db->one("SELECT r.pwr_ID, r.pwr_StaffID FROM sec_password_resets r
                    JOIN sec_staff_users u ON u.stf_ID = r.pwr_StaffID
                    WHERE r.pwr_Token = ? AND r.pwr_DateUsed IS NULL AND r.pwr_DateExpires > NOW() AND u.stf_IsActive = 1
                      AND u.stf_Role = 'admin'
                    FOR UPDATE", [hash('sha256', $token)]);
                if (!$r) {
                    throw new CmsError(400, $invalid);
                }
                $sid = (int) $r['pwr_StaffID'];
                $db->exec('UPDATE sec_staff_users SET stf_PasswordHash = ? WHERE stf_ID = ?', [password_hash($password, PASSWORD_DEFAULT), $sid]);
                $db->exec('UPDATE sec_password_resets SET pwr_DateUsed = NOW() WHERE pwr_ID = ?', [(int) $r['pwr_ID']]);
                Auth::revokeSessions('staff:' . $sid);
                CmsSecurity::revokeDevices($db, $sid); // the new password has to be confirmed again on each device
                self::systemAudit($db, $sid, 'password_reset', 'Contraseña restablecida; sesiones cerradas y dispositivos olvidados');
            });
            return new AppResponse(true, ['ok' => true, 'message' => 'Contraseña actualizada. Ya puedes entrar.']);
        });
    }

    /* ====================================================================
     * Helpers
     * ==================================================================== */

    /** The role gate and the store gate of the old login, shared by login and verifyDevice. */
    private static function assertCanUseCms(DtlSql $db, array $u): void
    {
        if (!in_array($u['stf_Role'], self::ROLES, true)) {
            throw new CmsError(403, 'Tu usuario no tiene acceso a la gestión de tiendas.');
        }
        if (!self::storeIdsOf($db, (int) $u['stf_ID'])) {
            throw new CmsError(403, 'Tu usuario no tiene tiendas asignadas. Pide a gerencia que te asigne una.');
        }
    }

    /**
     * Opens the session (token store, HttpOnly cookie) and answers the staff payload. $secret, when known, lets a
     * stored hash be upgraded. Renews the week of trust of this device.
     */
    private static function startSession(DtlSql $db, array $u, ?string $secret, string $devHash): AppResponse
    {
        $sid = (int) $u['stf_ID'];
        if ($secret !== null && password_needs_rehash((string) $u['stf_PasswordHash'], PASSWORD_DEFAULT)) {
            $db->exec('UPDATE sec_staff_users SET stf_PasswordHash = ? WHERE stf_ID = ?', [password_hash($secret, PASSWORD_DEFAULT), $sid]);
        }
        $db->exec('UPDATE sec_staff_users SET stf_DateLastLogin = NOW() WHERE stf_ID = ?', [$sid]);
        CmsSecurity::trust($db, $sid, $devHash);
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
            'storeIds' => array_values(self::storeIdsOf($db, $sid)),
        ]);
    }

    /** 'a***@example.com': the screen says where the code went without giving the address away. */
    private static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        return $at === false || $at < 1 ? '' : substr($email, 0, 1) . str_repeat('*', max(2, min(6, $at - 1))) . substr($email, $at);
    }

    /** Audit row for something done before there is a session (CmsBase::audit needs a signed-in member). */
    private static function systemAudit(DtlSql $db, int $staffId, string $action, string $note): void
    {
        $db->exec("INSERT INTO sec_audit_logs (aud_StaffID, aud_StoreID, aud_Entity, aud_EntityRef, aud_Action, aud_Note)
            VALUES (?, NULL, 'sec_staff_users', ?, ?, ?)", [$staffId, $staffId, $action, $note]);
    }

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
     * Sends the recovery link through Hermes (template _CFG_CMS_EMAIL_TPL_RECOVERY; fields name, url).
     * Does nothing until the campaign and template are configured. See CmsSecurity::mail().
     */
    private static function sendRecoveryEmail(string $email, string $name, string $link): bool
    {
        return CmsSecurity::mail('_CFG_CMS_EMAIL_TPL_RECOVERY', $email, ['name' => $name, 'url' => $link]);
    }
}
