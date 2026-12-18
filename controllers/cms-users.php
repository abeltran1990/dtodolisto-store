<?php
// Version 1.0.0
//
// Staff user management of the store-staff CMS ("Gestion"): who can sign in, with which role and for which stores.
// Admin only. Users are never deleted (orders and the audit log point to them): they are deactivated.
//
// Routes (routes.php, private: each needs a routePolicy entry in controllers/authorization.php):
//   GET::cms/users            listAll()     every staff user with role, stores, active flag and last sign-in, plus the store list
//   POST::cms/users           create()      body: firstName, lastName, email, username, phone, role, storeIds[], isActive, password
//   POST::cms/users/:id       update($id)   same keys; password is optional (empty = keep)
//   POST::cms/users/:id/reset-secret  resetSecret($id)   a new PIN for a non-admin (admins recover by email)
//
// Two kinds of sign-in (controllers/cms-auth.php): an admin has an email and a password (8+ characters); everyone else
// (store_manager, driver) has a username (lower case letters, numbers, . _ -, 3 to 30) and a 6-digit PIN, and may have no
// email. The PIN is never typed by an admin: it is generated (create, reset-secret, or a role change to non-admin) and
// answered once as {generated: {name, username, pin}}; only its hash is kept. Changing a user's password, PIN, role,
// username or active flag signs them out and forgets their trusted devices (controllers/cms-security.php).
//
// Roles: admin and store_manager use the CMS; driver appears in the order screens' driver list. Every user needs at
// least one store (sign-in refuses a user without one). Rules: the email is unique, passwords have 8+ characters,
// you cannot deactivate or demote yourself, and the last active admin cannot be removed. A password change, a
// deactivation or a role change signs the user out everywhere (Auth::revokeSessions).
// Every write answers {ok, data}, where data is the store bootstrap plus usersAdmin and storesAdmin.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-read.php';
require_once __DIR__ . '/cms-security.php';

class CmsUsersController extends CmsBase
{
    const ROLES = ['admin', 'store_manager', 'driver'];

    /** GET cms/users */
    public function listAll()
    {
        return $this->respond(function () {
            self::requireAdmin(self::staff());
            $db = self::db();
            return new AppResponse(true, ['ok' => true, 'data' => ['users' => self::adminList($db), 'stores' => self::storeList($db)]]);
        });
    }

