<?php
// Buffer from the first byte so includes cannot leak BOM/whitespace into JSON.
if (ob_get_level() === 0) {
    ob_start();
}

require_once __DIR__ . '/../includes/api_bootstrap.php';
require_once __DIR__ . '/../models/OrderStatusService.php';
// Older production configs may not load sensitive_data.php.
if (!function_exists('crmEncryptSensitiveValue')) {
    require_once __DIR__ . '/../includes/sensitive_data.php';
}

api_bootstrap([
    'post' => true,
    'csrf' => true,
    'rate' => ['action' => 'order_full', 'max' => 30, 'window' => 60],
]);

/**
 * Read an optional numeric POST field; empty string keeps the current DB value.
 */
$crmReadOptionalMoney = static function (string $key, $fallback): float {
    if (!array_key_exists($key, $_POST) || $_POST[$key] === '' || $_POST[$key] === null) {
        $value = (float)$fallback;
    } elseif (!is_numeric($_POST[$key])) {
        throw new Exception(__('missing_data'));
    } else {
        $value = (float)$_POST[$key];
    }
    if (!is_finite($value) || $value < 0) {
        throw new Exception(__('missing_data'));
    }
    return $value;
};

$order_id = $_POST['order_id'] ?? null;
if (!$order_id) {
    api_json_exit(['success' => false, 'message' => __('missing_id')]);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
    $stmt->execute([$order_id]);
    $current = $stmt->fetch();

    if (!$current) {
        throw new Exception('Order not found');
    }

    if (!currentUserCanEditOrder($order_id)) {
        throw new Exception(__('access_denied_msg'));
    }

    OrderStatusService::assertFormCurrent($current, $_POST['order_version'] ?? null);
    $is_admin = hasPermission('admin_access');
    $new_status = $_POST['status'] ?? $current['status'];
    $canonical_new_status = canonicalOrderStatus($new_status);
    if (!in_array($canonical_new_status, getAllStatuses(), true)) {
        throw new Exception('Invalid status');
    }
    $new_status = getOrderStatusStorageValue($canonical_new_status);

    $incoming_final_cost = $crmReadOptionalMoney('final_cost', $current['final_cost'] ?? 0);
    $incoming_shipping = trim((string)($_POST['shipping_method'] ?? $current['shipping_method'] ?? ''));
    if ($incoming_shipping === '') {
        $incoming_shipping = (string)($current['shipping_method'] ?? '');
    }

    $incoming_order_type = isset($_POST['order_type'])
        ? trim((string)$_POST['order_type'])
        : (string)($current['order_type'] ?? 'Non-Warranty');
    $allowed_order_types = ['Non-Warranty', 'Warranty'];
    if (
        isset($_POST['order_type'])
        && $incoming_order_type !== (string)($current['order_type'] ?? '')
        && !in_array($incoming_order_type, $allowed_order_types, true)
    ) {
        throw new InvalidArgumentException(__('missing_data'));
    }

    $incoming_priority = isset($_POST['priority'])
        ? trim((string)$_POST['priority'])
        : (string)($current['priority'] ?? 'Normal');
    $allowed_priorities = ['Normal', 'High'];
    if (
        isset($_POST['priority'])
        && $incoming_priority !== (string)($current['priority'] ?? '')
        && !in_array($incoming_priority, $allowed_priorities, true)
    ) {
        throw new InvalidArgumentException(__('missing_data'));
    }

    $incoming_device_model = isset($_POST['device_model'])
        ? trim((string)$_POST['device_model'])
        : trim((string)($current['device_model'] ?? ''));
    if (isset($_POST['device_model']) && $incoming_device_model === '') {
        throw new InvalidArgumentException(__('missing_fields'));
    }
    $incoming_estimated_cost = $crmReadOptionalMoney('estimated_cost', $current['estimated_cost'] ?? 0);
    $incoming_extra_expenses = $is_admin
        ? $crmReadOptionalMoney('extra_expenses', $current['extra_expenses'] ?? 0)
        : (float)($current['extra_expenses'] ?? 0);
    if (
        !is_finite($incoming_estimated_cost) ||
        !is_finite($incoming_extra_expenses) ||
        $incoming_estimated_cost < 0 ||
        $incoming_extra_expenses < 0
    ) {
        throw new Exception(__('missing_data'));
    }

    $canonical_current_status = canonicalOrderStatus($current['status']);
    OrderStatusService::assertCanChangeFromTerminal(
        $canonical_current_status,
        $canonical_new_status,
        $is_admin
    );

    // Closed orders: technicians may still edit notes/description, but not the inputs
    // of revenue and payout (final cost, order type) or the customer.
    // NULL-safe: forms prefill an empty final cost with the estimate, and revenue falls back
    // final_cost -> estimated_cost, so compare against what revenue currently uses.
    $postedMoney = static function (string $key): ?float {
        $raw = $_POST[$key] ?? null;
        return ($raw === null || $raw === '') ? null : (float)$raw;
    };
    $postedFinal = $postedMoney('final_cost');
    $postedEstimate = $postedMoney('estimated_cost');
    $currentRevenueBase = $current['final_cost'] !== null ? (float)$current['final_cost'] : (float)($current['estimated_cost'] ?? 0);
    $moneyChanged = ($postedFinal !== null && abs($postedFinal - $currentRevenueBase) > 0.004)
        || ($postedEstimate !== null && abs($postedEstimate - (float)($current['estimated_cost'] ?? 0)) > 0.004)
        || (isset($_POST['order_type']) && $incoming_order_type !== (string)($current['order_type'] ?? 'Non-Warranty'));
    if (mb_strlen($incoming_shipping) > 50) {
        throw new InvalidArgumentException(__('missing_data'));
    }
    if ($moneyChanged || $incoming_shipping !== (string)($current['shipping_method'] ?? '')) {
        OrderStatusService::assertClosedOrderEditable($canonical_current_status, $is_admin);
    }

    $effective_final_for_issue = $postedFinal ?? $current['final_cost'];

    // Handover requirements guard the transition into Issued and changes to what it was
    // validated on; editing only notes of an already issued (possibly legacy) order must work.
    if (
        $canonical_new_status === 'Issued'
        && ($canonical_current_status !== 'Issued' || $moneyChanged || $incoming_shipping !== (string)($current['shipping_method'] ?? ''))
    ) {
        OrderStatusService::assertIssuedRequirements(
            $canonical_new_status,
            $effective_final_for_issue,
            $incoming_shipping !== '' ? $incoming_shipping : null,
            true,
            $incoming_order_type
        );
    }

    $incoming_cancellation_reason = trim($_POST['cancellation_reason'] ?? '');
    OrderStatusService::assertCancellationReason(
        $canonical_new_status,
        $incoming_cancellation_reason,
        tableColumnExists('orders', 'cancellation_reason'),
        true,
        $current['cancellation_reason'] ?? null
    );

    // PIN is encrypted at rest. Never wipe an existing encrypted value when the
    // form posts empty (typical after a decrypt failure in the UI), and never
    // accept raw ciphertext from the browser as a new plaintext PIN.
    if (!array_key_exists('pin_code', $_POST)) {
        $storedPinCode = $current['pin_code'];
    } else {
        $incomingPin = trim((string)$_POST['pin_code']);
        $currentPin = (string)($current['pin_code'] ?? '');
        if ($incomingPin !== '' && function_exists('crmSensitiveDataIsEncrypted') && crmSensitiveDataIsEncrypted($incomingPin)) {
            $storedPinCode = $current['pin_code'];
        } elseif ($incomingPin === '' && function_exists('crmSensitiveDataIsEncrypted') && crmSensitiveDataIsEncrypted($currentPin)) {
            $storedPinCode = $current['pin_code'];
        } else {
            $storedPinCode = crmEncryptSensitiveValue($incomingPin);
        }
    }

    $sql = "UPDATE orders SET
        customer_id = ?,
        device_model = ?,
        device_brand = ?,
        device_type = ?,
        order_type = ?,
        status = ?,
        technician_id = ?,
        estimated_cost = ?,
        final_cost = ?,
        extra_expenses = ?,
        problem_description = ?,
        technician_notes = ?,
        pin_code = ?,
        appearance = ?,
        priority = ?,
        serial_number = ?,
        serial_number_2 = ?,
        updated_at = CURRENT_TIMESTAMP";

    $new_tech_id = ($is_admin && isset($_POST['technician_id']) && $_POST['technician_id'] !== '')
        ? $_POST['technician_id']
        : $current['technician_id'];

    $new_customer_id = ($is_admin && !empty($_POST['customer_id'])) ? (int)$_POST['customer_id'] : $current['customer_id'];
    if ((int)$new_customer_id !== (int)$current['customer_id']) {
        $customerCheck = $pdo->prepare('SELECT 1 FROM customers WHERE id = ?');
        $customerCheck->execute([$new_customer_id]);
        if (!$customerCheck->fetchColumn()) {
            throw new Exception(__('missing_data'));
        }
    }
    $new_device_type = crmValidatedDeviceType($_POST['device_type'] ?? null, $current['device_type']);

    $stored_final_cost = ($postedFinal === null && $current['final_cost'] === null) ? null : $incoming_final_cost;

    $params = [
        $new_customer_id,
        $incoming_device_model,
        isset($_POST['device_brand']) ? trim((string)$_POST['device_brand']) : $current['device_brand'],
        $new_device_type,
        $incoming_order_type,
        $new_status,
        $new_tech_id,
        $incoming_estimated_cost,
        // Keep an unset final cost NULL: storing 0 would override the estimated_cost revenue fallback.
        $stored_final_cost,
        $incoming_extra_expenses,
        isset($_POST['problem_description']) ? $_POST['problem_description'] : $current['problem_description'],
        isset($_POST['technician_notes']) ? $_POST['technician_notes'] : $current['technician_notes'],
        $storedPinCode,
        isset($_POST['appearance']) ? $_POST['appearance'] : $current['appearance'],
        $incoming_priority,
        isset($_POST['serial_number']) ? $_POST['serial_number'] : $current['serial_number'],
        isset($_POST['serial_number_2']) ? $_POST['serial_number_2'] : $current['serial_number_2'],
    ];

    if (tableColumnExists('orders', 'cancellation_reason')) {
        if (in_array($canonical_new_status, OrderStatusService::REASON_REQUIRED, true) && $incoming_cancellation_reason !== '') {
            $sql .= ', cancellation_reason = ?';
            $params[] = $incoming_cancellation_reason;
        } elseif (!in_array($canonical_new_status, OrderStatusService::REASON_REQUIRED, true)) {
            $sql .= ', cancellation_reason = ?';
            $params[] = null;
        }
    }

    // The Issued gate above was validated against the posted handover method; persist it
    // so the stored order matches what was checked.
    if ($incoming_shipping !== '' && $incoming_shipping !== (string)($current['shipping_method'] ?? '')) {
        $sql .= ', shipping_method = ?';
        $params[] = $incoming_shipping;
    }

    $sql .= ' WHERE id = ?';
    $params[] = $order_id;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $effects = OrderStatusService::applyInTransaction(
        $pdo,
        (int)$order_id,
        $current['status'],
        $new_status,
        $stored_final_cost
    );

    saveDeviceModelUsage($_POST['device_brand'] ?? $current['device_brand'], $incoming_device_model);

    $pdo->commit();

    $sync_result = OrderStatusService::afterCommit(
        $pdo,
        (int)$order_id,
        $current['status'],
        $new_status,
        $stored_final_cost,
        $effects['invoice_to_sync']
    );

    // Full edit can reassign technician — notify like status change.
    OrderStatusService::notifyTechnicianReassignment(
        $pdo,
        (int)$order_id,
        $current['technician_id'],
        $new_tech_id,
        $current
    );

    api_json_exit(['success' => true, 'myinvoice_sync' => $sync_result]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('update_order_full.php: ' . $e->getMessage());
    api_json_exit(['success' => false, 'message' => publicExceptionMessage($e)]);
}
