<?php
// Version 1.0.0
//
// Order picking and change proposals of the store-staff CMS ("Gestion"), ported from api/cms.php
// (the live prototype): picks and confirmed quantities of an accepted order, substitutes for
// unavailable lines (drafts), and the change proposal sent to the customer (send_changes).
// Business rules, messages and JSON keys are the prototype's. Split from cms-orders.php for size.
//
// Public static methods (class CmsOrderItems extends CmsBase):
//   saveItems(DtlSql $db, int $sid, array $b): void   old cms_order_items (body: orderId, items[])
//   propose(DtlSql $db, int $sid, array $o): int      old cms_propose (creates one pending proposal; returns its id)
//   subSave / subDrop / subAmounts                    substitute drafts of unavailable lines
//
// Uses CmsOrdersController::lock() and the order helpers in cms-orders.php, and the shared order-change
// functions of controllers/changes.php (dtl_line_amount, dtl_order_recalc).

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';

class CmsOrderItems extends CmsBase
{
    /** Amounts of a substitute for an unavailable line, at the store's price today. */
    public static function subAmounts(DtlSql $db, int $sid, array $item, int $subId): array
    {
        $qty = (int) $item['ori_Quantity'];
        $unitOrig = round((float) $item['ori_UnitPrice'] + (float) $item['ori_OptionsTotal'], 2);
        $unit = self::salePrice($db, $sid, $subId) ?? 0.0;
        return ['qty' => $qty, 'unit' => $unit, 'delta' => round($unit * $qty - $unitOrig * $qty, 2)];
    }

    /** Saves the substitute of an unavailable line as its draft (proposed, not yet linked to a proposal). */
    public static function subSave(DtlSql $db, int $sid, array $item, string $sku): void
    {
        $subId = self::prodId($db, $sku);
        if ($subId === (int) $item['ori_ProductID']) {
            throw new CmsError(400, 'El reemplazo debe ser otro producto.');
        }
        $spr = $db->one('SELECT spr_IsAvailable FROM web_store_products WHERE spr_StoreID = ? AND spr_ProductID = ?', [$sid, $subId]);
        if (!$spr) {
            throw new CmsError(409, 'Ese producto no se vende en esta tienda.');
        }
        if (!(int) $spr['spr_IsAvailable']) {
            throw new CmsError(409, 'Ese producto no está disponible hoy en esta tienda.');
        }
        if ($db->one('SELECT 1 FROM web_product_option_groups WHERE pog_ProductID = ?', [$subId])) {
            throw new CmsError(409, 'Ese producto tiene opciones. Elige otro reemplazo.');
        }
        $name = (string) $db->one('SELECT prd_Name FROM web_products WHERE prd_ID = ?', [$subId])['prd_Name'];
        $a = self::subAmounts($db, $sid, $item, $subId);
        $draft = $db->one("SELECT oad_ID FROM web_order_adjustments WHERE oad_OrderItemID = ? AND oad_Status = 'proposed'
            AND oad_OrderChangeID IS NULL AND oad_Reason = 'substitution'", [$item['ori_ID']]);
        if ($draft) {
            $db->exec('UPDATE web_order_adjustments SET oad_ProductID = ?, oad_ProductName = ?, oad_QuantityBefore = ?, oad_QuantityAfter = ?,
                oad_UnitPrice = ?, oad_AmountDelta = ?, oad_StaffID = ? WHERE oad_ID = ?',
                [$subId, $name, $a['qty'], $a['qty'], $a['unit'], $a['delta'], self::staffId(), $draft['oad_ID']]);
        } else {
            $db->exec("INSERT INTO web_order_adjustments (oad_OrderID, oad_OrderItemID, oad_ProductID, oad_ProductName, oad_AdjustmentType,
                oad_InitiatedBy, oad_Reason, oad_QuantityBefore, oad_QuantityAfter, oad_UnitPrice, oad_AmountDelta, oad_Status, oad_OrderChangeID, oad_StaffID)
                VALUES (?, ?, ?, ?, 'added', 'store', 'substitution', ?, ?, ?, ?, 'proposed', NULL, ?)",
                [$item['ori_OrderID'], $item['ori_ID'], $subId, $name, $a['qty'], $a['qty'], $a['unit'], $a['delta'], self::staffId()]);
        }
    }

