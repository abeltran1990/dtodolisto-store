<?php
// Version 1.0.0
//
// Promotions, standalone banners and the catalog copy of the store-staff CMS ("Gestion"), ported from
// api/cms.php (the live prototype): promo_save, promo_copy, promo_addstores, promo_toggle, banner_save,
// banner_copy, banner_addstores, banner_delete and catalog_copy (the copy logic is in cms-catalog-copy.php,
// CmsCatalogCopy::copyListing). Business rules, messages and JSON keys are the prototype's.
//
// Routes (routes.php, private: each needs a routePolicy entry), replacing ?action= on the old file.
// Every write answers {ok, warnings, data} where data is the store's bootstrap (CmsReadController::bootstrapData);
// catalogCopy answers {ok, warnings, plan, applied, data} (data is null when not applied).
//   POST::cms/promotions                 promoSave()          old POST ?action=promo_save
//   POST::cms/promotions/copy            promoCopy()          old POST ?action=promo_copy (body: id, stores[])
//   POST::cms/promotions/add-stores      promoAddStores()     old POST ?action=promo_addstores (body: id, stores[])
//   POST::cms/promotions/:id/toggle      promoToggle($id)     old POST ?action=promo_toggle ($id goes into body 'id')
//   POST::cms/banners                    bannerSave()         old POST ?action=banner_save
//   POST::cms/banners/copy               bannerCopy()         old POST ?action=banner_copy (body: id, stores[])
//   POST::cms/banners/add-stores         bannerAddStores()    old POST ?action=banner_addstores (body: id, stores[])
//   POST::cms/banners/:id/delete         bannerDelete($id)    old POST ?action=banner_delete ($id goes into body 'id')
//   POST::cms/catalog/copy               catalogCopy()        old POST ?action=catalog_copy (body: from, to[], mode, apply, confirm)
//
// Order of checks in each write: signed-in staff (401), body (400), store (400 / 404), store access (403), then the work.
// Every write runs in CmsBase::tx where the old code did.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-read.php';
require_once __DIR__ . '/cms-catalog.php';
require_once __DIR__ . '/cms-catalog-copy.php';

class CmsPromoController extends CmsBase
{
    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** POST cms/promotions: a promotion on one product or on a category, per-store values, dates, time window and optional banner. */
    public function promoSave()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::savePromo($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/promotions/copy: a NEW promotion with the same content in the chosen stores. The original is not changed. */
    public function promoCopy()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::copyPromo($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/promotions/add-stores: applies an existing promotion in more stores. */
    public function promoAddStores()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::addPromoStores($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/promotions/:id/toggle: pauses or resumes a promotion (only when it applies in the member's stores alone). */
    public function promoToggle($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::togglePromo($db, $b);
                return [];
            }, ['id' => (int) $id]);
        });
    }

