<?php
// Version 1.0.0
//
// Device trust and sign-in codes of the store-staff CMS ("Gestion"). Used by cms-auth.php (sign-in) and
// cms-devices.php (admin approvals). Not a controller: no routes.
//
// How it works
//   * Every browser holds a random device cookie (<prefix>dev, HttpOnly, one year). Its SHA-256 is the device.
//   * A device is trusted per staff member (sec_trusted_devices). Trust ends when TRUST_DAYS pass without a
//     sign-in on it. Every sign-in on a trusted device renews it. One shared machine can be trusted for
//     several people, and an admin who signs in on a non-admin's machine is simply a new device for the admin.
//   * A sign-in from a device that is not trusted is a challenge (sec_device_challenges): the password or PIN
//     was right, but no session is opened until a 6-digit code is entered.
//       - admin:     the code is emailed to the admin (method 'email').
//       - non-admin: the code is generated in the app and shown only to admins in the CMS (method 'app'); the
//                    admins are warned by email too. An admin reads it out to the person.
//   * A code lasts CODE_TTL_MINUTES, allows MAX_CODE_TRIES wrong entries, and is stored as an HMAC. The 'app'
//     code is also kept in clear (dch_CodePlain) until the challenge ends, so an admin can read it.
//
// Email goes through modules/email (Hermes). Settings in configuration.php (all optional until the Hermes
// templates exist): _CFG_CMS_EMAIL_CAMPAIGN, _CFG_CMS_EMAIL_TPL_DEVICE_CODE (fields: name, code, minutes),
// _CFG_CMS_EMAIL_TPL_DEVICE_ALERT (fields: name, user, device, ip, time, url), _CFG_CMS_EMAIL_TPL_RECOVERY
// (fields: name, url). Without them nothing is sent; on localhost with _CFG_CMS_DEV_RESET_LOG on, the
// codes and links are written to dtodo_reset_links.log in the system temp folder instead.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/sql.php';

final class CmsSecurity
{
    /** A trusted device must sign in at least this often (days). */
    const TRUST_DAYS = 7;
    /** A device code is valid this long. */
    const CODE_TTL_MINUTES = 10;
    /** Wrong codes allowed before the challenge is closed. */
    const MAX_CODE_TRIES = 5;
    /** Challenges one person can open in CHALLENGE_WINDOW_MINUTES (stops flooding the admins). */
    const MAX_CHALLENGES = 5;
    const CHALLENGE_WINDOW_MINUTES = 15;
    /** The device cookie lives a year; the trust itself is judged on the server. */
    const COOKIE_DAYS = 365;

    /* ====================================================================
     * Device cookie and trust
     * ==================================================================== */

    public static function cookieName(): string
    {
        return (defined('_CFG_COOKIE_PREFIX') ? _CFG_COOKIE_PREFIX : '') . 'dev';
    }

    /** The device cookie of this request when it has the expected shape (64 hex characters), else ''. */
    public static function deviceToken(): string
    {
        $raw = (string) ($_COOKIE[self::cookieName()] ?? '');
        return preg_match('/^[a-f0-9]{64}$/', $raw) ? $raw : '';
    }

    /** Sets the device cookie (renewing it for a year). */
    public static function setDeviceCookie(string $token): void
    {
        setcookie(self::cookieName(), $token, [
            'expires' => time() + self::COOKIE_DAYS * 86400,
            'path' => '/',
            'samesite' => 'Lax',
            'secure' => Auth::cookiesAreSecure(),
            'httponly' => true,
        ]);
        $_COOKIE[self::cookieName()] = $token;
    }

    /** The device token of this request, or a new one. */
    public static function ensureDeviceToken(): string
    {
        $t = self::deviceToken();
        if ($t === '') {
            $t = bin2hex(random_bytes(32));
        }
        return $t;
    }

