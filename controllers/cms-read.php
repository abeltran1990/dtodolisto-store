<?php
// Version 1.0.0
//
// Read side of the store-staff CMS ("Gestion"), ported from api/cms.php (the live prototype):
// the bootstrap data of a store (also returned after every write), the order list of today, and the
// sales and search report. Business rules, messages and JSON keys are the prototype's.
//
// Routes (routes.php, private: each needs a routePolicy entry), replacing ?action= on the old file:
//   GET::cms/bootstrap        bootstrap()   old GET ?action=bootstrap&store=   -> {ok, data}
//   GET::cms/orders           orders()      old GET ?action=orders&store=     -> {ok, orders}
//   GET::cms/reports          reports()     old GET ?action=reports&store=&range= -> {ok, report}
// Public static helpers used by the write controllers: CmsReadController::bootstrapData(DtlSql $db, int $sid).
//
// Order of checks: signed-in staff (401), then store (404 / 400 'Falta la tienda.'), then store access (403).
// Store: ?store= or, when absent, the first store the member may open.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-orders.php';

class CmsReadController extends CmsBase
{
    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** GET cms/bootstrap?store=: everything the screen needs for one store. */
    public function bootstrap()
    {
        return $this->respond(function () {
            $me = self::staff();
            $db = self::db();
            $sid = self::readStore($db, self::storeRaw([]));
            self::assertStore($me, $sid);
            return new AppResponse(true, ['ok' => true, 'data' => self::bootstrapData($db, $sid)]);
        });
    }

    /** GET cms/orders?store=: the orders of today for one store. */
    public function orders()
    {
        return $this->respond(function () {
            $me = self::staff();
            $db = self::db();
            $sid = self::readStore($db, self::storeRaw([]));
            self::assertStore($me, $sid);
            return new AppResponse(true, ['ok' => true, 'orders' => CmsOrdersController::listFor($db, $sid, date('Y-m-d'))]);
        });
    }

    /** GET cms/reports?store=&range=hoy|7d|30d: sales and searches for one store. */
    public function reports()
    {
        return $this->respond(function () {
            $me = self::staff();
            $db = self::db();
            $sid = self::readStore($db, self::storeRaw([]));
            self::assertStore($me, $sid);
            return new AppResponse(true, ['ok' => true, 'report' => self::report($db, $sid, (string) ($_GET['range'] ?? 'hoy'))]);
        });
    }

    /* ====================================================================
     * Bootstrap data (the old cms_bootstrap and cms_bootstrap_tail)
     * ==================================================================== */

