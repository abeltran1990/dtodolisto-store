<?php
// Version 1.0.0
//
// Catalog side of the store-staff CMS ("Gestion"), ported from api/cms.php (the live prototype): product
// master data and the product listing of a store (product_save, store_product), the per-store option
// settings (store_option), store closures (closure_save, closure_delete), store settings (store_save), and
// the catalog copy between stores (catalog_copy: its logic is in cms-catalog-copy.php; the route is in cms-promos.php).
// Business rules, messages and JSON keys are the prototype's.
//
// Routes (routes.php, private: each needs a routePolicy entry), replacing ?action= on the old file.
// Every write answers {ok, warnings, data} where data is the store's bootstrap (CmsReadController::bootstrapData).
//   POST::cms/products/:id              productSave($id)     old POST ?action=product_save. $id is the product SKU
//                                                            (the old body key 'id' holds the SKU, not the numeric id).
//                                                            No $id (or a body 'id') with no SKU = create a product.
//   POST::cms/products/:id/retire       productRetire($id)   body: retired (true = retire, false = bring back). Admin only
//   POST::cms/store-products            storeProduct()       old POST ?action=store_product (body: sku, sold, price, available)
//   POST::cms/store-options             storeOption()        old POST ?action=store_option (body: optionId, sold, priceDelta, available)
//   POST::cms/closures                  closureSave()        old POST ?action=closure_save
//   POST::cms/closures/:id/delete       closureDelete($id)   old POST ?action=closure_delete ($id goes into body 'id')
//   POST::cms/store-settings            storeSave()          old POST ?action=store_save
//
// Order of checks in each write: signed-in staff (401), body (400), store (400 / 404), store access (403), then the work.
// Public static helpers: CmsCatalogController::storeActive(), storeName() (the catalog copy is CmsCatalogCopy, cms-catalog-copy.php),
// old cms_store_id_exists and cms_store_name.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-read.php';