    public static function deviceHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isTrusted(DtlSql $db, int $staffId, string $deviceHash): bool
    {
        return (bool) $db->one('SELECT 1 FROM sec_trusted_devices
            WHERE tdv_StaffID = ? AND tdv_DeviceHash = ? AND tdv_DateRevoked IS NULL
              AND tdv_DateLastLogin > DATE_SUB(NOW(), INTERVAL ' . self::TRUST_DAYS . ' DAY)', [$staffId, $deviceHash]);
    }

    /** Trusts the device for the staff member, or renews its trust (a sign-in just happened on it). */
    public static function trust(DtlSql $db, int $staffId, string $deviceHash): void
    {
        $db->exec('INSERT INTO sec_trusted_devices (tdv_StaffID, tdv_DeviceHash, tdv_UserAgent, tdv_IpAddress, tdv_DateLastLogin)
            VALUES (?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE tdv_DateLastLogin = NOW(), tdv_DateRevoked = NULL, tdv_UserAgent = VALUES(tdv_UserAgent), tdv_IpAddress = VALUES(tdv_IpAddress)',
            [$staffId, $deviceHash, self::ua(), self::ip()]);
    }

    /** Forgets every trusted device of the staff member (a new password or PIN, a deactivation). */
    public static function revokeDevices(DtlSql $db, int $staffId): void
    {
        $db->exec('UPDATE sec_trusted_devices SET tdv_DateRevoked = NOW() WHERE tdv_StaffID = ? AND tdv_DateRevoked IS NULL', [$staffId]);
        $db->exec("UPDATE sec_device_challenges SET dch_Outcome = 'superseded', dch_CodePlain = NULL WHERE dch_StaffID = ? AND dch_Outcome IS NULL", [$staffId]);
    }

    /* ====================================================================
     * Challenges
     * ==================================================================== */

    /**
     * Opens a challenge for a sign-in from an unknown device and delivers the code.
     * Returns ['token' => what the sign-in screen holds, 'method' => 'email'|'app', 'minutes' => lifetime].
     * Refuses (429) when this person opened too many challenges lately.
     * $user is the sec_staff_users row. Non-admins get the 'app' method.
     */
    public static function openChallenge(DtlSql $db, array $user, string $deviceHash): array
    {
        $sid = (int) $user['stf_ID'];
        $recent = (int) $db->scalar('SELECT COUNT(*) FROM sec_device_challenges
            WHERE dch_StaffID = ? AND dch_DateCreated > DATE_SUB(NOW(), INTERVAL ' . self::CHALLENGE_WINDOW_MINUTES . ' MINUTE)', [$sid]);
        if ($recent >= self::MAX_CHALLENGES) {
            throw new CmsError(429, 'Demasiados intentos desde un dispositivo nuevo. Espera unos minutos.');
        }
        $isAdmin = $user['stf_Role'] === 'admin';
        $method = $isAdmin ? 'email' : 'app';
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = bin2hex(random_bytes(24));
        $db->exec("UPDATE sec_device_challenges SET dch_Outcome = 'superseded', dch_CodePlain = NULL
            WHERE dch_StaffID = ? AND dch_DeviceHash = ? AND dch_Outcome IS NULL", [$sid, $deviceHash]);
        $db->exec('INSERT INTO sec_device_challenges
            (dch_StaffID, dch_TokenHash, dch_DeviceHash, dch_Method, dch_CodeHash, dch_CodePlain, dch_UserAgent, dch_IpAddress, dch_DateExpires)
            VALUES (?,?,?,?,?,?,?,?, DATE_ADD(NOW(), INTERVAL ' . self::CODE_TTL_MINUTES . ' MINUTE))',
            [$sid, hash('sha256', $token), $deviceHash, $method, self::codeHash($sid, $code), $isAdmin ? null : $code, self::ua(), self::ip()]);

        $name = self::fullName($user);
        if ($isAdmin) {
            self::sendCodeEmail($user, $name, $code);
        } else {
            self::alertAdmins($db, $user, $name);
        }
        return ['token' => $token, 'method' => $method, 'minutes' => self::CODE_TTL_MINUTES];
    }

    /**
     * Checks a code for the challenge token. Returns the challenge row when right and marks it verified.
     * Wrong code: 401 (counted by the router's limits), and the challenge closes after MAX_CODE_TRIES.
     * Unknown, expired or closed challenge: 400.
     */
    public static function verifyChallenge(DtlSql $db, string $token, string $code): array
    {
        $gone = 'El código venció o ya no es válido. Vuelve a entrar.';
        if (!preg_match('/^[a-f0-9]{48}$/', $token) || !preg_match('/^\d{6}$/', $code)) {
            throw new CmsError(400, preg_match('/^[a-f0-9]{48}$/', $token) ? 'El código tiene 6 números.' : $gone);
        }
        $ch = $db->one('SELECT * FROM sec_device_challenges
            WHERE dch_TokenHash = ? AND dch_Outcome IS NULL AND dch_DateExpires > NOW()', [hash('sha256', $token)]);
        if (!$ch) {
            throw new CmsError(400, $gone);
        }
        $sid = (int) $ch['dch_StaffID'];
        if (!hash_equals((string) $ch['dch_CodeHash'], self::codeHash($sid, $code))) {
            // Counted in one atomic update, outside any transaction, so the count survives the refusal.
            $db->exec('UPDATE sec_device_challenges SET dch_Attempts = dch_Attempts + 1 WHERE dch_ID = ? AND dch_Outcome IS NULL', [(int) $ch['dch_ID']]);
            $closed = (int) $db->exec("UPDATE sec_device_challenges SET dch_Outcome = 'failed', dch_CodePlain = NULL
                WHERE dch_ID = ? AND dch_Outcome IS NULL AND dch_Attempts >= " . self::MAX_CODE_TRIES, [(int) $ch['dch_ID']]) > 0;
            usleep(400000);
            throw new CmsError(401, $closed ? 'Demasiados intentos. Vuelve a entrar para pedir otro código.' : 'El código no es correcto.');
        }
        // Only the request that flips the open challenge to verified gets it: a code works once.
        if ($db->exec("UPDATE sec_device_challenges SET dch_Outcome = 'verified', dch_CodePlain = NULL WHERE dch_ID = ? AND dch_Outcome IS NULL", [(int) $ch['dch_ID']]) < 1) {
            throw new CmsError(400, $gone);
        }
        return $ch;
    }

    /** Open 'app' challenges for the admins' screen: who, from what device, and the code to read out. */
    public static function pendingForAdmins(DtlSql $db): array
    {
        $rows = $db->all("SELECT c.*, u.stf_FirstName, u.stf_LastName, u.stf_Username, u.stf_Role
            FROM sec_device_challenges c JOIN sec_staff_users u ON u.stf_ID = c.dch_StaffID
            WHERE c.dch_Method = 'app' AND c.dch_Outcome IS NULL AND c.dch_DateExpires > NOW()
            ORDER BY c.dch_DateCreated DESC");
        return array_map(fn($r) => [
            'id' => (string) $r['dch_ID'],
            'staffId' => (string) $r['dch_StaffID'],
            'name' => self::fullName(['stf_FirstName' => $r['stf_FirstName'], 'stf_LastName' => $r['stf_LastName']]),
            'username' => (string) ($r['stf_Username'] ?? ''),
            'role' => (string) $r['stf_Role'],
            'device' => self::deviceLabel((string) $r['dch_UserAgent']),
            'ip' => (string) ($r['dch_IpAddress'] ?? ''),
            'code' => (string) ($r['dch_CodePlain'] ?? ''),
            'createdAt' => substr((string) $r['dch_DateCreated'], 0, 16),
            'expiresAt' => substr((string) $r['dch_DateExpires'], 0, 16),
            'secondsLeft' => max(0, strtotime((string) $r['dch_DateExpires']) - time()),
        ], $rows);
    }

    /* ====================================================================
     * Email and logs
     * ==================================================================== */

    /** Admin sign-in code, by email. */
    private static function sendCodeEmail(array $user, string $name, string $code): void
    {
        self::devLog('device-code staff=' . (int) $user['stf_ID'] . ' code=' . $code);
        self::mail('_CFG_CMS_EMAIL_TPL_DEVICE_CODE', (string) ($user['stf_Email'] ?? ''), [
            'name' => $name, 'code' => $code, 'minutes' => self::CODE_TTL_MINUTES,
        ]);
    }

    /** Warns every active admin that a non-admin is signing in from a new device. The code is not in the email. */
    private static function alertAdmins(DtlSql $db, array $user, string $name): void
    {
        $url = defined('_CFG_CMS_ADMIN_URL') ? (string) _CFG_CMS_ADMIN_URL : '';
        $admins = $db->all("SELECT stf_Email, stf_FirstName, stf_LastName FROM sec_staff_users
            WHERE stf_Role = 'admin' AND stf_IsActive = 1 AND stf_Email IS NOT NULL AND stf_Email <> ''");
        foreach ($admins as $a) {
            self::mail('_CFG_CMS_EMAIL_TPL_DEVICE_ALERT', (string) $a['stf_Email'], [
                'name' => self::fullName($a), 'user' => $name . ' (' . ($user['stf_Username'] ?? '') . ')',
                'device' => self::deviceLabel(self::ua()), 'ip' => self::ip(), 'time' => date('Y-m-d H:i'), 'url' => $url,
            ]);
        }
    }

    /**
     * Sends a Hermes template named by a setting. Returns false (and logs) when the template or campaign is not
     * configured, or the send fails. Never throws: a mail problem must not break sign-in.
     */
    public static function mail(string $templateSetting, string $to, array $data): bool
    {
        $campaign = defined('_CFG_CMS_EMAIL_CAMPAIGN') ? (string) _CFG_CMS_EMAIL_CAMPAIGN : '';
        $template = defined($templateSetting) ? (string) constant($templateSetting) : '';
        if ($to === '' || $campaign === '' || $template === '' || !class_exists('Email')) {
            return false;
        }
        try {
            Email::send(['campaign' => $campaign, 'template' => $template, 'to' => $to, 'data' => $data]);
            return true;
        } catch (Throwable $e) {
            error_log('[dtodo cms] email ' . $templateSetting . ': ' . $e->getMessage());
            return false;
        }
    }

    /** DEV ONLY: appends a line to dtodo_reset_links.log in the system temp dir, on localhost, when _CFG_CMS_DEV_RESET_LOG is on. */
    public static function devLog(string $line): void
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (defined('_CFG_CMS_DEV_RESET_LOG') && _CFG_CMS_DEV_RESET_LOG
            && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host)) {
            @file_put_contents(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dtodo_reset_links.log',
                date('Y-m-d H:i:s') . ' ' . $line . "\n", FILE_APPEND);
        }
    }

    /* ====================================================================
     * Small helpers
     * ==================================================================== */

    private static function codeHash(int $staffId, string $code): string
    {
        $key = defined('_ENV_JWT_LOCAL_KEY') && (string) _ENV_JWT_LOCAL_KEY !== '' ? (string) _ENV_JWT_LOCAL_KEY : (string) (defined('_ENV_JWT_KEY') ? _ENV_JWT_KEY : '');
        return hash_hmac('sha256', $staffId . '|' . $code, $key);
    }

    public static function fullName(array $u): string
    {
        return trim(($u['stf_FirstName'] ?? '') . ' ' . ($u['stf_LastName'] ?? ''));
    }

    private static function ua(): ?string
    {
        return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null;
    }

    private static function ip(): ?string
    {
        return substr((string) getIp(), 0, 45) ?: null;
    }

    /** "Chrome · Windows" from a User-Agent: enough for an admin to tell devices apart. */
    public static function deviceLabel(string $ua): string
    {
        if ($ua === '') {
            return 'Dispositivo desconocido';
        }
        $browser = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\/|Opera/', $ua) ? 'Opera'
            : (preg_match('/Firefox\//', $ua) ? 'Firefox' : (preg_match('/Chrome\/|CriOS/', $ua) ? 'Chrome'
            : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Navegador'))));
        $os = preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Android/', $ua) ? 'Android'
            : (preg_match('/iPhone|iPad|iOS/', $ua) ? 'iOS' : (preg_match('/Mac OS X|Macintosh/', $ua) ? 'macOS'
            : (preg_match('/Linux/', $ua) ? 'Linux' : ''))));
        return $os !== '' ? $browser . ' · ' . $os : $browser;
    }
}
