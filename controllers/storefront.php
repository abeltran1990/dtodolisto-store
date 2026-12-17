<?php
// Version 1.0.0
//
// Customer storefront of D' Todo Listo, ported from api/storefront.php (the live prototype).
// The business rules, messages and JSON keys are the prototype's; the prototype stays the spec.
//
// Routes (routes.php, class 'public'), replacing ?action= on the old file:
//   GET::storefront/bootstrap                 bootstrap()      old GET ?action=bootstrap&store=<slug>
//   POST::storefront/orders                   createOrder()    old POST ?action=order
//   GET::storefront/orders/:uuid              getOrder()       old GET ?action=order&uuid=  (phone in header X-Order-Phone)
//   POST::storefront/orders/:uuid/cancel      cancelOrder()    old POST ?action=cancel      (uuid in the path; phone, reasonCode, note in the body)
//   POST::storefront/orders/:uuid/change      answerChange()   old POST ?action=change_answer (uuid in the path; phone, decision, ochId or token, note in the body)
//
// Failures: a refusal is an AppResponse(false, ['error' => msg, ...extra], status), so the body is
// {"error": "..."} as before. Successes are AppResponse(true, payload, status); the router sends the payload.
// Every price, option delta, availability and rule is computed here from the database.
// Order access needs the order UUID AND the checkout phone. A wrong or missing phone gets the same 404
// as an unknown order, after a 300 ms pause, so the API never reveals whether an order exists.
//
// Database: controllers/sql.php (DtlSql, the framework's own connection with prepared statements and
// transactions). Shared change logic: controllers/changes.php.

declare(strict_types=1);

if (!defined("_CFG_APPTYPE")) {
    die("Error");
}

require_once __DIR__ . '/sql.php';
require_once __DIR__ . '/changes.php';

/** A refusal with an HTTP status, a Spanish message and optional extra keys for the body. */
final class StorefrontError extends RuntimeException
{
    public function __construct(public int $status, string $msg, public array $extra = [])
    {
        parent::__construct($msg);
    }
}

class StorefrontController {

    const STORE_SLUGS = ['Z10' => 'z10', 'TRR' => 'torre', 'Z14' => 'z14', 'Z15' => 'z15', 'CAY' => 'cayala'];

    // Tint of each top-level category (the coloured tile). Subcategories inherit it.
    const TOP_TINTS = [
        'combos' => 't-naranja', 'snacks' => 't-naranja', 'bebidas' => 't-azul', 'hotdogs' => 't-amarillo',
        'pizzas' => 't-naranja', 'sandwiches' => 't-amarillo', 'cafe' => 't-gris', 'abarrotes' => 't-amarillo',
        'frutas' => 't-naranja', 'limpieza' => 't-azul',
    ];

    // Banner colour theme from the tint (gray has no banner colour, so it uses amarillo).
    const THEME_OF_TINT = ['t-amarillo' => 'amarillo', 't-naranja' => 'naranja', 't-azul' => 'azul', 't-gris' => 'amarillo'];

    const OPEN_STATUSES = ['PLACED', 'ACCEPTED', 'AWAITING_CUSTOMER', 'READY_FOR_PICKUP'];
    const CUSTOMER_REASONS = ['CUSTOMER_CHANGED_MIND', 'TOO_SLOW'];

    /** @var DtlSql|null Created on first use, once per request. */
    private $db = null;

    /* ====================================================================
     * Routes
     * ==================================================================== */

    /** GET storefront/bootstrap?store=<slug>: stores, categories, products, banners, promotions (public, no personal data). */
    public function bootstrap() {
        return $this->respond(function () {
            $db = $this->db();
            $now = self::now();
            $stores = self::stores($db, $now);

            $slug = trim((string) ($_GET['store'] ?? ''));
            $store = $slug !== '' ? self::findStore($stores, $slug) : null;

            $cats = self::categories($db);
            $promos = $store ? self::promos($db, $store) : [];
            $products = self::products($db, $store, $now, $cats['paths'], $promos);

            // Options not offered in this store (no web_store_options row) are hidden, like hidden products.
            if ($store) {
                foreach ($products as $i => $p) {
                    foreach ($p['optionGroups'] as $gi => $g) {
                        $products[$i]['optionGroups'][$gi]['options'] = array_values(array_filter($g['options'], fn($o) => $o['offered']));
                    }
                }
            }

            // Category tiles show the category's own image only (cat_ImageUrl); a category without one gets a tinted initial.
            // Product images are never borrowed for a category.
            $tree = $cats['tree'];

            // Promotions shown to the customer right now (dates and time window checked).
            $activePromos = [];
            foreach ($promos as $pr) {
                if (!self::promoOn($pr, $now)) {
                    continue;
                }
                $prodSlugs = [];
                $catPaths = [];
                foreach ($pr['targets'] as $t) {
                    if ($t['type'] === 'product') {
                        foreach ($products as $p) {
                            if ($p['id'] === $t['productId']) {
                                $prodSlugs[] = $p['slug'];
                            }
                        }
                    } elseif ($t['type'] === 'category' && $t['path']) {
                        $catPaths[] = $t['path'];
                    }
                }
                $activePromos[] = [
                    'id' => $pr['id'],
                    'name' => $pr['name'],
                    'type' => $pr['type'],
                    'value' => $pr['value'],
                    'endsOn' => $pr['to'] ? $pr['to']->format('Y-m-d') : null,
                    'targets' => ['products' => $prodSlugs, 'categories' => $catPaths],
                ];
            }

            $banners = self::banners($db, $store, $now, $products, $promos, $cats['paths']);

            // Public shape: store slug, hours and closures as the storefront uses them.
            foreach ($stores as $i => $s) {
                unset($stores[$i]['id']);
            }

            return new AppResponse(true, [
                'serverNow' => $now->format('Y-m-d H:i:s'),
                'serverNowMs' => (int) floor(microtime(true) * 1000),
                'store' => $store['slug'] ?? null,
                'stores' => $stores,
                'categories' => $tree,
                'products' => $products,
                'promotions' => $activePromos,
                'banners' => $banners,
            ]);
        });
    }