    /** POST cms/users: creates a staff user. An admin gets the password sent; anyone else gets a generated PIN, answered once. */
    public function create()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, array $b): array {
                $v = self::validate($db, $b, null);
                $isAdmin = $v['role'] === 'admin';
                if ($isAdmin && $v['password'] === '') {
                    throw new CmsError(400, 'Escribe una contraseña de al menos 8 caracteres.');
                }
                $pin = $isAdmin ? null : self::newPin();
                $hash = password_hash($isAdmin ? $v['password'] : $pin, PASSWORD_DEFAULT);
                self::tx($db, function () use ($db, $v, $hash) {
                    $id = (int) $db->insert('INSERT INTO sec_staff_users (stf_UUID, stf_Email, stf_Username, stf_FirstName, stf_LastName, stf_PhoneNumber, stf_PasswordHash, stf_Role, stf_IsActive)
                        VALUES (?,?,?,?,?,?,?,?,?)',
                        [self::uuid(), $v['email'], $v['username'], $v['first'], $v['last'], $v['phone'], $hash, $v['role'], $v['active']]);
                    self::syncStores($db, $id, $v['role'], $v['storeIds']);
                    self::syncDriver($db, $id, $v['role']);
                    self::audit($db, null, 'sec_staff_users', $id, 'user_create', ($v['email'] ?? $v['username']) . ' (' . $v['role'] . ')');
                });
                return $pin === null ? [] : ['generated' => self::generated($v, $pin)];
            });
        });
    }

    /** POST cms/users/:id */
    public function update($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, array $b) use ($id): array {
                $uid = (int) $id;
                $cur = $db->one('SELECT * FROM sec_staff_users WHERE stf_ID = ?', [$uid]);
                if (!$cur) {
                    throw new CmsError(404, 'Usuario no encontrado.');
                }
                $v = self::validate($db, $b, $cur);
                if ($uid === self::staffId()) {
                    if (!$v['active']) {
                        throw new CmsError(400, 'No puedes desactivar tu propio usuario.');
                    }
                    if ($v['role'] !== 'admin') {
                        throw new CmsError(400, 'No puedes quitarte el rol de administración.');
                    }
                }
                $wasAdmin = $cur['stf_Role'] === 'admin' && (int) $cur['stf_IsActive'] === 1;
                if ($wasAdmin && ($v['role'] !== 'admin' || !$v['active'])) {
                    $others = (int) $db->scalar("SELECT COUNT(*) FROM sec_staff_users WHERE stf_Role = 'admin' AND stf_IsActive = 1 AND stf_ID <> ?", [$uid]);
                    if ($others < 1) {
                        throw new CmsError(409, 'Tiene que quedar al menos un administrador activo.');
                    }
                }
                // A password never carries over between the two kinds of sign-in: a PIN would be a terrible admin password.
                $toAdmin = $v['role'] === 'admin' && $cur['stf_Role'] !== 'admin';
                $toOther = $v['role'] !== 'admin' && $cur['stf_Role'] === 'admin';
                if ($toAdmin && $v['password'] === '') {
                    throw new CmsError(400, 'Escribe una contraseña de al menos 8 caracteres para el nuevo administrador.');
                }
                $pin = $toOther ? self::newPin() : null;
                $newHash = $toOther ? password_hash($pin, PASSWORD_DEFAULT) : ($v['password'] !== '' ? password_hash($v['password'], PASSWORD_DEFAULT) : null);
                $signOut = $newHash !== null || !$v['active'] || $v['role'] !== $cur['stf_Role']
                    || $v['email'] !== $cur['stf_Email'] || $v['username'] !== $cur['stf_Username'];
                self::tx($db, function () use ($db, $uid, $v, $newHash, $signOut) {
                    $db->exec('UPDATE sec_staff_users SET stf_Email=?, stf_Username=?, stf_FirstName=?, stf_LastName=?, stf_PhoneNumber=?, stf_Role=?, stf_IsActive=? WHERE stf_ID=?',
                        [$v['email'], $v['username'], $v['first'], $v['last'], $v['phone'], $v['role'], $v['active'], $uid]);
                    if ($newHash !== null) {
                        $db->exec('UPDATE sec_staff_users SET stf_PasswordHash=? WHERE stf_ID=?', [$newHash, $uid]);
                    }
                    self::syncStores($db, $uid, $v['role'], $v['storeIds']);
                    self::syncDriver($db, $uid, $v['role']);
                    if ($signOut) {
                        CmsSecurity::revokeDevices($db, $uid);
                    }
                    $note = ($v['email'] ?? $v['username']) . ' (' . $v['role'] . ($v['active'] ? '' : ', inactivo') . ')' . ($newHash !== null ? ', contraseña o PIN cambiado' : '');
                    self::audit($db, null, 'sec_staff_users', $uid, 'user_update', $note);
                });
                if ($signOut && $uid !== self::staffId()) {
                    Auth::revokeSessions('staff:' . $uid);
                }
                return $pin === null ? [] : ['generated' => self::generated($v, $pin)];
            });
        });
    }

    /**
     * POST cms/users/:id/reset-secret: the admin's way to "recover" a non-admin: a new generated PIN, answered once.
     * Closes the person's sessions and forgets their trusted devices.
     */
    public function resetSecret($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, array $b) use ($id): array {
                $uid = (int) $id;
                $cur = $db->one('SELECT * FROM sec_staff_users WHERE stf_ID = ?', [$uid]);
                if (!$cur) {
                    throw new CmsError(404, 'Usuario no encontrado.');
                }
                if ($cur['stf_Role'] === 'admin') {
                    throw new CmsError(400, 'Los administradores recuperan su contraseña con el enlace que llega a su correo.');
                }
                if (trim((string) ($cur['stf_Username'] ?? '')) === '') {
                    throw new CmsError(400, 'Este usuario no tiene nombre de usuario. Edítalo y escribe uno primero.');
                }
                $pin = self::newPin();
                self::tx($db, function () use ($db, $uid, $pin) {
                    $db->exec('UPDATE sec_staff_users SET stf_PasswordHash = ? WHERE stf_ID = ?', [password_hash($pin, PASSWORD_DEFAULT), $uid]);
                    CmsSecurity::revokeDevices($db, $uid);
                    self::audit($db, null, 'sec_staff_users', $uid, 'user_reset_secret', 'PIN nuevo generado');
                });
                Auth::revokeSessions('staff:' . $uid);
                $v = ['first' => (string) $cur['stf_FirstName'], 'last' => $cur['stf_LastName'], 'username' => $cur['stf_Username']];
                return ['generated' => self::generated($v, $pin)];
            });
        });
    }

    /* ====================================================================
     * Helpers
     * ==================================================================== */

    private static function requireAdmin(array $me): void
    {
        if ($me['staff']['role'] !== 'admin') {
            throw new CmsError(403, 'Solo un administrador puede gestionar usuarios.');
        }
    }

    /** Shared write wrapper: staff, admin, body, then the work (which may return extra answer keys). Answers the bootstrap plus usersAdmin and storesAdmin. */
    private static function write(callable $work): AppResponse
    {
        $me = self::staff();
        self::requireAdmin($me);
        $body = self::input();
        $db = self::db();
        $raw = self::storeRaw($body);
        $sid = $raw === '' ? self::defaultStore() : self::storeId($db, $raw);
        self::assertStore($me, $sid);
        $extra = $work($db, $body); // optional keys for the answer, e.g. ['generated' => {name, username, pin}]
        $data = CmsReadController::bootstrapData($db, $sid);
        $data['usersAdmin'] = self::adminList($db);
        $data['storesAdmin'] = self::storeList($db);
        return new AppResponse(true, ['ok' => true, 'data' => $data] + (is_array($extra) ? $extra : []));
    }

    /** Checks the form. $cur is the stored row when editing. */
    private static function validate(DtlSql $db, array $b, ?array $cur): array
    {
        $first = trim((string) ($b['firstName'] ?? ''));
        $last = trim((string) ($b['lastName'] ?? ''));
        if ($first === '') {
            throw new CmsError(400, 'Escribe el nombre.');
        }
        if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
            throw new CmsError(400, 'El nombre y el apellido no pueden pasar de 100 caracteres.');
        }
        $role = (string) ($b['role'] ?? '');
        if (!in_array($role, self::ROLES, true)) {
            throw new CmsError(400, 'Elige un rol.');
        }
        $isAdmin = $role === 'admin';
        // Admins sign in with the email. Everyone else signs in with a username, and the email is optional.
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        if ($email === '' && $isAdmin) {
            throw new CmsError(400, 'Escribe un correo válido.');
        }
        if ($email !== '' && (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new CmsError(400, 'Escribe un correo válido.');
        }
        if ($email !== '') {
            $dup = $db->one('SELECT stf_ID FROM sec_staff_users WHERE stf_Email = ?', [$email]);
            if ($dup && (!$cur || (int) $dup['stf_ID'] !== (int) $cur['stf_ID'])) {
                throw new CmsError(409, 'Ya existe un usuario con ese correo.');
            }
        }
        $username = null;
        if (!$isAdmin) {
            $username = strtolower(trim((string) ($b['username'] ?? '')));
            if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,29}$/', $username)) {
                throw new CmsError(400, 'El usuario debe tener de 3 a 30 caracteres: letras sin acento, números, punto, guion o guion bajo.');
            }
            $dupU = $db->one('SELECT stf_ID FROM sec_staff_users WHERE stf_Username = ?', [$username]);
            if ($dupU && (!$cur || (int) $dupU['stf_ID'] !== (int) $cur['stf_ID'])) {
                throw new CmsError(409, 'Ya existe un usuario con ese nombre de usuario.');
            }
        }
        $phone = trim((string) ($b['phone'] ?? ''));
        if (strlen($phone) > 20) {
            throw new CmsError(400, 'El teléfono no puede pasar de 20 caracteres.');
        }
        $storeIds = array_values(array_unique(array_map('intval', (array) ($b['storeIds'] ?? []))));
        $valid = array_map(fn($s) => (int) $s['sto_ID'], $db->all('SELECT sto_ID FROM web_stores'));
        $storeIds = array_values(array_filter($storeIds, fn($s) => in_array($s, $valid, true)));
        if (!$storeIds) {
            throw new CmsError(400, 'Asigna al menos una tienda.');
        }
        // Only admins have a password. Anyone else has a generated PIN, so a password sent for them is ignored.
        $password = $isAdmin ? (string) ($b['password'] ?? '') : '';
        if ($password !== '' && strlen($password) < 8) {
            throw new CmsError(400, 'La contraseña debe tener al menos 8 caracteres.');
        }
        $active = array_key_exists('isActive', $b) ? (int) (bool) $b['isActive'] : 1;
        return ['first' => $first, 'last' => $last !== '' ? $last : null, 'email' => $email !== '' ? $email : null, 'username' => $username, 'phone' => $phone !== '' ? $phone : null,
            'role' => $role, 'storeIds' => $storeIds, 'password' => $password, 'active' => $active];
    }

    /** Store access rows: exactly the chosen stores, with the role the user has there (admins act as store managers). */
    private static function syncStores(DtlSql $db, int $uid, string $role, array $storeIds): void
    {
        $at = $role === 'driver' ? 'driver' : 'store_manager';
        $db->exec('DELETE FROM sec_staff_stores WHERE sst_StaffID = ?', [$uid]);
        foreach ($storeIds as $s) {
            $db->exec('INSERT INTO sec_staff_stores (sst_StaffID, sst_StoreID, sst_RoleAtStore) VALUES (?,?,?)', [$uid, $s, $at]);
        }
    }

    /** Drivers need a status row for the order screens. */
    private static function syncDriver(DtlSql $db, int $uid, string $role): void
    {
        if ($role === 'driver' && !$db->one('SELECT 1 FROM sec_driver_statuses WHERE drv_StaffID = ?', [$uid])) {
            $db->exec("INSERT INTO sec_driver_statuses (drv_StaffID, drv_Status) VALUES (?, 'available')", [$uid]);
        }
    }

    /** A random 6-digit PIN. Never chosen by a person: it is read out once by the admin who generated it. */
    private static function newPin(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** What the screen shows once, after a PIN is generated. $v has first, last, username. */
    private static function generated(array $v, string $pin): array
    {
        return ['name' => trim(($v['first'] ?? '') . ' ' . ($v['last'] ?? '')), 'username' => (string) $v['username'], 'pin' => $pin];
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    private static function storeList(DtlSql $db): array
    {
        return array_map(fn($s) => ['id' => (string) $s['sto_ID'], 'name' => $s['sto_Name'], 'active' => (bool) $s['sto_IsActive']],
            $db->all('SELECT sto_ID, sto_Name, sto_IsActive FROM web_stores ORDER BY sto_ID'));
    }

    /** Every staff user, admins first, then by name. */
    private static function adminList(DtlSql $db): array
    {
        $stores = [];
        foreach ($db->all('SELECT sst_StaffID, sst_StoreID FROM sec_staff_stores ORDER BY sst_StoreID') as $r) {
            $stores[(int) $r['sst_StaffID']][] = (string) $r['sst_StoreID'];
        }
        $out = [];
        foreach ($db->all("SELECT * FROM sec_staff_users ORDER BY FIELD(stf_Role,'admin','store_manager','driver'), stf_FirstName, stf_ID") as $u) {
            $out[] = [
                'id' => (string) $u['stf_ID'], 'firstName' => $u['stf_FirstName'] ?? '', 'lastName' => $u['stf_LastName'] ?? '',
                'email' => $u['stf_Email'] ?? '', 'username' => $u['stf_Username'] ?? '', 'phone' => $u['stf_PhoneNumber'] ?? '', 'role' => $u['stf_Role'],
                'isActive' => (bool) $u['stf_IsActive'], 'storeIds' => $stores[(int) $u['stf_ID']] ?? [],
                'lastLogin' => $u['stf_DateLastLogin'] ? substr((string) $u['stf_DateLastLogin'], 0, 16) : null,
                'hasPassword' => !empty($u['stf_PasswordHash']),
            ];
        }
        return $out;
    }
}
