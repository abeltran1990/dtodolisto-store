<?php
// Version 1.0.0
//
// Staff user management of the store-staff CMS ("Gestion"): who can sign in, with which role and for which stores.
// Admin only. Users are never deleted (orders and the audit log point to them): they are deactivated.
//
// Routes (routes.php, private: each needs a routePolicy entry in controllers/authorization.php):
//   GET::cms/users            listAll()     every staff user with role, stores, active flag and last sign-in, plus the store list
//   POST::cms/users           create()      body: firstName, lastName, email, phone, role, storeIds[], isActive, password
//   POST::cms/users/:id       update($id)   same keys; password is optional (empty = keep)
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

    /** POST cms/users: creates a staff user with a first password. */
    public function create()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, array $b): void {
                $v = self::validate($db, $b, null);
                if ($v['password'] === '') {
                    throw new CmsError(400, 'Escribe una contraseña de al menos 8 caracteres.');
                }
                self::tx($db, function () use ($db, $v) {
                    $id = (int) $db->insert('INSERT INTO sec_staff_users (stf_UUID, stf_Email, stf_FirstName, stf_LastName, stf_PhoneNumber, stf_PasswordHash, stf_Role, stf_IsActive)
                        VALUES (?,?,?,?,?,?,?,?)',
                        [self::uuid(), $v['email'], $v['first'], $v['last'], $v['phone'], password_hash($v['password'], PASSWORD_DEFAULT), $v['role'], $v['active']]);
                    self::syncStores($db, $id, $v['role'], $v['storeIds']);
                    self::syncDriver($db, $id, $v['role']);
                    self::audit($db, null, 'sec_staff_users', $id, 'user_create', $v['email'] . ' (' . $v['role'] . ')');
                });
            });
        });
    }

    /** POST cms/users/:id */
    public function update($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, array $b) use ($id): void {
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
                $signOut = $v['password'] !== '' || !$v['active'] || $v['role'] !== $cur['stf_Role'] || $v['email'] !== $cur['stf_Email'];
                self::tx($db, function () use ($db, $uid, $v, $cur) {
                    $db->exec('UPDATE sec_staff_users SET stf_Email=?, stf_FirstName=?, stf_LastName=?, stf_PhoneNumber=?, stf_Role=?, stf_IsActive=? WHERE stf_ID=?',
                        [$v['email'], $v['first'], $v['last'], $v['phone'], $v['role'], $v['active'], $uid]);
                    if ($v['password'] !== '') {
                        $db->exec('UPDATE sec_staff_users SET stf_PasswordHash=? WHERE stf_ID=?', [password_hash($v['password'], PASSWORD_DEFAULT), $uid]);
                    }
                    self::syncStores($db, $uid, $v['role'], $v['storeIds']);
                    self::syncDriver($db, $uid, $v['role']);
                    $note = $v['email'] . ' (' . $v['role'] . ($v['active'] ? '' : ', inactivo') . ')' . ($v['password'] !== '' ? ', contraseña cambiada' : '');
                    self::audit($db, null, 'sec_staff_users', $uid, 'user_update', $note);
                });
                if ($signOut && $uid !== self::staffId()) {
                    Auth::revokeSessions('staff:' . $uid);
                }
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

    /** Shared write wrapper: staff, admin, body, then the work. Answers the bootstrap plus usersAdmin and storesAdmin. */
    private static function write(callable $work): AppResponse
    {
        $me = self::staff();
        self::requireAdmin($me);
        $body = self::input();
        $db = self::db();
        $raw = self::storeRaw($body);
        $sid = $raw === '' ? self::defaultStore() : self::storeId($db, $raw);
        self::assertStore($me, $sid);
        $work($db, $body);
        $data = CmsReadController::bootstrapData($db, $sid);
        $data['usersAdmin'] = self::adminList($db);
        $data['storesAdmin'] = self::storeList($db);
        return new AppResponse(true, ['ok' => true, 'data' => $data]);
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
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new CmsError(400, 'Escribe un correo válido.');
        }
        $dup = $db->one('SELECT stf_ID FROM sec_staff_users WHERE stf_Email = ?', [$email]);
        if ($dup && (!$cur || (int) $dup['stf_ID'] !== (int) $cur['stf_ID'])) {
            throw new CmsError(409, 'Ya existe un usuario con ese correo.');
        }
        $phone = trim((string) ($b['phone'] ?? ''));
        if (strlen($phone) > 20) {
            throw new CmsError(400, 'El teléfono no puede pasar de 20 caracteres.');
        }
        $role = (string) ($b['role'] ?? '');
        if (!in_array($role, self::ROLES, true)) {
            throw new CmsError(400, 'Elige un rol.');
        }
        $storeIds = array_values(array_unique(array_map('intval', (array) ($b['storeIds'] ?? []))));
        $valid = array_map(fn($s) => (int) $s['sto_ID'], $db->all('SELECT sto_ID FROM web_stores'));
        $storeIds = array_values(array_filter($storeIds, fn($s) => in_array($s, $valid, true)));
        if (!$storeIds) {
            throw new CmsError(400, 'Asigna al menos una tienda.');
        }
        $password = (string) ($b['password'] ?? '');
        if ($password !== '' && strlen($password) < 8) {
            throw new CmsError(400, 'La contraseña debe tener al menos 8 caracteres.');
        }
        $active = array_key_exists('isActive', $b) ? (int) (bool) $b['isActive'] : 1;
        return ['first' => $first, 'last' => $last !== '' ? $last : null, 'email' => $email, 'phone' => $phone !== '' ? $phone : null,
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
                'email' => $u['stf_Email'], 'phone' => $u['stf_PhoneNumber'] ?? '', 'role' => $u['stf_Role'],
                'isActive' => (bool) $u['stf_IsActive'], 'storeIds' => $stores[(int) $u['stf_ID']] ?? [],
                'lastLogin' => $u['stf_DateLastLogin'] ? substr((string) $u['stf_DateLastLogin'], 0, 16) : null,
                'hasPassword' => !empty($u['stf_PasswordHash']),
            ];
        }
        return $out;
    }
}
