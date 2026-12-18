<?php
// Version 1.0.0
//
// Device approvals for the admins of the store-staff CMS ("Gestion"). When a non-admin (store manager, driver)
// signs in from a device that is not trusted for them, the app generates a 6-digit code and shows it here, to admins
// only. The admin reads it to the person (in person or by phone); the person types it on their sign-in screen.
// How the code is made and checked: controllers/cms-security.php.
//
// Routes (routes.php, private: each needs a routePolicy entry in controllers/authorization.php). Admin only:
//   GET::cms/devices/pending          pending()       open approvals with their code, newest first
//   POST::cms/devices/:id/reject      reject($id)     closes one without approving it (a sign-in nobody expects)
//
// Answers: {ok, pending: [{id, staffId, name, username, role, device, ip, code, createdAt, expiresAt, secondsLeft}]}.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-security.php';

class CmsDevicesController extends CmsBase
{
    /** GET cms/devices/pending */
    public function pending()
    {
        return $this->respond(function () {
            self::requireAdmin();
            return new AppResponse(true, ['ok' => true, 'pending' => CmsSecurity::pendingForAdmins(self::db())]);
        });
    }

    /** POST cms/devices/:id/reject */
    public function reject($id)
    {
        return $this->respond(function () use ($id) {
            self::requireAdmin();
            $db = self::db();
            $cid = (int) $id;
            $ch = $db->one("SELECT dch_ID, dch_StaffID FROM sec_device_challenges
                WHERE dch_ID = ? AND dch_Method = 'app' AND dch_Outcome IS NULL AND dch_DateExpires > NOW()", [$cid]);
            if (!$ch) {
                throw new CmsError(404, 'Esa solicitud ya no está pendiente.');
            }
            $db->exec("UPDATE sec_device_challenges SET dch_Outcome = 'rejected', dch_CodePlain = NULL WHERE dch_ID = ? AND dch_Outcome IS NULL", [$cid]);
            self::audit($db, null, 'sec_staff_users', (int) $ch['dch_StaffID'], 'device_rejected', 'Solicitud de dispositivo nuevo rechazada');
            return new AppResponse(true, ['ok' => true, 'pending' => CmsSecurity::pendingForAdmins($db)]);
        });
    }

    private static function requireAdmin(): void
    {
        if (self::staff()['staff']['role'] !== 'admin') {
            throw new CmsError(403, 'Solo un administrador puede aprobar dispositivos.');
        }
    }
}