class CmsCatalogController extends CmsBase
{
    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** POST cms/products/:id (SKU) or cms/products: create or edit a product, its categories, combo parts, option groups and listing. */
    public function productSave($id = null)
    {
        return $this->respond(function () use ($id) {
            $extra = ($id !== null && $id !== '') ? ['id' => (string) $id] : [];
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                $r = self::saveProduct($db, $sid, $b);
                return $r['warnings'];
            }, $extra);
        });
    }

    /**
     * POST cms/products/:id/retire (:id = SKU). Body: retired (default true). Retires a product from every store and the storefront
     * (prd_IsActive = 0) or brings it back (retired = false). Admin only. Past orders keep their lines (they point to the product id
     * and a name snapshot). Refused while an active combo uses it as a component; active promotions and banners are only warned about.
     */
    public function productRetire($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, int $sid, array $b) use ($id): array {
                if (!self::isAdmin()) {
                    throw new CmsError(403, 'Solo administración puede retirar o reactivar productos.');
                }
                $pid = self::prodId($db, (string) $id);
                $retire = !array_key_exists('retired', $b) || !empty($b['retired']);
                $p = $db->one('SELECT prd_Name, prd_Sku FROM web_products WHERE prd_ID = ?', [$pid]);
                $warn = [];
                if ($retire) {
                    $combos = $db->all('SELECT DISTINCT c.prd_Name FROM web_combo_items ci JOIN web_products c ON c.prd_ID = ci.cmb_ComboProductID
                        WHERE ci.cmb_ComponentProductID = ? AND c.prd_IsActive = 1', [$pid]);
                    if ($combos) {
                        throw new CmsError(409, 'No se puede retirar: es parte de ' . implode(', ', array_map(fn($r) => '“' . $r['prd_Name'] . '”', $combos)) . '. Quítalo de esos combos primero.');
                    }
                    $promos = (int) $db->scalar('SELECT COUNT(DISTINCT t.ptg_PromotionID) FROM web_promotion_targets t JOIN web_promotions pr ON pr.pro_ID = t.ptg_PromotionID
                        WHERE t.ptg_ProductID = ? AND pr.pro_IsActive = 1', [$pid]);
                    $banners = (int) $db->scalar('SELECT COUNT(*) FROM web_banners WHERE ban_ProductID = ? AND ban_IsActive = 1', [$pid]);
                    if ($promos || $banners) {
                        $warn[] = 'Estaba en ' . implode(' y ', array_filter([$promos ? $promos . ' promoción(es)' : '', $banners ? $banners . ' banner(s)' : ''])) . ': quedan sin efecto para este producto.';
                    }
                }
                $db->exec('UPDATE web_products SET prd_IsActive = ?, prd_UpdatedByStaffID = ? WHERE prd_ID = ?', [$retire ? 0 : 1, self::staffId(), $pid]);
                self::audit($db, null, 'web_products', $pid, $retire ? 'product_retire' : 'product_reactivate', $p['prd_Sku'] . ' ' . $p['prd_Name']);
                return $warn;
            });
        });
    }

    /** POST cms/store-products: sold switch, price override and today's availability of a product in the store. */
    public function storeProduct()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                return self::saveStoreProduct($db, $sid, $b)['warnings'];
            });
        });
    }

    /** POST cms/store-options: per-store option settings (sold, price delta, today's availability). */
    public function storeOption()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::tx($db, fn() => self::saveStoreOption($db, $sid, $b));
                return [];
            });
        });
    }

    /** POST cms/closures: a holiday or temporary closure of the store (new or existing). */
    public function closureSave()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::saveClosure($db, $sid, $b);
                return [];
            });
        });
    }

    /** POST cms/closures/:id/delete: deletes one closure of the store. */
    public function closureDelete($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::deleteClosure($db, $sid, $b);
                return [];
            }, ['id' => (int) $id]);
        });
    }

    /** POST cms/store-settings: name, address, phone, delivery ETA, methods, fees, pause, zone, buildings and weekly hours. */
    public function storeSave()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, int $sid, array $b): array {
                self::saveStore($db, $sid, $b);
                return [];
            });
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
     * Stores (old cms_store_id_exists, cms_store_name)
     * ==================================================================== */

    /** Whether a store exists and is active. */
    public static function storeActive(DtlSql $db, int $sid): bool
    {
        return (bool) $db->one('SELECT 1 FROM web_stores WHERE sto_ID = ? AND sto_IsActive = 1', [$sid]);
    }

    /** Short name of a store. */
    public static function storeName(DtlSql $db, int $sid): string
    {
        $r = $db->one('SELECT sto_ShortName FROM web_stores WHERE sto_ID = ?', [$sid]);
        return $r ? (string) $r['sto_ShortName'] : '';
    }

    /* ====================================================================
     * Product master data (old cms_master_db, cms_master_req, cms_master_diff, cms_product_save)
     * ==================================================================== */

    /** The master fields of a product as the product form shows them. */
    private static function masterDb(DtlSql $db, int $pid): array
    {
        $p = $db->one('SELECT * FROM web_products WHERE prd_ID = ?', [$pid]);
        $combo = $p['prd_ProductType'] === 'combo';
        // Additional categories as the form shows them: without the primary category and its ancestors.
        $anc = self::anc($db, (int) $p['prd_CategoryID']);
        $cats2 = array_values(array_diff(array_map('intval', array_column($db->all('SELECT pca_CategoryID FROM web_product_categories WHERE pca_ProductID = ?', [$pid]), 'pca_CategoryID')), $anc));
        sort($cats2);
        $items = [];
        if ($combo) {
            foreach ($db->all('SELECT p.prd_Sku, ci.cmb_Quantity FROM web_combo_items ci JOIN web_products p ON p.prd_ID = ci.cmb_ComponentProductID
                WHERE ci.cmb_ComboProductID = ? ORDER BY ci.cmb_ID', [$pid]) as $r) {
                $items[] = $r['prd_Sku'] . ':' . (int) $r['cmb_Quantity'];
            }
        }
        $groups = [];
        foreach ($db->all('SELECT g.opg_ID, g.opg_Name, g.opg_MinSelect, g.opg_MaxSelect FROM web_product_option_groups pog
            JOIN web_option_groups g ON g.opg_ID = pog.pog_OptionGroupID AND g.opg_IsActive = 1
            WHERE pog.pog_ProductID = ? ORDER BY pog.pog_SortOrder, pog.pog_ID', [$pid]) as $g) {
            $opts = [];
            foreach ($db->all('SELECT o.opt_ID, o.opt_Name, o.opt_PriceDelta, lp.prd_Sku AS linked_sku FROM web_options o
                LEFT JOIN web_products lp ON lp.prd_ID = o.opt_LinkedProductID
                WHERE o.opt_OptionGroupID = ? AND o.opt_IsActive = 1 ORDER BY o.opt_SortOrder, o.opt_ID', [(int) $g['opg_ID']]) as $o) {
                $opts[] = [(int) $o['opt_ID'], (string) $o['opt_Name'], round((float) $o['opt_PriceDelta'], 2), (string) ($o['linked_sku'] ?? '')];
            }
            $groups[] = [(int) $g['opg_ID'], (string) $g['opg_Name'], (int) $g['opg_MinSelect'], (int) $g['opg_MaxSelect'], $opts];
        }
        return [
            'name' => (string) $p['prd_Name'], 'short' => (string) ($p['prd_ShortName'] ?? ''), 'desc' => (string) ($p['prd_Description'] ?? ''),
            'unit' => (string) ($p['prd_UnitLabel'] ?? ''), 'combo' => $combo, 'cost' => self::f($p['prd_Cost']), 'price' => self::f($p['prd_Price']),
            'min' => self::f($p['prd_PriceMin']), 'max' => self::f($p['prd_PriceMax']), 'cat' => (int) $p['prd_CategoryID'], 'cats2' => $cats2,
            'sup' => $p['prd_SupplierID'] ? (int) $p['prd_SupplierID'] : null, 'tint' => $p['prd_Tint'] ?: null,
            'items' => $items, 'groups' => $groups,
        ];
    }

    /** The same master fields as the request, normalised the way saveProduct writes them. */
    private static function masterReq(DtlSql $db, array $b, int $primary, array $cats2, bool $isCombo, array $items, array $groups, ?float $cost, ?float $price, ?float $min, ?float $max, ?string $tint): array
    {
        $name = trim((string) ($b['name'] ?? ''));
        $cats2s = array_values(array_diff(array_map('intval', $cats2), self::anc($db, $primary)));
        sort($cats2s);
        $itemRows = [];
        foreach ($isCombo ? $items : [] as $it) {
            $itemRows[] = trim((string) ($it['pid'] ?? '')) . ':' . max(1, (int) ($it['qty'] ?? 1));
        }
        $groupRows = [];
        foreach ($groups as $g) {
            $opts = [];
            foreach ((array) ($g['o'] ?? []) as $o) {
                $oname = trim((string) ($o[1] ?? ''));
                $olink = trim((string) ($o[3] ?? ''));
                if ($oname === '' && $olink === '') {
                    continue;
                }
                $opts[] = [ctype_digit((string) ($o[0] ?? '')) ? (int) $o[0] : 0, $oname, round(max(0, (float) ($o[2] ?? 0)), 2), $olink];
            }
            $gmax = max(1, (int) ($g['max'] ?? 1));
            $groupRows[] = [ctype_digit((string) ($g['id'] ?? '')) ? (int) $g['id'] : 0, trim((string) ($g['name'] ?? '')) ?: 'Opciones',
                $isCombo ? $gmax : max(0, (int) ($g['min'] ?? 0)), $gmax, $opts];
        }
        return [
            'name' => $name, 'short' => mb_substr((string) ($b['short'] ?? $name), 0, 50), 'desc' => (string) ($b['desc'] ?? ''),
            'unit' => (string) ($b['unit'] ?? ''), 'combo' => $isCombo, 'cost' => $cost, 'price' => $price, 'min' => $min, 'max' => $max,
            'cat' => $primary, 'cats2' => $cats2s, 'sup' => ($b['sup'] ?? '') !== '' ? (int) $b['sup'] : null, 'tint' => $tint,
            'items' => $itemRows, 'groups' => $groupRows,
        ];
    }

    /** Names (in Spanish) of the master fields that differ between the catalog and the request. */
    private static function masterDiff(array $cur, array $req): array
    {
        $labels = ['name' => 'nombre', 'desc' => 'descripción', 'unit' => 'unidad', 'combo' => 'tipo de producto',
            'cost' => 'costo', 'price' => 'precio base', 'min' => 'mínimo de oferta', 'max' => 'máximo de oferta', 'cat' => 'categoría',
            'cats2' => 'categorías adicionales', 'sup' => 'proveedor', 'tint' => 'color', 'items' => 'componentes del combo', 'groups' => 'opciones'];
        $out = [];
        foreach ($labels as $k => $label) {
            if (json_encode($cur[$k]) !== json_encode($req[$k])) {
                $out[] = $label;
            }
        }
        return $out;
    }

    /** product_save: create or edit a product, its categories, combo parts, option groups, image and per-store listing. */
    private static function saveProduct(DtlSql $db, int $sid, array $b): array
    {
        $name = trim((string) ($b['name'] ?? ''));
        $price = self::f($b['price'] ?? null);
        $cost = self::f($b['cost'] ?? null);
        $min = self::f($b['min'] ?? null);
        $max = self::f($b['max'] ?? null);
        $cats = array_values(array_filter(array_map('intval', (array) ($b['cat'] ?? [])))); // top -> leaf
        $primary = $cats ? (int) end($cats) : 0;
        $cats2 = array_values(array_unique(array_filter(array_map('intval', (array) ($b['cats2'] ?? [])), fn($c) => $c !== $primary)));
        $isCombo = ($b['type'] ?? 'product') === 'combo';
        $items = $isCombo ? (array) ($b['items'] ?? []) : [];
        $groups = (array) ($b['groups'] ?? []);
        // Store listings only for the stores this staff member may open (the catalog itself is shared).
        $stores = array_intersect_key((array) ($b['stores'] ?? []), array_flip(self::myStoreIds()));
        $tint = trim((string) ($b['tint'] ?? ''));
        if (!in_array($tint, ['', 't-amarillo', 't-naranja', 't-azul', 't-gris'], true)) {
            throw new CmsError(400, 'El color de la tarjeta no es válido.');
        }
        $tint = $tint === '' ? null : $tint;

        if ($name === '' || !$price || $price <= 0 || !$primary) {
            throw new CmsError(400, 'Completa nombre, precio y categoría.');
        }
        if ($isCombo && !$items) {
            throw new CmsError(400, 'Agrega al menos un producto principal al combo.');
        }
        if ($isCombo) {
            // A combo is fixed items plus required choices. Each choice is a list of catalog products; the customer picks N (min = max = N) from it.
            if (!$groups) {
                throw new CmsError(400, 'Agrega al menos una elección al combo (por ejemplo, la bebida).');
            }
            foreach ($groups as $g) {
                $all = array_filter((array) ($g['o'] ?? []), fn($o) => trim((string) ($o[1] ?? '')) !== '' || trim((string) ($o[3] ?? '')) !== '');
                $linked = array_filter($all, fn($o) => trim((string) ($o[3] ?? '')) !== '');
                $gl = trim((string) ($g['name'] ?? '')) ?: 'Opciones';
                if (!$linked) {
                    throw new CmsError(400, 'La elección «' . $gl . '» necesita al menos un producto de la lista.');
                }
                if (count($linked) !== count($all)) {
                    throw new CmsError(400, 'En la elección «' . $gl . '» cada opción debe ser un producto del catálogo.');
                }
                if (max(1, (int) ($g['max'] ?? 1)) > count($linked)) {
                    throw new CmsError(400, 'La elección «' . $gl . '» pide más productos de los que ofrece la lista.');
                }
            }
        }
        [$err, $warn] = self::guard($cost, $min, $max, $price);
        if ($err) {
            throw new CmsError(400, $err[0]);
        }
        // The catalog is global: only admins create products or change master data. Store managers change their listing.
        $editPid = $b['id'] ?? '';
        $editPid = $editPid !== '' && $editPid !== null ? self::prodId($db, (string) $editPid) : 0;
        if (!self::isAdmin()) {
            if (!$editPid) {
                throw new CmsError(403, 'Solo administración puede crear productos. Pide el alta a administración.');
            }
            $changed = self::masterDiff(self::masterDb($db, $editPid), self::masterReq($db, $b, $primary, $cats2, $isCombo, $items, $groups, $cost, $price, $min, $max, $tint));
            if ($changed) {
                throw new CmsError(403, 'Solo administración puede cambiar los datos del producto (' . implode(', ', $changed) . '). Como gerente puedes cambiar si se vende aquí, su precio de tienda y su disponibilidad.');
            }
        }
        // Photo: admins only (it is master data). Checked before anything is saved.
        $photo = isset($b['image']) && is_string($b['image']) && $b['image'] !== '' ? self::decodeImage($b['image']) : null;
        $photoOut = $photo === null && !empty($b['removeImage']);
        if (($photo || $photoOut) && !self::isAdmin()) {
            throw new CmsError(403, 'Solo administración puede cambiar la foto del producto.');
        }
        // Brand, product code and supplier codes are master data: admins only, and a store manager's form never changes them.
        $admin = self::isAdmin();
        $brand = false;   // false = leave as is
        if ($admin && array_key_exists('brand', $b)) {
            $bid = ($b['brand'] ?? '') === '' || $b['brand'] === null ? null : (int) $b['brand'];
            if ($bid !== null && !$db->one('SELECT 1 FROM web_brands WHERE brn_ID = ?', [$bid])) {
                throw new CmsError(400, 'La marca no existe.');
            }
            $brand = $bid;
        }
        $newCode = null;  // null = no change
        $codeIn = trim((string) ($b['sku'] ?? ''));
        if ($admin && $editPid && $codeIn !== '') {
            $curCode = (string) $db->scalar('SELECT prd_Sku FROM web_products WHERE prd_ID = ?', [$editPid]);
            if ($codeIn !== $curCode) {
                $newCode = self::checkCode($db, $codeIn, $editPid);
            }
        } elseif (!$editPid && $codeIn !== '') {
            self::checkCode($db, $codeIn, 0);
        }
        $supCodes = $admin && array_key_exists('supCodes', $b) ? self::cleanSupCodes((array) $b['supCodes']) : null;
        foreach ($stores as $s => $v) {
            if (!self::storeActive($db, (int) $s)) {
                continue;
            }
            if (isset($v['price']) && $v['price'] !== null && $v['price'] !== '') {
                $sp = (float) $v['price'];
                if ($sp <= 0) {
                    throw new CmsError(400, 'El precio de tienda debe ser mayor que cero.');
                }
                $sw = self::storeWarn($sp, $cost, $min, $max);
                if ($sw !== '') {
                    $warn[] = self::storeName($db, (int) $s) . ': el precio de tienda ' . self::money($sp) . ' está ' . lcfirst($sw) . '.';
                }
            }
        }

        $editing = isset($b['id']) && $b['id'] !== '' && $b['id'] !== null;
        // The short name is not in the form: store managers keep the stored one.
        $shortVal = mb_substr((string) ($b['short'] ?? $name), 0, 50);
        if ($editing && !self::isAdmin()) {
            $row = $db->one('SELECT prd_ShortName FROM web_products WHERE prd_ID = ?', [$editPid]);
            $shortVal = $row ? (string) $row['prd_ShortName'] : '';
        }
        $pid = self::tx($db, function () use ($db, $sid, $b, $editing, $name, $price, $cost, $min, $max, $primary, $cats2, $isCombo, $items, $groups, $stores, $tint, $shortVal, $brand, $newCode, $supCodes) {
            if ($editing) {
                $pid = self::prodId($db, (string) $b['id']);
                $prevType = $db->one('SELECT prd_ProductType FROM web_products WHERE prd_ID=?', [$pid]);
                $db->exec('UPDATE web_products SET prd_Name=?, prd_ShortName=?, prd_Description=?, prd_UnitLabel=?, prd_ProductType=?,
                    prd_IsCustomizable=COALESCE(?, prd_IsCustomizable), prd_Cost=?, prd_Price=?, prd_PriceMin=?, prd_PriceMax=?, prd_CategoryID=?, prd_SupplierID=?,
                    prd_Tint=?, prd_UpdatedByStaffID=? WHERE prd_ID=?', [
                    $name, $shortVal, (string) ($b['desc'] ?? ''), (string) ($b['unit'] ?? ''),
                    $isCombo ? 'combo' : (($prevType ? $prevType['prd_ProductType'] : null) === 'prepared' ? 'prepared' : 'simple'),
                    // The form does not edit "customizable": keep the stored value unless the request sends it.
                    array_key_exists('customizable', $b) ? (int) !empty($b['customizable']) : null,
                    $cost, $price, $min, $max, $primary, ($b['sup'] ?? '') !== '' ? (int) $b['sup'] : null,
                    $tint, self::staffId(), $pid,
                ]);
            } else {
                $sku = trim((string) ($b['sku'] ?? '')) ?: self::slug($name);
                $base = $sku;
                for ($i = 2; $db->one('SELECT 1 FROM web_products WHERE prd_Sku = ?', [$sku]); $i++) {
                    $sku = $base . '-' . $i;
                }
                $pid = $db->insert('INSERT INTO web_products (prd_Sku, prd_Name, prd_ShortName, prd_Description, prd_UnitLabel, prd_ProductType,
                    prd_IsCustomizable, prd_Cost, prd_Price, prd_PriceMin, prd_PriceMax, prd_CategoryID, prd_SupplierID, prd_IsActive, prd_UpdatedByStaffID, prd_Tint)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?)', [
                    $sku, $name, mb_substr((string) ($b['short'] ?? $name), 0, 50), (string) ($b['desc'] ?? ''), (string) ($b['unit'] ?? ''),
                    $isCombo ? 'combo' : 'simple', (int) !empty($b['customizable']), $cost, $price, $min, $max, $primary,
                    ($b['sup'] ?? '') !== '' ? (int) $b['sup'] : null, self::staffId(), $tint,
                ]);
                // New products are sold in every active store unless the draft says otherwise.
                foreach (self::myStores($db) as $st) {
                    if (!isset($stores[(string) $st['sto_ID']])) {
                        $stores[(string) $st['sto_ID']] = ['active' => true];
                    }
                }
            }

            $db->exec('DELETE FROM web_product_categories WHERE pca_ProductID = ?', [$pid]);
            foreach ($cats2 as $i => $c) {
                $db->exec('INSERT INTO web_product_categories (pca_ProductID, pca_CategoryID, pca_SortOrder) VALUES (?,?,?)', [$pid, $c, $i + 1]);
            }

            $db->exec('DELETE FROM web_combo_items WHERE cmb_ComboProductID = ?', [$pid]);
            if ($isCombo) {
                foreach ($items as $it) {
                    $cp = self::prodId($db, (string) $it['pid']);
                    $db->exec('INSERT INTO web_combo_items (cmb_ComboProductID, cmb_ComponentProductID, cmb_Quantity) VALUES (?,?,?)', [$pid, $cp, max(1, (int) ($it['qty'] ?? 1))]);
                }
            }

            // Option groups: keep ids that already exist, create the rest; unlink the ones removed.
            $keepGroups = [];
            foreach ($groups as $gi => $g) {
                $gid = ctype_digit((string) ($g['id'] ?? '')) ? (int) $g['id'] : 0;
                $gmax = max(1, (int) ($g['max'] ?? 1));
                // Combo choices are never optional: the customer must pick exactly the group's number (min = max).
                $gmin = $isCombo ? $gmax : max(0, (int) ($g['min'] ?? 0));
                $gname = trim((string) ($g['name'] ?? '')) ?: 'Opciones';
                if ($gid && $db->one('SELECT 1 FROM web_option_groups WHERE opg_ID = ?', [$gid])) {
                    $db->exec('UPDATE web_option_groups SET opg_Name=?, opg_MinSelect=?, opg_MaxSelect=?, opg_SortOrder=? WHERE opg_ID=?', [$gname, $gmin, $gmax, $gi + 1, $gid]);
                } else {
                    $gid = (int) $db->insert('INSERT INTO web_option_groups (opg_Name, opg_InternalName, opg_MinSelect, opg_MaxSelect, opg_SortOrder) VALUES (?,?,?,?,?)',
                        [$gname, self::slug($gname), $gmin, $gmax, $gi + 1]);
                }
                $keepGroups[] = $gid;
                $db->exec('INSERT INTO web_product_option_groups (pog_ProductID, pog_OptionGroupID, pog_SortOrder) VALUES (?,?,?)
                    ON DUPLICATE KEY UPDATE pog_SortOrder = VALUES(pog_SortOrder)', [$pid, $gid, $gi + 1]);
                $keepOpts = [];
                foreach ((array) ($g['o'] ?? []) as $oi => $o) {
                    $oid = ctype_digit((string) ($o[0] ?? '')) ? (int) $o[0] : 0;
                    $delta = max(0, (float) ($o[2] ?? 0));
                    $oname = trim((string) ($o[1] ?? ''));
                    $olink = trim((string) ($o[3] ?? ''));
                    $lp = $olink !== '' ? self::prodId($db, $olink) : null;
                    if ($lp !== null && $oname === '') {
                        $lr = $db->one('SELECT prd_Name FROM web_products WHERE prd_ID = ?', [$lp]);
                        $oname = $lr ? (string) $lr['prd_Name'] : '';
                    }
                    if ($oname === '') {
                        continue;
                    }
                    if ($oid && $db->one('SELECT 1 FROM web_options WHERE opt_ID = ? AND opt_OptionGroupID = ?', [$oid, $gid])) {
                        $db->exec('UPDATE web_options SET opt_Name=?, opt_PriceDelta=?, opt_LinkedProductID=?, opt_SortOrder=?, opt_IsActive=1 WHERE opt_ID=?', [$oname, $delta, $lp, $oi + 1, $oid]);
                    } else {
                        $oid = (int) $db->insert('INSERT INTO web_options (opt_OptionGroupID, opt_Name, opt_PriceDelta, opt_LinkedProductID, opt_SortOrder) VALUES (?,?,?,?,?)', [$gid, $oname, $delta, $lp, $oi + 1]);
                        // A new option is offered in every store by default (the storefront hides options without a store row); stores switch it off per store.
                        $db->exec('INSERT INTO web_store_options (sop_StoreID, sop_OptionID, sop_IsAvailable, sop_UpdatedByStaffID) SELECT sto_ID, ?, 1, ? FROM web_stores', [$oid, self::staffId()]);
                    }
                    $keepOpts[] = $oid;
                }
                // Options removed from the group are deactivated, not deleted (orders keep their snapshots).
                foreach ($db->all('SELECT opt_ID FROM web_options WHERE opt_OptionGroupID = ? AND opt_IsActive = 1', [$gid]) as $r) {
                    if (!in_array((int) $r['opt_ID'], $keepOpts, true)) {
                        $db->exec('UPDATE web_options SET opt_IsActive = 0 WHERE opt_ID = ?', [$r['opt_ID']]);
                    }
                }
            }
            foreach ($db->all('SELECT pog_OptionGroupID FROM web_product_option_groups WHERE pog_ProductID = ?', [$pid]) as $r) {
                if (!in_array((int) $r['pog_OptionGroupID'], $keepGroups, true)) {
                    $db->exec('DELETE FROM web_product_option_groups WHERE pog_ProductID = ? AND pog_OptionGroupID = ?', [$pid, $r['pog_OptionGroupID']]);
                }
            }

            // Per-store listing: sold (row exists), price override.
            foreach ($stores as $s => $v) {
                $s = (int) $s;
                if (!self::storeActive($db, $s) || !is_array($v)) {
                    continue;
                }
                $has = $db->one('SELECT spr_ID FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$s, $pid]);
                if (array_key_exists('active', $v) && !$v['active']) {
                    $db->exec('DELETE FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$s, $pid]);
                    continue;
                }
                if (!$has) {
                    $db->exec('INSERT INTO web_store_products (spr_StoreID, spr_ProductID, spr_IsAvailable, spr_UpdatedByStaffID) VALUES (?,?,1,?)', [$s, $pid, self::staffId()]);
                }
                if (array_key_exists('sellable', $v)) {
                    // Off = the product exists in the store (stock is counted) but is not offered on its own; its combos still use it.
                    $db->exec('UPDATE web_store_products SET spr_IsSellable = ?, spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?', [!empty($v['sellable']) ? 1 : 0, self::staffId(), $s, $pid]);
                }
                if (array_key_exists('price', $v)) {
                    $pv = $v['price'] === null || $v['price'] === '' ? null : (float) $v['price'];
                    $db->exec('UPDATE web_store_products SET spr_PriceOverride = ?, spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?', [$pv, self::staffId(), $s, $pid]);
                }
            }
            if ($brand !== false) {
                $db->exec('UPDATE web_products SET prd_BrandID = ? WHERE prd_ID = ?', [$brand, $pid]);
            }
            if ($newCode !== null) {
                $old = (string) $db->scalar('SELECT prd_Sku FROM web_products WHERE prd_ID = ?', [$pid]);
                $db->exec('UPDATE web_products SET prd_Sku = ? WHERE prd_ID = ?', [$newCode, $pid]);
                $db->exec('INSERT INTO web_product_code_history (pch_ProductID, pch_OldCode, pch_NewCode, pch_ChangedByStaffID) VALUES (?,?,?,?)', [$pid, $old, $newCode, self::staffId()]);
                self::audit($db, null, 'web_products', $pid, 'product_code_change', $old . ' -> ' . $newCode);
            }
            if ($supCodes !== null) {
                self::saveSupCodes($db, (int) $pid, $supCodes);
            }
            self::audit($db, $sid, 'web_products', $pid, $editing ? 'update' : 'create', $name);
            return $pid;
        });
        if ($photo || $photoOut) {
            self::saveProductPhoto($db, (int) $pid, $photo, $name);
        }
        return ['productId' => $pid, 'warnings' => $warn];
    }

    /** A valid, free product code (prd_Sku). It is also the product's public id in the storefront, so it is URL-safe. */
    private static function checkCode(DtlSql $db, string $code, int $exceptPid): string
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,50}$/', $code)) {
            throw new CmsError(400, 'El SKU solo puede tener letras, números, punto, guion y guion bajo (máximo 50).');
        }
        $row = $db->one('SELECT prd_ID, prd_Name FROM web_products WHERE prd_Sku = ?', [$code]);
        if ($row && (int) $row['prd_ID'] !== $exceptPid) {
            throw new CmsError(409, 'El SKU ' . $code . ' ya lo usa “' . $row['prd_Name'] . '”.');
        }
        $old = $db->one('SELECT p.prd_Name, h.pch_ProductID FROM web_product_code_history h JOIN web_products p ON p.prd_ID = h.pch_ProductID WHERE h.pch_OldCode = ? LIMIT 1', [$code]);
        if ($old && (int) $old['pch_ProductID'] !== $exceptPid) {
            throw new CmsError(409, 'El SKU ' . $code . ' lo tuvo antes “' . $old['prd_Name'] . '”. Usa otro SKU para no confundir enlaces y pedidos viejos.');
        }
        return $code;
    }

    /** Supplier codes from the form: [{supplier: name, code}], trimmed, empty rows dropped, duplicates removed. */
    private static function cleanSupCodes(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $sup = trim((string) ($r['supplier'] ?? ''));
            $code = trim((string) ($r['code'] ?? ''));
            if ($sup === '' && $code === '') {
                continue;
            }
            if ($sup === '' || $code === '') {
                throw new CmsError(400, 'Cada código de proveedor necesita el proveedor y el código.');
            }
            if (mb_strlen($sup) > 150 || mb_strlen($code) > 60) {
                throw new CmsError(400, 'El proveedor puede tener hasta 150 caracteres y el código hasta 60.');
            }
            $out[mb_strtolower($sup) . "\0" . mb_strtolower($code)] = ['supplier' => $sup, 'code' => $code];
        }
        return array_values($out);
    }

    /** Replaces the product's supplier codes. A supplier name that does not exist yet is created. */
    private static function saveSupCodes(DtlSql $db, int $pid, array $rows): void
    {
        $db->exec('DELETE FROM web_product_supplier_codes WHERE psc_ProductID = ?', [$pid]);
        foreach ($rows as $r) {
            $sup = $db->one('SELECT sup_ID FROM web_suppliers WHERE sup_Name = ? LIMIT 1', [$r['supplier']]);
            $supId = $sup ? (int) $sup['sup_ID'] : (int) $db->insert('INSERT INTO web_suppliers (sup_Name) VALUES (?)', [$r['supplier']]);
            $db->exec('INSERT INTO web_product_supplier_codes (psc_ProductID, psc_SupplierID, psc_Code) VALUES (?,?,?)', [$pid, $supId, $r['code']]);
        }
    }

    const PHOTO_DIR = 'images/products';

    /** The product's photo is public/images/products/<product id>.<ext> and web_product_images keeps one primary row for it. $img null = remove. */
    private static function saveProductPhoto(DtlSql $db, int $pid, ?array $img, string $name): void
    {
        $base = dirname(__DIR__) . '/public/' . self::PHOTO_DIR . '/' . $pid;
        foreach (glob($base . '.*') ?: [] as $old) {
            @unlink($old);   // a replacement may have another extension; never leave two files for one product
        }
        if ($img === null) {
            $db->exec('DELETE FROM web_product_images WHERE pim_ProductID = ? AND pim_IsPrimary = 1', [$pid]);
            return;
        }
        $file = $pid . '.' . $img['ext'];
        self::writeImage(self::PHOTO_DIR, $file, $img);
        $url = '/' . self::PHOTO_DIR . '/' . $file;
        if ($db->one('SELECT 1 FROM web_product_images WHERE pim_ProductID = ? AND pim_IsPrimary = 1', [$pid])) {
            $db->exec('UPDATE web_product_images SET pim_Url = ?, pim_AltText = ? WHERE pim_ProductID = ? AND pim_IsPrimary = 1', [$url, mb_substr($name, 0, 255), $pid]);
        } else {
            $db->exec('INSERT INTO web_product_images (pim_ProductID, pim_Url, pim_AltText, pim_SortOrder, pim_IsPrimary) VALUES (?,?,?,0,1)', [$pid, $url, mb_substr($name, 0, 255)]);
        }
    }

    /* ====================================================================
     * Store listing (old cms_store_product, cms_store_option)
     * ==================================================================== */

    /** store_product: sold switch (row exists), price override, availability switch. */
    private static function saveStoreProduct(DtlSql $db, int $sid, array $b): array
    {
        $pid = self::prodId($db, (string) ($b['sku'] ?? ''));
        $warn = [];
        self::tx($db, function () use ($db, $sid, $pid, $b, &$warn) {
            $has = $db->one('SELECT spr_ID FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$sid, $pid]);
            if (array_key_exists('sold', $b)) {
                if (!$b['sold']) {
                    $db->exec('DELETE FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$sid, $pid]);
                    return;
                }
                if (!$has) {
                    $db->exec('INSERT INTO web_store_products (spr_StoreID, spr_ProductID, spr_IsAvailable, spr_UpdatedByStaffID) VALUES (?,?,1,?)', [$sid, $pid, self::staffId()]);
                }
            }
            if (!$db->one('SELECT 1 FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$sid, $pid])) {
                throw new CmsError(409, 'Este producto no se vende en la tienda.');
            }
            if (array_key_exists('sellable', $b)) {
                $db->exec('UPDATE web_store_products SET spr_IsSellable = ?, spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?', [!empty($b['sellable']) ? 1 : 0, self::staffId(), $sid, $pid]);
            }
            if (array_key_exists('price', $b)) {
                $pv = $b['price'] === null || $b['price'] === '' ? null : (float) $b['price'];
                if ($pv !== null && $pv <= 0) {
                    throw new CmsError(400, 'El precio de tienda debe ser mayor que cero.');
                }
                $db->exec('UPDATE web_store_products SET spr_PriceOverride = ?, spr_UpdatedByStaffID = ? WHERE spr_StoreID = ? AND spr_ProductID = ?', [$pv, self::staffId(), $sid, $pid]);
                if ($pv !== null) {
                    $p = $db->one('SELECT prd_Cost, prd_PriceMin, prd_PriceMax FROM web_products WHERE prd_ID = ?', [$pid]);
                    $w = self::storeWarn($pv, self::f($p['prd_Cost']), self::f($p['prd_PriceMin']), self::f($p['prd_PriceMax']));
                    if ($w !== '') {
                        $warn[] = 'El precio de tienda ' . self::money($pv) . ' está ' . lcfirst($w) . '.';
                    }
                }
            }
            if (array_key_exists('available', $b)) {
                self::setProductAvail($db, $sid, $pid, (bool) $b['available']);
            }
        });
        return ['warnings' => $warn];
    }

    /** Per-store option settings: "Vendido aquí" (row exists = offered), price override, and today's availability. */
    private static function saveStoreOption(DtlSql $db, int $sid, array $b): void
    {
        $oid = (int) ($b['optionId'] ?? 0);
        if (!$db->one('SELECT 1 FROM web_options WHERE opt_ID = ?', [$oid])) {
            throw new CmsError(404, 'Opción no encontrada.');
        }
        $has = (bool) $db->one('SELECT 1 FROM web_store_options WHERE sop_StoreID = ? AND sop_OptionID = ?', [$sid, $oid]);
        if (array_key_exists('sold', $b)) {
            if (!$b['sold']) {
                $db->exec('DELETE FROM web_store_options WHERE sop_StoreID = ? AND sop_OptionID = ?', [$sid, $oid]);
                return;
            }
            if (!$has) {
                $db->exec('INSERT INTO web_store_options (sop_StoreID, sop_OptionID, sop_IsAvailable, sop_UpdatedByStaffID) VALUES (?,?,1,?)', [$sid, $oid, self::staffId()]);
                $has = true;
            }
        }
        if (!$has) {
            throw new CmsError(409, 'Esta opción no se vende en la tienda.');
        }
        if (array_key_exists('priceDelta', $b)) {
            $raw = $b['priceDelta'];
            $pv = $raw === null || $raw === '' ? null : (is_numeric($raw) ? round((float) $raw, 2) : -1);
            if ($pv !== null && $pv < 0) {
                throw new CmsError(400, 'El precio adicional de la opción debe ser un número mayor o igual que cero.');
            }
            $db->exec('UPDATE web_store_options SET sop_PriceDeltaOverride = ?, sop_UpdatedByStaffID = ? WHERE sop_StoreID = ? AND sop_OptionID = ?',
                [$pv, self::staffId(), $sid, $oid]);
        }
        if (array_key_exists('available', $b)) {
            self::setOptionAvail($db, $sid, $oid, (bool) $b['available']);
        }
    }

    /* ====================================================================
     * Closures and store settings (old cms_closure_save, cms_closure_delete, cms_store_save)
     * ==================================================================== */

    private static function saveClosure(DtlSql $db, int $sid, array $b): void
    {
        $from = (string) ($b['from'] ?? '');
        $to = (string) ($b['to'] ?? '');
        $type = ($b['type'] ?? 'holiday') === 'temporary' ? 'temporary' : 'holiday';
        $applies = in_array($b['applies'] ?? 'all', ['all', 'delivery', 'pickup'], true) ? $b['applies'] : 'all';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $to) || $to <= $from) {
            throw new CmsError(400, 'La fecha y hora final deben ser después de la inicial.');
        }
        $msg = trim((string) ($b['msg'] ?? ''));
        if ($msg === '') {
            throw new CmsError(400, 'Escribe el mensaje que verán los clientes.');
        }
        $reason = trim((string) ($b['reason'] ?? '')) ?: ($type === 'holiday' ? 'Feriado' : 'Cierre temporal');
        $vals = [$type, str_replace('T', ' ', $from) . ':00', str_replace('T', ' ', $to) . ':00', $applies,
            (int) ($type === 'holiday' && !empty($b['yearly'])), $reason, substr($msg, 0, 255)];
        self::tx($db, function () use ($db, $sid, $b, $vals) {
            $id = isset($b['id']) && ctype_digit((string) $b['id']) ? (int) $b['id'] : 0;
            if ($id) {
                $db->exec('UPDATE web_store_closures SET stc_ClosureType=?, stc_DateStarts=?, stc_DateEnds=?, stc_AppliesTo=?, stc_IsRecurringYearly=?, stc_Reason=?, stc_CustomerMessage=? WHERE stc_ID=? AND stc_StoreID=?',
                    array_merge($vals, [$id, $sid]));
            } else {
                $id = $db->insert('INSERT INTO web_store_closures (stc_StoreID, stc_ClosureType, stc_DateStarts, stc_DateEnds, stc_AppliesTo, stc_IsRecurringYearly, stc_Reason, stc_CustomerMessage, stc_CreatedByStaffID)
                    VALUES (?,?,?,?,?,?,?,?,?)', array_merge([$sid], $vals, [self::staffId()]));
            }
            self::audit($db, $sid, 'web_store_closures', $id, ($b['id'] ?? null) ? 'update' : 'create', $vals[5]);
        });
    }

    private static function deleteClosure(DtlSql $db, int $sid, array $b): void
    {
        $db->exec('DELETE FROM web_store_closures WHERE stc_ID = ? AND stc_StoreID = ?', [(int) ($b['id'] ?? 0), $sid]);
    }

    /** store_save: settings, fees, methods, pause, zone, buildings and the weekly hours. Only keys present are changed. */
    private static function saveStore(DtlSql $db, int $sid, array $b): void
    {
        $sets = [];
        $p = [];
        $text = ['name' => 'sto_Name', 'addr' => 'sto_AddressLine', 'phone' => 'sto_Phone', 'pausedReason' => 'sto_PausedReason'];
        foreach ($text as $k => $col) {
            if (array_key_exists($k, $b)) {
                $v = trim((string) $b[$k]);
                if ($k === 'name' && $v === '') {
                    throw new CmsError(400, 'El nombre de la tienda no puede quedar vacío.');
                }
                $sets[] = "$col = ?";
                $p[] = $v === '' ? null : $v;
            }
        }
        if (isset($b['eta'])) {
            // [lower, upper] minutes shown to customers as "Llega en lower–upper min".
            $e = array_values((array) $b['eta']);
            $lo = (int) ($e[0] ?? 0);
            $hi = (int) ($e[1] ?? 0);
            if ($lo < 1 || $hi < 1) {
                throw new CmsError(400, 'El tiempo de entrega debe ser de al menos 1 minuto.');
            }
            if ($lo > $hi) {
                throw new CmsError(400, 'El tiempo mínimo de entrega no puede ser mayor que el máximo.');
            }
            $sets[] = 'sto_DeliveryEtaMinutes = ?, sto_DeliveryEtaMinutesMin = ?';
            array_push($p, $hi, $lo);
        }
        if (isset($b['methods'])) {
            $m = (array) $b['methods'];
            $sets[] = 'sto_IsDeliveryNowEnabled = ?, sto_IsScheduledEnabled = ?, sto_IsPickupEnabled = ?';
            array_push($p, (int) !empty($m['now']), (int) !empty($m['later']), (int) !empty($m['pickup']));
        }
        if (isset($b['fees'])) {
            $f = (array) $b['fees'];
            $def = max(0, (float) ($f['def'] ?? 0));
            $min = max(0, (float) ($f['min'] ?? 0));
            $below = max(0, (float) ($f['below'] ?? 0));
            $sets[] = 'sto_DefaultDeliveryFee = ?, sto_DeliveryMinOrderAmount = ?, sto_DeliveryFeeBelowMin = ?';
            array_push($p, $def, $min, $below);
        }
        if (array_key_exists('accepting', $b)) {
            $sets[] = 'sto_IsAcceptingOrders = ?';
            $p[] = (int) !empty($b['accepting']);
        }
        if (array_key_exists('pausedUntil', $b)) {
            $sets[] = 'sto_DatePausedUntil = ?';
            $p[] = $b['pausedUntil'] ? str_replace('T', ' ', (string) $b['pausedUntil']) . ':00' : null;
        }
        $hours = isset($b['hours']) ? array_values((array) $b['hours']) : null;
        $zone = isset($b['zone']) ? (array) $b['zone'] : null;
        $buildings = isset($b['buildings']) ? array_values(array_filter(array_map(fn($x) => trim((string) $x), (array) $b['buildings']), fn($x) => $x !== '')) : null;

        self::tx($db, function () use ($db, $sid, $sets, $p, $hours, $zone, $buildings) {
            if ($sets) {
                $db->exec('UPDATE web_stores SET ' . implode(', ', $sets) . ', sto_UpdatedByStaffID = ? WHERE sto_ID = ?', array_merge($p, [self::staffId(), $sid]));
            }
            $pk = $db->one('SELECT sto_IsPickupEnabled FROM web_stores WHERE sto_ID = ?', [$sid]);
            $pickupOn = $pk ? (bool) $pk['sto_IsPickupEnabled'] : false;
            if ($hours !== null) {
                foreach ($hours as $dw => $h) {
                    if ($dw > 6 || !is_array($h)) {
                        continue;
                    }
                    $closed = !empty($h['closed']);
                    $t = function ($k) use ($closed, $h) {
                        $hv = $h[$k] ?? null;
                        return $closed ? null : self::hhmm(is_scalar($hv) ? (string) $hv : null, $k);
                    };
                    $vals = [$closed ? 1 : 0, $t('open'), $t('close'), $t('ds'), $t('de'), $pickupOn ? $t('ps') : null, $pickupOn ? $t('pe') : null];
                    if (!$closed && $vals[1] && $vals[2] && $vals[2] <= $vals[1]) {
                        throw new CmsError(400, 'La hora de cierre debe ser después de la de apertura (' . $dw . ').');
                    }
                    $db->exec('INSERT INTO web_store_hours (sth_StoreID, sth_DayOfWeek, sth_IsClosed, sth_OpensAt, sth_ClosesAt, sth_DeliveryStarts, sth_DeliveryEnds, sth_PickupStarts, sth_PickupEnds)
                        VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE sth_IsClosed = VALUES(sth_IsClosed), sth_OpensAt = VALUES(sth_OpensAt),
                        sth_ClosesAt = VALUES(sth_ClosesAt), sth_DeliveryStarts = VALUES(sth_DeliveryStarts), sth_DeliveryEnds = VALUES(sth_DeliveryEnds),
                        sth_PickupStarts = VALUES(sth_PickupStarts), sth_PickupEnds = VALUES(sth_PickupEnds)',
                        array_merge([$sid, $dw], $vals));
                }
            }
            if ($zone !== null) {
                $type = ($zone['type'] ?? 'grid') === 'buildings' ? 'building_list' : 'street_grid';
                $c = array_map('intval', (array) ($zone['calles'] ?? [1, 18]));
                $a = array_map('intval', (array) ($zone['avenidas'] ?? [1, 12]));
                if ($c[0] > $c[1] || $a[0] > $a[1]) {
                    throw new CmsError(400, 'El rango de calles o avenidas está al revés.');
                }
                $z = $db->one('SELECT szn_ID FROM web_store_delivery_zones WHERE szn_StoreID = ? AND szn_IsActive = 1 ORDER BY szn_SortOrder, szn_ID', [$sid]);
                if ($z) {
                    $zid = (int) $z['szn_ID'];
                    $db->exec('UPDATE web_store_delivery_zones SET szn_ZoneType=?, szn_CalleFrom=?, szn_CalleTo=?, szn_AvenidaFrom=?, szn_AvenidaTo=? WHERE szn_ID=?',
                        [$type, $c[0], $c[1], $a[0], $a[1], $zid]);
                } else {
                    $zid = (int) $db->insert('INSERT INTO web_store_delivery_zones (szn_StoreID, szn_Name, szn_ZoneType, szn_CalleFrom, szn_CalleTo, szn_AvenidaFrom, szn_AvenidaTo) VALUES (?,?,?,?,?,?,?)',
                        [$sid, 'Zona de entrega', $type, $c[0], $c[1], $a[0], $a[1]]);
                }
                if ($buildings !== null && $type === 'building_list') {
                    $db->exec('UPDATE web_store_zone_buildings SET bld_IsActive = 0 WHERE bld_DeliveryZoneID = ?', [$zid]);
                    foreach ($buildings as $i => $name) {
                        $ex = $db->one('SELECT bld_ID FROM web_store_zone_buildings WHERE bld_DeliveryZoneID = ? AND bld_Name = ?', [$zid, $name]);
                        if ($ex) {
                            $db->exec('UPDATE web_store_zone_buildings SET bld_IsActive = 1, bld_SortOrder = ? WHERE bld_ID = ?', [$i + 1, $ex['bld_ID']]);
                        } else {
                            $db->exec('INSERT INTO web_store_zone_buildings (bld_DeliveryZoneID, bld_Name, bld_SortOrder) VALUES (?,?,?)', [$zid, $name, $i + 1]);
                        }
                    }
                }
            }
            self::audit($db, $sid, 'web_stores', $sid, 'update', 'store_save');
        });
    }
}