    /** Removes the substitute draft of a line (if any). */
    public static function subDrop(DtlSql $db, int $itemId): void
    {
        $db->exec("DELETE FROM web_order_adjustments WHERE oad_OrderItemID = ? AND oad_Status = 'proposed'
            AND oad_OrderChangeID IS NULL AND oad_Reason = 'substitution'", [$itemId]);
    }

    /**
     * send_changes: creates one pending proposal from the picks (drafts, removals, smaller quantities) and
     * links the drafts to it. Changes nothing on the order itself: the customer has to approve first.
     */
    public static function propose(DtlSql $db, int $sid, array $o): int
    {
        $oid = (int) $o['ord_ID'];
        $items = $db->all('SELECT oi.*, p.prd_Sku FROM web_order_items oi JOIN web_products p ON p.prd_ID = oi.ori_ProductID WHERE oi.ori_OrderID = ? ORDER BY oi.ori_ID', [$oid]);
        if ($db->one("SELECT 1 FROM web_order_items WHERE ori_OrderID = ? AND ori_PickStatus = 'pending' AND ori_ReplacesOrderItemID IS NULL", [$oid])) {
            throw new CmsError(409, 'Revisa todos los productos antes de enviar cambios.');
        }
        $status = [];
        foreach ($items as $it) {
            $status[(int) $it['ori_ID']] = $it;
        }
        $drafts = [];
        foreach ($db->all("SELECT * FROM web_order_adjustments WHERE oad_OrderID = ? AND oad_Status = 'proposed'
            AND oad_OrderChangeID IS NULL AND oad_Reason = 'substitution'", [$oid]) as $d) {
            $line = $status[(int) $d['oad_OrderItemID']] ?? null;
            if ($line && $line['ori_PickStatus'] === 'unavailable') {
                $drafts[(int) $d['oad_OrderItemID']] = $d;
            } else {
                $db->exec('DELETE FROM web_order_adjustments WHERE oad_ID = ?', [$d['oad_ID']]); // stale draft
            }
        }

        $rows = [];
        $before = 0.0;
        $after = 0.0;
        foreach ($items as $it) {
            $iid = (int) $it['ori_ID'];
            $qty = (int) $it['ori_Quantity'];
            $unit = round((float) $it['ori_UnitPrice'] + (float) $it['ori_OptionsTotal'], 2);
            if (!in_array($it['ori_PickStatus'], ['removed', 'replaced'], true)) {
                $before += $unit * $qty;
            }
            if ($it['ori_PickStatus'] === 'unavailable' && isset($drafts[$iid])) {
                $d = $drafts[$iid];
                $a = self::subAmounts($db, $sid, $it, (int) $d['oad_ProductID']);
                $db->exec('UPDATE web_order_adjustments SET oad_UnitPrice = ?, oad_AmountDelta = ? WHERE oad_ID = ?', [$a['unit'], $a['delta'], $d['oad_ID']]);
                $after += $a['unit'] * $qty;
            } elseif ($it['ori_PickStatus'] === 'unavailable') {
                $rows[] = ['type' => 'removed', 'reason' => 'unavailable', 'pid' => $it['ori_ProductID'], 'item' => $iid, 'before' => $qty, 'after' => 0,
                    'unit' => $unit, 'delta' => -round($unit * $qty, 2)];
            } elseif ($it['ori_PickStatus'] === 'picked' && $it['ori_QuantityConfirmed'] !== null && (int) $it['ori_QuantityConfirmed'] < $qty) {
                $c = (int) $it['ori_QuantityConfirmed'];
                $rows[] = ['type' => 'quantity_changed', 'reason' => 'unavailable', 'pid' => $it['ori_ProductID'], 'item' => $iid, 'before' => $qty, 'after' => $c,
                    'unit' => $unit, 'delta' => -round($unit * ($qty - $c), 2)];
            }
            $after += $it['ori_PickStatus'] === 'unavailable' ? 0.0 : dtl_line_amount($it);
        }
        if (!$rows && !$drafts) {
            throw new CmsError(409, 'No hay cambios que enviar.');
        }

        $och = $db->insert("INSERT INTO web_order_changes (och_OrderID, och_Token, och_ProposedByStaffID, och_Channel, och_Status, och_TotalBefore, och_TotalAfter, och_DateExpires)
            VALUES (?, ?, ?, 'whatsapp_link', 'pending', ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))",
            [$oid, bin2hex(random_bytes(16)), self::staffId(), round($before + (float) $o['ord_DeliveryFee'], 2), round($after + (float) $o['ord_DeliveryFee'], 2)]);
        foreach ($rows as $r) {
            $db->exec("INSERT INTO web_order_adjustments (oad_OrderID, oad_OrderItemID, oad_ProductID, oad_ProductName, oad_AdjustmentType, oad_InitiatedBy, oad_Reason,
                oad_QuantityBefore, oad_QuantityAfter, oad_UnitPrice, oad_AmountDelta, oad_Status, oad_OrderChangeID, oad_StaffID)
                VALUES (?, ?, ?, (SELECT prd_Name FROM web_products WHERE prd_ID = ?), ?, 'store', ?, ?, ?, ?, ?, 'proposed', ?, ?)",
                [$oid, $r['item'], $r['pid'], $r['pid'], $r['type'], $r['reason'], $r['before'], $r['after'], $r['unit'], $r['delta'], $och, self::staffId()]);
        }
        $db->exec("UPDATE web_order_adjustments SET oad_OrderChangeID = ? WHERE oad_OrderID = ? AND oad_Status = 'proposed' AND oad_OrderChangeID IS NULL", [$och, $oid]);
        return $och;
    }

