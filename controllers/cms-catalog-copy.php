<?php
// Version 1.0.0
//
// Catalog copy of the store-staff CMS ("Gestion"), ported from api/cms.php (the live prototype): copies the
// product listing and option configuration of one store to other stores (old cms_catalog_copy). The route is
// CmsPromoController::catalogCopy (cms-promos.php); the logic lives here so cms-catalog.php stays a reasonable size.
// Business rules, messages and JSON keys are the prototype's.
//
// Public static helper: CmsCatalogCopy::copyListing(DtlSql $db, array $b): array
//   returns ['plan' => [...], 'warnings' => [...], 'applied' => bool]

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-catalog.php';

class CmsCatalogCopy extends CmsBase
{
    /* ====================================================================
     * Catalog copy (old cms_catalog_copy). Route: CmsPromoController::catalogCopy.
     * ==================================================================== */

    /**
     * Copies the listing of one store (sold products, their price and cost overrides, option rows) to other stores.
     * apply=false: preview with counts only. apply=true (with confirm): writes all target stores in one transaction,
     * one audit row each. mode "combinar" adds what is missing and keeps the target's rows; "reemplazar" makes the
     * target match the source. Availability of the day is never copied. Option availability is copied with the rows.
     * Returns ['plan' => [...], 'warnings' => [...], 'applied' => bool].
     */
    public static function copyListing(DtlSql $db, array $b): array
    {
        $mine = self::myStoreIds();
        $from = (int) ($b['from'] ?? 0);
        $to = array_values(array_diff(array_unique(array_map('intval', (array) ($b['to'] ?? []))), [$from]));
        $mode = ($b['mode'] ?? 'combinar') === 'reemplazar' ? 'reemplazar' : 'combinar';
        $apply = !empty($b['apply']);
        if (!$from || !in_array($from, $mine, true)) {
            throw new CmsError(403, 'No tienes acceso a la tienda de origen.');
        }
        if (!$to) {
            throw new CmsError(400, 'Elige al menos una tienda de destino distinta de la de origen.');
        }
        foreach ($to as $t) {
            if (!in_array($t, $mine, true)) {
                throw new CmsError(403, 'No tienes acceso a una de las tiendas de destino.');
            }
            if (!CmsCatalogController::storeActive($db, $t)) {
                throw new CmsError(404, 'Tienda no encontrada.');
            }
        }
        if (!CmsCatalogController::storeActive($db, $from)) {
            throw new CmsError(404, 'Tienda no encontrada.');
        }
        if ($apply && empty($b['confirm'])) {
            throw new CmsError(400, 'Confirma la copia antes de aplicarla.');
        }
        $fromName = CmsCatalogController::storeName($db, $from);

        // Catalog products (active) and the source listing.
        $active = [];
        foreach ($db->all('SELECT prd_ID, prd_Price, prd_Cost, prd_PriceMin, prd_PriceMax FROM web_products WHERE prd_IsActive = 1') as $p) {
            $active[(int) $p['prd_ID']] = $p;
        }
        $listing = function (int $s) use ($db, $active): array {
            $out = [];
            foreach ($db->all('SELECT spr_ProductID, spr_PriceOverride, spr_CostOverride FROM web_store_products WHERE spr_StoreID = ?', [$s]) as $r) {
                $pid = (int) $r['spr_ProductID'];
                if (isset($active[$pid])) {
                    $out[$pid] = ['price' => self::f($r['spr_PriceOverride']), 'cost' => self::f($r['spr_CostOverride'])];
                }
            }
            return $out;
        };
        // Option configuration of a store: offered (row exists) and the price override. The daily state is never copied.
        $optRows = function (int $s) use ($db): array {
            $out = [];
            foreach ($db->all('SELECT sop_OptionID, sop_PriceDeltaOverride FROM web_store_options WHERE sop_StoreID = ?', [$s]) as $r) {
                $out[(int) $r['sop_OptionID']] = ['delta' => self::f($r['sop_PriceDeltaOverride'])];
            }
            return $out;
        };
        $src = $listing($from);
        $cnt = $db->one('SELECT COUNT(*) AS c FROM web_store_products WHERE spr_StoreID = ?', [$from]);
        $skippedInactive = (int) $cnt['c'] - count($src);
        // Options of the active products: the universe compared between the stores.
        $optIds = [];
        foreach ($db->all('SELECT pog.pog_ProductID, o.opt_ID FROM web_product_option_groups pog JOIN web_options o ON o.opt_OptionGroupID = pog.pog_OptionGroupID') as $r) {
            if (isset($active[(int) $r['pog_ProductID']])) {
                $optIds[(int) $r['opt_ID']] = true;
            }
        }
        $optIds = array_keys($optIds);
        $srcOpt = $optRows($from);

        $warn = [];
        if ($skippedInactive > 0) {
            $warn[] = "$skippedInactive producto(s) inactivo(s) de $fromName no se copiaron.";
        }
        $plan = [];
        $work = [];
        foreach ($to as $t) {
            $tgt = $listing($t);
            $tgtOpt = $optRows($t);
            $c = ['add' => 0, 'remove' => 0, 'priceChanged' => 0, 'kept' => 0, 'optAdd' => 0, 'optPriceChanged' => 0, 'optRemove' => 0, 'outOfRange' => 0];
            $w = ['ins' => [], 'upd' => [], 'del' => [], 'oIns' => [], 'oUpd' => [], 'oDel' => []];
            foreach ($src as $pid => $v) {
                $cur = $tgt[$pid] ?? null;
                $differs = $cur && ($v['price'] !== $cur['price'] || $v['cost'] !== $cur['cost']);
                if (!$cur) {
                    $c['add']++;
                    $w['ins'][] = [$pid, $v];
                } elseif ($mode === 'combinar') {
                    $c['kept']++;
                    if ($differs) {
                        $c['priceChanged']++; // kept: the target's own price stays
                    }
                    continue;
                } elseif ($differs) {
                    $c['priceChanged']++;
                    $w['upd'][] = [$pid, $v];
                }
                $eff = $v['price'] ?? (float) $active[$pid]['prd_Price'];
                $min = self::f($active[$pid]['prd_PriceMin']);
                $max = self::f($active[$pid]['prd_PriceMax']);
                if ($v['price'] !== null && self::storeWarn($eff, $v['cost'], $min, $max) !== '') {
                    $c['outOfRange']++;
                }
            }
            if ($mode === 'reemplazar') {
                foreach ($tgt as $pid => $cur) {
                    if (!isset($src[$pid])) {
                        $c['remove']++;
                        $w['del'][] = $pid;
                    }
                }
            }
            foreach ($optIds as $o) {
                $s = $srcOpt[$o] ?? null;
                $cur = $tgtOpt[$o] ?? null;
                if ($s && !$cur) {
                    $c['optAdd']++;
                    $w['oIns'][] = [$o, $s];
                } elseif ($s && $cur && $s['delta'] !== $cur['delta']) {
                    $c['optPriceChanged']++; // combinar: the target's own price override stays
                    if ($mode === 'reemplazar') {
                        $w['oUpd'][] = [$o, $s];
                    }
                } elseif (!$s && $cur && $mode === 'reemplazar') {
                    $c['optRemove']++;
                    $w['oDel'][] = $o;
                }
            }
            if ($c['outOfRange'] > 0) {
                $warn[] = CmsCatalogController::storeName($db, $t) . ": {$c['outOfRange']} precio(s) de tienda quedan fuera del rango de oferta del producto; revísalos en el catálogo.";
            }
            $plan[] = ['storeId' => (string) $t, 'store' => CmsCatalogController::storeName($db, $t)] + $c;
            $work[] = $w;
        }

        if ($apply) {
            self::tx($db, function () use ($db, $plan, $work, $fromName, $mode) {
                foreach ($plan as $i => $row) {
                    $t = (int) $row['storeId'];
                    $w = $work[$i];
                    foreach ($w['ins'] as [$pid, $v]) {
                        $db->exec('INSERT INTO web_store_products (spr_StoreID, spr_ProductID, spr_IsAvailable, spr_PriceOverride, spr_CostOverride, spr_UpdatedByStaffID)
                            VALUES (?,?,1,?,?,?)', [$t, $pid, $v['price'], $v['cost'], self::staffId()]);
                    }
                    foreach ($w['upd'] as [$pid, $v]) {
                        $db->exec('UPDATE web_store_products SET spr_PriceOverride=?, spr_CostOverride=?, spr_UpdatedByStaffID=? WHERE spr_StoreID=? AND spr_ProductID=?',
                            [$v['price'], $v['cost'], self::staffId(), $t, $pid]);
                    }
                    foreach ($w['del'] as $pid) {
                        $db->exec('DELETE FROM web_store_products WHERE spr_StoreID=? AND spr_ProductID=?', [$t, $pid]);
                    }
                    // Copied option rows are offered and available today (sop_IsAvailable = 1); the daily state of an existing row is left alone.
                    foreach ($w['oIns'] as [$o, $s]) {
                        $db->exec('INSERT INTO web_store_options (sop_StoreID, sop_OptionID, sop_IsAvailable, sop_DateUnavailableSince, sop_PriceDeltaOverride, sop_UpdatedByStaffID)
                            VALUES (?,?,1,NULL,?,?)', [$t, $o, $s['delta'], self::staffId()]);
                    }
                    foreach ($w['oUpd'] as [$o, $s]) {
                        $db->exec('UPDATE web_store_options SET sop_PriceDeltaOverride=?, sop_UpdatedByStaffID=? WHERE sop_StoreID=? AND sop_OptionID=?',
                            [$s['delta'], self::staffId(), $t, $o]);
                    }
                    foreach ($w['oDel'] as $o) {
                        $db->exec('DELETE FROM web_store_options WHERE sop_StoreID=? AND sop_OptionID=?', [$t, $o]);
                    }
                    self::audit($db, $t, 'web_stores', $t, 'copy_listing',
                        "Desde $fromName · $mode · +{$row['add']} −{$row['remove']} precio {$row['priceChanged']} · opciones +{$row['optAdd']} precio {$row['optPriceChanged']} −{$row['optRemove']}");
                }
            });
        }
        return ['plan' => $plan, 'warnings' => $warn, 'applied' => $apply];
    }
}
