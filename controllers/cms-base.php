<?php
// Version 1.0.0
//
// Shared base of the store-staff CMS ("Gestion") of D' Todo Listo, ported from api/cms.php (the live
// prototype). The business rules, messages and JSON keys are the prototype's; the prototype stays the spec.
// Every CMS controller extends CmsBase, so the helpers below are available as $this->... or CmsBase::...
//
// Controllers: cms-auth.php (CmsAuthController), cms-read.php (CmsReadController), cms-orders.php
// (CmsOrdersController), and the catalog and promotion controllers written on top of this file.
//
// Database: controllers/sql.php (DtlSql). Shared order-change logic: controllers/changes.php.
// Staff sessions: the framework token store (Auth::TYPE_LOCAL, table sec_sessions), see cms-auth.php.
//
// Public static helpers of CmsBase (all take DtlSql $db first where they read the database):
//   Request and response:  respond(callable $fn): AppResponse   input(): array   db(): DtlSql
//                          tx(DtlSql $db, callable $fn): mixed  (begin, run, commit; rollback on any throwable)
//                          storeRaw(array $body): string   storeId(DtlSql $db, $raw): int
//                          readStore(DtlSql $db, string $raw): int   (the store of a read: '' = defaultStore)
//   Staff:                 staff(): array {staff, storeIds} (401 when not signed in; cached per request)
//                          staffId(): int   myStoreIds(): int[]   myStores(DtlSql $db): array
//                          assertStore(array $me, int $storeId): void (403)   defaultStore(): int (403)
//                          isAdmin(): bool   staffNames(DtlSql $db): array   audit(DtlSql $db, ?int $sid, string $entity, int $ref, string $action, ?string $note)
//                          storeIdsOf(DtlSql $db, int $staffId): int[]
//   Stores:                stores(DtlSql $db): array (active stores, ORDER BY sto_ID)
//                          setProductAvail(DtlSql $db, int $sid, int $pid, ?bool $available): void
//                          setOptionAvail(DtlSql $db, int $sid, int $oid, ?bool $available): void
//   Products:              prodId(DtlSql $db, string $sku): int (404)   anc(DtlSql $db, int $cid): int[]
//                          promoFor(DtlSql $db, int $sid, int $pid): ?array   salePrice(DtlSql $db, int $sid, int $pid): ?float
//                          guard(?float $cost, ?float $min, ?float $max, ?float $price): array [errors, warnings]
//                          storeWarn(float $sp, ?float $cost, ?float $min, ?float $max): string
//   Values:                f($v): ?float   money(float): string   ms(?string): ?int   iso(?string): ?string
//                          day(?string): ?string   now(): string   hhmm(?string, string $field): ?string (400)
//                          slug(string): string   trackUrl(string $uuid, string $token = ''): string
//   Constants:             TINT (category slug to tint), UI_STATUS (order status to screen status), ACTIVE_STATUSES
//
// Failures: CmsError (status, message, optional extra keys). respond() turns it, and DtlChangeError, into
// AppResponse(false, ['error' => msg] + extra, status). Any other throwable becomes 500 'Error interno del servidor.'.
// Success: AppResponse(true, $payload); the router sends ->data on success and ->error on failure.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/sql.php';
require_once __DIR__ . '/changes.php';

/** A refusal with an HTTP status, a Spanish message and optional extra keys for the body. */
final class CmsError extends RuntimeException
{
    public function __construct(public int $status, string $msg, public array $extra = [])
    {
        parent::__construct($msg);
    }
}

abstract class CmsBase
{
    /** Order statuses that count as open on the CMS screen. */
    const ACTIVE_STATUSES = ['PLACED', 'ACCEPTED', 'AWAITING_CUSTOMER', 'READY_FOR_PICKUP', 'OUT_FOR_DELIVERY'];

    /** Order status to the screen's status word. */
    const UI_STATUS = [
        'PLACED' => 'new', 'ACCEPTED' => 'prep', 'AWAITING_CUSTOMER' => 'wait', 'READY_FOR_PICKUP' => 'ready',
        'OUT_FOR_DELIVERY' => 'route', 'DELIVERED' => 'done', 'PICKED_UP' => 'done', 'REJECTED' => 'rej', 'CANCELLED' => 'cancel',
    ];

