<?php
// Version 1.0.0
//
// Category management of the store-staff CMS ("Gestion"): the three-level product tree (web_categories).
// Admin only, like the rest of the catalog master data.
//
// Routes (routes.php, private: each needs a routePolicy entry in controllers/authorization.php):
//   GET::cms/categories                 listAll()     every category, active or not, with its depth, path, child and product counts
//   POST::cms/categories                create()   body: name, slug (optional), parentId (null = top level), sortOrder, isActive,
//                                                  image (optional JPG/PNG/WebP data URL), removeImage (update only)
//   POST::cms/categories/:id           update($id) body: same keys; moving a category moves its whole subtree
//   POST::cms/categories/:id/delete     remove($id) refused while the category has subcategories, products, or promotion/banner targets
//
// Rules: at most 3 levels (cat_Depth 1..3), paths are unique (idx_categories_Path) and built as parent path + '/' + slug,
// a category cannot become its own descendant, and a move is refused when the deepest subcategory would pass level 3.
// Every write answers {ok, warnings, data}, where data is the store's bootstrap (CmsReadController::bootstrapData) plus
// categoriesAdmin: the full list for the screen. The storefront reads cat_Path, so a renamed slug changes the public URL.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-read.php';

class CmsCategoriesController extends CmsBase
{
    const MAX_DEPTH = 3;

    /** GET cms/categories: the full management list. */
    public function listAll()
    {
        return $this->respond(function () {
            $me = self::staff();
            self::requireAdmin($me);
            $db = self::db();
            return new AppResponse(true, ['ok' => true, 'data' => ['categories' => self::adminList($db)]]);
        });
    }

    /** POST cms/categories: creates a category under a parent (or at the top level). */
    public function create()
    {
        return $this->respond(function () {
            return self::write(function (DtlSql $db, array $b): array {
                $v = self::validate($db, $b, null);
                $parent = $v['parent'];
                $newId = self::tx($db, function () use ($db, $v, $parent) {
                    $path = ($parent ? $parent['cat_Path'] : '') . '/' . $v['slug'];
                    $depth = $parent ? ((int) $parent['cat_Depth'] + 1) : 1;
                    self::assertPathFree($db, $path, null);
                    $img = self::storeImage($v['image'], $v['slug']);
                    $id = $db->insert('INSERT INTO web_categories (cat_ParentCategoryID, cat_Name, cat_Slug, cat_Path, cat_Depth, cat_ImageUrl, cat_SortOrder, cat_IsActive, cat_UpdatedByStaffID)
                        VALUES (?,?,?,?,?,?,?,?,?)',
                        [$parent ? (int) $parent['cat_ID'] : null, $v['name'], $v['slug'], $path, $depth, $img, $v['sort'], $v['active'], self::staffId()]);
                    self::audit($db, null, 'web_categories', (int) $id, 'category_create', $path);
                    return (int) $id;
                });
                return [];
            });
        });
    }

