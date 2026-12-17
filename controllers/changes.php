<?php
// Version 1.0.0
//
// The one implementation of an order change proposal ("och") and how it is answered.
// Ported from api/_changes.php (D' Todo Listo). Used by controllers/storefront.php (the
// customer answers the link) and, later, by the CMS (staff answers by phone).
// Schema: db/schema.sql (web_order_changes, web_order_adjustments, web_order_items,
// web_orders, web_order_status_events).
//
// Public functions:
//   dtl_change_resolve(DtlSql $db, int $ochId, bool $approve, string $note, string $by): array
//       $by = 'customer' | 'staff' | 'staff:<staffId>'. Throws DtlChangeError (409/404/400) when refused.
//   dtl_change_for_order(DtlSql $db, int $orderId): ?array     pending, unexpired proposal with its adjustments
//   dtl_change_id_by_token(DtlSql $db, string $token): ?int    och id for the answer link token
//   dtl_change_expire(DtlSql $db, int $ochId): void            closes an expired pending proposal (staff path)
//   dtl_line_amount(array $item): float                        line amount used for order totals
//   dtl_order_recalc(DtlSql $db, int $orderId): void           line totals and order totals from the lines
//
// Port notes: the PDO handle became DtlSql (controllers/sql.php). Statements, rules,
// messages and status codes are unchanged. Error type unchanged: DtlChangeError
// (no framework naming rule requires a rename).

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/sql.php';

/** Refusal with an HTTP status and a Spanish message. */
final class DtlChangeError extends RuntimeException
{
    public function __construct(public int $status, string $msg)
    {
        parent::__construct($msg);
    }
}

function dtl_change_one(DtlSql $db, string $sql, array $p = []): ?array
{
    return $db->one($sql, $p);
}

function dtl_change_rows(DtlSql $db, string $sql, array $p = []): array
{
    return $db->all($sql, $p);
}

function dtl_change_run(DtlSql $db, string $sql, array $p = []): int
{
    return $db->exec($sql, $p);
}

function dtl_change_ins(DtlSql $db, string $sql, array $p = []): int
{
    return $db->insert($sql, $p);
}

/** Runs $fn in a transaction, or joins the caller's one. Any throwable rolls back what this call started. */
function dtl_change_tx(DtlSql $db, callable $fn): mixed
{
    $own = !$db->inTransaction();
    if ($own) {
        $db->begin();
    }
    try {
        $r = $fn();
        if ($own) {
            $db->commit();
        }
        return $r;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->rollback();
        }
        throw $e;
    }
}

/** Amount a line adds to the order total: 0 when removed, replaced or unavailable. */
function dtl_line_amount(array $it): float
{
    if (in_array($it['ori_PickStatus'], ['removed', 'replaced', 'unavailable'], true)) {
        return 0.0;
    }
    $qty = (int) ($it['ori_QuantityConfirmed'] ?? $it['ori_Quantity'] ?? 1);
    return round(((float) $it['ori_UnitPrice'] + (float) $it['ori_OptionsTotal']) * $qty, 2);
}

/** Recomputes every line total and the order subtotal and total from the lines. */
function dtl_order_recalc(DtlSql $db, int $oid): void
{
    $sub = 0.0;
    foreach (dtl_change_rows($db, 'SELECT * FROM web_order_items WHERE ori_OrderID = ?', [$oid]) as $it) {
        $line = dtl_line_amount($it);
        dtl_change_run($db, 'UPDATE web_order_items SET ori_LineTotal = ? WHERE ori_ID = ?', [$line, $it['ori_ID']]);
        $sub += $line;
    }
    $o = dtl_change_one($db, 'SELECT ord_DeliveryFee FROM web_orders WHERE ord_ID = ?', [$oid]);
    dtl_change_run($db, 'UPDATE web_orders SET ord_SubtotalFinal = ?, ord_TotalFinal = ? WHERE ord_ID = ?',
        [round($sub, 2), round($sub + (float) $o['ord_DeliveryFee'], 2), $oid]);
}