    /**
     * order_items: picks, confirmed quantities and substitutes on an accepted order.
     * Each entry is saved at once: { id, pick?: ok|miss|null, qty?, sub?: sku|null }. A reload shows the same state.
     */
    public static function saveItems(DtlSql $db, int $sid, array $b): void
    {
        $oid = (int) ($b['orderId'] ?? 0);
        self::tx($db, function () use ($db, $sid, $oid, $b) {
            $o = CmsOrdersController::lock($db, $oid, $sid);
            if ($o['ord_Status'] !== 'ACCEPTED') {
                throw new CmsError(409, 'Solo se revisan productos de pedidos en preparación.');
            }
            foreach ((array) ($b['items'] ?? []) as $it) {
                $row = $db->one('SELECT * FROM web_order_items WHERE ori_ID = ? AND ori_OrderID = ?', [(int) ($it['id'] ?? 0), $oid]);
                if (!$row) {
                    throw new CmsError(400, 'Producto no pertenece al pedido.');
                }
                if (array_key_exists('pick', $it)) {
                    $pick = $it['pick'];
                    $ordered = (int) $row['ori_Quantity'];
                    if ($pick === 'ok') {
                        $qty = isset($it['qty']) ? max(1, min($ordered, (int) $it['qty'])) : $ordered;
                        $db->exec("UPDATE web_order_items SET ori_PickStatus = 'picked', ori_QuantityConfirmed = ? WHERE ori_ID = ?", [$qty, $row['ori_ID']]);
                        self::subDrop($db, (int) $row['ori_ID']);
                    } elseif ($pick === 'miss') {
                        $db->exec("UPDATE web_order_items SET ori_PickStatus = 'unavailable', ori_QuantityConfirmed = 0 WHERE ori_ID = ?", [$row['ori_ID']]);
                    } else {
                        $db->exec("UPDATE web_order_items SET ori_PickStatus = 'pending', ori_QuantityConfirmed = NULL WHERE ori_ID = ?", [$row['ori_ID']]);
                        self::subDrop($db, (int) $row['ori_ID']);
                    }
                    $row = $db->one('SELECT * FROM web_order_items WHERE ori_ID = ?', [$row['ori_ID']]);
                }
                if (array_key_exists('sub', $it)) {
                    if ($row['ori_PickStatus'] !== 'unavailable') {
                        throw new CmsError(409, 'Marca el producto como no disponible antes de elegir un reemplazo.');
                    }
                    $sku = trim((string) ($it['sub'] ?? ''));
                    if ($sku === '') {
                        self::subDrop($db, (int) $row['ori_ID']);
                    } else {
                        self::subSave($db, $sid, $row, $sku);
                    }
                }
            }
            dtl_order_recalc($db, $oid);
        });
    }
}
