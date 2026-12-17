<?php
// Version 1.0.0
//
// Orders and the availability sweep of the store-staff CMS ("Gestion"), ported from api/cms.php
// (the live prototype): the order list of a day, the order status actions (accept, reject, cancel,
// ready, dispatch, finish, receipt, send_changes, approve or reject changes), and today's availability sweep.
// Business rules, messages and JSON keys are the prototype's. Picks and change proposals are in
// cms-orders-items.php (CmsOrderItems).
//
// Routes (routes.php, private: each needs a routePolicy entry), replacing ?action= on the old file.
// Every write answers {ok, warnings, data} where data is the store's bootstrap (CmsReadController::bootstrapData).
//   POST::cms/orders/:id/status    orderStatus($id)   old POST ?action=order_status (body: action, reasonCode, note, driverId; store in body or ?store=)
//   POST::cms/orders/:id/items     orderItems($id)    old POST ?action=order_items  (body: items[])
//   POST::cms/sweep/start          sweepStart()       old POST ?action=sweep, op=start
//   POST::cms/sweep/mark           sweepMark()        old POST ?action=sweep, op=mark (body: key, available)
//   POST::cms/sweep/finish         sweepFinish()      old POST ?action=sweep, op=finish
//
// Order of checks in each write: signed-in staff (401), body (400), store (400 / 404), store access (403), then the work.
// Public static helpers: CmsOrdersController::listFor(DtlSql, sid, day) (old cms_orders),
// CmsOrdersController::lock(), event(), freeDriver(), status(), and the sweep helpers.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/cms-base.php';
require_once __DIR__ . '/cms-read.php';
require_once __DIR__ . '/cms-orders-items.php';

class CmsOrdersController extends CmsBase
{
    /** Order event text for the order log. */
    const EVENT_TXT = [
        'PLACED' => 'Pedido recibido desde la tienda en línea', 'AWAITING_CUSTOMER' => 'Cambios enviados al cliente',
        'READY_FOR_PICKUP' => 'Listo para recoger', 'OUT_FOR_DELIVERY' => 'Despachado', 'DELIVERED' => 'Entregado',
        'PICKED_UP' => 'Recogido en tienda', 'REJECTED' => 'Rechazado', 'CANCELLED' => 'Cancelado',
    ];

    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** POST cms/orders/:id/status: accept, reject, cancel, ready, dispatch, finish, receipt, send_changes, approve_changes, reject_changes. */
    public function orderStatus($id)
    {
        return $this->respond(function () use ($id) {
            return self::write((int) $id, function (DtlSql $db, int $sid, array $b): array {
                $notice = self::status($db, $sid, $b);
                return $notice !== null ? [$notice] : [];
            });
        });
    }

    /** POST cms/orders/:id/items: picks, confirmed quantities and substitutes on an accepted order. */
    public function orderItems($id)
    {
        return $this->respond(function () use ($id) {
            return self::write((int) $id, function (DtlSql $db, int $sid, array $b): array {
                CmsOrderItems::saveItems($db, $sid, $b);
                return [];
            });
        });
    }

    /** POST cms/sweep/start: creates today's sweep for the store when it does not exist yet. */
    public function sweepStart()
    {
        return $this->respond(function () {
            return self::write(null, function (DtlSql $db, int $sid): array {
                self::tx($db, fn() => self::ensureSweep($db, $sid));
                return [];
            });
        });
    }

    /** POST cms/sweep/mark: body { key: 'p:<sku>' | 'o:<optionId>', available: true | false | null }. */
    public function sweepMark()
    {
        return $this->respond(function () {
            return self::write(null, function (DtlSql $db, int $sid, array $b): array {
                self::markSweep($db, $sid, $b);
                return [];
            });
        });
    }

    /** POST cms/sweep/finish: closes today's sweep and stores its counts. */
    public function sweepFinish()
    {
        return $this->respond(function () {
            return self::write(null, function (DtlSql $db, int $sid): array {
                self::finishSweep($db, $sid);
                return [];
            });
        });
    }