    /** The bootstrap payload of one store. Used by GET cms/bootstrap and returned after the write actions. */
    public static function bootstrapData(DtlSql $db, int $sid): array
    {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $stores = self::myStores($db);
        $storeIds = array_map(fn($s) => (int) $s['sto_ID'], $stores);

        $hours = [];
        foreach ($db->all('SELECT * FROM web_store_hours') as $h) {
            $hours[(int) $h['sth_StoreID']][(int) $h['sth_DayOfWeek']] = $h;
        }
        $closures = [];
        foreach ($db->all('SELECT * FROM web_store_closures ORDER BY stc_DateStarts, stc_ID') as $c) {
            $closures[(int) $c['stc_StoreID']][] = $c;
        }
        $zones = [];
        foreach ($db->all('SELECT * FROM web_store_delivery_zones WHERE szn_IsActive = 1 ORDER BY szn_SortOrder, szn_ID') as $z) {
            $zones[(int) $z['szn_StoreID']][] = $z;
        }
        $blds = [];
        foreach ($db->all('SELECT * FROM web_store_zone_buildings WHERE bld_IsActive = 1 ORDER BY bld_SortOrder, bld_ID') as $b) {
            $blds[(int) $b['bld_DeliveryZoneID']][] = $b['bld_Name'];
        }

        $storesOut = [];
        foreach ($stores as $s) {
            $id = (int) $s['sto_ID'];
            $etaMax = $s['sto_DeliveryEtaMinutes'] !== null ? (int) $s['sto_DeliveryEtaMinutes'] : 0;
            $etaMin = $s['sto_DeliveryEtaMinutesMin'] !== null ? (int) $s['sto_DeliveryEtaMinutesMin'] : $etaMax;
            $zone = ['type' => 'grid', 'calles' => [1, 18], 'avenidas' => [1, 12]];
            $bl = [];
            if (!empty($zones[$id])) {
                $z = $zones[$id][0];
                $zone = [
                    'type' => $z['szn_ZoneType'] === 'building_list' ? 'buildings' : 'grid',
                    'calles' => [(int) $z['szn_CalleFrom'], (int) $z['szn_CalleTo']],
                    'avenidas' => [(int) $z['szn_AvenidaFrom'], (int) $z['szn_AvenidaTo']],
                ];
                $bl = $blds[(int) $z['szn_ID']] ?? [];
            }
            $hrs = [];
            for ($d = 0; $d < 7; $d++) {
                $h = $hours[$id][$d] ?? null;
                $hrs[] = $h ? [
                    'closed' => (bool) $h['sth_IsClosed'],
                    'open' => $h['sth_OpensAt'], 'close' => $h['sth_ClosesAt'],
                    'ds' => $h['sth_DeliveryStarts'], 'de' => $h['sth_DeliveryEnds'],
                    'ps' => $h['sth_PickupStarts'], 'pe' => $h['sth_PickupEnds'],
                ] : ['closed' => true, 'open' => null, 'close' => null, 'ds' => null, 'de' => null, 'ps' => null, 'pe' => null];
            }
            $cls = [];
            foreach ($closures[$id] ?? [] as $c) {
                $cls[] = [
                    'id' => (string) $c['stc_ID'], 'type' => $c['stc_ClosureType'],
                    'from' => self::iso($c['stc_DateStarts']), 'to' => self::iso($c['stc_DateEnds']),
                    'applies' => $c['stc_AppliesTo'], 'yearly' => (bool) $c['stc_IsRecurringYearly'],
                    'reason' => $c['stc_Reason'] ?? '', 'msg' => $c['stc_CustomerMessage'] ?? '',
                ];
            }
            $storesOut[] = [
                'id' => (string) $id, 'code' => $s['sto_Code'], 'name' => $s['sto_Name'],
                'short' => $s['sto_ShortName'] ?: $s['sto_Name'], 'addr' => $s['sto_AddressLine'] ?? '',
                'phone' => $s['sto_Phone'] ?? '',
                'eta' => [$etaMin, $etaMax],
                'pickup' => (bool) $s['sto_IsPickupEnabled'],
                'fees' => ['def' => (float) $s['sto_DefaultDeliveryFee'], 'min' => (float) $s['sto_DeliveryMinOrderAmount'], 'below' => (float) ($s['sto_DeliveryFeeBelowMin'] ?? 0)],
                'methods' => ['now' => (bool) $s['sto_IsDeliveryNowEnabled'], 'later' => (bool) $s['sto_IsScheduledEnabled'], 'pickup' => (bool) $s['sto_IsPickupEnabled']],
                'zone' => $zone, 'loc' => [(int) ($s['sto_Calle'] ?? 1), (int) ($s['sto_Avenida'] ?? 1)], 'buildings' => $bl,
                'hours' => $hrs, 'closures' => $cls,
                'accepting' => (bool) $s['sto_IsAcceptingOrders'],
                'pausedReason' => $s['sto_PausedReason'] ?? '', 'pausedUntil' => self::iso($s['sto_DatePausedUntil']),
            ];
        }

        // Categories: tree, ids as strings.
        $catRows = $db->all('SELECT cat_ID, cat_ParentCategoryID, cat_Name, cat_Slug FROM web_categories WHERE cat_IsActive = 1 ORDER BY cat_SortOrder, cat_ID');
        $catById = [];
        $catKids = [];
        foreach ($catRows as $c) {
            $catById[(int) $c['cat_ID']] = $c;
            $catKids[(int) ($c['cat_ParentCategoryID'] ?? 0)][] = $c;
        }
        $build = function (int $parent) use (&$build, $catKids): array {
            $out = [];
            foreach ($catKids[$parent] ?? [] as $c) {
                $n = ['id' => (string) $c['cat_ID'], 'name' => $c['cat_Name'], 'slug' => $c['cat_Slug']];
                $k = $build((int) $c['cat_ID']);
                if ($k) {
                    $n['kids'] = $k;
                }
                $out[] = $n;
            }
            return $out;
        };
        $catTree = $build(0);
        $topSlug = function (int $cid) use ($catById): string {
            $top = $cid;
            $seen = 0;
            while (isset($catById[$top]) && $catById[$top]['cat_ParentCategoryID'] && $seen++ < 4) {
                $top = (int) $catById[$top]['cat_ParentCategoryID'];
            }
            return $catById[$top]['cat_Slug'] ?? '';
        };
        $ancestors = function (int $cid) use ($catById): array {
            $out = [];
            for ($i = 0; $cid && isset($catById[$cid]) && $i < 4; $i++) {
                array_unshift($out, (string) $cid);
                $cid = (int) ($catById[$cid]['cat_ParentCategoryID'] ?? 0);
            }
            return $out;
        };

        // Option groups per product and options, with per-store availability.
        $optRows = $db->all('SELECT o.*, lp.prd_Sku AS linked_sku FROM web_options o LEFT JOIN web_products lp ON lp.prd_ID = o.opt_LinkedProductID
            WHERE o.opt_IsActive = 1 ORDER BY o.opt_SortOrder, o.opt_ID');
        $optsByGroup = [];
        foreach ($optRows as $o) {
            $optsByGroup[(int) $o['opt_OptionGroupID']][] = [(string) $o['opt_ID'], $o['opt_Name'], (float) $o['opt_PriceDelta'], (string) ($o['linked_sku'] ?? '')]; // 4th: SKU of the catalog product the option stands for (combo choices)
        }
        $grpRows = [];
        foreach ($db->all('SELECT * FROM web_option_groups WHERE opg_IsActive = 1') as $g) {
            $grpRows[(int) $g['opg_ID']] = $g;
        }
        $pogRows = $db->all('SELECT pog.* FROM web_product_option_groups pog JOIN web_option_groups opg ON opg.opg_ID = pog.pog_OptionGroupID AND opg.opg_IsActive = 1 ORDER BY pog.pog_SortOrder, pog.pog_ID');
        $pogByProduct = [];
        foreach ($pogRows as $pg) {
            $pogByProduct[(int) $pg['pog_ProductID']][] = (int) $pg['pog_OptionGroupID'];
        }

        // Products.
        $imgs = [];
        foreach ($db->all('SELECT pim_ProductID, pim_Url FROM web_product_images WHERE pim_IsPrimary = 1 ORDER BY pim_SortOrder, pim_ID') as $i) {
            $imgs[(int) $i['pim_ProductID']] ??= $i['pim_Url'];
        }
        $extra = [];
        foreach ($db->all('SELECT pca_ProductID, pca_CategoryID FROM web_product_categories ORDER BY pca_SortOrder, pca_ID') as $x) {
            $extra[(int) $x['pca_ProductID']][] = (string) $x['pca_CategoryID'];
        }
        $combo = [];
        foreach ($db->all('SELECT ci.cmb_ComboProductID, p.prd_Sku, ci.cmb_Quantity FROM web_combo_items ci JOIN web_products p ON p.prd_ID = ci.cmb_ComponentProductID ORDER BY ci.cmb_ID') as $ci) {
            $combo[(int) $ci['cmb_ComboProductID']][] = ['pid' => $ci['prd_Sku'], 'qty' => (int) $ci['cmb_Quantity']];
        }
        $supCodes = [];
        foreach ($db->all('SELECT c.psc_ProductID, s.sup_Name, c.psc_Code FROM web_product_supplier_codes c JOIN web_suppliers s ON s.sup_ID = c.psc_SupplierID ORDER BY s.sup_Name, c.psc_Code') as $x) {
            $supCodes[(int) $x['psc_ProductID']][] = ['supplier' => $x['sup_Name'], 'code' => $x['psc_Code']];
        }
        $spr = [];
        foreach ($db->all('SELECT * FROM web_store_products') as $r) {
            $spr[(int) $r['spr_StoreID']][(int) $r['spr_ProductID']] = $r;
        }
        $sop = [];
        foreach ($db->all('SELECT * FROM web_store_options') as $r) {
            $sop[(int) $r['sop_StoreID']][(int) $r['sop_OptionID']] = $r;
        }
        // Options offered per store (row exists): price override only; today's state is in $avail below.
        $optStore = [];
        foreach ($storeIds as $s) {
            $m = [];
            foreach ($sop[$s] ?? [] as $oid => $r) {
                $m[(string) $oid] = ['delta' => self::f($r['sop_PriceDeltaOverride'])];
            }
            $optStore[(string) $s] = (object) $m;
        }

        $prods = [];
        $optsOut = [];
        $prodIdSku = [];
        $retired = [];   // retired products (prd_IsActive = 0): only admins get them, for the "Retirados" filter
        foreach ($db->all('SELECT * FROM web_products ORDER BY prd_SortOrder, prd_ID') as $p) {
            $pid = (int) $p['prd_ID'];
            $prodIdSku[$pid] = $p['prd_Sku'];
            $primary = $ancestors((int) $p['prd_CategoryID']);
            $groups = [];
            foreach ($pogByProduct[$pid] ?? [] as $gid) {
                if (!isset($grpRows[$gid])) {
                    continue;
                }
                $g = $grpRows[$gid];
                $groups[] = [
                    'id' => (string) $gid, 'name' => $g['opg_Name'], 'min' => (int) $g['opg_MinSelect'], 'max' => (int) $g['opg_MaxSelect'],
                    'o' => $optsByGroup[$gid] ?? [],
                ];
            }
            if ($groups) {
                $optsOut[$p['prd_Sku']] = $groups;
            }
            $st = [];
            foreach ($storeIds as $s) {
                $row = $spr[$s][$pid] ?? null;
                $st[(string) $s] = ['active' => $row !== null, 'sellable' => $row === null || (int) ($row['spr_IsSellable'] ?? 1) === 1];
                if ($row && $row['spr_PriceOverride'] !== null) {
                    $st[(string) $s]['price'] = (float) $row['spr_PriceOverride'];
                }
            }
            $row = [
                'id' => $p['prd_Sku'], 'dbId' => $pid, 'name' => $p['prd_Name'], 'short' => $p['prd_ShortName'] ?? '',
                'desc' => $p['prd_Description'] ?? '', 'unit' => $p['prd_UnitLabel'] ?? '',
                'type' => $p['prd_ProductType'] === 'combo' ? 'combo' : 'product', 'ptype' => $p['prd_ProductType'],
                'customizable' => (bool) $p['prd_IsCustomizable'], 'prep' => $p['prd_PrepMinutes'] !== null ? (int) $p['prd_PrepMinutes'] : null,
                'price' => self::f($p['prd_Price']), 'cost' => self::f($p['prd_Cost']), 'min' => self::f($p['prd_PriceMin']), 'max' => self::f($p['prd_PriceMax']),
                'sup' => $p['prd_SupplierID'] ? (string) $p['prd_SupplierID'] : '',
                'brand' => $p['prd_BrandID'] ? (string) $p['prd_BrandID'] : '', 'supCodes' => $supCodes[$pid] ?? [],
                'cat' => array_map('strval', $primary), 'cats2' => array_values(array_filter($extra[$pid] ?? [], fn($c) => !in_array($c, $primary, true))),
                'items' => $combo[$pid] ?? [], 'opts' => $groups ? $p['prd_Sku'] : '',
                'photo' => isset($imgs[$pid]) ? preg_replace('#^assets/#', '', $imgs[$pid]) : null,
                // tint: what the tile shows; tintSet: the stored choice (null = follow the category, tintAuto).
                'art' => ['bread'], 'tint' => $p['prd_Tint'] ?: (self::TINT[$topSlug((int) $p['prd_CategoryID'])] ?? 't-gris'),
                'tintSet' => $p['prd_Tint'] ?: null, 'tintAuto' => self::TINT[$topSlug((int) $p['prd_CategoryID'])] ?? 't-gris',
                'st' => (object) $st,
            ];
            if ((int) $p['prd_IsActive']) {
                $prods[] = $row;
            } elseif (self::isAdmin()) {
                $retired[] = $row;
            }
        }

        // Availability: keys 'p:<sku>' and 'o:<optionId>' with the day they went unavailable.
        $avail = [];
        foreach ($storeIds as $s) {
            $avail[(string) $s] = [];
        }
        foreach ($db->all('SELECT spr_StoreID, spr_ProductID, spr_DateUnavailableSince FROM web_store_products WHERE spr_IsAvailable = 0') as $r) {
            $sku = $prodIdSku[(int) $r['spr_ProductID']] ?? null;
            if ($sku !== null && isset($avail[(string) $r['spr_StoreID']])) {
                $avail[(string) $r['spr_StoreID']]['p:' . $sku] = self::day($r['spr_DateUnavailableSince']) ?? $today;
            }
        }
        foreach ($db->all('SELECT sop_StoreID, sop_OptionID, sop_DateUnavailableSince FROM web_store_options WHERE sop_IsAvailable = 0') as $r) {
            if (isset($avail[(string) $r['sop_StoreID']])) {
                $avail[(string) $r['sop_StoreID']]['o:' . $r['sop_OptionID']] = self::day($r['sop_DateUnavailableSince']) ?? $today;
            }
        }
        foreach ($avail as $k => $v) {
            $avail[$k] = (object) $v;
        }

        $suppliers = [];
        foreach ($db->all('SELECT sup_ID, sup_Name FROM web_suppliers WHERE sup_IsActive = 1 ORDER BY sup_Name') as $s) {
            $suppliers[] = [(string) $s['sup_ID'], $s['sup_Name']];
        }

        $brands = [];
        foreach ($db->all('SELECT brn_ID, brn_Name FROM web_brands WHERE brn_IsActive = 1 ORDER BY brn_Name') as $r) {
            $brands[] = [(string) $r['brn_ID'], $r['brn_Name']];
        }

        $me = self::staff();
        $meId = (int) $me['staff']['id'];
        return self::bootstrapTail($db, $sid, [
            'today' => $today, 'yesterday' => $yesterday, 'todayDow' => (int) date('w'),
            'staffId' => $meId,
            'staff' => ['id' => $meId, 'name' => self::staffNames($db)[$meId] ?? '', 'role' => $me['staff']['role']],
            'stores' => $storesOut, 'storeId' => (string) $sid,
            'categories' => $catTree, 'products' => $prods, 'optionGroups' => (object) $optsOut,
            'suppliers' => $suppliers, 'brands' => $brands, 'retired' => $retired, 'avail' => (object) $avail, 'optStore' => (object) $optStore,
        ], $prodIdSku);
    }

    /** Second half of the bootstrap: promotions, banners, reasons, drivers, sweep state and orders. */
    private static function bootstrapTail(DtlSql $db, int $sid, array $out, array $prodIdSku): array
    {
        $today = $out['today'];
        $skuOf = fn(?int $pid) => $pid && isset($prodIdSku[$pid]) ? $prodIdSku[$pid] : null;

        $tg = [];
        foreach ($db->all('SELECT * FROM web_promotion_targets') as $t) {
            $tg[(int) $t['ptg_PromotionID']][] = $t;
        }
        $pst = [];
        foreach ($db->all('SELECT * FROM web_promotion_stores') as $r) {
            $pst[(int) $r['pst_PromotionID']][] = $r;
        }
        $bans = [];
        foreach ($db->all('SELECT * FROM web_banners WHERE ban_IsActive = 1 ORDER BY ban_SortOrder, ban_ID') as $b) {
            $bans[$b['ban_PromotionID'] ? 'p' . $b['ban_PromotionID'] : 'b' . $b['ban_ID']] = $b;
        }
        $bst = [];
        foreach ($db->all('SELECT * FROM web_banner_stores') as $r) {
            $bst[(int) $r['bst_BannerID']][] = (string) $r['bst_StoreID'];
        }
        // Store scope: promotions and banners show only the stores the staff member may open.
        $mineInts = self::myStoreIds();
        $allActive = array_map(fn($s) => (int) $s['sto_ID'], self::stores($db));
        $tintOfCat = [];
        foreach ($db->all('SELECT cat_ID, cat_Slug FROM web_categories') as $c) {
            $tintOfCat[(int) $c['cat_ID']] = self::TINT[$c['cat_Slug']] ?? 't-gris';
        }
        $themeOf = fn(string $tint) => ['t-amarillo' => 'amarillo', 't-naranja' => 'naranja', 't-azul' => 'azul'][$tint] ?? 'amarillo';
        // Banner colour: the stored choice (ban_Theme); when NULL it follows the linked product's (or category's) tint.
        $banOut = function (array $b) use ($themeOf, $tintOfCat, $skuOf): array {
            $pid = $skuOf($b['ban_ProductID'] ? (int) $b['ban_ProductID'] : null);
            $cid = $b['ban_CategoryID'] ? (int) $b['ban_CategoryID'] : null;
            $tint = $pid !== null ? ($tintOfCat[(int) $b['ban_ProductID']] ?? 't-gris') : ($cid ? ($tintOfCat[$cid] ?? 't-gris') : 't-gris');
            return [
                'overline' => $b['ban_Overline'] ?? '', 'title' => $b['ban_Title'] ?? '', 'subtitle' => $b['ban_Subtitle'] ?? '',
                'theme' => $b['ban_Theme'] ?: $themeOf($tint), 'themeSet' => $b['ban_Theme'] ?: null, 'click' => $b['ban_LinkType'] !== null,
                'link' => $b['ban_LinkType'] === 'category' ? 'category' : 'product',
                'target' => $b['ban_LinkType'] === 'category' ? (string) $cid : (string) $pid,
                'from' => self::day($b['ban_DateStarts']), 'to' => self::day($b['ban_DateEnds']),
            ];
        };
        $promos = [];
        foreach ($db->all('SELECT * FROM web_promotions WHERE pro_IsActive = 1 ORDER BY pro_ID') as $pr) {
            $pid = (int) $pr['pro_ID'];
            $prodSku = '';
            $catId = null;
            $target = 'product';
            foreach ($tg[$pid] ?? [] as $t) {
                if ($t['ptg_TargetType'] === 'category') {
                    $catId = (string) $t['ptg_CategoryID'];
                    $target = 'category';
                } elseif ($t['ptg_TargetType'] === 'product') {
                    $prodSku = $skuOf((int) $t['ptg_ProductID']) ?? '';
                }
            }
            $ovr = [];
            $all = [];
            foreach ($pst[$pid] ?? [] as $r) {
                $all[] = (int) $r['pst_StoreID'];
                if ($r['pst_ValueOverride'] !== null && in_array((int) $r['pst_StoreID'], $mineInts, true)) {
                    $ovr[(string) $r['pst_StoreID']] = (float) $r['pst_ValueOverride'];
                }
            }
            if ((int) $pr['pro_IsAllStores'] === 1) {
                $all = $allActive;
            }
            $mineHere = array_values(array_intersect($all, $mineInts));
            if (!$mineHere) {
                continue; // not in any store this staff member may open
            }
            $stores = array_map('strval', $mineHere);
            $ban = $bans['p' . $pid] ?? null;
            $promos[] = [
                'id' => (string) $pid, 'name' => $pr['pro_Name'], 'pid' => $prodSku, 'catId' => $catId, 'target' => $target,
                'shared' => count(array_diff($all, $mineInts)) > 0, // also applies in stores outside this staff member's access
                'all' => (int) $pr['pro_IsAllStores'] === 1,
                'type' => $pr['pro_PromoType'] === 'percent_off' ? 'pct' : 'fixed',
                'value' => (float) $pr['pro_Value'], 'ovr' => (object) $ovr, 'stores' => $stores,
                'from' => self::day($pr['pro_DateStarts']), 'to' => self::day($pr['pro_DateEnds']),
                'tf' => $pr['pro_TimeFrom'], 'tt' => $pr['pro_TimeTo'],
                'ro' => $pr['pro_PromoType'] === 'amount_off',
                'banner' => $ban !== null,
                'ban' => $ban ? $banOut($ban) : null,
            ];
        }
        $cbanners = [];
        foreach ($db->all('SELECT * FROM web_banners WHERE ban_IsActive = 1 AND ban_PromotionID IS NULL ORDER BY ban_SortOrder, ban_ID') as $b) {
            $pidSku = $skuOf($b['ban_ProductID'] ? (int) $b['ban_ProductID'] : null);
            if ($pidSku === null) {
                continue;
            }
            $bAll = array_map('intval', $bst[(int) $b['ban_ID']] ?? []);
            $bMine = array_values(array_intersect($bAll, $mineInts));
            if (!$bMine) {
                continue;
            }
            $cbanners[] = ['id' => (string) $b['ban_ID'], 'pid' => $pidSku, 'stores' => array_map('strval', $bMine),
                'shared' => count(array_diff($bAll, $mineInts)) > 0, 'ban' => $banOut($b)];
        }

        $reasons = [];
        $custReasons = [];
        foreach ($db->all('SELECT * FROM web_cancellation_reasons WHERE crs_IsActive = 1 ORDER BY crs_SortOrder, crs_ID') as $r) {
            if ($r['crs_AppliesTo'] === 'customer') {
                $custReasons[$r['crs_Code']] = $r['crs_Label'];
            } else {
                $reasons[] = ['code' => $r['crs_Code'], 'label' => $r['crs_Label'], 'note' => (bool) $r['crs_IsNoteRequired']];
            }
        }

        $drivers = [];
        $stateTxt = ['on_delivery' => 'En ruta', 'available' => 'Disponible', 'offline' => 'Fuera de turno'];
        foreach ($db->all("SELECT u.stf_ID, u.stf_FirstName, u.stf_LastName, d.drv_Status
            FROM sec_staff_users u
            JOIN sec_staff_stores ss ON ss.sst_StaffID = u.stf_ID AND ss.sst_StoreID = ?
            LEFT JOIN sec_driver_statuses d ON d.drv_StaffID = u.stf_ID
            WHERE u.stf_Role = 'driver' AND u.stf_IsActive = 1 ORDER BY u.stf_ID", [$sid]) as $d) {
            $drivers[] = [
                'id' => (string) $d['stf_ID'], 'name' => trim($d['stf_FirstName'] . ' ' . ($d['stf_LastName'] ?? '')),
                'state' => $stateTxt[$d['drv_Status'] ?? 'offline'] ?? 'Fuera de turno',
            ];
        }

        $names = self::staffNames($db);
        $lastSweep = [];
        foreach ($db->all("SELECT avs_StoreID, avs_StaffID, avs_DateCompleted FROM web_availability_sweeps
            WHERE avs_Status = 'completed' AND avs_DateSweep < ? ORDER BY avs_DateSweep DESC, avs_ID DESC", [$today . ' 00:00:00']) as $r) {
            if (!in_array((int) $r['avs_StoreID'], $mineInts, true)) {
                continue;
            }
            $lastSweep[(string) $r['avs_StoreID']] ??= [$names[(int) $r['avs_StaffID']] ?? '', substr((string) $r['avs_DateCompleted'], 11, 5)];
        }

        return $out + [
            'promotions' => $promos, 'banners' => $cbanners, 'reasons' => $reasons, 'customerReasons' => (object) $custReasons,
            'drivers' => $drivers, 'lastSweep' => (object) $lastSweep,
            'sweep' => self::sweepState($db, $sid),
            'orders' => CmsOrdersController::listFor($db, $sid, $today),
        ];
    }

    /** Today's availability sweep of a store: the items pre-filled from the previous sweep and the marks so far. */
    public static function sweepState(DtlSql $db, int $sid): array
    {
        $day = date('Y-m-d') . ' 00:00:00';
        $row = $db->one('SELECT * FROM web_availability_sweeps WHERE avs_StoreID = ? AND avs_DateSweep = ?', [$sid, $day]);
        if (!$row) {
            return ['exists' => false, 'finished' => null, 'prev' => (object) [], 'marks' => (object) [], 'sum' => null];
        }
        $items = $db->all('SELECT avi.avi_ProductID, avi.avi_OptionID, avi.avi_IsPreviouslyUnavailable, avi.avi_IsAvailable, p.prd_Sku
            FROM web_availability_sweep_items avi LEFT JOIN web_products p ON p.prd_ID = avi.avi_ProductID
            WHERE avi.avi_AvailabilitySweepID = ?
              AND (avi.avi_OptionID IS NULL OR EXISTS (SELECT 1 FROM web_store_options sop WHERE sop.sop_StoreID = ? AND sop.sop_OptionID = avi.avi_OptionID))',
            [(int) $row['avs_ID'], $sid]);
        $prev = [];
        $marks = [];
        $newly = $back = $open = $checked = 0;
        foreach ($items as $it) {
            $key = $it['prd_Sku'] !== null ? 'p:' . $it['prd_Sku'] : 'o:' . $it['avi_OptionID'];
            $v = $it['avi_IsAvailable'] === null ? null : (bool) $it['avi_IsAvailable'];
            if ($v !== null) {
                $checked++;
            }
            if ((int) $it['avi_IsPreviouslyUnavailable'] === 1) {
                $prev[$key] = $v;
                if ($v === true) {
                    $back++;
                } elseif ($v === null) {
                    $open++;
                }
            } elseif ($v === false) {
                $marks[$key] = true;
                $newly++;
            }
        }
        return [
            'exists' => true,
            'finished' => $row['avs_Status'] === 'completed' ? self::ms($row['avs_DateCompleted']) : null,
            'prev' => (object) $prev, 'marks' => (object) $marks,
            'sum' => ['newly' => $newly, 'back' => $back, 'open' => $open, 'checked' => $checked],
        ];
    }

    /* ====================================================================
     * Reports (sales and searches), the old cms_report
     * ==================================================================== */

    /** Sales and search figures of one store for 'hoy', '7d' or '30d'. */
    public static function report(DtlSql $db, int $sid, string $range): array
    {
        $today = date('Y-m-d');
        $n = $range === '30d' ? 30 : ($range === '7d' ? 7 : 1);
        $startDay = date('Y-m-d', strtotime('-' . ($n - 1) . ' days', strtotime($today)));
        $prevStart = date('Y-m-d', strtotime('-' . (2 * $n - 1) . ' days', strtotime($today)));
        $end = date('Y-m-d', strtotime('+1 day', strtotime($today)));
        $rows = $db->all("SELECT ord_ID, ord_DateCreated, ord_FulfilmentType, ord_Status, ord_DateAccepted, ord_DateReady,
            COALESCE(ord_TotalFinal, ord_TotalOriginal) AS total FROM web_orders WHERE ord_StoreID = ? AND ord_DateCreated >= ? AND ord_DateCreated < ?",
            [$sid, $prevStart . ' 00:00:00', $end . ' 00:00:00']);
        $done = ['DELIVERED', 'PICKED_UP'];
        $labels = [];
        if ($range === 'hoy') {
            foreach (range(7, 21) as $h) {
                $k = sprintf('%02d', $h);
                $labels[$k] = [$k, 0.0, 0];
            }
        } else {
            for ($i = $n - 1; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-$i days", strtotime($today)));
                $dow = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'][(int) date('w', strtotime($d))];
                $labels[$d] = [$n === 7 ? $dow . ' ' . (int) substr($d, 8) : substr($d, 8) . '/' . substr($d, 5, 2), 0.0, 0];
            }
        }
        $prev = ['total' => 0.0, 'n' => 0];
        $ordersDone = [];
        foreach ($rows as $r) {
            $ts = strtotime((string) $r['ord_DateCreated']);
            $isCur = $r['ord_DateCreated'] >= $startDay . ' 00:00:00';
            if (!$isCur) {
                if (in_array($r['ord_Status'], $done, true)) {
                    $prev['total'] += (float) $r['total'];
                    $prev['n']++;
                }
                continue;
            }
            if (!in_array($r['ord_Status'], $done, true)) {
                continue;
            }
            $ordersDone[] = $r;
            $k = $range === 'hoy' ? date('H', $ts) : date('Y-m-d', $ts);
            if (isset($labels[$k])) {
                $labels[$k][1] += (float) $r['total'];
                $labels[$k][2]++;
            }
        }
        $pts = [];
        $tot = 0.0;
        $cnt = 0;
        foreach ($labels as $l) {
            $pts[] = [$l[0], round($l[1], 2), $l[2]];
            $tot += $l[1];
            $cnt += $l[2];
        }
        $prepMins = [];
        $methods = ['now' => 0, 'later' => 0, 'pickup' => 0];
        foreach ($ordersDone as $r) {
            $m = ['delivery_now' => 'now', 'delivery_scheduled' => 'later', 'pickup' => 'pickup'][$r['ord_FulfilmentType']] ?? 'now';
            $methods[$m]++;
            if ($r['ord_DateAccepted'] && $r['ord_DateReady']) {
                $prepMins[] = (strtotime($r['ord_DateReady']) - strtotime($r['ord_DateAccepted'])) / 60;
            }
        }
        $changed = (int) $db->one("SELECT COUNT(DISTINCT o.ord_ID) AS c FROM web_orders o JOIN web_order_adjustments a ON a.oad_OrderID = o.ord_ID
            WHERE o.ord_StoreID = ? AND o.ord_DateCreated >= ? AND o.ord_DateCreated < ?", [$sid, $startDay . ' 00:00:00', $end . ' 00:00:00'])['c'];
        $top = $db->all("SELECT p.prd_Sku, SUM(COALESCE(oi.ori_QuantityConfirmed, oi.ori_Quantity)) AS units, SUM(oi.ori_LineTotal) AS revenue
            FROM web_order_items oi JOIN web_orders o ON o.ord_ID = oi.ori_OrderID JOIN web_products p ON p.prd_ID = oi.ori_ProductID
            WHERE o.ord_StoreID = ? AND o.ord_Status IN ('DELIVERED','PICKED_UP') AND o.ord_DateCreated >= ? AND o.ord_DateCreated < ?
            GROUP BY p.prd_Sku ORDER BY units DESC, revenue DESC LIMIT 5", [$sid, $startDay . ' 00:00:00', $end . ' 00:00:00']);

        // Search report (sta_searches).
        $sFrom = $startDay . ' 00:00:00';
        $sp = [$sid, $sFrom, $end . ' 00:00:00'];
        $total = (int) $db->one('SELECT COUNT(*) AS c FROM sta_searches WHERE srh_StoreID = ? AND srh_DateCreated >= ? AND srh_DateCreated < ?', $sp)['c'];
        $missN = (int) $db->one('SELECT COUNT(*) AS c FROM sta_searches WHERE srh_StoreID = ? AND srh_DateCreated >= ? AND srh_DateCreated < ? AND srh_IsHit = 0', $sp)['c'];
        $cartN = (int) $db->one('SELECT COUNT(*) AS c FROM sta_searches WHERE srh_StoreID = ? AND srh_DateCreated >= ? AND srh_DateCreated < ? AND srh_IsAddedToCart = 1', $sp)['c'];
        $termTop = $db->all("SELECT srh_QueryNormalized AS term, COUNT(*) AS n, AVG(srh_IsHit) AS hit, AVG(srh_IsAddedToCart) AS cart
            FROM sta_searches WHERE srh_StoreID = ? AND srh_DateCreated >= ? AND srh_DateCreated < ? AND srh_QueryNormalized <> ''
            GROUP BY srh_QueryNormalized ORDER BY n DESC, term LIMIT 10", $sp);
        $termMiss = $db->all("SELECT srh_QueryNormalized AS term, COUNT(*) AS n FROM sta_searches
            WHERE srh_StoreID = ? AND srh_DateCreated >= ? AND srh_DateCreated < ? AND srh_IsHit = 0 AND srh_QueryNormalized <> ''
            GROUP BY srh_QueryNormalized ORDER BY n DESC, term LIMIT 6", $sp);

        return [
            'unit' => $range === 'hoy' ? 'hora' : 'día',
            'pts' => $pts,
            'total' => round($tot, 2), 'count' => $cnt,
            'prev' => round($prev['total'], 2), 'prevN' => $prev['n'],
            'changesPct' => count($ordersDone) ? round($changed / max(1, count($ordersDone)) * 100) : null,
            'prepMin' => $prepMins ? round(array_sum($prepMins) / count($prepMins)) : null,
            'top' => array_map(fn($t) => ['pid' => $t['prd_Sku'], 'units' => (int) $t['units'], 'revenue' => round((float) $t['revenue'], 2)], $top),
            'methods' => $methods,
            'search' => [
                'total' => $total, 'missN' => $missN, 'cartN' => $cartN,
                'top' => array_map(fn($t) => [$t['term'], (int) $t['n'], round((float) $t['hit'], 2), round((float) $t['cart'], 2)], $termTop),
                'miss' => array_map(fn($t) => [$t['term'], (int) $t['n']], $termMiss),
            ],
        ];
    }
}