    /** Tint of each top-level category (the coloured tile). Subcategories inherit it. */
    const TINT = [
        'combos' => 't-naranja', 'snacks' => 't-naranja', 'bebidas' => 't-azul', 'hotdogs' => 't-amarillo', 'pizzas' => 't-naranja',
        'sandwiches' => 't-amarillo', 'cafe' => 't-gris', 'abarrotes' => 't-amarillo', 'frutas' => 't-naranja', 'limpieza' => 't-azul',
    ];

    /** @var DtlSql|null One connection wrapper per request. */
    private static $conn = null;

    /** @var array|null The signed-in staff of this request, cached by staff(). */
    private static $me = null;

    /* ====================================================================
     * Request, response, transactions
     * ==================================================================== */

    /**
     * Runs a handler and turns refusals into failure responses. An open transaction is rolled back first.
     * Controllers call it as $this->respond(function () { ... }).
     */
    public static function respond(callable $fn): AppResponse
    {
        try {
            return $fn();
        } catch (CmsError $e) {
            self::abort();
            return new AppResponse(false, ['error' => $e->getMessage()] + $e->extra, $e->status);
        } catch (DtlChangeError $e) {
            self::abort();
            return new AppResponse(false, ['error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            error_log('[dtodo cms] ' . $e->getMessage());
            self::abort();
            return new AppResponse(false, ['error' => 'Error interno del servidor.'], 500);
        }
    }

    private static function abort(): void
    {
        if (self::$conn !== null && self::$conn->inTransaction()) {
            self::$conn->rollback();
        }
    }

    /** The request's database wrapper (controllers/sql.php), created on first use. */
    public static function db(): DtlSql
    {
        if (self::$conn === null) {
            global $connObj;
            self::$conn = new DtlSql($connObj);
        }
        return self::$conn;
    }

    /* Uploaded photos (categories, products): the form sends a JPG/PNG/WebP data URL, already scaled down by the browser. */
    const IMG_MAX_BYTES = 3145728;
    const IMG_EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Checks an image data URL. Returns ['bytes' => raw, 'ext' => 'jpg'|'png'|'webp'] or refuses (400). */
    public static function decodeImage(string $dataUrl): array
    {
        if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $m)) {
            throw new CmsError(400, 'La foto debe ser JPG, PNG o WebP.');
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::IMG_MAX_BYTES) {
            throw new CmsError(400, 'La foto no es válida o pesa más de 3 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info['mime'] ?? '') !== $m[1]) {
            throw new CmsError(400, 'El archivo no es una imagen válida.');
        }
        return ['bytes' => $bytes, 'ext' => self::IMG_EXT[$m[1]]];
    }

    /** Writes $file (a plain name) under public/$subdir/, creating the folder when needed. */
    public static function writeImage(string $subdir, string $file, array $img): void
    {
        $dir = dirname(__DIR__) . '/public/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new CmsError(500, 'No se pudo guardar la foto.');
        }
        if (file_put_contents($dir . '/' . $file, $img['bytes']) === false) {
            throw new CmsError(500, 'No se pudo guardar la foto.');
        }
    }