/** Parses the answering party: 'customer', 'staff' or 'staff:<id>'. */
function dtl_change_who(string $by, ?array $order): array
{
    if ($by === 'customer') {
        return ['type' => 'customer', 'staffId' => null, 'customerId' => $order ? (int) $order['ord_CustomerID'] : null];
    }
    if (preg_match('/^staff(?::(\d+))?$/', $by, $m)) {
        return ['type' => 'staff', 'staffId' => isset($m[1]) ? (int) $m[1] : null, 'customerId' => null];
    }
    throw new DtlChangeError(400, 'Quién responde el cambio no es válido.');
}

/** Locks the order, then the proposal (same order everywhere, to avoid deadlocks). Returns [order, proposal]. */
function dtl_change_lock(DtlSql $db, int $ochId): array
{
    $head = dtl_change_one($db, 'SELECT och_OrderID FROM web_order_changes WHERE och_ID = ?', [$ochId]);
    if (!$head) {
        throw new DtlChangeError(404, 'Propuesta de cambios no encontrada.');
    }
    $o = dtl_change_one($db, 'SELECT * FROM web_orders WHERE ord_ID = ? FOR UPDATE', [(int) $head['och_OrderID']]);
    $och = dtl_change_one($db, 'SELECT *, (och_DateExpires IS NOT NULL AND och_DateExpires <= NOW()) AS is_expired
        FROM web_order_changes WHERE och_ID = ? FOR UPDATE', [$ochId]);
    return [$o, $och];
}

/** Applies the accepted adjustments to the order lines (same rules as the CMS always used). */
function dtl_change_apply(DtlSql $db, array $och, array $adjs): void
{
    $oid = (int) $och['och_OrderID'];
    foreach ($adjs as $a) {
        if ($a['oad_AdjustmentType'] === 'quantity_changed') {
            // The store's count is already on the line. The agreed quantity becomes the ordered quantity
            // (so it is not proposed again); the adjustment keeps the quantity the customer first asked for.
            dtl_change_run($db, 'UPDATE web_order_items SET ori_Quantity = ?, ori_QuantityConfirmed = ? WHERE ori_ID = ?',
                [$a['oad_QuantityAfter'], $a['oad_QuantityAfter'], $a['oad_OrderItemID']]);
        } elseif ($a['oad_AdjustmentType'] === 'removed') {
            dtl_change_run($db, "UPDATE web_order_items SET ori_PickStatus = 'removed' WHERE ori_ID = ?", [$a['oad_OrderItemID']]);
        } else {
            $orig = dtl_change_one($db, 'SELECT * FROM web_order_items WHERE ori_ID = ? AND ori_OrderID = ?', [$a['oad_OrderItemID'], $oid]);
            if (!$orig) {
                continue;
            }
            dtl_change_run($db, "UPDATE web_order_items SET ori_PickStatus = 'replaced' WHERE ori_ID = ?", [$orig['ori_ID']]);
            $name = dtl_change_one($db, 'SELECT prd_Name FROM web_products WHERE prd_ID = ?', [$a['oad_ProductID']])['prd_Name'] ?? $a['oad_ProductName'];
            $newId = dtl_change_ins($db, "INSERT INTO web_order_items (ori_OrderID, ori_ProductID, ori_ProductName, ori_Quantity, ori_QuantityConfirmed, ori_UnitBasePrice,
                ori_UnitPrice, ori_OptionsTotal, ori_DiscountAmount, ori_LineTotal, ori_PickStatus, ori_ReplacesOrderItemID, ori_IsAddedByStaff, ori_OrderChangeID)
                VALUES (?,?,?,?,?,?,?,0,0,0,'picked',?,0,?)",
                [$oid, $a['oad_ProductID'], $name, $orig['ori_Quantity'], $orig['ori_Quantity'], $a['oad_UnitPrice'], $a['oad_UnitPrice'], $orig['ori_ID'], $och['och_ID']]);
            dtl_change_run($db, 'UPDATE web_order_adjustments SET oad_OrderItemID = ? WHERE oad_ID = ?', [$newId, $a['oad_ID']]);
        }
        dtl_change_run($db, "UPDATE web_order_adjustments SET oad_Status = 'applied' WHERE oad_ID = ?", [$a['oad_ID']]);
    }
    dtl_order_recalc($db, $oid);
}