    /** POST cms/banners: a standalone banner in the chosen stores. */
    public function bannerSave()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::saveBanner($db, $b);
                return [];
            });
        });
    }

    /** POST cms/banners/copy: a new standalone banner with the same content in the chosen stores. */
    public function bannerCopy()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::copyBanner($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/banners/add-stores: shows a standalone banner in more stores. */
    public function bannerAddStores()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::addBannerStores($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/banners/:id/delete: takes the banner out of the member's stores; switched off when no store is left. */
    public function bannerDelete($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::deleteBanner($db, $b);
            }, ['id' => (int) $id]);
        });
    }

    /** POST cms/catalog/copy: copies the listing of the store (from the store param) to other stores. Preview unless apply and confirm. */
    public function catalogCopy()
    {
        return $this->respond(function () {
            $me = self::staff();
            $body = self::input();
            $db = self::db();
            $sid = self::storeId($db, self::storeRaw($body));
            self::assertStore($me, $sid);
            $r = CmsCatalogCopy::copyListing($db, $body);
            return new AppResponse(true, [
                'ok' => true,
                'warnings' => $r['warnings'],
                'plan' => $r['plan'],
                'applied' => $r['applied'],
                'data' => $r['applied'] ? CmsReadController::bootstrapData($db, $sid) : null,
            ]);
        });
    }

    /**
     * The frame of every write route: signed-in staff (401), JSON body (400), store (400 / 404), store access (403),
     * then $work. $set is merged into the body first (the path id of the :id routes). Answers {ok, warnings, data}.
     */
    private static function write(callable $work, array $set = []): AppResponse
    {
        $me = self::staff();
        $body = array_merge(self::input(), $set);
        $db = self::db();
        $sid = self::storeId($db, self::storeRaw($body));
        self::assertStore($me, $sid);
        $warnings = $work($db, $sid, $body);
        return new AppResponse(true, [
            'ok' => true,
            'warnings' => $warnings,
            'data' => CmsReadController::bootstrapData($db, $sid),
        ]);
    }

    /* ====================================================================
     * Shared helpers (old cms_theme_of, cms_category_products, cms_sku_of, cms_promo_all_stores,
     * cms_assert_promo_visible, cms_banner_stores, cms_sold_warn)
     * ==================================================================== */

    /** Banner colour from the form: amarillo | naranja | azul, or null to follow the product's tint. */
    private static function themeOf($v): ?string
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            return null;
        }
        if (!in_array($v, ['amarillo', 'naranja', 'azul'], true)) {
            throw new CmsError(400, 'El color del banner no es válido.');
        }
        return $v;
    }

    /** Active products that belong to a category, or to any category below it (primary or additional). pid => row. */
    private static function categoryProducts(DtlSql $db, int $cid): array
    {
        $extra = [];
        foreach ($db->all('SELECT pca_ProductID, pca_CategoryID FROM web_product_categories') as $x) {
            $extra[(int) $x['pca_ProductID']][] = (int) $x['pca_CategoryID'];
        }
        $out = [];
        foreach ($db->all('SELECT prd_ID, prd_CategoryID, prd_Name, prd_Price, prd_PriceMin, prd_PriceMax FROM web_products WHERE prd_IsActive = 1') as $p) {
            $pid = (int) $p['prd_ID'];
            foreach (array_merge([(int) $p['prd_CategoryID']], $extra[$pid] ?? []) as $c) {
                if (in_array($cid, self::anc($db, $c), true)) {
                    $out[$pid] = $p;
                    break;
                }
            }
        }
        return $out;
    }

    /** SKU of a product id ('' when missing). */
    private static function skuOf(DtlSql $db, int $pid): string
    {
        $r = $db->one('SELECT prd_Sku FROM web_products WHERE prd_ID = ?', [$pid]);
        return $r ? (string) $r['prd_Sku'] : '';
    }

    /** Store ids a promotion applies to: every active store when pro_IsAllStores, else its web_promotion_stores rows. */
    private static function promoStores(DtlSql $db, int $pid): array
    {
        $pr = $db->one('SELECT pro_IsAllStores FROM web_promotions WHERE pro_ID = ?', [$pid]);
        if (!$pr) {
            return [];
        }
        if ((int) $pr['pro_IsAllStores'] === 1) {
            return array_map(fn($s) => (int) $s['sto_ID'], self::stores($db));
        }
        return array_map('intval', array_column($db->all('SELECT pst_StoreID FROM web_promotion_stores WHERE pst_PromotionID = ? ORDER BY pst_StoreID', [$pid]), 'pst_StoreID'));
    }

    /** A promotion the member can see (it applies in at least one of their stores). 404 otherwise. Returns all its store ids. */
    private static function assertPromoVisible(DtlSql $db, int $pid): array
    {
        $all = self::promoStores($db, $pid);
        if (!$all || !array_intersect($all, self::myStoreIds())) {
            throw new CmsError(404, 'Promoción no encontrada.');
        }
        return $all;
    }

    /** Store ids a standalone banner is shown in. */
    private static function bannerStores(DtlSql $db, int $bid): array
    {
        return array_map('intval', array_column($db->all('SELECT bst_StoreID FROM web_banner_stores WHERE bst_BannerID = ?', [$bid]), 'bst_StoreID'));
    }

    /** Warnings for the stores where a product is not sold: a promotion or banner for it will not show there. */
    private static function soldWarn(DtlSql $db, int $pid, array $stores): array
    {
        $out = [];
        $row = $db->one('SELECT prd_Name FROM web_products WHERE prd_ID = ?', [$pid]);
        $name = $row ? (string) $row['prd_Name'] : '';
        foreach ($stores as $s) {
            if (!$db->one('SELECT 1 FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$s, $pid])) {
                $out[] = CmsCatalogController::storeName($db, (int) $s) . ': "' . $name . '" no se vende ahí; no se verá en esa tienda hasta que lo agregues.';
            }
        }
        return $out;
    }

    /* ====================================================================
     * Promotions (old cms_promo_body, cms_promo_sig, cms_promo_save, cms_promo_copy,
     * cms_promo_addstores, cms_promo_toggle)
     * ==================================================================== */

    /** A promotion as the promo form sends it, limited to the stores the member may open. */
    private static function promoBody(DtlSql $db, int $pid): array
    {
        $pr = $db->one('SELECT * FROM web_promotions WHERE pro_ID = ?', [$pid]);
        $mine = self::myStoreIds();
        $all = self::promoStores($db, $pid);
        $target = 'product';
        $pidSku = '';
        $catId = '';
        foreach ($db->all('SELECT ptg_TargetType, ptg_ProductID, ptg_CategoryID FROM web_promotion_targets WHERE ptg_PromotionID = ? ORDER BY ptg_ID', [$pid]) as $t) {
            if ($t['ptg_TargetType'] === 'category') {
                $target = 'category';
                $catId = (string) $t['ptg_CategoryID'];
            } elseif ($t['ptg_TargetType'] === 'product') {
                $pidSku = self::skuOf($db, (int) $t['ptg_ProductID']);
            }
        }
        $ovr = [];
        foreach ($db->all('SELECT pst_StoreID, pst_ValueOverride FROM web_promotion_stores WHERE pst_PromotionID = ?', [$pid]) as $r) {
            if ($r['pst_ValueOverride'] !== null && in_array((int) $r['pst_StoreID'], $mine, true)) {
                $ovr[(string) $r['pst_StoreID']] = (float) $r['pst_ValueOverride'];
            }
        }
        $ban = $db->one('SELECT * FROM web_banners WHERE ban_PromotionID = ? AND ban_IsActive = 1 ORDER BY ban_ID LIMIT 1', [$pid]);
        $bb = [];
        if ($ban) {
            $link = $ban['ban_LinkType'] === 'category' ? 'category' : 'product';
            $bb = [
                'overline' => (string) ($ban['ban_Overline'] ?? ''), 'title' => (string) ($ban['ban_Title'] ?? ''),
                'subtitle' => (string) ($ban['ban_Subtitle'] ?? ''), 'click' => $ban['ban_LinkType'] !== null, 'link' => $link,
                'target' => $link === 'category' ? (string) $ban['ban_CategoryID'] : self::skuOf($db, (int) $ban['ban_ProductID']),
                'from' => self::day($ban['ban_DateStarts']), 'to' => self::day($ban['ban_DateEnds']), 'themeSet' => $ban['ban_Theme'] ?: null,
            ];
        }
        return [
            'name' => (string) $pr['pro_Name'], 'target' => $target, 'pid' => $pidSku, 'catId' => $catId,
            'type' => $pr['pro_PromoType'] === 'percent_off' ? 'pct' : 'fixed', 'value' => (float) $pr['pro_Value'],
            'from' => self::day($pr['pro_DateStarts']), 'to' => self::day($pr['pro_DateEnds']),
            'tf' => $pr['pro_TimeFrom'] ? substr((string) $pr['pro_TimeFrom'], 0, 5) : null,
            'tt' => $pr['pro_TimeTo'] ? substr((string) $pr['pro_TimeTo'], 0, 5) : null,
            'stores' => array_values(array_intersect($all, $mine)), 'ovr' => $ovr,
            'allStores' => (int) $pr['pro_IsAllStores'] === 1, 'banner' => (bool) $ban, 'ban' => $bb,
        ];
    }

    /** The part of a promotion every store shares (name, target, value, dates, time window, banner). Compared to block store-limited edits. */
    private static function promoSig(array $b): string
    {
        $bb = is_array($b['ban'] ?? null) ? $b['ban'] : [];
        $banOn = !empty($b['banner']);
        $click = !empty($bb['click']);
        $bLink = ($bb['link'] ?? 'product') === 'category';
        $ban = $banOn ? [
            (string) ($bb['overline'] ?? ''), trim((string) ($bb['title'] ?? '')), trim((string) ($bb['subtitle'] ?? '')),
            $click, $click ? ($bLink ? 'category:' : 'product:') . (string) ($bb['target'] ?? '') : '',
            (string) ($bb['from'] ?? ''), (string) ($bb['to'] ?? ''), (string) ($bb['themeSet'] ?? ''),
        ] : null;
        return json_encode([
            trim((string) ($b['name'] ?? '')),
            ($b['target'] ?? 'product') === 'category' ? 'category:' . (int) ($b['catId'] ?? 0) : 'product:' . (string) ($b['pid'] ?? ''),
            ($b['type'] ?? 'fixed') === 'pct' ? 'pct' : 'fixed', round((float) ($b['value'] ?? 0), 2),
            (string) ($b['from'] ?? ''), (string) ($b['to'] ?? ''), substr((string) ($b['tf'] ?? ''), 0, 5), substr((string) ($b['tt'] ?? ''), 0, 5),
            $ban,
        ]);
    }

    /**
     * promo_save: a promotion on one product or on a category, per-store values, dates, time window and an optional banner.
     * $opt: 'action' and 'note' for the audit row. Returns ['id' => promotion id, 'warnings' => [...]].
     * Store-limited users may change only their own stores; a promotion that also applies elsewhere keeps its shared part.
     */
    private static function savePromo(DtlSql $db, int $sid, array $b, array $opt = []): array
    {
        $type = ($b['type'] ?? 'fixed') === 'pct' ? 'percent_off' : 'fixed_price';
        $value = self::f($b['value'] ?? null);
        $from = (string) ($b['from'] ?? '');
        $to = (string) ($b['to'] ?? '');
        $stores = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        $ovr = (array) ($b['ovr'] ?? []);
        $isCat = ($b['target'] ?? 'product') === 'category';
        $pidSku = (string) ($b['pid'] ?? '');
        $catId = (int) ($b['catId'] ?? 0);
        if (($isCat ? $catId <= 0 : $pidSku === '') || !$value || $value <= 0 || !$stores) {
            throw new CmsError(400, $isCat ? 'Elige categoría, valor y al menos una tienda.' : 'Elige producto, valor y al menos una tienda.');
        }
        if ($type === 'percent_off' && $value >= 100) {
            throw new CmsError(400, 'El descuento debe ser menor a 100%.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) {
            throw new CmsError(400, 'La fecha final debe ser después de la inicial.');
        }
        $mine = self::myStoreIds();
        foreach ($stores as $s) {
            if (!in_array($s, $mine, true)) {
                throw new CmsError(403, 'No tienes acceso a una de las tiendas elegidas.');
            }
        }
        // Time window: both ends or none; the end after the start.
        $keepTime = !array_key_exists('tf', $b) && !array_key_exists('tt', $b);
        $tf = $keepTime ? null : self::hhmm(isset($b['tf']) ? (string) $b['tf'] : null, 'inicial de la promoción');
        $tt = $keepTime ? null : self::hhmm(isset($b['tt']) ? (string) $b['tt'] : null, 'final de la promoción');
        if (!$keepTime && (($tf === null) !== ($tt === null) || ($tf !== null && $tt <= $tf))) {
            throw new CmsError(400, 'Revisa el horario de la promoción: ambas horas o ninguna, y la final después de la inicial.');
        }

        $promoId = isset($b['id']) && ctype_digit((string) $b['id']) ? (int) $b['id'] : 0;
        $others = [];
        if ($promoId) {
            $all = self::assertPromoVisible($db, $promoId);
            $others = array_values(array_diff($all, $mine));
            if ($others) {
                $cur = self::promoBody($db, $promoId);
                if ($cur['allStores']) {
                    throw new CmsError(403, 'Esta promoción aplica en todas las tiendas. Para cambiarla en tus tiendas, cópiala a ellas con “Copiar a otras tiendas”.');
                }
                $reqSig = $b;
                foreach (['tf', 'tt'] as $k) {
                    if (!array_key_exists($k, $b)) {
                        $reqSig[$k] = $cur[$k];
                    }
                }
                if (self::promoSig($reqSig) !== self::promoSig($cur)) {
                    throw new CmsError(403, 'Esta promoción también aplica en otras tiendas. Solo puedes cambiar tus tiendas y sus valores. Para cambiar el nombre, el valor, las fechas o el banner, cópiala a tus tiendas con “Copiar a otras tiendas”.');
                }
            }
        }

        // Products the promotion reaches: one product, or every product under the category.
        $pid = 0;
        if ($isCat) {
            $cat = $db->one('SELECT cat_Name FROM web_categories WHERE cat_ID = ?', [$catId]);
            if (!$cat) {
                throw new CmsError(404, 'Categoría no encontrada.');
            }
            $fallbackName = (string) $cat['cat_Name'];
            $products = self::categoryProducts($db, $catId);
            if (!$products) {
                throw new CmsError(400, 'Esa categoría no tiene productos activos.');
            }
        } else {
            $pid = self::prodId($db, $pidSku);
            $p = $db->one('SELECT prd_Name, prd_Price, prd_PriceMin, prd_PriceMax FROM web_products WHERE prd_ID = ?', [$pid]);
            $fallbackName = (string) $p['prd_Name'];
            $products = [$pid => $p];
        }

        // Offer price per store must stay inside the product range: an error for one product, a warning for a category.
        $warn = [];
        $outside = 0;
        foreach ($products as $prodId => $p) {
            foreach ($stores as $s) {
                $spr = $db->one('SELECT spr_PriceOverride FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$s, $prodId]);
                if (!$spr) {
                    continue;
                }
                $base = $spr['spr_PriceOverride'] !== null ? (float) $spr['spr_PriceOverride'] : (float) $p['prd_Price'];
                $v = isset($ovr[(string) $s]) && $ovr[(string) $s] !== null && $ovr[(string) $s] !== '' ? (float) $ovr[(string) $s] : $value;
                $price = $type === 'fixed_price' ? $v : round($base * (1 - $v / 100), 2);
                $min = self::f($p['prd_PriceMin']);
                $max = self::f($p['prd_PriceMax']);
                if ($price <= 0) {
                    throw new CmsError(400, 'Hay precios en cero o negativos. Corrígelos para guardar.');
                }
                if (($min !== null && $price < $min - 1e-9) || ($max !== null && $price > $max + 1e-9)) {
                    if (!$isCat) {
                        throw new CmsError(400, 'Hay precios fuera del rango permitido. Corrígelos para guardar.');
                    }
                    $outside++;
                }
            }
        }
        if ($outside) {
            $warn[] = "$outside precio(s) de la categoría quedan fuera del rango de oferta de sus productos; el cliente verá el precio ajustado al límite.";
        }

        $allStores = count($stores) === count(self::stores($db)) && !$others;
        $id = self::tx($db, function () use ($db, $b, $promoId, $type, $value, $from, $to, $stores, $ovr, $isCat, $pid, $catId, $fallbackName, $allStores, $sid, $mine, $opt, $keepTime, $tf, $tt) {
            $name = trim((string) ($b['name'] ?? '')) ?: $fallbackName;
            $dStart = $from . ' 00:00:00';
            $dEnd = $to . ' 23:59:00';
            if ($promoId) {
                $params = [$name, $type, $value, $dStart, $dEnd, (int) $allStores, self::staffId()];
                $timeSql = '';
                if (!$keepTime) {
                    $timeSql = ', pro_TimeFrom=?, pro_TimeTo=?';
                    array_push($params, $tf, $tt);
                }
                $params[] = $promoId;
                $db->exec('UPDATE web_promotions SET pro_Name=?, pro_PromoType=?, pro_Value=?, pro_DateStarts=?, pro_DateEnds=?, pro_IsAllStores=?, pro_UpdatedByStaffID=?' . $timeSql . ' WHERE pro_ID=?', $params);
                $id = $promoId;
            } else {
                $id = $db->insert('INSERT INTO web_promotions (pro_Name, pro_PromoType, pro_Value, pro_DateStarts, pro_DateEnds, pro_TimeFrom, pro_TimeTo, pro_IsAllStores, pro_Priority, pro_IsActive, pro_IsShownInOffers, pro_CreatedByStaffID, pro_UpdatedByStaffID)
                    VALUES (?,?,?,?,?,?,?,?,10,1,1,?,?)', [$name, $type, $value, $dStart, $dEnd, $tf, $tt, (int) $allStores, self::staffId(), self::staffId()]);
            }
            $db->exec('DELETE FROM web_promotion_targets WHERE ptg_PromotionID = ?', [$id]);
            if ($isCat) {
                $db->exec("INSERT INTO web_promotion_targets (ptg_PromotionID, ptg_TargetType, ptg_CategoryID) VALUES (?,'category',?)", [$id, $catId]);
            } else {
                $db->exec("INSERT INTO web_promotion_targets (ptg_PromotionID, ptg_TargetType, ptg_ProductID) VALUES (?,'product',?)", [$id, $pid]);
            }
            // Only the chosen stores of the member's own change: rows of other stores are left alone.
            $db->exec('DELETE FROM web_promotion_stores WHERE pst_PromotionID = ? AND pst_StoreID IN (' . implode(',', $mine ?: [0]) . ')', [$id]);
            foreach ($stores as $s) {
                $o = isset($ovr[(string) $s]) && $ovr[(string) $s] !== null && $ovr[(string) $s] !== '' ? (float) $ovr[(string) $s] : null;
                $db->exec('INSERT INTO web_promotion_stores (pst_PromotionID, pst_StoreID, pst_ValueOverride) VALUES (?,?,?)', [$id, $s, $o]);
            }
            // Banner for the promotion (optional).
            $ban = $db->one('SELECT ban_ID FROM web_banners WHERE ban_PromotionID = ? ORDER BY ban_ID LIMIT 1', [$id]);
            if (!empty($b['banner']) && is_array($b['ban'] ?? null)) {
                $bb = $b['ban'];
                if (trim((string) ($bb['title'] ?? '')) === '') {
                    throw new CmsError(400, 'Escribe el título del banner.');
                }
                $link = !empty($bb['click']) ? ($bb['link'] ?? ($isCat ? 'category' : 'product')) : null;
                $linkProd = null;
                $linkCat = null;
                if ($link === 'product') {
                    $linkProd = self::prodId($db, (string) ($bb['target'] ?? ''));
                } elseif ($link === 'category') {
                    $linkCat = (int) ($bb['target'] ?? 0);
                    if (!$db->one('SELECT 1 FROM web_categories WHERE cat_ID = ?', [$linkCat])) {
                        throw new CmsError(400, 'Elige la categoría a la que lleva el banner.');
                    }
                }
                $bFrom = !empty($bb['from']) ? $bb['from'] . ' 00:00:00' : null;
                $bTo = !empty($bb['to']) ? $bb['to'] . ' 23:59:00' : null;
                $params = [substr((string) ($bb['overline'] ?? ''), 0, 60), substr((string) $bb['title'], 0, 100), substr((string) ($bb['subtitle'] ?? ''), 0, 150),
                    $link, $linkProd, $linkCat, $bFrom, $bTo, self::themeOf($bb['themeSet'] ?? null)];
                if ($ban) {
                    $db->exec('UPDATE web_banners SET ban_Overline=?, ban_Title=?, ban_Subtitle=?, ban_LinkType=?, ban_ProductID=?, ban_CategoryID=?, ban_DateStarts=?, ban_DateEnds=?, ban_Theme=?, ban_IsActive=1 WHERE ban_ID=?',
                        array_merge($params, [$ban['ban_ID']]));
                    $bid = (int) $ban['ban_ID'];
                } else {
                    $bid = $db->insert('INSERT INTO web_banners (ban_PromotionID, ban_Overline, ban_Title, ban_Subtitle, ban_LinkType, ban_ProductID, ban_CategoryID, ban_DateStarts, ban_DateEnds, ban_Theme, ban_IsActive)
                        VALUES (?,?,?,?,?,?,?,?,?,?,1)', array_merge([$id], $params));
                }
                $db->exec('DELETE FROM web_banner_stores WHERE bst_BannerID = ? AND bst_StoreID IN (' . implode(',', $mine ?: [0]) . ')', [$bid]);
                foreach ($stores as $s) {
                    $db->exec('INSERT INTO web_banner_stores (bst_BannerID, bst_StoreID) VALUES (?,?)', [$bid, $s]);
                }
            } elseif ($ban) {
                $db->exec('UPDATE web_banners SET ban_IsActive = 0 WHERE ban_ID = ?', [$ban['ban_ID']]);
            }
            self::audit($db, $sid, 'web_promotions', $id, $opt['action'] ?? ($promoId ? 'update' : 'create'), $opt['note'] ?? $name);
            return $id;
        });
        return ['id' => (int) $id, 'warnings' => $warn];
    }

    /** promo_copy: a NEW promotion with the same content in the chosen stores. The original is not changed. */
    private static function copyPromo(DtlSql $db, int $sid, array $b): array
    {
        $src = (int) ($b['id'] ?? 0);
        $all = self::assertPromoVisible($db, $src);
        $stores = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        if (!$stores) {
            throw new CmsError(400, 'Elige al menos una tienda para la copia.');
        }
        $body = self::promoBody($db, $src);
        $warn = [];
        // Per-store values travel only when the copy covers exactly the same stores (then all of them are the member's).
        $sameSet = !array_diff($stores, $all) && !array_diff($all, $stores);
        if (!$sameSet) {
            $cnt = $db->one('SELECT COUNT(*) AS c FROM web_promotion_stores WHERE pst_PromotionID = ? AND pst_ValueOverride IS NOT NULL', [$src]);
            $ovrRows = (int) $cnt['c'];
            if ($ovrRows > 0) {
                $warn[] = "No se copiaron $ovrRows valor(es) por tienda de la promoción original, porque las tiendas de la copia son otras. La copia usa el valor general: ajústalos si hace falta.";
            }
            $body['ovr'] = [];
        }
        if ($body['target'] === 'product' && $body['pid'] !== '') {
            $warn = array_merge($warn, self::soldWarn($db, self::prodId($db, $body['pid']), $stores));
        }
        unset($body['id']);
        $body['stores'] = $stores;
        $r = self::savePromo($db, $sid, $body, ['action' => 'copy', 'note' => "Copia de la promoción #$src"]);
        $r['warnings'] = array_merge($warn, $r['warnings']);
        return $r;
    }

    /** promo_addstores: adds stores to an existing promotion (its banner follows). The other stores are not changed. */
    private static function addPromoStores(DtlSql $db, int $sid, array $b): array
    {
        $pid = (int) ($b['id'] ?? 0);
        $all = self::assertPromoVisible($db, $pid);
        $add = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        if (!$add) {
            throw new CmsError(400, 'Elige al menos una tienda.');
        }
        $body = self::promoBody($db, $pid);
        if ($body['allStores']) {
            throw new CmsError(409, 'Esta promoción ya aplica en todas las tiendas.');
        }
        $new = array_values(array_diff($add, $all));
        if (!$new) {
            throw new CmsError(409, 'La promoción ya aplica en esas tiendas.');
        }
        $warn = [];
        if ($body['target'] === 'product' && $body['pid'] !== '') {
            $warn = self::soldWarn($db, self::prodId($db, $body['pid']), $new);
        }
        $body['id'] = $pid;
        $body['stores'] = array_values(array_unique(array_merge($body['stores'], $add)));
        $r = self::savePromo($db, $sid, $body, ['action' => 'add_stores', 'note' => 'Aplicada en más tiendas: ' . implode(', ', $new)]);
        $r['warnings'] = array_merge($warn, $r['warnings']);
        return $r;
    }

    /** promo_toggle: pauses or resumes a promotion. Only when it applies in the member's stores alone. */
    private static function togglePromo(DtlSql $db, array $b): void
    {
        $id = (int) ($b['id'] ?? 0);
        $all = self::assertPromoVisible($db, $id);
        if (array_diff($all, self::myStoreIds())) {
            throw new CmsError(403, 'Esta promoción también aplica en otras tiendas. Pide a administración que la pause o la quite.');
        }
        $on = (int) !empty($b['active']);
        self::tx($db, function () use ($db, $id, $on) {
            $db->exec('UPDATE web_promotions SET pro_IsActive = ?, pro_UpdatedByStaffID = ? WHERE pro_ID = ?', [$on, self::staffId(), $id]);
            $db->exec('UPDATE web_banners SET ban_IsActive = ? WHERE ban_PromotionID = ?', [$on, $id]);
        });
    }

    /* ====================================================================
     * Standalone banners (old cms_banner_sig, cms_banner_row_sig, cms_assert_banner_visible,
     * cms_banner_save, cms_banner_copy, cms_banner_addstores, cms_banner_delete)
     * ==================================================================== */

    /** Comparable content of a standalone banner (what the banner form edits). */
    private static function bannerSig(array $f): string
    {
        return json_encode([(string) $f['link'], (string) $f['overline'], trim((string) $f['title']), trim((string) $f['subtitle']),
            (string) $f['from'], (string) $f['to'], (string) $f['theme']]);
    }

    private static function bannerRowSig(DtlSql $db, array $r): string
    {
        $link = $r['ban_LinkType'] === null ? 'none'
            : ($r['ban_LinkType'] === 'category' ? 'category:' . (int) $r['ban_CategoryID'] : 'product:' . self::skuOf($db, (int) $r['ban_ProductID']));
        return self::bannerSig(['link' => $link, 'overline' => $r['ban_Overline'] ?? '', 'title' => $r['ban_Title'] ?? '', 'subtitle' => $r['ban_Subtitle'] ?? '',
            'from' => self::day($r['ban_DateStarts']), 'to' => self::day($r['ban_DateEnds']), 'theme' => $r['ban_Theme'] ?? '']);
    }

    /** A standalone (not promotion) banner the member can see. 404 otherwise. Returns its store ids. */
    private static function assertBannerVisible(DtlSql $db, int $bid): array
    {
        $all = self::bannerStores($db, $bid);
        if (!$db->one('SELECT 1 FROM web_banners WHERE ban_ID = ? AND ban_PromotionID IS NULL AND ban_IsActive = 1', [$bid])
            || !array_intersect($all, self::myStoreIds())) {
            throw new CmsError(404, 'Banner no encontrado.');
        }
        return $all;
    }

    /** banner_save: a combo banner in the chosen stores. A banner that also shows elsewhere keeps its content. */
    private static function saveBanner(DtlSql $db, array $b): void
    {
        $bb = (array) ($b['ban'] ?? []);
        $pidSku = (string) ($b['pid'] ?? '');
        $stores = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        if (trim((string) ($bb['title'] ?? '')) === '') {
            throw new CmsError(400, 'Escribe el título del banner.');
        }
        if (!$stores) {
            throw new CmsError(400, 'Elige al menos una tienda.');
        }
        $mine = self::myStoreIds();
        foreach ($stores as $s) {
            if (!in_array($s, $mine, true)) {
                throw new CmsError(403, 'No tienes acceso a una de las tiendas elegidas.');
            }
        }
        if (empty($bb['from']) || empty($bb['to']) || $bb['to'] < $bb['from']) {
            throw new CmsError(400, 'Revisa las fechas del banner.');
        }
        $prod = self::prodId($db, $pidSku);
        $id = isset($b['id']) && ctype_digit((string) $b['id']) ? (int) $b['id'] : 0;
        $theme = self::themeOf($bb['themeSet'] ?? null);
        if ($id) {
            $all = self::assertBannerVisible($db, $id);
            if (array_diff($all, $mine)) {
                $cur = $db->one('SELECT * FROM web_banners WHERE ban_ID = ?', [$id]);
                $req = self::bannerSig(['link' => !empty($bb['click']) ? 'product:' . $pidSku : 'none', 'overline' => $bb['overline'] ?? '',
                    'title' => $bb['title'] ?? '', 'subtitle' => $bb['subtitle'] ?? '', 'from' => $bb['from'], 'to' => $bb['to'], 'theme' => $theme ?? '']);
                if ($req !== self::bannerRowSig($db, $cur)) {
                    throw new CmsError(403, 'Este banner también se muestra en otras tiendas. Solo puedes quitarlo de tus tiendas o copiarlo con “Copiar a otras tiendas”.');
                }
            }
        }
        self::tx($db, function () use ($db, $bb, $stores, $prod, $id, $theme, $mine) {
            $params = [substr((string) ($bb['overline'] ?? ''), 0, 60), substr((string) $bb['title'], 0, 100), substr((string) ($bb['subtitle'] ?? ''), 0, 150),
                !empty($bb['click']) ? 'product' : null, $prod, $bb['from'] . ' 00:00:00', $bb['to'] . ' 23:59:00', $theme];
            $bid = $id;
            if ($id) {
                $db->exec('UPDATE web_banners SET ban_Overline=?, ban_Title=?, ban_Subtitle=?, ban_LinkType=?, ban_ProductID=?, ban_DateStarts=?, ban_DateEnds=?, ban_Theme=?, ban_IsActive=1 WHERE ban_ID=?',
                    array_merge($params, [$id]));
            } else {
                $bid = $db->insert('INSERT INTO web_banners (ban_Overline, ban_Title, ban_Subtitle, ban_LinkType, ban_ProductID, ban_DateStarts, ban_DateEnds, ban_Theme, ban_IsActive) VALUES (?,?,?,?,?,?,?,?,1)', $params);
            }
            $db->exec('DELETE FROM web_banner_stores WHERE bst_BannerID = ? AND bst_StoreID IN (' . implode(',', $mine ?: [0]) . ')', [$bid]);
            foreach ($stores as $s) {
                $db->exec('INSERT INTO web_banner_stores (bst_BannerID, bst_StoreID) VALUES (?,?)', [$bid, $s]);
            }
        });
    }

    /** banner_copy: a new standalone banner with the same content in the chosen stores. The original is not changed. */
    private static function copyBanner(DtlSql $db, int $sid, array $b): array
    {
        $src = (int) ($b['id'] ?? 0);
        self::assertBannerVisible($db, $src);
        $cur = $db->one('SELECT * FROM web_banners WHERE ban_ID = ?', [$src]);
        $stores = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        if (!$stores) {
            throw new CmsError(400, 'Elige al menos una tienda para la copia.');
        }
        $mine = self::myStoreIds();
        foreach ($stores as $s) {
            if (!in_array($s, $mine, true)) {
                throw new CmsError(403, 'No tienes acceso a una de las tiendas elegidas.');
            }
        }
        $warn = $cur['ban_ProductID'] && $cur['ban_LinkType'] !== 'category' ? self::soldWarn($db, (int) $cur['ban_ProductID'], $stores) : [];
        $new = self::tx($db, function () use ($db, $sid, $cur, $stores, $src) {
            $id = $db->insert('INSERT INTO web_banners (ban_PromotionID, ban_Overline, ban_Title, ban_Subtitle, ban_LinkType, ban_ProductID, ban_CategoryID, ban_DateStarts, ban_DateEnds, ban_Theme, ban_IsActive)
                VALUES (NULL,?,?,?,?,?,?,?,?,?,1)', [$cur['ban_Overline'], $cur['ban_Title'], $cur['ban_Subtitle'], $cur['ban_LinkType'], $cur['ban_ProductID'],
                $cur['ban_CategoryID'], $cur['ban_DateStarts'], $cur['ban_DateEnds'], $cur['ban_Theme']]);
            foreach ($stores as $s) {
                $db->exec('INSERT INTO web_banner_stores (bst_BannerID, bst_StoreID) VALUES (?,?)', [$id, $s]);
            }
            self::audit($db, $sid, 'web_banners', $id, 'copy', "Copia del banner #$src");
            return $id;
        });
        return ['id' => (int) $new, 'warnings' => $warn];
    }

    /** banner_addstores: shows a standalone banner in more stores. */
    private static function addBannerStores(DtlSql $db, int $sid, array $b): array
    {
        $id = (int) ($b['id'] ?? 0);
        $all = self::assertBannerVisible($db, $id);
        $cur = $db->one('SELECT * FROM web_banners WHERE ban_ID = ?', [$id]);
        $add = array_values(array_unique(array_map('intval', (array) ($b['stores'] ?? []))));
        if (!$add) {
            throw new CmsError(400, 'Elige al menos una tienda.');
        }
        $mine = self::myStoreIds();
        foreach ($add as $s) {
            if (!in_array($s, $mine, true)) {
                throw new CmsError(403, 'No tienes acceso a una de las tiendas elegidas.');
            }
        }
        $new = array_values(array_diff($add, $all));
        if (!$new) {
            throw new CmsError(409, 'El banner ya se muestra en esas tiendas.');
        }
        $warn = $cur['ban_ProductID'] && $cur['ban_LinkType'] !== 'category' ? self::soldWarn($db, (int) $cur['ban_ProductID'], $new) : [];
        self::tx($db, function () use ($db, $sid, $id, $new) {
            foreach ($new as $s) {
                $db->exec('INSERT INTO web_banner_stores (bst_BannerID, bst_StoreID) VALUES (?,?)', [$id, $s]);
            }
            self::audit($db, $sid, 'web_banners', $id, 'add_stores', 'Aplicado en más tiendas: ' . implode(', ', $new));
        });
        return ['id' => $id, 'warnings' => $warn];
    }

    /** banner_delete: takes the banner out of the member's stores; it is switched off when no store is left. */
    private static function deleteBanner(DtlSql $db, array $b): array
    {
        $id = (int) ($b['id'] ?? 0);
        $all = self::assertBannerVisible($db, $id);
        $mine = self::myStoreIds();
        $warn = [];
        self::tx($db, function () use ($db, $id, $mine, $all, &$warn) {
            $db->exec('DELETE FROM web_banner_stores WHERE bst_BannerID = ? AND bst_StoreID IN (' . implode(',', $mine ?: [0]) . ')', [$id]);
            if (array_diff($all, $mine)) {
                $warn[] = 'El banner sigue activo en otras tiendas: solo se quitó de las tuyas.';
            } else {
                $db->exec('UPDATE web_banners SET ban_IsActive = 0 WHERE ban_ID = ? AND ban_PromotionID IS NULL', [$id]);
            }
        });
        return $warn;
    }
}