    /**
     * The frame of every write route: signed-in staff (401), JSON body (400), store (400 / 404),
     * store access (403), then $work. Answers {ok, warnings, data} with the store's bootstrap as data.
     * $orderId, when given, is put in the body as 'orderId' (the key the old actions read).
     */
    private static function write(?int $orderId, callable $work): AppResponse
    {
        $me = self::staff();
        $body = self::input();
        if ($orderId !== null) {
            $body['orderId'] = $orderId;
        }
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
     * Order list (old cms_orders): today's orders and the ones still open
     * ==================================================================== */

    /** Orders of the store for one day, plus the open ones of any day. Shape used by the screen. */
    public static function listFor(DtlSql $db, int $sid, string $day): array
    {
        $list = $db->all("SELECT * FROM web_orders WHERE ord_StoreID = ? AND (DATE(ord_DateCreated) = ?
            OR ord_Status IN ('PLACED','ACCEPTED','AWAITING_CUSTOMER','READY_FOR_PICKUP','OUT_FOR_DELIVERY'))
            ORDER BY ord_DateCreated, ord_ID", [$sid, $day]);
        if (!$list) {
            return [];
        }
        $ids = implode(',', array_map(fn($o) => (int) $o['ord_ID'], $list));
        $items = $db->all("SELECT oi.*, p.prd_Sku FROM web_order_items oi JOIN web_products p ON p.prd_ID = oi.ori_ProductID
            WHERE oi.ori_OrderID IN ($ids) ORDER BY oi.ori_ID");
        $itemById = [];
        foreach ($items as $it) {
            $itemById[(int) $it['ori_ID']] = $it;
        }
        $iids = implode(',', array_map('intval', array_keys($itemById)) ?: ['0']);
        $optsBy = [];
        foreach ($db->all("SELECT oio.oio_OrderItemID, oio.oio_OptionID, opt.opt_OptionGroupID FROM web_order_item_options oio
            LEFT JOIN web_options opt ON opt.opt_ID = oio.oio_OptionID WHERE oio.oio_OrderItemID IN ($iids)") as $o) {
            if ($o['oio_OptionID'] !== null) {
                $optsBy[(int) $o['oio_OrderItemID']][(string) $o['opt_OptionGroupID']][] = (string) $o['oio_OptionID'];
            }
        }
        $adjs = $db->all("SELECT oad.*, p.prd_Sku FROM web_order_adjustments oad LEFT JOIN web_products p ON p.prd_ID = oad.oad_ProductID
            WHERE oad.oad_OrderID IN ($ids) ORDER BY oad.oad_ID");
        // Substitutions on unavailable lines: draft (not sent yet) or part of the sent proposal.
        $subByItem = [];
        foreach ($adjs as $a) {
            if ($a['oad_Reason'] === 'substitution' && $a['oad_Status'] === 'proposed' && $a['oad_OrderItemID'] !== null) {
                $subByItem[(int) $a['oad_OrderItemID']] = [$a['prd_Sku'], $a['oad_OrderChangeID'] !== null, (int) $a['oad_ProductID']];
            }
        }
        $evs = $db->all("SELECT * FROM web_order_status_events WHERE ose_OrderID IN ($ids) ORDER BY ose_DateCreated, ose_ID");
        $crs = [];
        foreach ($db->all('SELECT crs_ID, crs_Code FROM web_cancellation_reasons') as $r) {
            $crs[(int) $r['crs_ID']] = $r;
        }
        $names = self::staffNames($db);
        $adjsBy = [];
        foreach ($adjs as $a) {
            $adjsBy[(int) $a['oad_OrderID']][] = $a;
        }
        $evsBy = [];
        foreach ($evs as $e) {
            $evsBy[(int) $e['ose_OrderID']][] = $e;
        }
        $itemsBy = [];
        foreach ($items as $it) {
            $itemsBy[(int) $it['ori_OrderID']][] = $it;
        }

        $out = [];
        foreach ($list as $o) {
            $oid = (int) $o['ord_ID'];
            $method = ['delivery_now' => 'now', 'delivery_scheduled' => 'later', 'pickup' => 'pickup'][$o['ord_FulfilmentType']] ?? 'now';
            $slot = null;
            if ($method === 'later' && $o['ord_DateScheduledStart']) {
                $d = self::day($o['ord_DateScheduledStart']) === $day ? 'Hoy' : substr($o['ord_DateScheduledStart'], 8, 2) . '/' . substr($o['ord_DateScheduledStart'], 5, 2);
                $slot = $d . ' ' . substr($o['ord_DateScheduledStart'], 11, 5) . '–' . substr((string) $o['ord_DateScheduledEnd'], 11, 5);
            }
            $phone = preg_replace('/^\+502/', '', (string) $o['ord_CustomerPhone']);
            if (preg_match('/^\d{8}$/', $phone)) {
                $phone = substr($phone, 0, 4) . ' ' . substr($phone, 4);
            }
            $lines = [];
            $sub = 0.0;
            $n = 0;
            foreach ($itemsBy[$oid] ?? [] as $it) {
                $iid = (int) $it['ori_ID'];
                if ($it['ori_PickStatus'] === 'replaced') {
                    continue;
                }
                $pick = ['picked' => 'ok', 'unavailable' => 'miss'][$it['ori_PickStatus']] ?? null;
                $ordered = (int) $it['ori_Quantity'];
                $confirmed = $it['ori_QuantityConfirmed'] !== null ? (int) $it['ori_QuantityConfirmed'] : null;
                $line = [
                    'id' => $iid, 'pid' => $it['prd_Sku'], 'qty' => $ordered,
                    'up' => round((float) $it['ori_UnitPrice'] + (float) $it['ori_OptionsTotal'], 2),
                    'opts' => (object) ($optsBy[$iid] ?? []), 'note' => $it['ori_SpecialInstructions'] ?? '',
                    'pick' => $pick, 'removed' => $it['ori_PickStatus'] === 'removed',
                    'added' => (bool) $it['ori_IsAddedByStaff'], 'replaced' => $it['ori_ReplacesOrderItemID'] !== null,
                ];
                if ($line['replaced']) {
                    $orig = $itemById[(int) $it['ori_ReplacesOrderItemID']] ?? null;
                    $line['origPid'] = $orig ? $orig['prd_Sku'] : null;
                }
                if ($pick === 'ok' && $confirmed !== null && $confirmed !== $ordered) {
                    $line['adj'] = $confirmed;
                }
                if (isset($subByItem[$iid])) {
                    [$line['sub'], $line['subSent']] = $subByItem[$iid];
                }
                $lines[] = $line;
                $sub += dtl_line_amount($it);
                // Unsent substitute draft: counted at the price send_changes would give it, so the total shown
                // before sending is the one the proposal gets (server och_TotalAfter).
                if ($it['ori_PickStatus'] === 'unavailable' && isset($subByItem[$iid]) && !$subByItem[$iid][1]) {
                    $sub += CmsOrderItems::subAmounts($db, $sid, $it, $subByItem[$iid][2])['unit'] * $ordered;
                }
                if (!$line['removed'] && $pick !== 'miss') {
                    $n += $confirmed ?? $ordered;
                }
            }
            $ship = (float) $o['ord_DeliveryFee'];
            $origSub = (float) ($o['ord_SubtotalOriginal'] ?? 0);
            $adj = [];
            foreach ($adjsBy[$oid] ?? [] as $a) {
                if ($a['oad_Status'] === 'proposed' && $a['oad_OrderChangeID'] === null) {
                    continue; // draft substitution, not sent yet: shown on its line only
                }
                $base = ['t' => self::ms($a['oad_DateCreated']), 'pid' => $a['prd_Sku'], 'who' => $names[(int) $a['oad_StaffID']] ?? '',
                    'by' => $a['oad_InitiatedBy'] === 'customer' ? 'customer' : 'store', 'status' => $a['oad_Status'],
                    'delta' => (float) $a['oad_AmountDelta'], 'note' => $a['oad_Note'] ?? '', 'qty' => (int) $a['oad_QuantityBefore']];
                if ($a['oad_AdjustmentType'] === 'quantity_changed') {
                    $adj[] = $base + ['kind' => 'quantity', 'from' => (int) $a['oad_QuantityBefore'], 'to' => (int) $a['oad_QuantityAfter']];
                } elseif ($a['oad_AdjustmentType'] === 'removed') {
                    $adj[] = $base + ['kind' => 'removed'];
                } elseif ($a['oad_Reason'] === 'substitution') {
                    $adj[] = $base + ['kind' => 'replaced', 'sub' => $a['prd_Sku']];
                } else {
                    $adj[] = $base + ['kind' => 'added', 'to' => (int) $a['oad_QuantityAfter']];
                }
            }
            $log = [];
            foreach ($evsBy[$oid] ?? [] as $e) {
                $who = $e['ose_StaffID'] ? ($names[(int) $e['ose_StaffID']] ?? 'Personal') : 'Cliente';
                $txt = $e['ose_ToStatus'] === 'ACCEPTED' ? "Aceptado por $who" : (self::EVENT_TXT[$e['ose_ToStatus']] ?? (string) $e['ose_ToStatus']);
                if ($e['ose_Note']) {
                    $txt .= ' · ' . $e['ose_Note'];
                }
                $log[] = ['t' => self::ms($e['ose_DateCreated']), 'msg' => $txt];
            }
            if ($o['ord_DateReceiptSent']) {
                $log[] = ['t' => self::ms($o['ord_DateReceiptSent']), 'msg' => 'Recibo enviado por ' . ($names[(int) $o['ord_ReceiptSentByStaffID']] ?? 'Personal')];
            }
            usort($log, fn($a, $b) => $a['t'] <=> $b['t']);
            $card = $o['ord_PaymentMethod'] === 'card';
            $obj = [
                'id' => $o['ord_OrderNumber'], 'dbId' => $oid, 'store' => (string) $sid,
                'created' => self::ms($o['ord_DateCreated']), 'name' => $o['ord_CustomerName'] ?? '', 'phone' => $phone,
                'email' => $o['ord_CustomerEmail'] ?: null, 'method' => $method, 'slot' => $slot,
                'address' => $o['ord_AddressText'] ?? '', 'building' => $o['ord_BuildingName'] ?? null,
                'calle' => $o['ord_Calle'] !== null ? (int) $o['ord_Calle'] : null, 'av' => $o['ord_Avenida'] !== null ? (int) $o['ord_Avenida'] : null,
                'ref' => $o['ord_Reference'] ?? '', 'notes' => $o['ord_SpecialInstructions'] ?? '',
                'status' => self::UI_STATUS[$o['ord_Status']] ?? 'new',
                'pay' => $card ? ['method' => 'card', 'card' => $o['ord_CardType'] === 'amex' ? 'amex' : 'visa']
                    : ['method' => 'cash', 'changeFor' => self::f($o['ord_CashChangeFor'])],
                'inv' => ['nit' => $o['ord_InvoiceNit'] ?: 'CF', 'name' => $o['ord_InvoiceName'] ?? '', 'addr' => $o['ord_InvoiceAddress'] ?? ''],
                'wa' => self::ms($o['ord_DateConfirmationSent']), 'receipt' => self::ms($o['ord_DateReceiptSent']),
                'below' => (bool) $o['ord_IsBelowDeliveryMin'],
                'items' => $lines, 'adj' => $adj, 'log' => $log,
                'totals' => ['orig' => round($origSub + $ship, 2), 'sub' => round($sub, 2), 'ship' => $ship, 'total' => round($sub + $ship, 2), 'n' => $n],
            ];
            if ($o['ord_DriverStaffID']) {
                $obj['driver'] = (string) $o['ord_DriverStaffID'];
            }
            // Proposal waiting for the customer: the answer link goes to the storefront tracking page.
            $obj['change'] = null;
            if ($o['ord_Status'] === 'AWAITING_CUSTOMER' && ($chg = dtl_change_for_order($db, $oid))) {
                $obj['change'] = [
                    'id' => $chg['id'], 'link' => self::trackUrl((string) $o['ord_UUID'], (string) $chg['token']),
                    'before' => $chg['totalBefore'], 'after' => $chg['totalAfter'],
                    'sent' => self::ms($chg['proposedAt']), 'expires' => self::ms($chg['expiresAt']),
                ];
            }
            if (in_array($o['ord_Status'], ['REJECTED', 'CANCELLED'], true)) {
                $c = $o['ord_CancellationReasonID'] ? ($crs[(int) $o['ord_CancellationReasonID']] ?? null) : null;
                $obj['cancel'] = [
                    'by' => $o['ord_CancelledByType'] === 'customer' ? 'customer' : 'staff',
                    'who' => $names[(int) $o['ord_CancelledByStaffID']] ?? '',
                    'code' => $c ? $c['crs_Code'] : '', 'note' => $o['ord_CancellationNote'] ?? '',
                    't' => self::ms($o['ord_DateCancelled']), 'from' => self::UI_STATUS[$o['ord_CancelledFromStatus']] ?? 'new',
                ];
            }
            $out[] = $obj;
        }
        return $out;
    }

    /* ====================================================================
     * Order helpers
     * ==================================================================== */

    /** Locks one order of the store (FOR UPDATE). 404 when it is not in this store. */
    public static function lock(DtlSql $db, int $oid, int $sid): array
    {
        $o = $db->one('SELECT * FROM web_orders WHERE ord_ID = ? AND ord_StoreID = ? FOR UPDATE', [$oid, $sid]);
        if (!$o) {
            throw new CmsError(404, 'Pedido no encontrado en esta tienda.');
        }
        return $o;
    }

    /** Moves an order to a new status and writes its status event (by the signed-in staff member). */
    public static function event(DtlSql $db, array $o, string $to, string $note = ''): void
    {
        $db->exec('UPDATE web_orders SET ord_Status = ? WHERE ord_ID = ?', [$to, $o['ord_ID']]);
        $db->exec("INSERT INTO web_order_status_events (ose_OrderID, ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_StaffID, ose_Note) VALUES (?,?,?,'staff',?,?)",
            [$o['ord_ID'], $o['ord_Status'], $to, self::staffId(), $note !== '' ? $note : null]);
    }

    /** Frees the driver when the order they carried is done or cancelled. */
    public static function freeDriver(DtlSql $db, array $o): void
    {
        if ($o['ord_DriverStaffID']) {
            $db->exec("UPDATE sec_driver_statuses SET drv_Status = 'available', drv_CurrentOrderID = NULL WHERE drv_StaffID = ? AND drv_CurrentOrderID = ?",
                [$o['ord_DriverStaffID'], $o['ord_ID']]);
        }
    }

    /** Cancellation or rejection reason from the body: [row, note]. 400 when unknown or when a note is required and missing. */
    public static function reason(DtlSql $db, array $b): array
    {
        $code = (string) ($b['reasonCode'] ?? '');
        $r = $db->one("SELECT * FROM web_cancellation_reasons WHERE crs_Code = ? AND crs_AppliesTo IN ('staff','both') AND crs_IsActive = 1", [$code]);
        if (!$r) {
            throw new CmsError(400, 'Elige un motivo.');
        }
        $note = trim((string) ($b['note'] ?? ''));
        if ($r['crs_IsNoteRequired'] && $note === '') {
            throw new CmsError(400, 'Escribe una nota para “Otro motivo”.');
        }
        return [$r, $note];
    }

    /**
     * Order status actions (old cms_order_status). Returns a notice for the screen when something was closed
     * instead of changed (an expired proposal), else null.
     */
    public static function status(DtlSql $db, int $sid, array $b): ?string
    {
        $oid = (int) ($b['orderId'] ?? 0);
        $act = (string) ($b['action'] ?? '');
        $notice = null;
        self::tx($db, function () use ($db, $sid, $oid, $act, $b, &$notice) {
            $o = self::lock($db, $oid, $sid);
            $st = $o['ord_Status'];
            $pickup = $o['ord_FulfilmentType'] === 'pickup';
            $need = function (array $allowed, string $msg) use ($st): void {
                if (!in_array($st, $allowed, true)) {
                    throw new CmsError(409, $msg);
                }
            };
            switch ($act) {
                case 'accept':
                    $need(['PLACED'], 'Este pedido ya no está en “Nuevo”.');
                    $db->exec('UPDATE web_orders SET ord_DateAccepted = NOW(), ord_AcceptedByStaffID = ? WHERE ord_ID = ?', [self::staffId(), $oid]);
                    self::event($db, $o, 'ACCEPTED');
                    break;
                case 'reject':
                case 'cancel':
                    if ($act === 'reject') {
                        $need(['PLACED'], 'Solo se pueden rechazar pedidos nuevos.');
                    } else {
                        $need(['ACCEPTED', 'AWAITING_CUSTOMER', 'READY_FOR_PICKUP', 'OUT_FOR_DELIVERY'], 'Este pedido ya no se puede cancelar.');
                    }
                    [$r, $note] = self::reason($db, $b);
                    $db->exec("UPDATE web_orders SET ord_CancelledByType='staff', ord_CancelledByStaffID=?, ord_CancellationReasonID=?,
                        ord_CancellationNote=?, ord_CancelledFromStatus=?, ord_DateCancelled=NOW() WHERE ord_ID=?",
                        [self::staffId(), $r['crs_ID'], $note !== '' ? $note : null, $st, $oid]);
                    self::freeDriver($db, $o);
                    self::event($db, $o, $act === 'reject' ? 'REJECTED' : 'CANCELLED', $r['crs_Label'] . ($note !== '' ? ' · ' . $note : ''));
                    break;
                case 'ready':
                    if (!$pickup) {
                        throw new CmsError(409, 'Solo los pedidos para recoger se marcan listos aquí.');
                    }
                    $need(['ACCEPTED'], 'El pedido debe estar en preparación.');
                    $db->exec('UPDATE web_orders SET ord_DateReady = NOW() WHERE ord_ID = ?', [$oid]);
                    self::event($db, $o, 'READY_FOR_PICKUP');
                    break;
                case 'dispatch':
                    if ($pickup) {
                        throw new CmsError(409, 'Los pedidos para recoger no se despachan.');
                    }
                    $need(['ACCEPTED'], 'El pedido debe estar en preparación.');
                    if ($db->one("SELECT 1 FROM web_order_items WHERE ori_OrderID = ? AND ori_PickStatus = 'pending' AND ori_ReplacesOrderItemID IS NULL", [$oid])) {
                        throw new CmsError(409, 'Revisa todos los productos antes de despachar.');
                    }
                    $drv = (int) ($b['driverId'] ?? 0);
                    if (!$db->one("SELECT 1 FROM sec_staff_users u JOIN sec_staff_stores ss ON ss.sst_StaffID = u.stf_ID AND ss.sst_StoreID = ?
                        WHERE u.stf_ID = ? AND u.stf_Role = 'driver' AND u.stf_IsActive = 1", [$sid, $drv])) {
                        throw new CmsError(400, 'Elige un repartidor de esta tienda.');
                    }
                    $db->exec('UPDATE web_orders SET ord_DriverStaffID = ?, ord_DateDispatched = NOW() WHERE ord_ID = ?', [$drv, $oid]);
                    $db->exec("INSERT INTO sec_driver_statuses (drv_StaffID, drv_Status, drv_CurrentOrderID) VALUES (?,'on_delivery',?)
                        ON DUPLICATE KEY UPDATE drv_Status = 'on_delivery', drv_CurrentOrderID = ?", [$drv, $oid, $oid]);
                    self::event($db, $o, 'OUT_FOR_DELIVERY');
                    break;
                case 'finish':
                    if ($pickup) {
                        $need(['READY_FOR_PICKUP'], 'El pedido debe estar listo para recoger.');
                        $to = 'PICKED_UP';
                    } else {
                        $need(['OUT_FOR_DELIVERY'], 'El pedido debe estar en camino.');
                        $to = 'DELIVERED';
                    }
                    $db->exec('UPDATE web_orders SET ord_DateDelivered = NOW(), ord_DateClosed = NOW() WHERE ord_ID = ?', [$oid]);
                    self::freeDriver($db, $o);
                    self::event($db, $o, $to);
                    break;
                case 'receipt':
                    $need(['DELIVERED', 'PICKED_UP'], 'El recibo se marca después de entregar o recoger el pedido.');
                    if ($o['ord_DateReceiptSent']) {
                        throw new CmsError(409, 'El recibo ya está marcado como enviado.');
                    }
                    $db->exec('UPDATE web_orders SET ord_DateReceiptSent = NOW(), ord_ReceiptSentByStaffID = ? WHERE ord_ID = ?', [self::staffId(), $oid]);
                    break;
                case 'send_changes':
                    $need(['ACCEPTED'], 'Solo se envían cambios de pedidos en preparación.');
                    $och = CmsOrderItems::propose($db, $sid, $o);
                    self::event($db, $o, 'AWAITING_CUSTOMER', 'Propuesta de cambios #' . $och);
                    break;
                case 'approve_changes':
                case 'reject_changes':
                    $need(['AWAITING_CUSTOMER'], 'El pedido no tiene cambios pendientes.');
                    $pend = $db->one("SELECT och_ID, (och_DateExpires IS NOT NULL AND och_DateExpires <= NOW()) AS expired
                        FROM web_order_changes WHERE och_OrderID = ? AND och_Status = 'pending' ORDER BY och_ID DESC LIMIT 1 FOR UPDATE", [$oid]);
                    if (!$pend) {
                        throw new CmsError(409, 'No hay cambios pendientes para este pedido.');
                    }
                    if ((int) $pend['expired'] === 1) {
                        // Too late to answer: close it so the store can send a new proposal.
                        dtl_change_expire($db, (int) $pend['och_ID']);
                        $notice = 'La propuesta venció sin respuesta. Los reemplazos quedaron como borrador: envía los cambios de nuevo.';
                        break;
                    }
                    dtl_change_resolve($db, (int) $pend['och_ID'], $act === 'approve_changes', '', 'staff:' . self::staffId());
                    break;
                default:
                    throw new CmsError(400, 'Acción no válida.');
            }
            self::audit($db, $sid, 'web_orders', $oid, $act);
        });
        return $notice;
    }

    /* ====================================================================
     * Availability sweep (old cms_key, cms_sweep_ensure, cms_sweep_mark, cms_sweep_finish)
     * ==================================================================== */

    /** 'p:<sku>' or 'o:<optionId>' to ['p', productId] or ['o', optionId]. 400 when malformed. */
    private static function sweepKey(DtlSql $db, string $key): array
    {
        if (str_starts_with($key, 'p:')) {
            return ['p', self::prodId($db, substr($key, 2))];
        }
        if (str_starts_with($key, 'o:') && ctype_digit(substr($key, 2))) {
            return ['o', (int) substr($key, 2)];
        }
        throw new CmsError(400, 'Clave de disponibilidad no válida.');
    }

    /** Today's sweep row, created on first use. Pre-fills the items unavailable after the previous sweep. */
    private static function ensureSweep(DtlSql $db, int $sid): int
    {
        $day = date('Y-m-d') . ' 00:00:00';
        $row = $db->one('SELECT avs_ID, avs_Status FROM web_availability_sweeps WHERE avs_StoreID = ? AND avs_DateSweep = ?', [$sid, $day]);
        if ($row) {
            return (int) $row['avs_ID'];
        }
        $id = $db->insert("INSERT INTO web_availability_sweeps (avs_StoreID, avs_StaffID, avs_DateSweep, avs_Status) VALUES (?,?,?,'in_progress')",
            [$sid, self::staffId(), $day]);
        foreach ($db->all('SELECT spr_ProductID AS id FROM web_store_products WHERE spr_StoreID = ? AND spr_IsAvailable = 0', [$sid]) as $r) {
            $db->exec('INSERT INTO web_availability_sweep_items (avi_AvailabilitySweepID, avi_ProductID, avi_IsPreviouslyUnavailable) VALUES (?,?,1)', [$id, $r['id']]);
        }
        foreach ($db->all('SELECT sop_OptionID AS id FROM web_store_options WHERE sop_StoreID = ? AND sop_IsAvailable = 0', [$sid]) as $r) {
            $db->exec('INSERT INTO web_availability_sweep_items (avi_AvailabilitySweepID, avi_OptionID, avi_IsPreviouslyUnavailable) VALUES (?,?,1)', [$id, $r['id']]);
        }
        return $id;
    }

    /** mark: available true / false (No hay) / null (unanswered in the recheck). Updates the store listing at once. */
    private static function markSweep(DtlSql $db, int $sid, array $b): void
    {
        [$type, $rid] = self::sweepKey($db, (string) ($b['key'] ?? ''));
        $avail = array_key_exists('available', $b) ? ($b['available'] === null ? null : (bool) $b['available']) : true;
        self::tx($db, function () use ($db, $sid, $type, $rid, $avail) {
            $swId = self::ensureSweep($db, $sid);
            $st = $db->one('SELECT avs_Status FROM web_availability_sweeps WHERE avs_ID = ?', [$swId]);
            if ($st['avs_Status'] === 'completed') {
                throw new CmsError(409, 'El recorrido de hoy ya terminó.');
            }
            $col = $type === 'p' ? 'avi_ProductID' : 'avi_OptionID';
            $item = $db->one("SELECT avi_ID FROM web_availability_sweep_items WHERE avi_AvailabilitySweepID = ? AND $col = ?", [$swId, $rid]);
            $v = $avail === null ? null : (int) $avail;
            if ($item) {
                $db->exec('UPDATE web_availability_sweep_items SET avi_IsAvailable = ?, avi_StaffID = ? WHERE avi_ID = ?', [$v, self::staffId(), $item['avi_ID']]);
            } else {
                $db->exec("INSERT INTO web_availability_sweep_items (avi_AvailabilitySweepID, $col, avi_IsPreviouslyUnavailable, avi_IsAvailable, avi_StaffID) VALUES (?,?,0,?,?)",
                    [$swId, $rid, $v, self::staffId()]);
            }
            if ($avail !== null) {
                if ($type === 'p') {
                    self::setProductAvail($db, $sid, $rid, $avail);
                } else {
                    self::setOptionAvail($db, $sid, $rid, $avail);
                }
            }
        });
    }

    /** Closes today's sweep and stores its counts (checked, unavailable, back available). */
    private static function finishSweep(DtlSql $db, int $sid): void
    {
        self::tx($db, function () use ($db, $sid) {
            $swId = self::ensureSweep($db, $sid);
            $st = $db->one('SELECT avs_Status FROM web_availability_sweeps WHERE avs_ID = ?', [$swId]);
            if ($st['avs_Status'] === 'completed') {
                throw new CmsError(409, 'El recorrido de hoy ya terminó.');
            }
            $c = $db->one('SELECT COUNT(*) AS checked,
                SUM(avi_IsAvailable = 0) AS unavailable,
                SUM(avi_IsPreviouslyUnavailable = 1 AND avi_IsAvailable = 1) AS back
                FROM web_availability_sweep_items WHERE avi_AvailabilitySweepID = ? AND avi_IsAvailable IS NOT NULL
                  AND (avi_OptionID IS NULL OR EXISTS (SELECT 1 FROM web_store_options sop JOIN web_availability_sweeps s ON s.avs_StoreID = sop.sop_StoreID
                        WHERE s.avs_ID = ? AND sop.sop_OptionID = avi_OptionID))', [$swId, $swId]);
            $db->exec("UPDATE web_availability_sweeps SET avs_Status = 'completed', avs_ItemsChecked = ?, avs_ItemsUnavailable = ?,
                avs_ItemsBackAvailable = ?, avs_DateCompleted = NOW() WHERE avs_ID = ?",
                [(int) $c['checked'], (int) $c['unavailable'], (int) $c['back'], $swId]);
        });
    }
}