/**
 * Answers a pending proposal. Accept applies its adjustments; reject marks them rejected and restores nothing.
 * Either way the order goes back to ACCEPTED with a status event naming who answered.
 */
function dtl_change_resolve(DtlSql $db, int $ochId, bool $approve, string $note, string $by): array
{
    return dtl_change_tx($db, function () use ($db, $ochId, $approve, $note, $by) {
        [$o, $och] = dtl_change_lock($db, $ochId);
        if (!$och) {
            throw new DtlChangeError(404, 'Propuesta de cambios no encontrada.');
        }
        if ($och['och_Status'] !== 'pending') {
            throw new DtlChangeError(409, 'Esta propuesta ya fue respondida.');
        }
        if ((int) $och['is_expired'] === 1) {
            throw new DtlChangeError(409, 'Esta propuesta venció. La tienda debe enviar los cambios de nuevo.');
        }
        if ($o['ord_Status'] !== 'AWAITING_CUSTOMER') {
            throw new DtlChangeError(409, 'El pedido ya no está esperando respuesta sobre los cambios.');
        }
        $who = dtl_change_who($by, $o);
        $note = trim($note);
        $fromCustomer = $who['type'] === 'customer';
        $defNote = $fromCustomer
            ? ($approve ? 'El cliente aprobó los cambios' : 'El cliente rechazó los cambios')
            : ($approve ? 'Cambios aprobados por teléfono' : 'Cambios rechazados por teléfono · llámale para acordar');

        dtl_change_run($db, "UPDATE web_order_changes SET och_Status = ?, och_DateResponded = NOW(), och_Notes = ? WHERE och_ID = ?",
            [$approve ? 'accepted' : 'rejected', $note !== '' ? $note : $defNote, $ochId]);
        $adjs = dtl_change_rows($db, "SELECT * FROM web_order_adjustments WHERE oad_OrderChangeID = ? AND oad_Status = 'proposed' ORDER BY oad_ID", [$ochId]);
        if ($approve) {
            dtl_change_apply($db, $och, $adjs);
        } else {
            dtl_change_run($db, "UPDATE web_order_adjustments SET oad_Status = 'rejected' WHERE oad_OrderChangeID = ? AND oad_Status = 'proposed'", [$ochId]);
            dtl_order_recalc($db, (int) $och['och_OrderID']);
        }
        dtl_change_run($db, "UPDATE web_orders SET ord_Status = 'ACCEPTED' WHERE ord_ID = ?", [$o['ord_ID']]);
        dtl_change_run($db, "INSERT INTO web_order_status_events (ose_OrderID, ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_StaffID, ose_CustomerID, ose_Note)
            VALUES (?, 'AWAITING_CUSTOMER', 'ACCEPTED', ?, ?, ?, ?)",
            [$o['ord_ID'], $who['type'], $who['staffId'], $who['customerId'], $note !== '' ? $defNote . ' · ' . $note : $defNote]);

        return ['ok' => true, 'orderId' => (int) $o['ord_ID'], 'status' => $approve ? 'accepted' : 'rejected'];
    });
}