    /** Decoded JSON request body. Refuses (400) when the body is not a JSON object. */
    public static function input(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new CmsError(400, 'El cuerpo de la solicitud debe ser un objeto JSON.');
        }
        return $data;
    }

    /** Runs $fn inside a transaction; any throwable rolls back and is rethrown. */
    public static function tx(DtlSql $db, callable $fn): mixed
    {
        $db->begin();
        try {
            $r = $fn();
            $db->commit();
            return $r;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollback();
            }
            throw $e;
        }
    }

    /* ====================================================================
     * Staff and stores
     * ==================================================================== */

    /**
     * The signed-in staff member of this request: ['staff' => [id, name, role], 'storeIds' => [int, ...]].
     * Needs a local staff token ($auth from public/index.php) and an active admin or store_manager row,
     * checked in the database on every request, so a deactivated user is refused at once. 401 otherwise.
     */
    public static function staff(): array
    {
        if (self::$me !== null) {
            return self::$me;
        }
        global $auth;
        $id = (isset($auth) && $auth instanceof Auth && $auth->type === Auth::TYPE_LOCAL) ? (int) $auth->userId : 0;
        $row = $id > 0 ? self::db()->one(
            "SELECT * FROM sec_staff_users WHERE stf_ID = ? AND stf_IsActive = 1 AND stf_Role IN ('admin','store_manager')",
            [$id]
        ) : null;
        if (!$row) {
            throw new CmsError(401, 'Inicia sesión para entrar a la gestión.');
        }
        self::$me = [
            'staff' => [
                'id' => (int) $row['stf_ID'],
                'name' => trim(($row['stf_FirstName'] ?? '') . ' ' . ($row['stf_LastName'] ?? '')),
                'role' => (string) $row['stf_Role'],
            ],
            'storeIds' => self::storeIdsOf(self::db(), (int) $row['stf_ID']),
        ];
        return self::$me;
    }

    /** Staff id of the signed-in member: the "who did it" field. Never a fixed value. */
    public static function staffId(): int
    {
        return (int) self::staff()['staff']['id'];
    }

    /** Whether the signed-in member is an admin (catalog master data is admin only). */
    public static function isAdmin(): bool
    {
        return self::staff()['staff']['role'] === 'admin';
    }

    /** Store ids the signed-in member may open (sec_staff_stores). */
    public static function myStoreIds(): array
    {
        return array_map('intval', self::staff()['storeIds']);
    }

    /** Active stores the signed-in member may open (sec_staff_stores). */
    public static function myStores(DtlSql $db): array
    {
        $ids = self::myStoreIds();
        if (!$ids) {
            return [];
        }
        return $db->all('SELECT * FROM web_stores WHERE sto_IsActive = 1 AND sto_ID IN (' . implode(',', $ids) . ') ORDER BY sto_ID');
    }

    /** Active store ids a staff member has a row for (sec_staff_stores JOIN web_stores). */
    public static function storeIdsOf(DtlSql $db, int $staffId): array
    {
        $rows = $db->all('SELECT s.sto_ID FROM sec_staff_stores ss JOIN web_stores s ON s.sto_ID = ss.sst_StoreID
            WHERE ss.sst_StaffID = ? AND s.sto_IsActive = 1 ORDER BY s.sto_ID', [$staffId]);
        return array_map(fn($r) => (int) $r['sto_ID'], $rows);
    }

    /** 403 when the staff member has no row for the store. $me is the array from staff(). */
    public static function assertStore(array $me, int $storeId): void
    {
        if (!in_array($storeId, array_map('intval', $me['storeIds']), true)) {
            throw new CmsError(403, 'No tienes acceso a esta tienda.');
        }
    }

    /** Default store for a screen without ?store=: the first store the member may open. 403 when none. */
    public static function defaultStore(): int
    {
        $ids = self::myStoreIds();
        if (!$ids) {
            throw new CmsError(403, 'No tienes tiendas asignadas.');
        }
        return $ids[0];
    }

    /** The raw store value: GET ?store=, else the body's 'store' key, else ''. */
    public static function storeRaw(array $body): string
    {
        $raw = $_GET['store'] ?? ($body['store'] ?? '');
        return is_scalar($raw) ? (string) $raw : '';
    }

    /** Store id from a raw value (id or code). 400 when empty, 404 when unknown. */
    public static function storeId(DtlSql $db, $raw): int
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            throw new CmsError(400, 'Falta la tienda.');
        }
        $row = ctype_digit($raw) ? $db->one('SELECT sto_ID FROM web_stores WHERE sto_ID = ?', [(int) $raw]) : null;
        if (!$row) {
            $row = $db->one('SELECT sto_ID FROM web_stores WHERE UPPER(sto_Code) = UPPER(?)', [$raw]);
        }
        if (!$row) {
            throw new CmsError(404, 'Tienda no encontrada.');
        }
        return (int) $row['sto_ID'];
    }

    /** Store of a read: '' means the default store (no ?store=), anything else is resolved by storeId(). */
    public static function readStore(DtlSql $db, string $raw): int
    {
        return $raw === '' ? self::defaultStore() : self::storeId($db, $raw);
    }

    /** Active stores the storefront may use. */
    public static function stores(DtlSql $db): array
    {
        return $db->all('SELECT * FROM web_stores WHERE sto_IsActive = 1 ORDER BY sto_ID');
    }

    /** Staff id to "Firstname Lastname" for every staff row. */
    public static function staffNames(DtlSql $db): array
    {
        $out = [];
        foreach ($db->all('SELECT stf_ID, stf_FirstName, stf_LastName FROM sec_staff_users') as $s) {
            $out[(int) $s['stf_ID']] = trim($s['stf_FirstName'] . ' ' . ($s['stf_LastName'] ?? ''));
        }
        return $out;
    }

    /** Writes a row to sec_audit_logs for the signed-in member. */
    public static function audit(DtlSql $db, ?int $sid, string $entity, int $ref, string $action, ?string $note = null): void
    {
        $db->exec('INSERT INTO sec_audit_logs (aud_StaffID, aud_StoreID, aud_Entity, aud_EntityRef, aud_Action, aud_Note) VALUES (?,?,?,?,?,?)',
            [self::staffId(), $sid, $entity, $ref, $action, $note]);
    }

    /* ====================================================================
     * Products, prices and availability
     * ==================================================================== */

    /** Product id from its SKU. 404 when unknown. */
    public static function prodId(DtlSql $db, string $sku): int
    {
        $r = $db->one('SELECT prd_ID FROM web_products WHERE prd_Sku = ?', [$sku])
            // A code the product used to have (a stale screen or an old link): follow it to the product.
            ?: $db->one('SELECT pch_ProductID AS prd_ID FROM web_product_code_history WHERE pch_OldCode = ? ORDER BY pch_ID DESC LIMIT 1', [$sku]);
        if (!$r) {
            throw new CmsError(404, 'Producto no encontrado.');
        }
        return (int) $r['prd_ID'];
    }

    /** Ancestors of a category, top level first, including itself. */
    public static function anc(DtlSql $db, int $cid): array
    {
        $out = [];
        for ($i = 0; $cid && $i < 4; $i++) {
            $out[] = $cid;
            $r = $db->one('SELECT cat_ParentCategoryID FROM web_categories WHERE cat_ID = ?', [$cid]);
            $cid = $r && $r['cat_ParentCategoryID'] ? (int) $r['cat_ParentCategoryID'] : 0;
        }
        return array_reverse($out);
    }

    /** Guardrail (cost <= min <= price <= max): [errors, warnings] as in the prototype. */
    public static function guard(?float $cost, ?float $min, ?float $max, ?float $price): array
    {
        $err = [];
        $warn = [];
        if ($min !== null && $max !== null && $min > $max) {
            $err[] = 'El mínimo de oferta (' . self::money($min) . ') es mayor que el máximo (' . self::money($max) . '). Así no se puede guardar.';
        }
        if ($cost !== null && $min !== null && $cost > $min) {
            $warn[] = 'El mínimo de oferta (' . self::money($min) . ') está bajo el costo (' . self::money($cost) . '): una oferta podría vender con pérdida.';
        }
        if ($cost !== null && $price !== null && $cost > $price) {
            $warn[] = 'Se vende con pérdida: el costo (' . self::money($cost) . ') es mayor que el precio base (' . self::money($price) . ').';
        }
        if ($price !== null && $min !== null && $price < $min) {
            $warn[] = 'El precio base (' . self::money($price) . ') está bajo el mínimo de oferta (' . self::money($min) . ').';
        }
        if ($price !== null && $max !== null && $price > $max) {
            $warn[] = 'El precio base (' . self::money($price) . ') está arriba del máximo de oferta (' . self::money($max) . ').';
        }
        return [$err, $warn];
    }

    /** Store price against the product range and cost (prototype storeWarn). '' when fine. */
    public static function storeWarn(float $sp, ?float $cost, ?float $min, ?float $max): string
    {
        $w = [];
        if ($min !== null && $sp < $min) {
            $w[] = 'Bajo el mínimo de oferta (' . self::money($min) . ')';
        }
        if ($max !== null && $sp > $max) {
            $w[] = 'Arriba del máximo de oferta (' . self::money($max) . ')';
        }
        if ($cost !== null && $sp < $cost) {
            $w[] = 'Menor que el costo (' . self::money($cost) . ')';
        }
        return implode(' · ', $w);
    }

    /** Price the storefront would charge today: store price, then the first live promotion for the product (clamped). */
    public static function salePrice(DtlSql $db, int $sid, int $pid): ?float
    {
        $p = $db->one('SELECT prd_Price, prd_PriceMin, prd_PriceMax FROM web_products WHERE prd_ID = ?', [$pid]);
        if (!$p) {
            return null;
        }
        $spr = $db->one('SELECT spr_PriceOverride FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$sid, $pid]);
        $base = $spr && $spr['spr_PriceOverride'] !== null ? (float) $spr['spr_PriceOverride'] : (float) $p['prd_Price'];
        $v = $base;
        $promo = self::promoFor($db, $sid, $pid);
        if ($promo) {
            $val = $promo['pst_ValueOverride'] !== null ? (float) $promo['pst_ValueOverride'] : (float) $promo['pro_Value'];
            $v = $promo['pro_PromoType'] === 'percent_off' ? round($base * (1 - $val / 100), 2) : $val;
            if ($p['prd_PriceMin'] !== null) {
                $v = max((float) $p['prd_PriceMin'], $v);
            }
            if ($p['prd_PriceMax'] !== null) {
                $v = min((float) $p['prd_PriceMax'], $v);
            }
        }
        return $v;
    }

    /** First active promotion that targets the product (directly or via a category) and is live now at the store. */
    public static function promoFor(DtlSql $db, int $sid, int $pid): ?array
    {
        $now = date('Y-m-d H:i:s');
        $hm = date('H:i');
        $cats = [];
        foreach ($db->all('SELECT prd_CategoryID AS c FROM web_products WHERE prd_ID = ? UNION SELECT pca_CategoryID FROM web_product_categories WHERE pca_ProductID = ?', [$pid, $pid]) as $r) {
            $cats = array_merge($cats, self::anc($db, (int) $r['c']));
        }
        $cands = $db->all('SELECT pr.*, pst.pst_ValueOverride FROM web_promotions pr
            LEFT JOIN web_promotion_stores pst ON pst.pst_PromotionID = pr.pro_ID AND pst.pst_StoreID = ?
            WHERE pr.pro_IsActive = 1 AND pr.pro_DateStarts <= ? AND pr.pro_DateEnds >= ?
              AND (pr.pro_IsAllStores = 1 OR pst.pst_ID IS NOT NULL)
            ORDER BY pr.pro_Priority DESC, pr.pro_ID', [$sid, $now, $now]);
        foreach ($cands as $pr) {
            if ($pr['pro_TimeFrom'] && $pr['pro_TimeTo'] && !($hm >= $pr['pro_TimeFrom'] && $hm <= $pr['pro_TimeTo'])) {
                continue;
            }
            foreach ($db->all('SELECT ptg_TargetType, ptg_ProductID, ptg_CategoryID FROM web_promotion_targets WHERE ptg_PromotionID = ?', [$pr['pro_ID']]) as $t) {
                if (($t['ptg_TargetType'] === 'product' && (int) $t['ptg_ProductID'] === $pid)
                    || ($t['ptg_TargetType'] === 'category' && in_array((int) $t['ptg_CategoryID'], $cats, true))) {
                    return $pr;
                }
            }
        }
        return null;
    }

    /** Sets today's availability of a product in a store. null = no change. Writes the store listing at once. */
    public static function setProductAvail(DtlSql $db, int $sid, int $pid, ?bool $available): void
    {
        if ($available === null) {
            return;
        }
        if ($available) {
            $db->exec('UPDATE web_store_products SET spr_IsAvailable = 1, spr_DateUnavailableSince = NULL, spr_DateLastChecked = NOW(), spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?',
                [self::staffId(), $sid, $pid]);
        } else {
            $db->exec('UPDATE web_store_products SET spr_IsAvailable = 0, spr_DateUnavailableSince = COALESCE(spr_DateUnavailableSince, NOW()), spr_DateLastChecked = NOW(), spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?',
                [self::staffId(), $sid, $pid]);
        }
    }

    /** Today's availability of an option in a store. Only an offered option (row exists) can be marked; this never offers it. */
    public static function setOptionAvail(DtlSql $db, int $sid, int $oid, ?bool $available): void
    {
        if ($available === null) {
            return;
        }
        if (!$db->one('SELECT 1 FROM web_options WHERE opt_ID = ?', [$oid])) {
            throw new CmsError(404, 'Opción no encontrada.');
        }
        if (!$db->one('SELECT 1 FROM web_store_options WHERE sop_StoreID = ? AND sop_OptionID = ?', [$sid, $oid])) {
            throw new CmsError(409, 'Esta opción no se vende en la tienda.');
        }
        $v = $available ? 1 : 0;
        $since = $available ? null : self::now();
        $db->exec('UPDATE web_store_options SET sop_IsAvailable = ?, sop_DateUnavailableSince = ?, sop_DateLastChecked = NOW(), sop_UpdatedByStaffID = ?
            WHERE sop_StoreID = ? AND sop_OptionID = ?', [$v, $since, self::staffId(), $sid, $oid]);
    }

    /* ====================================================================
     * Values and formatting
     * ==================================================================== */

    /** Decimal column to float, or null when empty. */
    public static function f($v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    /** 'Q 1,234.50' */
    public static function money(float $v): string
    {
        return 'Q ' . number_format($v, 2, '.', ',');
    }

    /** 'YYYY-MM-DD HH:MM:SS' to epoch milliseconds (JS Date), or null. */
    public static function ms(?string $dt): ?int
    {
        return $dt ? (int) strtotime($dt) * 1000 : null;
    }

    /** 'YYYY-MM-DD HH:MM:SS' to 'YYYY-MM-DDTHH:MM' (form used by the CMS closures). */
    public static function iso(?string $dt): ?string
    {
        return $dt ? substr($dt, 0, 10) . 'T' . substr($dt, 11, 5) : null;
    }

    /** 'YYYY-MM-DD HH:MM:SS' to 'YYYY-MM-DD'. */
    public static function day(?string $dt): ?string
    {
        return $dt ? substr($dt, 0, 10) : null;
    }

    /** Local now as 'Y-m-d H:i:s'. */
    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** 'HH:MM' (24 h) or null when empty. 400 with the field name when malformed. */
    public static function hhmm(?string $v, string $field): ?string
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        $v = trim($v);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            throw new CmsError(400, "La hora de $field debe tener formato HH:MM de 24 horas.");
        }
        return $v;
    }

    /** Lower-case ASCII slug, at most 50 characters, 'producto' when empty. */
    public static function slug(string $s): string
    {
        $s = strtr(mb_strtolower($s, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return substr($s !== '' ? $s : 'producto', 0, 50);
    }

    /** Whether the request came in over HTTPS (the prototype's rule). */
    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * Storefront tracking page of an order (the storefront at /, pages/storefront.html). With a change
     * token it is the customer's answer link.
     * Base: _CFG_CMS_STOREFRONT_URL (the full address of the storefront page) when configured, else the
     * site root of this request (the storefront is the base route /).
     */
    public static function trackUrl(string $uuid, string $token = ''): string
    {
        if (defined('_CFG_CMS_STOREFRONT_URL') && (string) _CFG_CMS_STOREFRONT_URL !== '') {
            $page = (string) _CFG_CMS_STOREFRONT_URL;
        } else {
            $page = (self::isHttps() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/';
        }
        return $page . '?pedido=' . rawurlencode($uuid) . ($token !== '' ? '&cambio=' . rawurlencode($token) : '');
    }
}