    /** POST cms/categories/:id: edits a category; a parent change moves its subtree and its paths. */
    public function update($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, array $b) use ($id): array {
                $cid = (int) $id;
                $cur = $db->one('SELECT * FROM web_categories WHERE cat_ID = ?', [$cid]);
                if (!$cur) {
                    throw new CmsError(404, 'Categoría no encontrada.');
                }
                $v = self::validate($db, $b, $cur);
                $parent = $v['parent'];
                $newDepth = $parent ? ((int) $parent['cat_Depth'] + 1) : 1;
                $oldDepth = (int) $cur['cat_Depth'];
                $oldPath = $cur['cat_Path'];
                $newPath = ($parent ? $parent['cat_Path'] : '') . '/' . $v['slug'];

                // Subtree height: the deepest descendant must still fit in MAX_DEPTH after the move.
                $subtree = self::subtreeIds($db, $cid);
                $deepest = $db->scalar('SELECT COALESCE(MAX(cat_Depth), ?) FROM web_categories WHERE cat_ID IN (' . self::in($subtree) . ')', [$oldDepth]);
                if ($newDepth + ((int) $deepest - $oldDepth) > self::MAX_DEPTH) {
                    throw new CmsError(400, 'Con esa ubicación pasaría de 3 niveles. Mueve primero sus subcategorías.');
                }
                if ($parent && in_array((int) $parent['cat_ID'], $subtree, true)) {
                    throw new CmsError(400, 'Una categoría no puede ir dentro de sí misma.');
                }
                if ($newPath !== $oldPath) {
                    self::assertPathFree($db, $newPath, $cid);
                }

                $oldImg = $cur['cat_ImageUrl'] ?? null;
                $newImg = $oldImg;
                if ($v['image'] !== null) {
                    $newImg = self::storeImage($v['image'], $v['slug']);
                } elseif ($v['removeImage']) {
                    $newImg = null;
                }
                self::tx($db, function () use ($db, $cid, $v, $parent, $newDepth, $oldDepth, $oldPath, $newPath, $newImg) {
                    $db->exec('UPDATE web_categories SET cat_ParentCategoryID=?, cat_Name=?, cat_Slug=?, cat_Path=?, cat_Depth=?, cat_ImageUrl=?, cat_SortOrder=?, cat_IsActive=?, cat_UpdatedByStaffID=? WHERE cat_ID=?',
                        [$parent ? (int) $parent['cat_ID'] : null, $v['name'], $v['slug'], $newPath, $newDepth, $newImg, $v['sort'], $v['active'], self::staffId(), $cid]);
                    if ($newPath !== $oldPath || $newDepth !== $oldDepth) {
                        // Descendants: same tail under the new path, depth shifted by the same amount.
                        $db->exec("UPDATE web_categories SET cat_Path = CONCAT(?, SUBSTRING(cat_Path, ?)), cat_Depth = cat_Depth + ?
                            WHERE LEFT(cat_Path, ?) = ? AND cat_ID <> ?",
                            [$newPath, strlen($oldPath) + 1, $newDepth - $oldDepth, strlen($oldPath) + 1, $oldPath . '/', $cid]);
                    }
                    self::audit($db, null, 'web_categories', $cid, 'category_update', $newPath);
                });
                if ($oldImg !== $newImg) {
                    self::deleteImage($oldImg);
                }
                return [];
            });
        });
    }

    /** POST cms/categories/:id/delete: deletes a category that nothing uses. */
    public function remove($id)
    {
        return $this->respond(function () use ($id) {
            return self::write(function (DtlSql $db, array $b) use ($id): array {
                $cid = (int) $id;
                $cur = $db->one('SELECT cat_ID, cat_Path, cat_ImageUrl FROM web_categories WHERE cat_ID = ?', [$cid]);
                if (!$cur) {
                    throw new CmsError(404, 'Categoría no encontrada.');
                }
                $kids = (int) $db->scalar('SELECT COUNT(*) FROM web_categories WHERE cat_ParentCategoryID = ?', [$cid]);
                if ($kids) {
                    throw new CmsError(409, 'Tiene subcategorías. Elimínalas o muévelas primero.');
                }
                $uses = [
                    'productos' => 'SELECT COUNT(*) FROM web_products WHERE prd_CategoryID = ?',
                    'productos adicionales' => 'SELECT COUNT(*) FROM web_product_categories WHERE pca_CategoryID = ?',
                    'promociones' => 'SELECT COUNT(*) FROM web_promotion_targets WHERE ptg_CategoryID = ?',
                    'banners' => 'SELECT COUNT(*) FROM web_banners WHERE ban_CategoryID = ?',
                ];
                $why = [];
                foreach ($uses as $label => $sql) {
                    $n = (int) $db->scalar($sql, [$cid]);
                    if ($n) $why[] = "$n $label";
                }
                if ($why) {
                    throw new CmsError(409, 'No se puede eliminar: la usan ' . implode(', ', $why) . '. Desactívala o muévelos primero.');
                }
                self::tx($db, function () use ($db, $cid, $cur) {
                    $db->exec('DELETE FROM web_categories WHERE cat_ID = ?', [$cid]);
                    self::audit($db, null, 'web_categories', $cid, 'category_delete', $cur['cat_Path']);
                });
                self::deleteImage($cur['cat_ImageUrl'] ?? null);
                return [];
            });
        });
    }

    /* ====================================================================
     * Helpers
     * ==================================================================== */

    /** Admin only: the catalog master data is not for store managers. */
    private static function requireAdmin(array $me): void
    {
        if ($me['staff']['role'] !== 'admin') {
            throw new CmsError(403, 'Solo un administrador puede editar las categorías.');
        }
    }

    /** Shared write wrapper: staff, admin, body, store, then the work. Answers the bootstrap plus categoriesAdmin. */
    private static function write(callable $work): AppResponse
    {
        $me = self::staff();
        self::requireAdmin($me);
        $body = self::input();
        $db = self::db();
        $raw = self::storeRaw($body);
        $sid = $raw === '' ? self::defaultStore() : self::storeId($db, $raw);
        self::assertStore($me, $sid);
        $warnings = $work($db, $body);
        $data = CmsReadController::bootstrapData($db, $sid);
        $data['categoriesAdmin'] = self::adminList($db);
        return new AppResponse(true, ['ok' => true, 'warnings' => $warnings, 'data' => $data]);
    }

    /** Checks the form: name, slug, parent (depth 1 or 2 only, so the child fits), sort and active flag. */
    private static function validate(DtlSql $db, array $b, ?array $cur): array
    {
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') {
            throw new CmsError(400, 'Escribe el nombre de la categoría.');
        }
        if (mb_strlen($name) > 100) {
            throw new CmsError(400, 'El nombre no puede pasar de 100 caracteres.');
        }
        $slugIn = trim((string) ($b['slug'] ?? ''));
        $slug = self::slug($slugIn !== '' ? $slugIn : $name);
        if ($slug === '' || strlen($slug) > 120) {
            throw new CmsError(400, 'El identificador (slug) no es válido.');
        }
        $parent = null;
        $pid = $b['parentId'] ?? null;
        if ($pid !== null && $pid !== '' && $pid !== 0 && $pid !== '0') {
            if (!ctype_digit((string) $pid)) {
                throw new CmsError(400, 'Categoría padre no válida.');
            }
            $parent = $db->one('SELECT * FROM web_categories WHERE cat_ID = ?', [(int) $pid]);
            if (!$parent) {
                throw new CmsError(400, 'La categoría padre no existe.');
            }
            if ((int) $parent['cat_Depth'] >= self::MAX_DEPTH) {
                throw new CmsError(400, 'Ya está en el tercer nivel; no admite subcategorías.');
            }
        }
        $sort = isset($b['sortOrder']) && is_numeric($b['sortOrder']) ? max(0, (int) $b['sortOrder']) : 0;
        $active = array_key_exists('isActive', $b) ? (int) (bool) $b['isActive'] : 1;
        $image = null;
        if (isset($b['image']) && is_string($b['image']) && $b['image'] !== '') {
            $image = self::decodeImage($b['image']);
        }
        return ['name' => $name, 'slug' => $slug, 'parent' => $parent, 'sort' => $sort, 'active' => $active,
            'image' => $image, 'removeImage' => !empty($b['removeImage'])];
    }

    /* Category photos (decodeImage / writeImage in CmsBase) are saved under public/images/categories/. cat_ImageUrl stores '/images/categories/<file>' (absolute, so it
     * resolves from every page). */
    const IMG_DIR = 'images/categories';
    /** Saves a decoded image and answers its cat_ImageUrl value; null when there is no image. */
    private static function storeImage(?array $img, string $slug): ?string
    {
        if ($img === null) {
            return null;
        }
        $file = substr($slug, 0, 60) . '-' . bin2hex(random_bytes(4)) . '.' . $img['ext'];
        self::writeImage(self::IMG_DIR, $file, $img);
        return '/' . self::IMG_DIR . '/' . $file;
    }

    /** Removes an uploaded photo from disk; ignores anything that is not one of ours (e.g. seeded illustrations). */
    private static function deleteImage(?string $url): void
    {
        if ($url && preg_match('#^\.\./' . preg_quote(self::IMG_DIR, '#') . '/([A-Za-z0-9._-]+)$#', $url, $m)) {
            @unlink(dirname(__DIR__) . '/public/' . self::IMG_DIR . '/' . $m[1]);
        }
    }

    /** 409 when another category already has this path. $exceptId is the category being edited. */
    private static function assertPathFree(DtlSql $db, string $path, ?int $exceptId): void
    {
        $row = $db->one('SELECT cat_ID FROM web_categories WHERE cat_Path = ?', [$path]);
        if ($row && (int) $row['cat_ID'] !== (int) $exceptId) {
            throw new CmsError(409, 'Ya existe una categoría con ese identificador en el mismo nivel.');
        }
    }

    /** The category and every descendant id (iterative, bounded by the 3 levels). */
    private static function subtreeIds(DtlSql $db, int $cid): array
    {
        $ids = [$cid];
        $frontier = [$cid];
        for ($i = 0; $i < self::MAX_DEPTH && $frontier; $i++) {
            $rows = $db->all('SELECT cat_ID FROM web_categories WHERE cat_ParentCategoryID IN (' . self::in($frontier) . ')');
            $frontier = array_map(fn($r) => (int) $r['cat_ID'], $rows);
            $ids = array_merge($ids, $frontier);
        }
        return array_values(array_unique($ids));
    }

    /** Comma-separated integer list for an IN (...) clause. */
    private static function in(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }

    /** URL-safe slug: lower case, ASCII letters and digits, hyphens. */
    public static function slug(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s);
        return trim((string) $s, '-');
    }

    /** Flat list of every category, ordered as a tree (parents before children), with counts. */
    private static function adminList(DtlSql $db): array
    {
        $rows = $db->all('SELECT c.cat_ID, c.cat_ParentCategoryID, c.cat_Name, c.cat_Slug, c.cat_Path, c.cat_Depth, c.cat_SortOrder, c.cat_IsActive, c.cat_ImageUrl,
                (SELECT COUNT(*) FROM web_categories k WHERE k.cat_ParentCategoryID = c.cat_ID) AS kids,
                (SELECT COUNT(*) FROM web_products p WHERE p.prd_CategoryID = c.cat_ID) AS products
            FROM web_categories c ORDER BY c.cat_Path');
        $byParent = [];
        foreach ($rows as $r) {
            $byParent[(int) ($r['cat_ParentCategoryID'] ?? 0)][] = $r;
        }
        foreach ($byParent as &$list) {
            usort($list, fn($a, $b) => [(int) $a['cat_SortOrder'], (int) $a['cat_ID']] <=> [(int) $b['cat_SortOrder'], (int) $b['cat_ID']]);
        }
        unset($list);
        $out = [];
        $walk = function (int $parent) use (&$walk, &$out, $byParent) {
            foreach ($byParent[$parent] ?? [] as $r) {
                $out[] = [
                    'id' => (string) $r['cat_ID'],
                    'parentId' => $r['cat_ParentCategoryID'] ? (string) $r['cat_ParentCategoryID'] : null,
                    'name' => $r['cat_Name'], 'slug' => $r['cat_Slug'], 'path' => $r['cat_Path'],
                    'depth' => (int) $r['cat_Depth'], 'sortOrder' => (int) $r['cat_SortOrder'],
                    'image' => $r['cat_ImageUrl'] ?: null,
                    'isActive' => (bool) $r['cat_IsActive'], 'kids' => (int) $r['kids'], 'products' => (int) $r['products'],
                ];
                $walk((int) $r['cat_ID']);
            }
        };
        $walk(0);
        return $out;
    }
}