/** Closes a pending proposal whose time ran out. Nothing is applied; substitutions return to draft so staff can resend. */
function dtl_change_expire(DtlSql $db, int $ochId): void
{
    dtl_change_tx($db, function () use ($db, $ochId) {
        [$o, $och] = dtl_change_lock($db, $ochId);
        if (!$och || $och['och_Status'] !== 'pending' || (int) $och['is_expired'] !== 1) {
            return;
        }
        dtl_change_run($db, "UPDATE web_order_changes SET och_Status = 'expired', och_DateResponded = NOW(), och_Notes = 'Venció sin respuesta' WHERE och_ID = ?", [$ochId]);
        $adjs = dtl_change_rows($db, "SELECT * FROM web_order_adjustments WHERE oad_OrderChangeID = ? AND oad_Status = 'proposed'", [$ochId]);
        dtl_change_run($db, "UPDATE web_order_adjustments SET oad_Status = 'rejected' WHERE oad_OrderChangeID = ? AND oad_Status = 'proposed'", [$ochId]);
        foreach ($adjs as $a) {
            if ($a['oad_Reason'] === 'substitution') {
                dtl_change_ins($db, "INSERT INTO web_order_adjustments (oad_OrderID, oad_OrderItemID, oad_ProductID, oad_ProductName, oad_AdjustmentType,
                    oad_InitiatedBy, oad_Reason, oad_QuantityBefore, oad_QuantityAfter, oad_UnitPrice, oad_AmountDelta, oad_Status, oad_StaffID, oad_Note)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,'proposed',?,?)",
                    [$a['oad_OrderID'], $a['oad_OrderItemID'], $a['oad_ProductID'], $a['oad_ProductName'], $a['oad_AdjustmentType'],
                        $a['oad_InitiatedBy'], $a['oad_Reason'], $a['oad_QuantityBefore'], $a['oad_QuantityAfter'], $a['oad_UnitPrice'],
                        $a['oad_AmountDelta'], $a['oad_StaffID'], 'Copia de la propuesta vencida']);
            }
        }
        dtl_order_recalc($db, (int) $o['ord_ID']);
        dtl_change_run($db, "UPDATE web_orders SET ord_Status = 'ACCEPTED' WHERE ord_ID = ?", [$o['ord_ID']]);
        dtl_change_run($db, "INSERT INTO web_order_status_events (ose_OrderID, ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_Note)
            VALUES (?, 'AWAITING_CUSTOMER', 'ACCEPTED', 'system', 'La propuesta de cambios venció sin respuesta')", [$o['ord_ID']]);
    });
}

/** The pending, unexpired proposal of an order with its proposed adjustments, or null. */
function dtl_change_for_order(DtlSql $db, int $orderId): ?array
{
    $c = dtl_change_one($db, "SELECT *, (och_DateExpires IS NOT NULL AND och_DateExpires <= NOW()) AS is_expired
        FROM web_order_changes WHERE och_OrderID = ? AND och_Status = 'pending' ORDER BY och_ID DESC LIMIT 1", [$orderId]);
    if (!$c || (int) $c['is_expired'] === 1) {
        return null;
    }
    $adjs = [];
    foreach (dtl_change_rows($db, "SELECT oad.*, p.prd_Sku FROM web_order_adjustments oad LEFT JOIN web_products p ON p.prd_ID = oad.oad_ProductID
        WHERE oad.oad_OrderChangeID = ? AND oad.oad_Status = 'proposed' ORDER BY oad.oad_ID", [(int) $c['och_ID']]) as $a) {
        $adjs[] = [
            'type' => $a['oad_AdjustmentType'], 'reason' => $a['oad_Reason'],
            'orderItemId' => $a['oad_OrderItemID'] !== null ? (int) $a['oad_OrderItemID'] : null,
            'productId' => $a['prd_Sku'], 'productName' => $a['oad_ProductName'],
            'qtyBefore' => $a['oad_QuantityBefore'] !== null ? (int) $a['oad_QuantityBefore'] : null,
            'qtyAfter' => $a['oad_QuantityAfter'] !== null ? (int) $a['oad_QuantityAfter'] : null,
            'unitPrice' => $a['oad_UnitPrice'] !== null ? (float) $a['oad_UnitPrice'] : null,
            'amountDelta' => $a['oad_AmountDelta'] !== null ? (float) $a['oad_AmountDelta'] : null,
        ];
    }
    return [
        'id' => (int) $c['och_ID'], 'token' => $c['och_Token'], 'status' => 'pending', 'notes' => $c['och_Notes'],
        'totalBefore' => $c['och_TotalBefore'] !== null ? (float) $c['och_TotalBefore'] : null,
        'totalAfter' => $c['och_TotalAfter'] !== null ? (float) $c['och_TotalAfter'] : null,
        'proposedAt' => $c['och_DateCreated'], 'expiresAt' => $c['och_DateExpires'],
        'adjustments' => $adjs,
    ];
}

/** The proposal id behind an answer-link token, or null. Expired or answered proposals are still found. */
function dtl_change_id_by_token(DtlSql $db, string $token): ?int
{
    if (!preg_match('/^[a-f0-9]{16,64}$/i', $token)) {
        return null;
    }
    $r = dtl_change_one($db, 'SELECT och_ID FROM web_order_changes WHERE och_Token = ?', [$token]);
    return $r ? (int) $r['och_ID'] : null;
}