    /** POST storefront/orders: creates an order from the cart. Body as the prototype's ?action=order. */
    public function createOrder() {
        return $this->respond(function () {
            $in = self::input();
            $db = $this->db();
            $now = self::now();
            $stores = self::stores($db, $now);
            $store = self::findStore($stores, (string) ($in['store'] ?? ''));

            $fulfilment = (string) ($in['fulfilment'] ?? '');
            if (!in_array($fulfilment, ['delivery_now', 'delivery_scheduled', 'pickup'], true)) {
                throw new StorefrontError(400, 'Elige cómo quieres recibir tu pedido.');
            }
            $isPickup = $fulfilment === 'pickup';
            $mode = $isPickup ? 'pickup' : 'delivery';

            // Customer, payment and invoice
            $cus = is_array($in['customer'] ?? null) ? $in['customer'] : [];
            $phone = self::phone((string) ($cus['phone'] ?? ''));
            $name = self::text($cus['name'] ?? null, 100);
            $email = self::text($cus['email'] ?? null, 255);
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new StorefrontError(400, 'Revisa tu correo electrónico.');
            }
            $wa = array_key_exists('whatsapp', $cus) ? ($cus['whatsapp'] ? 1 : 0) : 1;

            $pay = is_array($in['payment'] ?? null) ? $in['payment'] : [];
            $payMethod = (string) ($pay['method'] ?? '');
            if (!in_array($payMethod, ['cash', 'card'], true)) {
                throw new StorefrontError(400, 'Elige cómo pagas.');
            }
            $cardType = $payMethod === 'card' ? (($pay['cardType'] ?? '') === 'amex' ? 'amex' : 'visa_mastercard') : null;
            $cashFor = ($payMethod === 'cash' && isset($pay['cashFor']) && $pay['cashFor'] !== '') ? round((float) $pay['cashFor'], 2) : null;

            $inv = is_array($in['invoice'] ?? null) ? $in['invoice'] : [];
            $nit = trim((string) ($inv['nit'] ?? ''));
            if ($nit === '' || strtoupper($nit) === 'CF') {
                $nit = 'CF';
                $invName = 'Consumidor Final';
            } else {
                $invName = self::text($inv['name'] ?? null, 150);
                if ($invName === null) {
                    throw new StorefrontError(400, 'Completa los datos de factura.');
                }
            }
            $invAddr = self::text($inv['address'] ?? null, 255);
            $notes = self::text($in['notes'] ?? null, 500);

            // Service must be open now, or the scheduled slot must be valid
            if ($isPickup && !$store['pickup']) {
                throw new StorefrontError(400, 'Esta tienda no tiene recogida en tienda.');
            }
            if ($fulfilment === 'delivery_now' && !$store['deliveryNowEnabled']) {
                throw new StorefrontError(409, 'La entrega inmediata no está disponible en esta tienda en este momento.');
            }
            if ($fulfilment === 'delivery_scheduled') {
                if (!$store['scheduledEnabled']) {
                    throw new StorefrontError(409, 'Los pedidos programados no están disponibles en esta tienda.');
                }
                $scheduled = self::parse((string) ($in['scheduledStart'] ?? ''));
                if (!$scheduled) {
                    throw new StorefrontError(400, 'Elige un horario de entrega.');
                }
                if ($msg = self::slotProblem($store, $scheduled, $now)) {
                    throw new StorefrontError(409, $msg);
                }
            } else {
                $scheduled = null;
                if ($msg = self::serviceProblem($store, $mode, $now)) {
                    throw new StorefrontError(409, $msg, ['store' => $store['slug'], 'service' => $mode]);
                }
            }

            // Items: re-priced and re-checked from the database
            $rawItems = $in['items'] ?? null;
            if (!is_array($rawItems) || !$rawItems) {
                throw new StorefrontError(400, 'Tu carrito está vacío.');
            }
            if (count($rawItems) > 50) {
                throw new StorefrontError(400, 'Tu pedido tiene demasiados productos.');
            }
            $catalog = self::products($db, $store, $now, self::categories($db)['paths'], self::promos($db, $store));
            $byId = [];
            foreach ($catalog as $p) {
                $byId[$p['id']] = $p;
            }

            $lines = [];
            $unavailable = [];
            foreach ($rawItems as $it) {
                if (!is_array($it)) {
                    throw new StorefrontError(400, 'Revisa tu carrito.');
                }
                $pid = (int) ($it['productId'] ?? 0);
                $p = $byId[$pid] ?? null;
                if ($p === null) {
                    throw new StorefrontError(400, 'Hay un producto que ya no existe. Revisa tu carrito.');
                }
                $qty = (int) ($it['qty'] ?? 1);
                if ($qty < 1 || $qty > 10) {
                    throw new StorefrontError(400, 'La cantidad de cada producto debe estar entre 1 y 10.');
                }
                if (!$p['sold']) {
                    $unavailable[] = ['productId' => $pid, 'name' => $p['name'], 'reason' => 'not_sold'];
                    continue;
                }
                if (!$p['available']) {
                    $unavailable[] = ['productId' => $pid, 'name' => $p['name'], 'reason' => 'out_of_stock'];
                    continue;
                }

                // Options: each group's count must be within min and max; unavailable options block the item
                $sel = [];
                foreach (is_array($it['options'] ?? null) ? $it['options'] : [] as $gk => $list) {
                    $sel[(int) $gk] = array_values(array_unique(array_map('intval', is_array($list) ? $list : [$list])));
                }
                $groupIds = array_map(fn($g) => $g['id'], $p['optionGroups']);
                foreach (array_keys($sel) as $gid) {
                    if (!in_array($gid, $groupIds, true)) {
                        throw new StorefrontError(400, "Una opción de {$p['name']} ya no es válida. Revisa tu carrito.");
                    }
                }
                $optTotal = 0.0;
                $optRows = [];
                foreach ($p['optionGroups'] as $g) {
                    $ids = $sel[$g['id']] ?? [];
                    if (count($ids) < $g['min']) {
                        throw new StorefrontError(400, "Falta elegir «{$g['name']}» en {$p['name']}.");
                    }
                    if (count($ids) > $g['max']) {
                        throw new StorefrontError(400, "Elige como máximo {$g['max']} en «{$g['name']}» para {$p['name']}.");
                    }
                    foreach ($ids as $oid) {
                        $opt = null;
                        foreach ($g['options'] as $o) {
                            if ($o['id'] === $oid) {
                                $opt = $o;
                            }
                        }
                        if ($opt === null) {
                            throw new StorefrontError(400, "Una opción de {$p['name']} ya no es válida. Revisa tu carrito.");
                        }
                        if (!$opt['offered']) {
                            $unavailable[] = ['productId' => $pid, 'name' => $p['name'], 'option' => $opt['name'], 'reason' => 'option_not_sold'];
                            continue;
                        }
                        if (!$opt['available']) {
                            $unavailable[] = ['productId' => $pid, 'name' => $p['name'], 'option' => $opt['name'], 'reason' => 'option_unavailable'];
                            continue;
                        }
                        $optTotal += $opt['priceDelta'];
                        $optRows[] = ['optionId' => $oid, 'group' => $g['name'], 'name' => $opt['name'], 'delta' => $opt['priceDelta'], 'groupId' => $g['id']];
                    }
                }
                $optTotal = round($optTotal, 2);

                $lines[] = [
                    'product' => $p,
                    'qty' => $qty,
                    'note' => self::text($it['note'] ?? null, 255),
                    'base' => $p['storePrice'],
                    'unit' => $p['salePrice'],
                    'promoId' => $p['promo']['id'] ?? null,
                    'optTotal' => $optTotal,
                    'options' => $optRows,
                    'discount' => round(($p['storePrice'] - $p['salePrice']) * $qty, 2),
                    'lineTotal' => round(($p['salePrice'] + $optTotal) * $qty, 2),
                    'originalTotal' => round(($p['storePrice'] + $optTotal) * $qty, 2),
                ];
            }
            if ($unavailable) {
                throw new StorefrontError(409, 'Algunos productos ya no están disponibles en esta tienda. Revísalos en tu carrito.', ['items' => $unavailable]);
            }

            // Delivery address and zone
            $zone = null;
            $addr = null;
            if (!$isPickup) {
                if (!$store['zones']) {
                    throw new StorefrontError(400, 'Esta tienda no entrega a domicilio.');
                }
                $a = is_array($in['address'] ?? null) ? $in['address'] : [];
                $reference = self::text($a['reference'] ?? ($a['ref'] ?? null), 255);
                $bid = (int) ($a['building'] ?? ($a['buildingId'] ?? 0));
                if ($bid > 0) {
                    foreach ($store['zones'] as $z) {
                        foreach ($z['buildings'] as $b) {
                            if ($b['id'] === $bid) {
                                $zone = $z;
                                $building = $b;
                            }
                        }
                    }
                    if ($zone === null) {
                        throw new StorefrontError(400, 'Esa dirección no está en la zona de entrega de esta tienda.');
                    }
                    $unit = self::text($a['unit'] ?? ($a['apt'] ?? null), 50);
                    if ($unit === null) {
                        throw new StorefrontError(400, 'Escribe tu apartamento u oficina.');
                    }
                    $addr = [
                        'type' => 'building', 'zona' => $zone['zona'], 'calle' => null, 'avenida' => null, 'house' => null,
                        'buildingId' => $bid, 'unit' => $unit, 'reference' => $reference,
                        'text' => $building['name'] . ', ' . $unit . ($reference ? ' (' . $reference . ')' : ''),
                    ];
                } else {
                    $calle = (int) ($a['calle'] ?? 0);
                    $avenida = (int) ($a['avenida'] ?? 0);
                    $house = self::text($a['house'] ?? ($a['num'] ?? null), 20);
                    foreach ($store['zones'] as $z) {
                        if ($z['type'] !== 'street_grid') {
                            continue;
                        }
                        if ($calle >= $z['calles'][0] && $calle <= $z['calles'][1] && $avenida >= $z['avenidas'][0] && $avenida <= $z['avenidas'][1]) {
                            $zone = $z;
                            break;
                        }
                    }
                    if ($zone === null) {
                        throw new StorefrontError(400, 'La dirección está fuera de la zona de entrega de esta tienda.');
                    }
                    if ($house === null) {
                        throw new StorefrontError(400, 'Escribe el número de casa.');
                    }
                    $addr = [
                        'type' => 'street', 'zona' => $zone['zona'], 'calle' => $calle, 'avenida' => $avenida, 'house' => $house,
                        'buildingId' => null, 'unit' => null, 'reference' => $reference,
                        'text' => $house . ', ' . $calle . 'a calle y ' . $avenida . 'a avenida, zona ' . $zone['zona'] . ($reference ? ' (' . $reference . ')' : ''),
                    ];
                }
            }

            // Totals and fee
            $subtotal = round(array_sum(array_column($lines, 'lineTotal')), 2);
            $subtotalOriginal = round(array_sum(array_column($lines, 'originalTotal')), 2);
            $discount = round(array_sum(array_column($lines, 'discount')), 2);
            $fee = 0.0;
            $below = false;
            if (!$isPickup) {
                $f = $zone['fees'];
                if ($f['min'] > 0 && $subtotal < $f['min']) {
                    $fee = $f['below'];
                    $below = true;
                } else {
                    $fee = $f['def'];
                }
            }
            $total = round($subtotal + $fee, 2);
            if ($cashFor !== null && $cashFor < $total) {
                throw new StorefrontError(400, 'El billete debe cubrir el total.');
            }

            // Write: one transaction for the customer, address, order, lines, options and first status event
            $settings = self::settings($db);
            $db->begin();
            try {
                $cusId = self::upsertCustomer($db, $phone, $name, $email, $wa, $store['id'], $fulfilment, $nit, $invName, $invAddr);
                $addressId = $addr !== null ? self::upsertAddress($db, $cusId, $addr) : null;

                $uuid = self::uuid();
                $orderCols = ['ord_UUID', 'ord_OrderNumber', 'ord_StoreID', 'ord_CustomerID', 'ord_CustomerPhone',
                    'ord_CustomerName', 'ord_CustomerEmail', 'ord_InvoiceNit', 'ord_InvoiceName', 'ord_InvoiceAddress', 'ord_FulfilmentType',
                    'ord_DateScheduledStart', 'ord_DateScheduledEnd', 'ord_AddressID', 'ord_DeliveryZoneID', 'ord_BuildingID', 'ord_Zona',
                    'ord_Calle', 'ord_Avenida', 'ord_HouseNumber', 'ord_BuildingName', 'ord_Unit', 'ord_Reference', 'ord_AddressText',
                    'ord_SpecialInstructions', 'ord_SubtotalOriginal', 'ord_DiscountTotalOriginal', 'ord_DeliveryFee', 'ord_IsBelowDeliveryMin',
                    'ord_TotalOriginal', 'ord_SubtotalFinal', 'ord_DiscountTotalFinal', 'ord_TotalFinal', 'ord_Status', 'ord_Source',
                    'ord_PaymentMethod', 'ord_CardType', 'ord_CashChangeFor'];
                $orderId = $db->insert('INSERT INTO web_orders (' . implode(', ', $orderCols) . ') VALUES ('
                    . implode(', ', array_fill(0, count($orderCols), '?')) . ')', [
                        $uuid, 'TMP-' . bin2hex(random_bytes(6)), $store['id'], $cusId, $phone,
                        $name, $email, $nit, $invName, $invAddr, $fulfilment,
                        $scheduled?->format('Y-m-d H:i:s'), $scheduled?->modify('+' . $store['slotLengthMinutes'] . ' minutes')->format('Y-m-d H:i:s'),
                        $addressId, $zone['id'] ?? null, $addr['buildingId'] ?? null, $zone['zona'] ?? null,
                        $addr['calle'] ?? null, $addr['avenida'] ?? null, $addr['house'] ?? null,
                        $addr !== null && $addr['type'] === 'building' ? ($zone ? self::buildingName($zone, $addr['buildingId']) : null) : null,
                        $addr['unit'] ?? null, $addr['reference'] ?? null,
                        $isPickup ? $store['address'] : $addr['text'],
                        $notes, $subtotalOriginal, $discount, $fee, $below ? 1 : 0,
                        $total, $subtotal, $discount, $total, 'PLACED', 'web',
                        $payMethod, $cardType, $cashFor,
                    ]);
                $number = $settings['prefix'] . ($settings['start'] + $orderId - 1);
                $db->exec('UPDATE web_orders SET ord_OrderNumber = ? WHERE ord_ID = ?', [$number, $orderId]);

                foreach ($lines as $l) {
                    $itemId = $db->insert('INSERT INTO web_order_items (ori_OrderID, ori_ProductID, ori_ProductName, ori_Quantity,
                        ori_UnitBasePrice, ori_UnitPrice, ori_OptionsTotal, ori_DiscountAmount, ori_LineTotal, ori_PromotionID,
                        ori_SpecialInstructions, ori_PickStatus) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                            $orderId, $l['product']['id'], $l['product']['name'], $l['qty'],
                            $l['base'], $l['unit'], $l['optTotal'], $l['discount'], $l['lineTotal'], $l['promoId'],
                            $l['note'], 'pending',
                        ]);
                    foreach ($l['options'] as $o) {
                        $db->exec('INSERT INTO web_order_item_options (oio_OrderItemID, oio_OptionID, oio_OptionGroupName,
                            oio_OptionName, oio_PriceDelta, oio_Quantity) VALUES (?, ?, ?, ?, ?, 1)', [$itemId, $o['optionId'], $o['group'], $o['name'], $o['delta']]);
                    }
                }

                $db->exec('INSERT INTO web_order_status_events (ose_OrderID, ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_CustomerID, ose_Note)
                    VALUES (?, NULL, ?, ?, ?, ?)', [$orderId, 'PLACED', 'customer', $cusId, 'Pedido creado desde la tienda web']);

                $db->commit();
            } catch (Throwable $e) {
                $db->rollback();
                throw $e;
            }

            return new AppResponse(true, [
                'uuid' => $uuid,
                'orderNumber' => $number,
                'status' => 'PLACED',
                'fulfilment' => $fulfilment,
                'pickup' => $isPickup,
                'scheduledStart' => $scheduled?->format('Y-m-d H:i'),
                'store' => ['slug' => $store['slug'], 'name' => $store['name']],
                'totals' => [
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'deliveryFee' => round($fee, 2),
                    'total' => $total,
                    'isBelowDeliveryMin' => $below,
                ],
                'tracking' => ['uuid' => $uuid, 'path' => '?pedido=' . $uuid],
            ], 201);
        });
    }

    /** GET storefront/orders/:uuid: one order for tracking. Needs the checkout phone in the X-Order-Phone header. */
    public function getOrder($uuid) {
        return $this->respond(function () use ($uuid) {
            $uuid = self::uuidParam($uuid);
            $db = $this->db();
            $o = self::loadOrder($db, $uuid, $_SERVER['HTTP_X_ORDER_PHONE'] ?? null);
            return new AppResponse(true, self::orderView($db, $o));
        });
    }

    /** POST storefront/orders/:uuid/cancel: the customer cancels (only before OUT_FOR_DELIVERY). Body: phone, reasonCode, note. */
    public function cancelOrder($uuid) {
        return $this->respond(function () use ($uuid) {
            $in = self::input();
            $uuid = self::uuidParam($uuid);
            $code = (string) ($in['reasonCode'] ?? '');
            if (!in_array($code, self::CUSTOMER_REASONS, true)) {
                throw new StorefrontError(400, 'Elige un motivo de cancelación.');
            }
            $note = self::text($in['note'] ?? null, 500);
            $db = $this->db();

            $reason = $db->one("SELECT crs_ID, crs_Label FROM web_cancellation_reasons
                WHERE crs_Code = ? AND crs_IsActive = 1 AND crs_AppliesTo IN ('customer', 'both')", [$code]);
            if (!$reason) {
                throw new StorefrontError(400, 'Elige un motivo de cancelación.');
            }

            $db->begin();
            try {
                $o = self::loadOrder($db, $uuid, $in['phone'] ?? null, true);
                if (!in_array($o['ord_Status'], self::OPEN_STATUSES, true)) {
                    $db->rollback();
                    throw new StorefrontError(409, 'Este pedido ya no se puede cancelar.', ['status' => $o['ord_Status']]);
                }
                $from = $o['ord_Status'];
                $db->exec("UPDATE web_orders SET ord_Status = 'CANCELLED', ord_CancelledByType = 'customer',
                    ord_CancellationReasonID = ?, ord_CancellationNote = ?, ord_CancelledFromStatus = ?,
                    ord_DateCancelled = NOW(), ord_DateClosed = NOW() WHERE ord_ID = ?",
                    [(int) $reason['crs_ID'], $note, $from, (int) $o['ord_ID']]);
                $db->exec('INSERT INTO web_order_status_events (ose_OrderID, ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_CustomerID, ose_Note)
                    VALUES (?, ?, ?, ?, ?, ?)',
                    [(int) $o['ord_ID'], $from, 'CANCELLED', 'customer', (int) $o['ord_CustomerID'],
                        $reason['crs_Label'] . ($note ? ' · ' . $note : '')]);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollback();
                throw $e;
            }

            return new AppResponse(true, ['uuid' => $uuid, 'orderNumber' => $o['ord_OrderNumber'], 'status' => 'CANCELLED', 'cancelledFrom' => $from]);
        });
    }

    /**
     * POST storefront/orders/:uuid/change: the customer accepts or rejects the pending change proposal.
     * Body: phone, decision (approve|reject), ochId or token (optional, must match the pending proposal), note (optional).
     */
    public function answerChange($uuid) {
        return $this->respond(function () use ($uuid) {
            $in = self::input();
            $uuid = self::uuidParam($uuid);
            $db = $this->db();
            $o = self::loadOrder($db, $uuid, $in['phone'] ?? null);

            $decision = (string) ($in['decision'] ?? '');
            if (!in_array($decision, ['approve', 'reject'], true)) {
                throw new StorefrontError(400, 'Elige aceptar o rechazar los cambios.');
            }
            $pending = dtl_change_for_order($db, (int) $o['ord_ID']);
            if ($pending === null) {
                throw new StorefrontError(409, 'Este pedido ya no tiene cambios por responder.');
            }
            if (isset($in['ochId']) && (int) $in['ochId'] !== $pending['id']) {
                throw new StorefrontError(409, 'Esa propuesta ya no está vigente. Revisa tu pedido.');
            }
            if (isset($in['token']) && dtl_change_id_by_token($db, (string) $in['token']) !== $pending['id']) {
                throw new StorefrontError(409, 'Esa propuesta ya no está vigente. Revisa tu pedido.');
            }
            $note = self::text($in['note'] ?? null, 500) ?? '';

            // A DtlChangeError from the shared logic is answered by respond() with its own status and message.
            $result = dtl_change_resolve($db, $pending['id'], $decision === 'approve', $note, 'customer');

            $fresh = self::loadOrder($db, $uuid, $in['phone'] ?? null);
            return new AppResponse(true, ['result' => $result['status'], 'order' => self::orderView($db, $fresh)]);
        });
    }

    /* ====================================================================
     * Request handling
     * ==================================================================== */

    /** Runs a handler and turns refusals into failure responses. Any open transaction is rolled back first. */
    private function respond(callable $fn) {
        try {
            return $fn();
        } catch (StorefrontError $e) {
            $this->abort();
            return new AppResponse(false, ['error' => $e->getMessage()] + $e->extra, $e->status);
        } catch (DtlChangeError $e) {
            $this->abort();
            return new AppResponse(false, ['error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            error_log('[dtodo storefront] ' . $e->getMessage());
            $this->abort();
            return new AppResponse(false, ['error' => 'Error interno del servidor.'], 500);
        }
    }

    private function abort() {
        if ($this->db !== null && $this->db->inTransaction()) {
            $this->db->rollback();
        }
    }

    private function db(): DtlSql {
        if ($this->db === null) {
            global $connObj;
            $this->db = new DtlSql($connObj);
        }
        return $this->db;
    }

    /** Decoded JSON request body. Fails with 400 when the body is not a JSON object. */
    private static function input(): array {
        $raw = file_get_contents('php://input') ?: '';
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new StorefrontError(400, 'El cuerpo de la solicitud debe ser un objeto JSON.');
        }
        return $data;
    }

    /* ====================================================================
     * Time and small helpers
     * ==================================================================== */

    private static function tz(): DateTimeZone {
        static $tz = null;
        return $tz ??= new DateTimeZone('America/Guatemala');
    }

    private static function now(): DateTimeImmutable {
        return new DateTimeImmutable('now', self::tz());
    }

    private static function parse(?string $s): ?DateTimeImmutable {
        if ($s === null || trim($s) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable(trim($s), self::tz());
        } catch (Exception $e) {
            return null;
        }
    }

    /** Local time as the prototype compares it: YYYY-MM-DDTHH:MM. */
    private static function iso(DateTimeInterface $d): string {
        return $d->format('Y-m-d\TH:i');
    }

    /** 'HH:MM' to minutes after midnight. */
    private static function min(string $hm): int {
        return (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2);
    }

    private static function text(mixed $v, int $max): ?string {
        if (!is_string($v) && !is_numeric($v)) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function uuid(): string {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    private static function uuidParam(mixed $v): string {
        $s = is_string($v) ? strtolower(trim($v)) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $s)) {
            throw new StorefrontError(400, 'Pedido no válido.');
        }
        return $s;
    }

    /** Normalises a Guatemalan mobile number to E.164 (+502XXXXXXXX). */
    private static function phone(string $raw): string {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 8) {
            $digits = '502' . $digits;
        }
        if (strlen($digits) !== 11 || !str_starts_with($digits, '502')) {
            throw new StorefrontError(400, 'El número de teléfono debe tener 8 dígitos.');
        }
        return '+' . $digits;
    }

    private static function phoneDisplay(string $e164): string {
        $d = substr(preg_replace('/\D+/', '', $e164) ?? '', -8);
        return substr($d, 0, 4) . ' ' . substr($d, 4);
    }

    /** Digits of a phone as typed or stored, with the 502 country code added to 8-digit numbers. Null if not a Guatemalan mobile. */
    private static function phoneDigits(mixed $raw): ?string {
        $d = (is_string($raw) || is_int($raw)) ? (preg_replace('/\D+/', '', (string) $raw) ?? '') : '';
        if (strlen($d) === 8) {
            $d = '502' . $d;
        }
        return (strlen($d) === 11 && str_starts_with($d, '502')) ? $d : null;
    }

    /** Order access denied. Same answer for a wrong phone, a missing phone and an unknown order; slowed down to limit guessing. */
    private static function denyOrder(): never {
        usleep(300000);
        throw new StorefrontError(404, 'No encontramos ese pedido. Revisa el teléfono con el que lo hiciste.');
    }

    private static function phoneMatches(?string $stored, ?string $given): bool {
        $s = self::phoneDigits($stored);
        return $s !== null && $given !== null && hash_equals($s, $given);
    }

    private static function slugFor(string $code): string {
        $c = strtoupper(trim($code));
        return self::STORE_SLUGS[$c] ?? strtolower($c);
    }

    private static function tint(?string $stored, string $path): string {
        if (in_array($stored, ['t-amarillo', 't-naranja', 't-azul', 't-gris'], true)) {
            return $stored;
        }
        return self::TOP_TINTS[explode('/', ltrim($path, '/'))[0]] ?? 't-gris';
    }

    private static function theme(?string $stored, string $tint): string {
        if (in_array($stored, ['amarillo', 'naranja', 'azul'], true)) {
            return $stored;
        }
        return self::THEME_OF_TINT[$tint] ?? 'amarillo';
    }

    /* ====================================================================
     * Stores: hours, closures, delivery zones
     * ==================================================================== */

    /** Closures that apply now or later. Yearly ones are moved to the next occurrence. */
    private static function closures(array $rows, DateTimeImmutable $now): array {
        $out = [];
        foreach ($rows as $r) {
            $from = self::parse($r['stc_DateStarts']);
            $to = self::parse($r['stc_DateEnds']);
            if (!$from || !$to) {
                continue;
            }
            $yearly = (int) $r['stc_IsRecurringYearly'] === 1;
            if ($yearly) {
                $base = (int) $now->format('Y');
                for ($y = $base; $y <= $base + 1; $y++) {
                    $f = $from->setDate($y, (int) $from->format('n'), (int) $from->format('j'));
                    $t = $to->setDate($y, (int) $to->format('n'), (int) $to->format('j'));
                    if ($t >= $now) {
                        break;
                    }
                }
            } else {
                $f = $from;
                $t = $to;
                if ($t < $now) {
                    continue;
                }
            }
            $out[] = [
                'id' => (int) $r['stc_ID'],
                'type' => $r['stc_ClosureType'],
                'from' => self::iso($f),
                'to' => self::iso($t),
                'applies' => $r['stc_AppliesTo'] ?: 'all',
                'yearly' => $yearly,
                'msg' => $r['stc_CustomerMessage'] ?: $r['stc_Reason'],
            ];
        }
        return $out;
    }

    /** ETA range [min, max] in minutes. Upper bound NULL = 40. Lower bound NULL = upper minus 10. */
    private static function eta(array $s): array {
        $max = $s['sto_DeliveryEtaMinutes'] !== null ? (int) $s['sto_DeliveryEtaMinutes'] : 40;
        $min = $s['sto_DeliveryEtaMinutesMin'] !== null ? (int) $s['sto_DeliveryEtaMinutesMin'] : max(0, $max - 10);
        return [min($min, $max), $max];
    }

    /** Every active store with hours, closures, delivery zones and fees (store values, zones fall back to them). */
    private static function stores(DtlSql $db, DateTimeImmutable $now): array {
        $stores = $db->all('SELECT * FROM web_stores WHERE sto_IsActive = 1 ORDER BY sto_ID');
        if (!$stores) {
            return [];
        }
        $in = implode(',', array_map(fn($s) => (int) $s['sto_ID'], $stores)); // ints only

        $hours = [];
        foreach ($db->all("SELECT * FROM web_store_hours WHERE sth_StoreID IN ($in)") as $h) {
            $hours[(int) $h['sth_StoreID']][(int) $h['sth_DayOfWeek']] = $h;
        }
        $closures = [];
        foreach ($db->all("SELECT * FROM web_store_closures WHERE stc_StoreID IN ($in) ORDER BY stc_DateStarts, stc_ID") as $c) {
            $closures[(int) $c['stc_StoreID']][] = $c;
        }
        $zones = [];
        foreach ($db->all("SELECT * FROM web_store_delivery_zones WHERE szn_IsActive = 1 AND szn_StoreID IN ($in) ORDER BY szn_SortOrder, szn_ID") as $z) {
            $zones[(int) $z['szn_StoreID']][] = $z;
        }
        $buildings = [];
        $zoneIds = [];
        foreach ($zones as $list) {
            foreach ($list as $z) {
                $zoneIds[] = (int) $z['szn_ID'];
            }
        }
        if ($zoneIds) {
            $zin = implode(',', $zoneIds);
            foreach ($db->all("SELECT * FROM web_store_zone_buildings WHERE bld_IsActive = 1 AND bld_DeliveryZoneID IN ($zin) ORDER BY bld_SortOrder, bld_ID") as $b) {
                $buildings[(int) $b['bld_DeliveryZoneID']][] = $b;
            }
        }

        $out = [];
        foreach ($stores as $s) {
            $sid = (int) $s['sto_ID'];
            $pausedUntil = self::parse($s['sto_DatePausedUntil']);
            $paused = $pausedUntil !== null && $pausedUntil > $now;

            $eta = self::eta($s);

            $fees = [
                'def' => (float) ($s['sto_DefaultDeliveryFee'] ?? 0),
                'min' => (float) ($s['sto_DeliveryMinOrderAmount'] ?? 0),
                'below' => (float) ($s['sto_DeliveryFeeBelowMin'] ?? 0),
            ];

            $days = [];
            for ($d = 0; $d < 7; $d++) {
                $h = $hours[$sid][$d] ?? null;
                $closed = $h === null || (int) $h['sth_IsClosed'] === 1;
                $win = static fn($a, $b) => ($a && $b) ? [$a, $b] : null;
                $days[] = [
                    'day' => $d,
                    'closed' => $closed,
                    'open' => $closed ? null : $h['sth_OpensAt'],
                    'close' => $closed ? null : $h['sth_ClosesAt'],
                    'delivery' => $closed ? null : $win($h['sth_DeliveryStarts'], $h['sth_DeliveryEnds']),
                    'pickup' => $closed ? null : $win($h['sth_PickupStarts'], $h['sth_PickupEnds']),
                ];
            }

            $zoneOut = [];
            foreach ($zones[$sid] ?? [] as $z) {
                $isBuilding = $z['szn_ZoneType'] === 'building_list';
                $zid = (int) $z['szn_ID'];
                $zoneOut[] = [
                    'id' => $zid,
                    'name' => $z['szn_Name'],
                    'type' => $isBuilding ? 'building_list' : 'street_grid',
                    'zona' => $z['szn_Zona'] !== null ? (int) $z['szn_Zona'] : null,
                    'calles' => $isBuilding ? null : [(int) $z['szn_CalleFrom'], (int) $z['szn_CalleTo']],
                    'avenidas' => $isBuilding ? null : [(int) $z['szn_AvenidaFrom'], (int) $z['szn_AvenidaTo']],
                    'buildings' => $isBuilding ? array_map(fn($b) => [
                        'id' => (int) $b['bld_ID'],
                        'name' => $b['bld_Name'],
                        'address' => $b['bld_Address'],
                    ], $buildings[$zid] ?? []) : [],
                    'fees' => [
                        'def' => $z['szn_DefaultDeliveryFee'] !== null ? (float) $z['szn_DefaultDeliveryFee'] : $fees['def'],
                        'min' => $z['szn_DeliveryMinOrderAmount'] !== null ? (float) $z['szn_DeliveryMinOrderAmount'] : $fees['min'],
                        'below' => $z['szn_DeliveryFeeBelowMin'] !== null ? (float) $z['szn_DeliveryFeeBelowMin'] : $fees['below'],
                    ],
                    'etaMinutes' => $z['szn_EtaMinutes'] !== null ? (int) $z['szn_EtaMinutes'] : (int) $s['sto_DeliveryEtaMinutes'],
                ];
            }

            $out[] = [
                'id' => $sid,
                'slug' => self::slugFor((string) $s['sto_Code']),
                'code' => $s['sto_Code'],
                'name' => $s['sto_Name'],
                'short' => $s['sto_ShortName'] ?: $s['sto_Name'],
                'address' => $s['sto_AddressLine'],
                'phone' => $s['sto_Phone'],
                'pickup' => (int) $s['sto_IsPickupEnabled'] === 1,
                'deliveryNowEnabled' => (int) ($s['sto_IsDeliveryNowEnabled'] ?? 1) === 1,
                'scheduledEnabled' => (int) ($s['sto_IsScheduledEnabled'] ?? 1) === 1,
                'accepting' => (int) ($s['sto_IsAcceptingOrders'] ?? 1) === 1 && !$paused,
                'pausedReason' => $paused || (int) ($s['sto_IsAcceptingOrders'] ?? 1) === 0 ? ($s['sto_PausedReason'] ?: null) : null,
                'etaMinutes' => $eta[1],
                'etaMinutesMin' => $eta[0],
                'pickupReadyMinutes' => $s['sto_PickupReadyMinutes'] !== null ? (int) $s['sto_PickupReadyMinutes'] : null,
                'fees' => $fees,
                'slotLengthMinutes' => (int) ($s['sto_SlotLengthMinutes'] ?: 30),
                'slotLeadMinutes' => (int) ($s['sto_SlotLeadMinutes'] ?? 60),
                'scheduleDaysAhead' => (int) ($s['sto_ScheduleDaysAhead'] ?? 2),
                'hours' => $days,
                'closures' => self::closures($closures[$sid] ?? [], $now),
                'zones' => $zoneOut,
            ];
        }
        return $out;
    }

    private static function findStore(array $stores, string $slug): array {
        $slug = trim($slug);
        if ($slug === '') {
            throw new StorefrontError(400, 'Elige una tienda.');
        }
        foreach ($stores as $s) {
            if ($s['slug'] === $slug) {
                return $s;
            }
        }
        throw new StorefrontError(404, 'No encontramos esa tienda.');
    }

    /** Null when the service is open at $at, else the reason in Spanish. */
    private static function serviceProblem(array $store, string $mode, DateTimeImmutable $at): ?string {
        if (!$store['accepting']) {
            return $store['pausedReason'] ?: 'La tienda no está recibiendo pedidos por ahora.';
        }
        $what = $mode === 'pickup' ? 'La recogida en tienda' : 'La entrega a domicilio';
        $day = $store['hours'][(int) $at->format('w')];
        $win = $day['closed'] ? null : ($mode === 'pickup' ? $day['pickup'] : $day['delivery']);
        if (!$win) {
            return "$what no está disponible ese día.";
        }
        $m = (int) $at->format('H') * 60 + (int) $at->format('i');
        if ($m < self::min($win[0]) || $m >= self::min($win[1])) {
            return "$what no está disponible a esa hora. Horario: {$win[0]} a {$win[1]}.";
        }
        $iso = self::iso($at);
        foreach ($store['closures'] as $c) {
            if (($c['applies'] === 'all' || $c['applies'] === $mode) && $iso >= $c['from'] && $iso <= $c['to']) {
                return $c['msg'] ?: "$what no está disponible hoy.";
            }
        }
        return null;
    }

    /** Null when a scheduled delivery slot starting at $start is valid. */
    private static function slotProblem(array $store, DateTimeImmutable $start, DateTimeImmutable $now): ?string {
        $len = $store['slotLengthMinutes'];
        $msg = 'Ese horario ya no está disponible. Elige otro.';
        if ($start < $now->modify('+' . $store['slotLeadMinutes'] . ' minutes')) {
            return $msg;
        }
        $days = (int) floor(($start->setTime(0, 0)->getTimestamp() - $now->setTime(0, 0)->getTimestamp()) / 86400);
        if ($days < 0 || $days > $store['scheduleDaysAhead']) {
            return 'Ese día no está disponible para programar.';
        }
        $end = $start->modify('+' . $len . ' minutes');
        if (self::serviceProblem($store, 'delivery', $start) !== null || self::serviceProblem($store, 'delivery', $end->modify('-1 minute')) !== null) {
            return $msg;
        }
        return null;
    }

    /* ====================================================================
     * Catalog: categories, promotions, products, banners
     * ==================================================================== */

    /** Active categories as a tree plus an id => path map. */
    private static function categories(DtlSql $db): array {
        $rows = $db->all('SELECT cat_ID, cat_ParentCategoryID, cat_Name, cat_Slug, cat_Path, cat_ImageUrl, cat_IconUrl
            FROM web_categories WHERE cat_IsActive = 1 ORDER BY cat_SortOrder, cat_ID');
        $paths = [];
        $nodes = [];
        $kids = [];
        foreach ($rows as $r) {
            $id = (int) $r['cat_ID'];
            $path = ltrim((string) $r['cat_Path'], '/');
            $paths[$id] = $path;
            $nodes[$id] = [
                'slug' => $r['cat_Slug'],
                'name' => $r['cat_Name'],
                'path' => $path,
                'tint' => self::TOP_TINTS[explode('/', $path)[0]] ?? 't-gris',
                'image' => $r['cat_ImageUrl'] ?: ($r['cat_IconUrl'] ?: null),
            ];
            $kids[$r['cat_ParentCategoryID'] !== null ? (int) $r['cat_ParentCategoryID'] : 0][] = $id;
        }
        $build = function (int $parent) use (&$build, $nodes, $kids): array {
            $out = [];
            foreach ($kids[$parent] ?? [] as $id) {
                $n = $nodes[$id];
                $n['children'] = $build($id);
                $out[] = $n;
            }
            return $out;
        };
        return ['tree' => $build(0), 'paths' => $paths];
    }

    /** Promotions that apply to this store (active flag only; dates are checked per moment). */
    private static function promos(DtlSql $db, array $store): array {
        $prs = $db->all('SELECT * FROM web_promotions WHERE pro_IsActive = 1 ORDER BY pro_ID');
        $inStore = [];
        foreach ($db->all('SELECT pst_PromotionID, pst_ValueOverride FROM web_promotion_stores WHERE pst_StoreID = ?', [$store['id']]) as $r) {
            $inStore[(int) $r['pst_PromotionID']] = $r['pst_ValueOverride'];
        }
        $targets = [];
        foreach ($db->all('SELECT t.ptg_PromotionID, t.ptg_TargetType, t.ptg_ProductID, t.ptg_BrandID, c.cat_Path
            FROM web_promotion_targets t LEFT JOIN web_categories c ON c.cat_ID = t.ptg_CategoryID') as $t) {
            $targets[(int) $t['ptg_PromotionID']][] = [
                'type' => $t['ptg_TargetType'],
                'productId' => $t['ptg_ProductID'] !== null ? (int) $t['ptg_ProductID'] : null,
                'brandId' => $t['ptg_BrandID'] !== null ? (int) $t['ptg_BrandID'] : null,
                'path' => $t['cat_Path'] !== null ? ltrim($t['cat_Path'], '/') : null,
            ];
        }
        $out = [];
        foreach ($prs as $r) {
            $pid = (int) $r['pro_ID'];
            if ((int) $r['pro_IsAllStores'] !== 1 && !array_key_exists($pid, $inStore)) {
                continue;
            }
            $override = $inStore[$pid] ?? null;
            $out[] = [
                'id' => $pid,
                'name' => $r['pro_Name'],
                'type' => $r['pro_PromoType'],
                'value' => $override !== null ? (float) $override : (float) $r['pro_Value'],
                'priority' => (int) $r['pro_Priority'],
                'from' => self::parse($r['pro_DateStarts']),
                'to' => self::parse($r['pro_DateEnds']),
                'days' => $r['pro_DaysOfWeek'] ? array_map('intval', explode(',', $r['pro_DaysOfWeek'])) : null,
                'timeFrom' => $r['pro_TimeFrom'] ?: null,
                'timeTo' => $r['pro_TimeTo'] ?: null,
                'targets' => $targets[$pid] ?? [],
            ];
        }
        return $out;
    }

    private static function promoOn(array $pr, DateTimeImmutable $now): bool {
        if ($pr['from'] && $now < $pr['from']) {
            return false;
        }
        if ($pr['to'] && $now > $pr['to']) {
            return false;
        }
        if ($pr['days'] && !in_array((int) $now->format('w'), $pr['days'], true)) {
            return false;
        }
        if ($pr['timeFrom'] && $pr['timeTo']) {
            $m = (int) $now->format('H') * 60 + (int) $now->format('i');
            if ($m < self::min($pr['timeFrom']) || $m >= self::min($pr['timeTo'])) {
                return false;
            }
        }
        return true;
    }

    private static function promoTargets(array $pr, array $p): bool {
        foreach ($pr['targets'] as $t) {
            if ($t['type'] === 'product' && $t['productId'] === $p['dbId']) {
                return true;
            }
            if ($t['type'] === 'brand' && $t['brandId'] !== null && $t['brandId'] === $p['brandId']) {
                return true;
            }
            if ($t['type'] === 'category' && $t['path'] !== null) {
                foreach ($p['categories'] as $cp) {
                    if ($cp === $t['path'] || str_starts_with($cp, $t['path'] . '/')) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** Promotional price, clamped into the product guardrails. Null if it does not lower the store price. */
    private static function promoPrice(array $pr, array $p): ?float {
        $base = $p['storePrice'];
        $v = $pr['value'];
        switch ($pr['type']) {
            case 'fixed_price':
                $price = $v;
                break;
            case 'percent_off':
                $price = $base * (1 - $v / 100);
                break;
            case 'amount_off':
                $price = $base - $v;
                break;
            default:
                return null;
        }
        if ($p['priceMin'] !== null) {
            $price = max($price, $p['priceMin']);
        }
        if ($p['priceMax'] !== null) {
            $price = min($price, $p['priceMax']);
        }
        $price = round($price, 2);
        return $price < $base ? $price : null;
    }

    /** Best (lowest price, then highest priority) promotion for a product at this moment. */
    private static function bestPromo(array $p, array $promos, DateTimeImmutable $now): ?array {
        $best = null;
        foreach ($promos as $pr) {
            if (!self::promoOn($pr, $now) || !self::promoTargets($pr, $p)) {
                continue;
            }
            $price = self::promoPrice($pr, $p);
            if ($price === null) {
                continue;
            }
            if ($best === null || $price < $best['price'] || ($price == $best['price'] && $pr['priority'] > $best['promo']['priority'])) {
                $best = ['promo' => $pr, 'price' => $price];
            }
        }
        return $best;
    }

    /** In stock in a store: the store has the product (a row), its availability switch is on, and when stock is counted it is above zero. */
    private static function inStock(?array $row): bool
    {
        if ($row === null || (int) ($row['spr_IsAvailable'] ?? 1) !== 1) {
            return false;
        }
        return (int) ($row['spr_IsInventoryTracked'] ?? 0) !== 1 || (int) ($row['spr_StockQuantity'] ?? 0) > 0;
    }

    /** Active products. With a store: sellable there (row exists and spr_IsSellable), in stock now, store price and options. */
    private static function products(DtlSql $db, ?array $store, DateTimeImmutable $now, array $paths, array $promos): array {
        $rows = $db->all("SELECT p.*, (SELECT pi.pim_Url FROM web_product_images pi WHERE pi.pim_ProductID = p.prd_ID
            ORDER BY pi.pim_IsPrimary DESC, pi.pim_SortOrder, pi.pim_ID LIMIT 1) AS img_url
            FROM web_products p WHERE p.prd_IsActive = 1 ORDER BY p.prd_SortOrder, p.prd_ID");

        $sprs = [];
        $sops = [];
        if ($store) {
            foreach ($db->all('SELECT * FROM web_store_products WHERE spr_StoreID = ?', [$store['id']]) as $r) {
                $sprs[(int) $r['spr_ProductID']] = $r;
            }
            foreach ($db->all('SELECT * FROM web_store_options WHERE sop_StoreID = ?', [$store['id']]) as $r) {
                $sops[(int) $r['sop_OptionID']] = $r;
            }
        }

        $cats = [];
        foreach ($db->all('SELECT pca_ProductID, pca_CategoryID FROM web_product_categories ORDER BY pca_SortOrder, pca_ID') as $r) {
            $cats[(int) $r['pca_ProductID']][] = (int) $r['pca_CategoryID'];
        }
        $groups = [];
        foreach ($db->all('SELECT pog.pog_ProductID, og.opg_ID, og.opg_Name, og.opg_MinSelect, og.opg_MaxSelect,
            pog.pog_MinSelectOverride, pog.pog_MaxSelectOverride
            FROM web_product_option_groups pog JOIN web_option_groups og ON og.opg_ID = pog.pog_OptionGroupID AND og.opg_IsActive = 1
            ORDER BY pog.pog_SortOrder, pog.pog_ID') as $r) {
            $groups[(int) $r['pog_ProductID']][] = $r;
        }
        $opts = [];
        foreach ($db->all('SELECT opt_ID, opt_OptionGroupID, opt_Name, opt_PriceDelta, opt_LinkedProductID FROM web_options
            WHERE opt_IsActive = 1 ORDER BY opt_SortOrder, opt_ID') as $r) {
            $opts[(int) $r['opt_OptionGroupID']][] = $r;
        }
        $comps = [];
        foreach ($db->all('SELECT c.cmb_ComboProductID, c.cmb_Quantity, p.prd_ID, p.prd_Sku, p.prd_Name
            FROM web_combo_items c JOIN web_products p ON p.prd_ID = c.cmb_ComponentProductID ORDER BY c.cmb_ID') as $r) {
            $comps[(int) $r['cmb_ComboProductID']][] = [
                'productId' => (int) $r['prd_ID'],
                'slug' => $r['prd_Sku'],
                'name' => $r['prd_Name'],
                'quantity' => (int) ($r['cmb_Quantity'] ?? 1),
            ];
        }

        $out = [];
        foreach ($rows as $r) {
            $pid = (int) $r['prd_ID'];
            $spr = $sprs[$pid] ?? null;
            // Two separate facts per store. The row = the product exists here (its stock is counted). spr_IsSellable = it can be sold on its own.
            // A product that is not sellable stays out of the catalog, but the combos of the store can still use it.
            $sold = $store ? $spr !== null && (int) ($spr['spr_IsSellable'] ?? 1) === 1 : null;

            $from = self::parse($r['prd_DateAvailableFrom']);
            $until = self::parse($r['prd_DateAvailableUntil']);
            $inWindow = ($from === null || $now >= $from) && ($until === null || $now <= $until);
            $available = $inWindow && ($store ? ($sold && self::inStock($spr)) : true);
            if ($store && $available && ($r['prd_ProductType'] ?? '') === 'combo') {
                // A combo is offered only while each fixed item exists in this store and is in stock, whether or not that item is sellable on its own.
                foreach ($comps[$pid] ?? [] as $c) {
                    if (!self::inStock($sprs[$c['productId']] ?? null)) {
                        $available = false;
                    }
                }
            }

            $storePrice = $spr !== null && $spr['spr_PriceOverride'] !== null ? (float) $spr['spr_PriceOverride'] : (float) $r['prd_Price'];

            $catIds = array_values(array_unique(array_merge([(int) $r['prd_CategoryID']], $cats[$pid] ?? [])));
            $catPaths = [];
            foreach ($catIds as $cid) {
                if (isset($paths[$cid])) {
                    $catPaths[] = $paths[$cid];
                }
            }
            $primary = $catPaths[0] ?? '';

            // A combo asks for its own groups first, then for the groups of its fixed main products (e.g. the condiments of the hot dog).
            // A group already present is not asked twice, and the choice is made once per combo, whatever the quantity of the main product.
            $groupRows = $groups[$pid] ?? [];
            if (($r['prd_ProductType'] ?? '') === 'combo') {
                $have = array_map(fn($g) => (int) $g['opg_ID'], $groupRows);
                foreach ($comps[$pid] ?? [] as $c) {
                    foreach ($groups[$c['productId']] ?? [] as $g) {
                        if (!in_array((int) $g['opg_ID'], $have, true)) {
                            $have[] = (int) $g['opg_ID'];
                            $groupRows[] = $g;
                        }
                    }
                }
            }
            $groupsOut = [];
            foreach ($groupRows as $g) {
                $gid = (int) $g['opg_ID'];
                $optsOut = [];
                foreach ($opts[$gid] ?? [] as $o) {
                    $so = $sops[(int) $o['opt_ID']] ?? null;
                    // With a store: offered only when a web_store_options row exists; sop_IsAvailable is today's sweep.
                    $optsOut[] = [
                        'id' => (int) $o['opt_ID'],
                        'name' => $o['opt_Name'],
                        'priceDelta' => $so !== null && $so['sop_PriceDeltaOverride'] !== null
                            ? (float) $so['sop_PriceDeltaOverride'] : (float) $o['opt_PriceDelta'],
                        // An option that stands for a catalog product (a combo's drink) also needs that product sold, and in stock, in this store.
                        'offered' => $store ? $so !== null && ($o['opt_LinkedProductID'] === null || isset($sprs[(int) $o['opt_LinkedProductID']])) : true,
                        'available' => $store ? ($so !== null && (int) ($so['sop_IsAvailable'] ?? 1) === 1
                            && ($o['opt_LinkedProductID'] === null || self::inStock($sprs[(int) $o['opt_LinkedProductID']] ?? null))) : true,
                    ];
                }
                $groupsOut[] = [
                    'id' => $gid,
                    'name' => $g['opg_Name'],
                    'min' => (int) ($g['pog_MinSelectOverride'] ?? $g['opg_MinSelect'] ?? 0),
                    'max' => (int) ($g['pog_MaxSelectOverride'] ?? $g['opg_MaxSelect'] ?? 1),
                    'options' => $optsOut,
                ];
            }

            $pricing = [
                'dbId' => $pid,
                'brandId' => $r['prd_BrandID'] !== null ? (int) $r['prd_BrandID'] : null,
                'categories' => $catPaths,
                'storePrice' => $storePrice,
                'priceMin' => $r['prd_PriceMin'] !== null ? (float) $r['prd_PriceMin'] : null,
                'priceMax' => $r['prd_PriceMax'] !== null ? (float) $r['prd_PriceMax'] : null,
            ];
            $best = $store ? self::bestPromo($pricing, $promos, $now) : null;

            $out[] = [
                'id' => $pid,
                'slug' => $r['prd_Sku'],
                'name' => $r['prd_Name'],
                'shortName' => $r['prd_ShortName'] ?: $r['prd_Name'],
                'description' => $r['prd_Description'],
                'unitLabel' => $r['prd_UnitLabel'],
                'type' => $r['prd_ProductType'] ?: 'simple',
                // Any product with option groups opens its options first, even if prd_IsCustomizable was never set.
                'customizable' => (int) $r['prd_IsCustomizable'] === 1 || $groupsOut !== [],
                'prepMinutes' => $r['prd_PrepMinutes'] !== null ? (int) $r['prd_PrepMinutes'] : null,
                'categories' => $catPaths,
                'primaryCategory' => $primary,
                'tint' => self::tint($r['prd_Tint'] ?? null, $primary),
                'image' => $r['img_url'] ?: null,
                'brandId' => $pricing['brandId'],
                'price' => (float) $r['prd_Price'],
                'storePrice' => $storePrice,
                'salePrice' => $best ? $best['price'] : $storePrice,
                'promo' => $best ? [
                    'id' => $best['promo']['id'],
                    'name' => $best['promo']['name'],
                    'type' => $best['promo']['type'],
                    'value' => $best['promo']['value'],
                    'endsOn' => $best['promo']['to'] ? $best['promo']['to']->format('Y-m-d') : null,
                ] : null,
                'sold' => $sold,
                'available' => $available,
                'featured' => $spr !== null && (int) ($spr['spr_IsFeatured'] ?? 0) === 1,
                'sort' => $spr !== null && $spr['spr_SortOrder'] !== null ? (int) $spr['spr_SortOrder'] : (int) $r['prd_SortOrder'],
                'optionGroups' => $groupsOut,
                'components' => $comps[$pid] ?? [],
            ];
        }
        usort($out, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $out;
    }

    /** Banners active now. With a store, only the ones assigned to it. */
    private static function banners(DtlSql $db, ?array $store, DateTimeImmutable $now, array $products, array $promos, array $paths): array {
        $rows = $db->all('SELECT * FROM web_banners WHERE ban_IsActive = 1 ORDER BY ban_SortOrder, ban_ID');
        $bst = [];
        if ($store) {
            foreach ($db->all('SELECT bst_BannerID, bst_SortOrder FROM web_banner_stores WHERE bst_StoreID = ?', [$store['id']]) as $r) {
                $bst[(int) $r['bst_BannerID']] = $r;
            }
        }
        $productsById = [];
        foreach ($products as $p) {
            $productsById[$p['id']] = $p;
        }
        $promoById = [];
        foreach ($promos as $pr) {
            $promoById[$pr['id']] = $pr;
        }

        $out = [];
        foreach ($rows as $r) {
            $bid = (int) $r['ban_ID'];
            if ($store && !isset($bst[$bid])) {
                continue;
            }
            $from = self::parse($r['ban_DateStarts']);
            $to = self::parse($r['ban_DateEnds']);
            if (($from && $now < $from) || ($to && $now > $to)) {
                continue;
            }

            $prod = null;
            $cat = null;
            $url = null;
            switch ($r['ban_LinkType']) {
                case 'product':
                    $prod = $r['ban_ProductID'] ? ($productsById[(int) $r['ban_ProductID']] ?? null) : null;
                    break;
                case 'category':
                    $cat = $r['ban_CategoryID'] ? ($paths[(int) $r['ban_CategoryID']] ?? null) : null;
                    break;
                case 'promotion':
                    $pr = $promoById[(int) $r['ban_PromotionID']] ?? null;
                    foreach ($pr['targets'] ?? [] as $t) {
                        if ($t['type'] === 'product' && isset($productsById[$t['productId']])) {
                            $prod = $productsById[$t['productId']];
                            break;
                        }
                        if ($t['type'] === 'category' && $t['path'] !== null) {
                            $cat = $t['path'];
                            break;
                        }
                    }
                    break;
                case 'url':
                    $url = $r['ban_LinkUrl'] ?: null;
                    break;
            }

            $link = null;
            $tint = 't-gris';
            $img = null;
            if ($prod) {
                $link = ['type' => 'product', 'slug' => $prod['slug']];
                $tint = $prod['tint'];
                $img = $prod['image'];
            } elseif ($cat) {
                $link = ['type' => 'category', 'path' => $cat];
                $tint = self::TOP_TINTS[explode('/', $cat)[0]] ?? 't-gris';
                foreach ($products as $p) {
                    $first = $p['categories'][0] ?? '';
                    if ($p['image'] && ($first === $cat || str_starts_with($first, $cat . '/'))) {
                        $img = $p['image'];
                        break;
                    }
                }
            } elseif ($url) {
                $link = ['type' => 'url', 'url' => $url];
            }

            $out[] = [
                'id' => $bid,
                'overline' => $r['ban_Overline'],
                'title' => $r['ban_Title'],
                'subtitle' => $r['ban_Subtitle'],
                'theme' => self::theme($r['ban_Theme'] ?? null, $tint),
                'image' => $r['ban_ImageUrl'] ?: $img,
                'link' => $link,
                'from' => $from ? $from->format('Y-m-d') : null,
                'to' => $to ? $to->format('Y-m-d') : null,
                'sort' => $store && $bst[$bid]['bst_SortOrder'] !== null ? (int) $bst[$bid]['bst_SortOrder'] : (int) $r['ban_SortOrder'],
            ];
        }
        usort($out, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $out;
    }

    /* ====================================================================
     * Orders: writes
     * ==================================================================== */

    private static function settings(DtlSql $db): array {
        $prefix = 'DTL-';
        $start = 10482;
        foreach ($db->all("SELECT stg_Key, stg_Value FROM web_settings WHERE stg_Key IN ('order_number_prefix','order_number_start')") as $r) {
            if ($r['stg_Key'] === 'order_number_prefix') {
                $prefix = (string) $r['stg_Value'];
            } else {
                $start = (int) $r['stg_Value'];
            }
        }
        return ['prefix' => $prefix, 'start' => $start];
    }

    private static function upsertCustomer(DtlSql $db, string $phone, ?string $name, ?string $email, int $wa, int $storeId, string $fulfilment, string $nit, string $invName, ?string $invAddr): int {
        $row = $db->one('SELECT cus_ID, cus_IsBlocked FROM web_customers WHERE cus_PhoneNumber = ?', [$phone]);
        if ($row) {
            if ((int) $row['cus_IsBlocked'] === 1) {
                throw new StorefrontError(403, 'No podemos aceptar pedidos de este número. Comunícate con la tienda.');
            }
            $db->exec('UPDATE web_customers SET cus_FirstName = COALESCE(?, cus_FirstName), cus_Email = COALESCE(?, cus_Email),
                cus_IsWhatsAppOptIn = ?, cus_InvoiceNit = ?, cus_InvoiceName = ?, cus_InvoiceAddress = ?,
                cus_FavoriteStoreID = ?, cus_LastFulfilmentType = ?, cus_DateLastOrder = NOW() WHERE cus_ID = ?',
                [$name, $email, $wa, $nit, $invName, $invAddr, $storeId, $fulfilment, (int) $row['cus_ID']]);
            return (int) $row['cus_ID'];
        }
        return $db->insert('INSERT INTO web_customers (cus_UUID, cus_PhoneNumber, cus_FirstName, cus_Email, cus_InvoiceNit,
            cus_InvoiceName, cus_InvoiceAddress, cus_IsWhatsAppOptIn, cus_FavoriteStoreID, cus_LastFulfilmentType, cus_DateLastOrder)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [self::uuid(), $phone, $name, $email, $nit, $invName, $invAddr, $wa, $storeId, $fulfilment]);
    }

    /** Reuses an identical saved address of the customer, else stores a new one. */
    private static function upsertAddress(DtlSql $db, int $cusId, array $a): int {
        $id = $db->scalar('SELECT adr_ID FROM web_addresses WHERE adr_CustomerID = ? AND adr_AddressType = ?
            AND adr_Zona <=> ? AND adr_Calle <=> ? AND adr_Avenida <=> ? AND adr_HouseNumber <=> ?
            AND adr_BuildingID <=> ? AND adr_Unit <=> ? AND adr_Reference <=> ? LIMIT 1',
            [$cusId, $a['type'], $a['zona'], $a['calle'], $a['avenida'], $a['house'], $a['buildingId'], $a['unit'], $a['reference']]);
        if ($id) {
            $db->exec('UPDATE web_addresses SET adr_DateLastUsed = NOW() WHERE adr_ID = ?', [(int) $id]);
            return (int) $id;
        }
        return $db->insert('INSERT INTO web_addresses (adr_UUID, adr_CustomerID, adr_AddressType, adr_Zona, adr_Calle, adr_Avenida,
            adr_HouseNumber, adr_BuildingID, adr_Unit, adr_Reference, adr_IsDefault, adr_DateLastUsed)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())',
            [self::uuid(), $cusId, $a['type'], $a['zona'], $a['calle'], $a['avenida'], $a['house'], $a['buildingId'], $a['unit'], $a['reference']]);
    }

    private static function buildingName(array $zone, ?int $buildingId): ?string {
        foreach ($zone['buildings'] as $b) {
            if ($b['id'] === $buildingId) {
                return $b['name'];
            }
        }
        return null;
    }

    /* ====================================================================
     * Orders: reads
     * ==================================================================== */

    /** The order with this UUID when the phone matches its checkout phone, else a 404 (denyOrder). */
    private static function loadOrder(DtlSql $db, string $uuid, mixed $phoneRaw, bool $lock = false): array {
        $given = self::phoneDigits($phoneRaw);
        $o = $db->one('SELECT o.*, s.sto_Code, s.sto_Name, s.sto_ShortName, s.sto_AddressLine, s.sto_Phone,
            s.sto_DeliveryEtaMinutes, s.sto_DeliveryEtaMinutesMin, s.sto_PickupReadyMinutes
            FROM web_orders o JOIN web_stores s ON s.sto_ID = o.ord_StoreID WHERE o.ord_UUID = ?' . ($lock ? ' FOR UPDATE' : ''), [$uuid]);
        if (!$o || !self::phoneMatches($o['ord_CustomerPhone'], $given)) {
            if ($lock && $db->inTransaction()) {
                $db->rollback();
            }
            self::denyOrder();
        }
        return $o;
    }

    /** Public-facing order summary for the tracking screen. Only the order's own data; no staff ids or internal notes. */
    private static function orderView(DtlSql $db, array $o): array {
        $oid = (int) $o['ord_ID'];
        $eta = self::eta($o);

        $itemRows = $db->all("SELECT ori.*, p.prd_Sku, p.prd_CategoryID, c.cat_Path,
            (SELECT pi.pim_Url FROM web_product_images pi WHERE pi.pim_ProductID = p.prd_ID
                ORDER BY pi.pim_IsPrimary DESC, pi.pim_SortOrder, pi.pim_ID LIMIT 1) AS img_url
            FROM web_order_items ori
            JOIN web_products p ON p.prd_ID = ori.ori_ProductID
            LEFT JOIN web_categories c ON c.cat_ID = p.prd_CategoryID
            WHERE ori.ori_OrderID = ? AND ori.ori_PickStatus NOT IN ('removed', 'replaced') ORDER BY ori.ori_ID", [$oid]);

        $optsByItem = [];
        $itemIds = array_map(fn($r) => (int) $r['ori_ID'], $itemRows);
        if ($itemIds) {
            $in = implode(',', $itemIds);
            foreach ($db->all("SELECT oio.oio_OrderItemID, oio.oio_OptionID, oio.oio_OptionGroupName, oio.oio_OptionName,
                oio.oio_PriceDelta, opt.opt_OptionGroupID
                FROM web_order_item_options oio LEFT JOIN web_options opt ON opt.opt_ID = oio.oio_OptionID
                WHERE oio.oio_OrderItemID IN ($in) ORDER BY oio.oio_ID") as $r) {
                $optsByItem[(int) $r['oio_OrderItemID']][] = $r;
            }
        }

        $items = [];
        $count = 0;
        foreach ($itemRows as $r) {
            $iid = (int) $r['ori_ID'];
            $optIds = [];
            $names = [];
            $optList = [];
            foreach ($optsByItem[$iid] ?? [] as $op) {
                $optIds[(int) $op['opt_OptionGroupID']][] = (int) $op['oio_OptionID'];
                $names[] = $op['oio_OptionName'];
                $optList[] = ['group' => $op['oio_OptionGroupName'], 'name' => $op['oio_OptionName'], 'priceDelta' => (float) $op['oio_PriceDelta']];
            }
            $qty = (int) $r['ori_Quantity'];
            $count += $qty;
            $items[] = [
                'id' => $iid,
                'productId' => (int) $r['ori_ProductID'],
                'slug' => $r['prd_Sku'],
                'name' => $r['ori_ProductName'],
                'qty' => $qty,
                'image' => $r['img_url'] ?: null,
                'tint' => self::TOP_TINTS[explode('/', ltrim((string) $r['cat_Path'], '/'))[0]] ?? 't-gris',
                'unitPrice' => (float) $r['ori_UnitPrice'],
                'optionsTotal' => (float) $r['ori_OptionsTotal'],
                'lineTotal' => (float) $r['ori_LineTotal'],
                'optionsText' => implode(' · ', $names),
                'optionIds' => (object) $optIds,
                'options' => $optList,
                'note' => $r['ori_SpecialInstructions'],
            ];
        }

        $timeline = array_map(fn($e) => [
            'from' => $e['ose_FromStatus'],
            'to' => $e['ose_ToStatus'],
            'by' => $e['ose_ChangedByType'],
            'at' => $e['ose_DateCreated'],
        ], $db->all('SELECT ose_FromStatus, ose_ToStatus, ose_ChangedByType, ose_DateCreated FROM web_order_status_events WHERE ose_OrderID = ? ORDER BY ose_ID', [$oid]));

        $cancellation = null;
        if (in_array($o['ord_Status'], ['CANCELLED', 'REJECTED'], true)) {
            $label = null;
            if ($o['ord_CancellationReasonID']) {
                $label = $db->scalar('SELECT crs_Label FROM web_cancellation_reasons WHERE crs_ID = ?', [(int) $o['ord_CancellationReasonID']]) ?: null;
            }
            $cancellation = [
                'by' => $o['ord_CancelledByType'],
                'reason' => $label,
                // Staff notes are internal; only the customer's own cancellation note is shown back to them.
                'note' => $o['ord_CancelledByType'] === 'customer' ? $o['ord_CancellationNote'] : null,
                'at' => $o['ord_DateCancelled'],
                'fromStatus' => $o['ord_CancelledFromStatus'],
            ];
        }

        // Pending, unexpired change proposal with its adjustments (token left out: the customer already has the link).
        $change = dtl_change_for_order($db, $oid);
        if ($change !== null) {
            unset($change['token']);
        }

        $cash = $o['ord_CashChangeFor'] !== null ? (float) $o['ord_CashChangeFor'] : null;
        $total = (float) $o['ord_TotalFinal'];
        return [
            'uuid' => $o['ord_UUID'],
            'orderNumber' => $o['ord_OrderNumber'],
            'status' => $o['ord_Status'],
            'fulfilment' => $o['ord_FulfilmentType'],
            'pickup' => $o['ord_FulfilmentType'] === 'pickup',
            'store' => [
                'slug' => self::slugFor((string) $o['sto_Code']),
                'name' => $o['sto_Name'],
                'short' => $o['sto_ShortName'] ?: $o['sto_Name'],
                'address' => $o['sto_AddressLine'],
                'phone' => $o['sto_Phone'],
                'etaMinutes' => $eta[1],
                'etaMinutesMin' => $eta[0],
                'pickupReadyMinutes' => $o['sto_PickupReadyMinutes'] !== null ? (int) $o['sto_PickupReadyMinutes'] : null,
            ],
            'placedAt' => $o['ord_DateCreated'],
            'scheduledStart' => $o['ord_DateScheduledStart'] ? substr($o['ord_DateScheduledStart'], 0, 16) : null,
            'address' => $o['ord_AddressText'],
            'customer' => [
                'name' => $o['ord_CustomerName'],
                'phone' => self::phoneDisplay((string) $o['ord_CustomerPhone']),
            ],
            'notes' => $o['ord_SpecialInstructions'],
            'itemCount' => $count,
            'items' => $items,
            'totals' => [
                'subtotal' => (float) $o['ord_SubtotalFinal'],
                'discount' => (float) $o['ord_DiscountTotalFinal'],
                'deliveryFee' => (float) $o['ord_DeliveryFee'],
                'total' => $total,
                'isBelowDeliveryMin' => (int) $o['ord_IsBelowDeliveryMin'] === 1,
            ],
            'payment' => [
                'method' => $o['ord_PaymentMethod'],
                'cardType' => $o['ord_CardType'],
                'paysWith' => $cash,
                'change' => $o['ord_PaymentMethod'] === 'cash' && $cash !== null ? round($cash - $total, 2) : null,
            ],
            'invoice' => [
                'nit' => $o['ord_InvoiceNit'],
                'name' => $o['ord_InvoiceName'],
                'address' => $o['ord_InvoiceAddress'],
            ],
            'cancellation' => $cancellation,
            'change' => $change,
            'timeline' => $timeline,
            'cancellable' => in_array($o['ord_Status'], self::OPEN_STATUSES, true),
        ];
    }
}
