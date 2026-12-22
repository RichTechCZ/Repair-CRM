<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'models/OrderStatusService.php';
require_once 'includes/header.php';

// ── Pagination ────────────────────────────────────────────────────────────────
$limit  = 20;
$page = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $limit)],
]) ?: 1;
$offset = ($page - 1) * $limit;

// FIX #7: Whitelist filter values to prevent unexpected SQL behavior
$allowed_statuses = array_merge(['progress'], getAllStatuses(), array_keys(getLegacyStatusMap()));
$filter_status    = in_array($_GET['filter'] ?? '', $allowed_statuses, true) ? $_GET['filter'] : null;
$dashboard_status_groups = getDashboardStatusGroups();
$canonical_filter_status = canonicalOrderStatus($filter_status ?? '');

// Technician choice is a workshop-wide filter; scoped technicians always see only their own orders.
$list_filters = crmOrderListFilters($_GET, !isTechnicianScoped());
$has_list_filters = array_filter($list_filters, static fn($v) => $v !== null && $v !== '') !== [];
$list_query = array_filter(
    ['filter' => $filter_status, 'search' => $searchValue] + $list_filters,
    static fn($v) => $v !== null && $v !== ''
);
$listUrl = static function (array $change) use ($list_query): string {
    $query = array_filter(array_merge($list_query, $change), static fn($v) => $v !== null && $v !== '');
    return 'orders.php' . ($query ? '?' . http_build_query($query) : '');
};
$filterUrl = static fn(?string $status): string => $listUrl(['filter' => $status]);
$stage_since = [];
$handover_versions = [];
$orders       = [];
$total_orders = 0;
$imei_counts  = [];
$order_parts  = [];

if (isset($pdo)) {
    try {
        // Shared search path with Dashboard topbar: same scoring, same
        // optional-index fallback, with the directory's own technician scope.
        $orders_technician_id = null;
        if (isTechnicianScoped()) {
            $orders_technician_id = (int)($_SESSION['tech_id'] ?? 0);
        }
        $search_result = searchOrdersList(
            $pdo,
            $searchValue,
            $orders_technician_id,
            $filter_status,
            $limit,
            $offset,
            clampPage: true,
            list: $list_filters
        );
        $page = intdiv($search_result['offset'], $limit) + 1;
        $orders = $search_result['orders'];
        $total_orders = $search_result['total'];

        // FIX #4: Pre-load media flags in one query instead of N+1 in loop
        $has_media_ids = [];
        if (!empty($orders)) {
            $order_ids    = array_column($orders, 'id');
            $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
            $m_stmt       = $pdo->prepare(
                "SELECT order_id FROM order_attachments WHERE order_id IN ($placeholders) GROUP BY order_id"
            );
            $m_stmt->execute($order_ids);
            $has_media_ids = array_flip($m_stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        if (!empty($orders)) {
            $stage_stmt = $pdo->prepare(
                'SELECT o.id, ' . crmCurrentStageStartSql() . " AS since FROM orders o WHERE o.id IN ($placeholders)"
            );
            $stage_stmt->execute($order_ids);
            $stage_since = $stage_stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            // The handover dialog saves money: send the version of the order the operator is looking at.
            $ready_ids = array_column(array_filter(
                $orders,
                static fn($row) => canonicalOrderStatus($row['status']) === 'Ready'
            ), 'id');
            if ($ready_ids) {
                $ready_stmt = $pdo->prepare('SELECT * FROM orders WHERE id IN (' . implode(',', array_fill(0, count($ready_ids), '?')) . ')');
                $ready_stmt->execute($ready_ids);
                foreach ($ready_stmt->fetchAll(PDO::FETCH_ASSOC) as $ready_row) {
                    $handover_versions[(int)$ready_row['id']] = [
                        'version' => OrderStatusService::formVersion($ready_row),
                        'reclamation' => OrderStatusService::isReclamationOrderType($ready_row['order_type']),
                    ];
                }
            }
        }

        // Pre-load IMEI/Serial duplicate counts and parts for the page (no N+1)
        if (!empty($orders)) {
            $serials = [];
            foreach ($orders as $ord) {
                if (!empty(trim((string)$ord['serial_number'])))   $serials[] = trim((string)$ord['serial_number']);
                if (!empty(trim((string)$ord['serial_number_2']))) $serials[] = trim((string)$ord['serial_number_2']);
            }
            $serials = array_values(array_unique(array_filter($serials)));
            if (!empty($serials)) {
                $sn_ph = implode(',', array_fill(0, count($serials), '?'));
                // Scoped technicians count only their own orders: the badge must not reveal how many
                // orders other technicians hold for the same device (matches api/get_imei_duplicates.php).
                $dup_scope = isTechnicianScoped() ? ' AND technician_id = ?' : '';
                $dup_scope_params = isTechnicianScoped() ? [(int)currentTechnicianId()] : [];
                $dup_stmt = $pdo->prepare(
                    "SELECT sn, COUNT(*) AS cnt FROM (
                        SELECT serial_number AS sn FROM orders
                            WHERE serial_number IN ($sn_ph) AND serial_number <> ''$dup_scope
                        UNION ALL
                        SELECT serial_number_2 AS sn FROM orders
                            WHERE serial_number_2 IN ($sn_ph) AND serial_number_2 <> ''$dup_scope
                    ) AS combined GROUP BY sn HAVING cnt > 1"
                );
                $dup_stmt->execute(array_merge($serials, $dup_scope_params, $serials, $dup_scope_params));
                foreach ($dup_stmt->fetchAll() as $dup_row) {
                    $imei_counts[$dup_row['sn']] = (int)$dup_row['cnt'];
                }
            }

            // Financial breakdown (parts + extra expenses) is admin-only.
            // Covers users-table admin and technicians with admin_access
            // (e.g. Shaydovskyy Andriy).
            if (hasPermission('admin_access')) {
                $order_ids = array_map('intval', array_column($orders, 'id'));
                $parts_ph = implode(',', array_fill(0, count($order_ids), '?'));
                $parts_stmt = $pdo->prepare(
                    "SELECT oi.order_id,
                            oi.quantity,
                            oi.price,
                            COALESCE(NULLIF(TRIM(oi.part_name), ''), NULLIF(TRIM(i.part_name), ''), '—') AS part_label
                     FROM order_items oi
                     LEFT JOIN inventory i ON i.id = oi.inventory_id
                     WHERE oi.order_id IN ($parts_ph)
                     ORDER BY oi.id ASC"
                );
                $parts_stmt->execute($order_ids);
                foreach ($parts_stmt->fetchAll(PDO::FETCH_ASSOC) as $part_row) {
                    $oid = (int)$part_row['order_id'];
                    $qty = max(1, (int)($part_row['quantity'] ?? 1));
                    $unit = (float)($part_row['price'] ?? 0);
                    $line_total = $qty * $unit;
                    if (!isset($order_parts[$oid])) {
                        $order_parts[$oid] = ['total' => 0.0, 'lines' => []];
                    }
                    $order_parts[$oid]['total'] += $line_total;
                    $order_parts[$oid]['lines'][] = sprintf(
                        '%s ×%d — %s',
                        (string)$part_row['part_label'],
                        $qty,
                        formatMoney($line_total)
                    );
                }
            }
        }

    } catch (PDOException $e) {
        error_log('orders.php query error: ' . $e->getMessage());
        echo '<div role="alert" class="alert alert-danger">' . e(__('error_loading_data')) . '</div>';
        require 'includes/footer.php';
        return;
    }
}

$total_pages = $total_orders > 0 ? (int)ceil($total_orders / $limit) : 1;

$order_templates_raw = trim((string)get_setting('order_templates', ''));
$order_templates = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $order_templates_raw))));

$order_note_templates_raw = trim((string)get_setting('order_note_templates', ''));
$order_note_templates = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $order_note_templates_raw))));

// Status tiles: one GROUP BY query for all groups.
$s_new = $s_pending = $s_progress = $s_ready = 0;
if (isset($pdo)) {
    try {
        $dashboard_technician_id = null;
        if (isTechnicianScoped()) {
            $dashboard_technician_id = (int)($_SESSION['tech_id'] ?? 0);
        }
        $status_counts = countOrdersByStatusGroups($dashboard_status_groups, $dashboard_technician_id);
        $s_new = $status_counts['new'];
        $s_pending = $status_counts['pending'];
        $s_progress = $status_counts['progress'];
        $s_ready = $status_counts['ready'];
    } catch (PDOException $e) {
        error_log('orders.php stats error: ' . $e->getMessage());
    }
}

// Technicians for the New Order and Quick Edit modals (request-cached helper).
$techs_list = getActiveTechnicians();

$order_form_error = trim((string)($_SESSION['order_form_error'] ?? ''));
unset($_SESSION['order_form_error']);
$order_form_old = (isset($_SESSION['order_form_old']) && is_array($_SESSION['order_form_old'])) ? $_SESSION['order_form_old'] : null;
unset($_SESSION['order_form_old']);

$open_new_order_modal = (($_GET['new_order'] ?? '') === '1');
$order_prefill_customer = null;
if ($order_form_old === null && isset($pdo)) {
    $prefill_customer_id = filter_input(INPUT_GET, 'customer_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($prefill_customer_id && currentUserCanCreateOrderForCustomer($prefill_customer_id)) {
        try {
            $pc_stmt = $pdo->prepare('SELECT id, first_name, last_name, company, phone FROM customers WHERE id = ? LIMIT 1');
            $pc_stmt->execute([$prefill_customer_id]);
            if ($pc_row = $pc_stmt->fetch(PDO::FETCH_ASSOC)) {
                $pc_name = trim(($pc_row['last_name'] ?? '') . ' ' . ($pc_row['first_name'] ?? ''));
                $pc_company = trim((string)($pc_row['company'] ?? ''));
                if ($pc_company !== '') {
                    $pc_name = $pc_company . ($pc_name !== '' ? ' (' . $pc_name . ')' : '');
                }
                $pc_phone = trim((string)($pc_row['phone'] ?? ''));
                $order_prefill_customer = [
                    'customer_id' => (int)$pc_row['id'],
                    'customer_label' => $pc_name . ($pc_phone !== '' ? ' (' . $pc_phone . ')' : ''),
                ];
            }
        } catch (PDOException $e) {
            error_log('orders.php customer prefill: ' . $e->getMessage());
        }
    }
}
?>

<section class="workspace-overview workspace-overview--orders ui-ready" aria-labelledby="orders-overview-title">
    <div class="workspace-overview__head">
        <div class="workspace-overview__copy">
            <h1 id="orders-overview-title"><?php echo __('orders'); ?></h1>
            <p class="workspace-overview__total">
                <?php echo __('all_orders'); ?>: <strong class="financial-number"><?php echo $total_orders; ?></strong>
            </p>
        </div>
        <form action="<?php echo e($search_action); ?>" method="GET" class="workspace-overview__search" role="search">
            <?php foreach ($list_query as $key => $value): if ($key === 'search') continue; ?>
                <input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>">
            <?php endforeach; ?>
            <label for="ordersSearch" class="visually-hidden"><?php echo e(__('search_placeholder')); ?></label>
            <div class="search-shell">
                <span class="search-shell__icon" aria-hidden="true"></span>
                <input id="ordersSearch" type="search" name="search" maxlength="512" class="form-control" placeholder="<?php echo e($search_placeholder); ?>" value="<?php echo e($searchValue); ?>">
                <button class="btn btn-primary btn-sm px-3" type="submit"><?php echo e(__('search_btn')); ?></button>
            </div>
        </form>
        <div class="page-actions order-list-primary<?php echo $searchValue === '' ? '' : ' order-list-primary--searching'; ?>">
            <?php if ($searchValue !== ''): ?>
                <a href="<?= e($listUrl(['search' => ''])) ?>" class="btn btn-outline-secondary"><?= e(__('reset_search')) ?></a>
            <?php endif; ?>
            <button class="btn btn-primary order-list-new" data-bs-toggle="modal" data-bs-target="#newOrderModal">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <span><?php echo __('new_order'); ?></span>
            </button>
        </div>
    </div>

    <div class="workspace-overview__metrics workspace-overview__metrics--four" aria-label="<?php echo e(__('status')); ?>">
        <a href="<?= e($filterUrl('Accepted')) ?>" class="workspace-overview__metric <?php echo $canonical_filter_status == 'Accepted' ? 'is-active' : ''; ?>">
            <span class="workspace-overview__metric-label"><?php echo __('new_orders'); ?></span>
            <span class="workspace-overview__metric-data">
                <strong class="workspace-overview__metric-value financial-number"><?php echo $s_new; ?></strong>
                <?php echo getStatusBadge('Accepted'); ?>
            </span>
        </a>
        <a href="<?= e($filterUrl('Approval')) ?>" class="workspace-overview__metric <?php echo $canonical_filter_status == 'Approval' ? 'is-active' : ''; ?>">
            <span class="workspace-overview__metric-label"><?php echo __('pending_approval_orders'); ?></span>
            <span class="workspace-overview__metric-data">
                <strong class="workspace-overview__metric-value financial-number"><?php echo $s_pending; ?></strong>
                <?php echo getStatusBadge('Approval'); ?>
            </span>
        </a>
        <a href="<?= e($filterUrl('progress')) ?>" class="workspace-overview__metric <?php echo $filter_status === 'progress' ? 'is-active' : ''; ?>">
            <span class="workspace-overview__metric-label"><?php echo __('in_progress_orders'); ?></span>
            <span class="workspace-overview__metric-data">
                <strong class="workspace-overview__metric-value financial-number"><?php echo $s_progress; ?></strong>
            </span>
        </a>
        <a href="<?= e($filterUrl('Ready')) ?>" class="workspace-overview__metric <?php echo $canonical_filter_status == 'Ready' ? 'is-active' : ''; ?>">
            <span class="workspace-overview__metric-label"><?php echo __('queue_ready'); ?></span>
            <span class="workspace-overview__metric-data">
                <strong class="workspace-overview__metric-value financial-number"><?php echo $s_ready; ?></strong>
                <?php echo getStatusBadge('Ready'); ?>
            </span>
        </a>
    </div>
</section>

<?php if ($order_form_error !== ''): ?>
<div class="alert alert-danger order-created-feedback" role="alert">
    <?php echo e($order_form_error); ?>
</div>
<?php endif; ?>

<?php $created_order_id = filter_input(INPUT_GET, 'created_order_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); ?>
<?php if ($created_order_id): ?>
<div class="alert alert-success order-created-feedback d-flex flex-wrap align-items-center justify-content-between gap-3" role="status">
    <div>
        <strong><?php echo e(sprintf(__('order_created'), $created_order_id)); ?></strong>
        <div class="small text-white-75 mt-1"><?php echo e(__('order_created_hint')); ?></div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="view_order.php?id=<?php echo (int)$created_order_id; ?>" class="btn btn-outline-secondary btn-sm"><?php echo __('open_btn'); ?></a>
        <button class="btn btn-primary btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#newOrderModal"><?php echo __('new_order'); ?></button>
    </div>
</div>
<?php endif; ?>

<?php if($filter_status): ?>
    <?php $status_label = $filter_status === 'progress' ? __('in_progress_orders') : getStatusLabel($filter_status); ?>
    <div class="mb-4">
        <a class="summary-chip" href="<?= e($filterUrl(null)) ?>" aria-label="<?= e(__('clear_filter') . ': ' . $status_label) ?>"><?= e($status_label) ?> <span aria-hidden="true">×</span></a>
    </div>
<?php endif; ?>

<div class="card glass-card shadow-sm ui-ready">
    <div class="order-filters">
        <button type="button" class="btn btn-outline-secondary order-filters__toggle d-md-none" data-bs-toggle="collapse" data-bs-target="#orderFilters" aria-controls="orderFilters" aria-expanded="<?= $has_list_filters ? 'true' : 'false' ?>">
            <i class="fas fa-sliders me-2" aria-hidden="true"></i><?= e(__('order_filters')) ?>
        </button>
        <form action="orders.php" method="GET" id="orderFilters" class="collapse d-md-block <?= $has_list_filters ? 'show' : '' ?>">
            <?php if ($searchValue !== ''): ?>
                <input type="hidden" name="search" value="<?= e($searchValue) ?>">
            <?php endif; ?>
            <div class="order-filters__fields">
                <label><span><?= e(__('status')) ?></span>
                    <select name="filter" class="form-select">
                        <option value=""><?= e(__('all_orders')) ?></option>
                        <option value="progress" <?= $filter_status === 'progress' ? 'selected' : '' ?>><?= e(__('in_progress_orders')) ?></option>
                        <?php foreach (getAllStatuses() as $status_option): ?>
                            <option value="<?= e($status_option) ?>" <?= $canonical_filter_status === $status_option ? 'selected' : '' ?>><?= e(getStatusLabel($status_option)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if (!isTechnicianScoped()): ?>
                <label><span><?= e(__('technician')) ?></span>
                    <select name="technician" class="form-select">
                        <option value=""><?= e(__('order_filter_all_technicians')) ?></option>
                        <?php foreach ($techs_list as $t): ?>
                            <option value="<?= (int)$t['id'] ?>" <?= $list_filters['technician'] === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                        <?php endforeach; ?>
                        <option value="0" <?= $list_filters['technician'] === 0 ? 'selected' : '' ?>><?= e(__('order_filter_unassigned')) ?></option>
                    </select>
                </label>
                <?php endif; ?>
                <label><span><?= e(__('order_filter_from')) ?></span>
                    <input type="date" name="date_from" class="form-control" value="<?= e($list_filters['date_from']) ?>">
                </label>
                <label><span><?= e(__('order_filter_to')) ?></span>
                    <input type="date" name="date_to" class="form-control" value="<?= e($list_filters['date_to']) ?>">
                </label>
                <label><span><?= e(__('sort_label')) ?></span>
                    <select name="sort" class="form-select">
                        <?php foreach (['' => 'order_sort_newest', 'oldest' => 'order_sort_oldest', 'stage' => 'order_sort_stage', 'amount' => 'order_sort_amount'] as $sort_key => $sort_label): ?>
                            <option value="<?= e($sort_key) ?>" <?= $list_filters['sort'] === $sort_key ? 'selected' : '' ?>><?= e(__($sort_label)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="order-filters__actions">
                    <button type="submit" class="btn btn-primary"><?= e(__('apply_btn')) ?></button>
                    <?php if ($has_list_filters): ?>
                        <a class="btn btn-outline-secondary" href="<?= e($listUrl(array_fill_keys(array_keys($list_filters), null))) ?>"><?= e(__('order_filters_reset')) ?></a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive table-scroll-touch orders-table-wrap">
            <table class="table table-hover align-middle mb-0 table-mobile-cards order-list-table">
                <thead class="bg-transparent sticky-top orders-table-head">
                    <tr>
                        <th class="ps-4">ID / <?php echo __('created'); ?></th>
                        <th><?php echo __('client'); ?></th>
                        <th><?php echo __('device_model'); ?></th>
                        <th><?php echo __('problem'); ?></th>
                        <th><?php echo __('status'); ?></th>
                        <th><?php echo __('amount'); ?></th>
                        <th class="text-end pe-4"><?php echo __('action'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-white-75">
                                <div class="empty-state" role="status">
                                    <div class="empty-state__mark" aria-hidden="true"></div>
                                    <?= e(__('no_orders_found')) ?>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order): ?>
                        <?php
                            // FIX #4: use pre-loaded array instead of per-row query
                            $has_media   = isset($has_media_ids[$order['id']]);
                            $device_icon = getDeviceIcon($order['device_type']);
                        ?>
                        <tr <?php echo (($order['priority'] ?? '') === 'High') ? 'class="priority-high-row"' : ''; ?>>
                            <td class="ps-4 order-list-id" data-label="ID">
                                <a href="view_order.php?id=<?php echo (int)$order['id']; ?>" class="fw-bold text-decoration-none mobile-order-link">#<?php echo (int)$order['id']; ?></a>
                                <?php if($has_media): ?>
                                    <i class="fas fa-camera text-info ms-1" title="<?php echo __('media_files'); ?>"></i>
                                <?php endif; ?>
                                <div class="small text-white-75"><?php echo date('d.m.Y', strtotime($order['created_at'])); ?></div>
                                <?php if (($order['priority'] ?? '') === 'High'): ?>
                                    <div class="priority-chip priority-chip-animated">
                                        <i class="fas fa-bolt"></i>
                                        <span><?php echo __('high'); ?></span>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td data-label="<?php echo e(__('client')); ?>">
                                <div>
                                    <div><?php echo e(crmCustomerDisplayName($order)); ?></div>
                                    <?= crmPhoneQrTrigger($order['phone'] ?? null, 'small text-white-75') ?>
                                </div>
                            </td>
                            <td class="order-list-device" data-label="<?php echo e(__('device_model')); ?>">
                                <div class="fw-medium text-primary"><?php echo $device_icon; ?> <?php echo htmlspecialchars($order['device_brand']); ?></div>
                                <div class="small text-white-75"><?php echo htmlspecialchars($order['device_model']); ?></div>
                                <?php if(!empty($order['serial_number'])): ?>
                                    <div class="small text-white-75">
                                        <i class="fas fa-barcode me-1"></i><?php echo __('sn1'); ?>: <?php echo htmlspecialchars($order['serial_number']); ?>
                                        <?php $sn1_count = $imei_counts[trim($order['serial_number'])] ?? 0; if ($sn1_count > 1): ?>
                                            <button type="button" class="imei-dup-badge" data-sn="<?php echo e(trim($order['serial_number'])); ?>" aria-label="<?php echo e(sprintf(__('imei_duplicates_count'), $sn1_count)); ?>"><?php echo (int)$sn1_count; ?></button>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if(!empty($order['serial_number_2'])): ?>
                                    <div class="small text-white-75">
                                        <i class="fas fa-barcode me-1"></i><?php echo __('sn2'); ?>: <?php echo htmlspecialchars($order['serial_number_2']); ?>
                                        <?php $sn2_count = $imei_counts[trim($order['serial_number_2'])] ?? 0; if ($sn2_count > 1): ?>
                                            <button type="button" class="imei-dup-badge" data-sn="<?php echo e(trim($order['serial_number_2'])); ?>" aria-label="<?php echo e(sprintf(__('imei_duplicates_count'), $sn2_count)); ?>"><?php echo (int)$sn2_count; ?></button>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td data-label="<?php echo e(__('problem')); ?>">
                                <div class="small problem-snippet" title="<?php echo htmlspecialchars($order['problem_description']); ?>">
                                    <?php echo htmlspecialchars($order['problem_description']); ?>
                                </div>
                            </td>
                            <td class="order-list-status" data-label="<?php echo e(__('status')); ?>">
                                <?php echo getStatusBadge($order['status']); ?>
                                <?php if(!empty($order['shipping_method'])): ?>
                                    <div class="mt-1 small text-info"><i class="fas fa-truck me-1" aria-hidden="true"></i><?php echo e(crmShippingMethods()[$order['shipping_method']] ?? $order['shipping_method']); ?></div>
                                <?php endif; ?>
                                <div class="small text-white-75 mt-1">
                                    <span class="text-nowrap" title="<?= e(__('order_stage_since')) ?>"><i class="far fa-clock me-1" aria-hidden="true"></i><?php echo date('d.m.Y H:i', strtotime($stage_since[$order['id']] ?? $order['created_at'])); ?></span>
                                    <?php if(!empty($order['tech_name'])): ?>
                                    <span class="text-nowrap"><i class="fas fa-user-cog me-1" aria-hidden="true"></i><?php echo htmlspecialchars($order['tech_name']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="order-amount-cell" data-label="<?php echo e(__('amount')); ?>">
                                <?php
                                    $repair_total = $order['final_cost'] !== null ? (float)$order['final_cost'] : (float)($order['estimated_cost'] ?? 0);
                                    $show_amount_breakdown = hasPermission('admin_access');
                                ?>
                                <div>
                                <div class="order-amount-cell__total financial-number fw-bold text-white" title="<?php echo e(__('amount')); ?>">
                                    <?php echo e(formatMoney($repair_total)); ?>
                                </div>
                                <?php if ($show_amount_breakdown):
                                    $parts_meta = $order_parts[(int)$order['id']] ?? ['total' => 0.0, 'lines' => []];
                                    $parts_total = (float)$parts_meta['total'];
                                    $parts_tip = implode("\n", $parts_meta['lines']);
                                    $extra_exp = (float)($order['extra_expenses'] ?? 0);
                                ?>
                                    <?php if ($parts_total > 0): ?>
                                    <div class="order-amount-cell__parts small text-white-75"
                                         title="<?php echo e($parts_tip); ?>"
                                         tabindex="0"
                                         role="note"
                                         aria-label="<?php echo e(__('parts_cost') . ': ' . $parts_tip); ?>">
                                        <span class="order-amount-cell__label"><?php echo e(__('parts_cost')); ?></span>
                                        <span class="financial-number"><?php echo e(formatMoney($parts_total)); ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($extra_exp > 0): ?>
                                    <div class="order-amount-cell__extra small text-danger"
                                         title="<?php echo e(__('extra_expenses')); ?>">
                                        <span class="order-amount-cell__label"><?php echo e(__('extra_expenses')); ?></span>
                                        <span class="financial-number"><?php echo e(formatMoney($extra_exp)); ?></span>
                                    </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-end pe-4 mobile-row-actions" data-label="">
                                <?php
                                    $can_quick = hasPermission('admin_access')
                                        || (($_SESSION['role'] ?? '') === 'technician'
                                            && (int)($order['technician_id'] ?? 0) === (int)($_SESSION['tech_id'] ?? 0));
                                ?>
                                <?php
                                    $terminal_statuses = ['Issued', 'Issued Without Repair', 'Repair Cancelled'];
                                    $canonical_status = canonicalOrderStatus($order['status']);
                                    $can_cancel = !in_array($canonical_status, $terminal_statuses, true);
                                    $show_quick = $can_quick && (
                                        !in_array($canonical_status, $terminal_statuses, true) || $can_cancel
                                    );
                                ?>
                                <?php // inline quick-status buttons removed; using dropdown only ?>
                                <div class="btn-group btn-group-sm shadow-sm order-row-actions">
                                    <a href="view_order.php?id=<?php echo (int)$order['id']; ?>" class="btn btn-outline-primary d-md-none order-row-open">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                        <?php echo e(__('open_btn')); ?>
                                    </a>
                                    <?php if ($can_quick && isset($handover_versions[(int)$order['id']])): ?>
                                    <button type="button" class="btn btn-primary order-handover-btn"
                                            data-id="<?= (int)$order['id'] ?>"
                                            data-version="<?= e($handover_versions[(int)$order['id']]['version']) ?>"
                                            data-reclamation="<?= $handover_versions[(int)$order['id']]['reclamation'] ? '1' : '' ?>"
                                            data-client="<?= e(crmCustomerDisplayName($order)) ?>"
                                            data-device="<?= e(trim($order['device_brand'] . ' ' . $order['device_model'])) ?>"
                                            data-shipping="<?= e($order['shipping_method'] ?? '') ?>"
                                            data-final="<?= e($order['final_cost'] ?? '') ?>"
                                            data-estimate="<?= e($order['estimated_cost'] ?? '') ?>">
                                        <?= e(__('order_handover')) ?>
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($show_quick): ?>
                                    <div class="dropdown">
                                        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' title="<?php echo e(__('quick_status')); ?>" aria-label="<?php echo e(__('quick_status')); ?>">
                                            <i class="fas fa-bolt text-primary"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow">
                                            <?php if ($canonical_status === 'Accepted'): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="#" data-id="<?php echo (int)$order['id']; ?>" data-status="Diagnostics"><i class="fas fa-stethoscope me-2 text-primary"></i><?php echo getStatusLabel('Diagnostics'); ?></a></li>
                                            <?php elseif (in_array($canonical_status, ['Diagnostics', 'Approval', 'Waiting for Parts'], true)): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="#" data-id="<?php echo (int)$order['id']; ?>" data-status="In Repair"><i class="fas fa-tools me-2 text-warning"></i><?php echo getStatusLabel('In Repair'); ?></a></li>
                                            <?php elseif ($canonical_status === 'In Repair'): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="#" data-id="<?php echo (int)$order['id']; ?>" data-status="Waiting for Parts"><?php echo getStatusLabel('Waiting for Parts'); ?></a></li>
                                                <li><a class="dropdown-item quick-status-btn" href="#" data-id="<?php echo (int)$order['id']; ?>" data-status="Ready"><i class="fas fa-check me-2 text-success"></i><?php echo getStatusLabel('Ready'); ?></a></li>
                                            <?php endif; ?>
                                            <?php if ($can_cancel): ?>
                                                <li><a class="dropdown-item quick-status-btn" href="#" data-id="<?php echo (int)$order['id']; ?>" data-status="Repair Cancelled"><i class="fas fa-ban me-2 text-danger"></i><?php echo getStatusLabel('Repair Cancelled'); ?></a></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                    <?php endif; ?>
                                    <div class="dropdown">
                                        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' title="<?php echo e(__('print')); ?>" aria-label="<?php echo e(__('print')); ?>">
                                            <i class="fas fa-print text-white-75"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow">
                                            <li><a class="dropdown-item" href="#" data-crm-action="open-preview" data-preview-url="print_order.php?id=<?php echo (int)$order['id']; ?>" data-preview-title="Order #<?php echo (int)$order['id']; ?>"><i class="fas fa-file-invoice me-2 text-primary"></i> <?php echo __('a4_invoice'); ?></a></li>
                                            <li><a class="dropdown-item" href="#" data-crm-action="open-reception-language" data-crm-id="<?php echo (int)$order['id']; ?>"><i class="fas fa-file-import me-2 text-info"></i> <?php echo __('reception_act_thermal'); ?></a></li>
                                            <li><a class="dropdown-item" href="#" data-crm-action="open-preview" data-preview-url="print_workshop.php?id=<?php echo (int)$order['id']; ?>" data-preview-title="Workshop Order #<?php echo (int)$order['id']; ?>"><i class="fas fa-tools me-2 text-warning"></i> <?php echo __('work_order'); ?></a></li>
                                            <li><a class="dropdown-item" href="#" data-crm-action="open-preview" data-preview-url="print_thermal.php?id=<?php echo (int)$order['id']; ?>" data-preview-title="Receipt #<?php echo (int)$order['id']; ?>"><i class="fas fa-receipt me-2 text-success"></i> <?php echo __('thermal_receipt'); ?></a></li>
                                        </ul>
                                    </div>
                                    <?php if (hasPermission('admin_access')): ?>
                                    <button type="button" class="btn btn-outline-secondary accounting-btn" data-id="<?php echo (int)$order['id']; ?>" title="<?php echo e(__('accounting')); ?>" aria-label="<?php echo e(__('accounting')); ?>">
                                        <i class="fas fa-file-invoice-dollar text-success" aria-hidden="true"></i><span class="row-action-label"><?php echo e(__('accounting')); ?></span>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Pagination -->
<?php if ($total_pages > 1): ?>
<nav class="mt-4">
    <ul class="pagination flex-wrap justify-content-center">
        <?php
        $url_prefix = $list_query ? '&amp;' . e(http_build_query($list_query)) : '';
        ?>
        
        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link border-0 shadow-sm rounded-circle mx-1" aria-label="<?php echo e(__('prev_page')); ?>" href="?p=<?php echo $page - 1 . $url_prefix; ?>">
                <i class="fas fa-chevron-left"></i>
            </a>
        </li>

        <?php 
        $start = max(1, $page - 2);
        $end = min($total_pages, $page + 2);
        
        if ($start > 1) {
            echo '<li class="page-item"><a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p=1'.$url_prefix.'">1</a></li>';
            if ($start > 2) echo '<li class="page-item disabled"><span class="page-link border-0 bg-transparent">...</span></li>';
        }

        for ($i = $start; $i <= $end; $i++): 
        ?>
            <li class="page-item <?php echo $page == $i ? 'active' : ''; ?>">
                <a class="page-link border-0 shadow-sm rounded-circle mx-1" <?php echo $page === $i ? 'aria-current="page"' : ''; ?> href="?p=<?php echo $i . $url_prefix; ?>">
                    <?php echo $i; ?>
                </a>
            </li>
        <?php endfor; ?>

        <?php 
        if ($end < $total_pages) {
            if ($end < $total_pages - 1) echo '<li class="page-item disabled"><span class="page-link border-0 bg-transparent">...</span></li>';
            echo '<li class="page-item"><a class="page-link border-0 shadow-sm rounded-circle mx-1" href="?p='.$total_pages.$url_prefix.'">'.$total_pages.'</a></li>';
        }
        ?>

        <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
            <a class="page-link border-0 shadow-sm rounded-circle mx-1" aria-label="<?php echo e(__('next_page')); ?>" href="?p=<?php echo $page + 1 . $url_prefix; ?>">
                <i class="fas fa-chevron-right"></i>
            </a>
        </li>
    </ul>
</nav>
<?php endif; ?>



<div class="toast-container crm-toast-container position-fixed bottom-0 end-0 p-3">
    <div id="quickStatusToast" class="toast crm-toast crm-toast--success align-items-center" role="status" aria-live="polite" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="quickStatusToastBody"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="<?php echo e(__('close')); ?>"></button>
        </div>
    </div>
</div>



<!-- IMEI Duplicates Modal -->
<div class="modal fade" id="imeiDuplicatesModal" tabindex="-1" aria-labelledby="imeiDuplicatesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-dark bg-opacity-25 border-secondary">
                <h5 class="modal-title" id="imeiDuplicatesModalLabel">
                    <i class="fas fa-copy me-2 text-danger"></i>
                    Дубликаты: <span id="imeiModalSn" class="text-warning font-monospace"></span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
            </div>
            <div class="modal-body" id="imeiModalBody">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Загрузка...</span></div>
                </div>
            </div>
            <div class="modal-footer border-secondary">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('close'); ?></button>
            </div>
        </div>
    </div>
</div>


<!-- New Order Modal -->
<div class="modal fade" id="newOrderModal" tabindex="-1" aria-labelledby="newOrderModalTitle" data-bs-backdrop="static"
     data-draft-account="<?= e($_SESSION['user_id']) ?>"
     data-draft-done="<?= $created_order_id ? '1' : '' ?>"
     data-draft-skip="<?= $order_form_old !== null || $order_prefill_customer !== null ? '1' : '' ?>">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <form action="api/add_order.php" method="POST" enctype="multipart/form-data" data-crm-once>
                <?php echo csrfField(); ?> <!-- FIX #6: CSRF protection -->
                <div class="modal-header new-order-modal__header">
                    <div class="new-order-modal__heading">
                        <h5 class="modal-title" id="newOrderModalTitle"><?php echo __('new_order'); ?></h5>
                    </div>
                    <div class="new-order-copy" role="group" aria-label="<?php echo e(__('copy_order')); ?>">
                        <label class="visually-hidden" for="copyOrderIdInput"><?php echo e(__('copy_order_placeholder')); ?></label>
                        <span class="new-order-copy__prefix" aria-hidden="true">#</span>
                        <input type="number"
                               id="copyOrderIdInput"
                               class="form-control new-order-copy__input"
                               placeholder="<?php echo e(__('copy_order_id_placeholder')); ?>"
                               aria-label="<?php echo e(__('copy_order_placeholder')); ?>"
                               inputmode="numeric"
                               autocomplete="off"
                               min="1">
                        <button type="button" class="btn new-order-copy__button" id="copyOrderBtn" title="<?php echo e(__('copy_order_btn')); ?>">
                            <i class="fas fa-copy" aria-hidden="true"></i>
                            <span><?php echo __('copy_order_btn'); ?></span>
                        </button>
                    </div>
                    <button type="button" class="new-order-modal__close" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>">
                        <i class="fas fa-times" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2" id="orderDraftNotice" role="status" hidden>
                        <span><?= e(__('order_draft_restored')) ?></span>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="orderDraftDiscard"><?= e(__('order_draft_discard')) ?></button>
                    </div>
                    <!-- ═══ 1. КЛИЕНТ ═══ -->
                    <div class="mb-2">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-user text-primary me-2"></i>
                            <span class="fw-semibold small text-uppercase"><?php echo __('client'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <select name="customer_id" class="form-select select2-customer" style="width: 100%;" aria-label="<?php echo e(__('client')); ?>" required>
                                    <option value=""><?php echo __('enter_name_or_phone'); ?></option>
                                </select>
                            </div>
                            <div class="col-md-6 d-flex align-items-end">
                                <button type="button" class="btn btn-outline-secondary w-100" id="toggleNewCustomerPanelBtn" data-bs-toggle="collapse" data-bs-target="#inlineNewCustomerPanel" aria-expanded="false">
                                    <i class="fas fa-user-plus me-1"></i> <?php echo __('new_customer_btn'); ?>
                                </button>
                            </div>
                            <!-- Inline New Customer Panel (collapsible, inside the same modal) -->
                            <div class="col-12">
                                <div class="collapse" id="inlineNewCustomerPanel">
                                    <div class="card border-secondary bg-dark bg-opacity-25 mt-2">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center mb-3">
                                                <h6 class="mb-0 text-white"><i class="fas fa-user-plus me-2 text-primary"></i><?php echo __('add_customer'); ?></h6>
                                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#inlineNewCustomerPanel">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            </div>
                                            <div id="newCustomerInlineForm">
                                                <div class="mb-3">
                                                    <div class="btn-group w-100" role="group">
                                                        <input type="radio" class="btn-check" name="customer_type" id="inline_type_private" value="private" checked>
                                                        <label class="btn btn-outline-primary" for="inline_type_private"><?php echo __('private_person'); ?></label>
                                                        <input type="radio" class="btn-check" name="customer_type" id="inline_type_company" value="company">
                                                        <label class="btn btn-outline-primary" for="inline_type_company"><?php echo __('company_entity'); ?></label>
                                                    </div>
                                                </div>
                                                <div id="inline_company_fields" class="d-none border border-secondary p-3 rounded bg-transparent mb-3">
                                                    <div class="mb-3">
                                                        <label class="form-label"><?php echo __('ico'); ?></label>
                                                        <div class="input-group">
                                                            <input type="text" name="ico" id="inline_ico_input" class="form-control" placeholder="12345678">
                                                            <button class="btn btn-outline-secondary" type="button" id="inline_btn_fetch_ares">
                                                                <i class="fas fa-search me-1"></i> <?php echo __('fetch_ares'); ?>
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label"><?php echo __('company_name'); ?></label>
                                                        <input type="text" name="company_name" id="inline_ares_name" class="form-control">
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label"><?php echo __('dic'); ?></label>
                                                        <input type="text" name="dic" id="inline_ares_dic" class="form-control" placeholder="CZ12345678">
                                                    </div>
                                                </div>
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <label class="form-label"><?php echo __('client'); ?> (<?php echo __('name_col'); ?>) <span class="text-danger">*</span></label>
                                                        <input type="text" name="first_name" id="inline_first_name" class="form-control">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label"><?php echo __('client'); ?> (<?php echo __('last_name_label'); ?>) <span class="text-danger">*</span></label>
                                                        <input type="text" name="last_name" id="inline_last_name" class="form-control">
                                                    </div>
                                                    <div class="col-12">
                                                        <label class="form-label"><?php echo __('phone'); ?> <span class="text-danger">*</span></label>
                                                        <input type="tel" name="phone" id="inline_phone" class="form-control">
                                                        <div class="customer-duplicates" id="inlineCustomerDuplicates" role="alert" hidden></div>
                                                    </div>
                                                    <div class="col-12">
                                                        <label class="form-label">Email</label>
                                                        <input type="email" name="inline_email" class="form-control">
                                                    </div>
                                                    <div class="col-12">
                                                        <label class="form-label"><?php echo __('address'); ?></label>
                                                        <textarea name="address" id="inline_address" class="form-control" rows="2"></textarea>
                                                    </div>
                                                    <div class="col-12">
                                                        <button type="button" class="btn btn-success w-100" id="saveNewCustomerBtn">
                                                            <i class="fas fa-check me-2"></i><?php echo __('save'); ?>
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <hr class="border-secondary my-3 opacity-50">

                    <!-- ═══ 2. УСТРОЙСТВО ═══ -->
                    <div class="mb-2">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-laptop text-info me-2"></i>
                            <span class="fw-semibold small text-uppercase"><?php echo __('section_device'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-12">
                                <span class="form-label device-type-picker__label" id="new-order-device-type-label"><?php echo __('device_type'); ?></span>
                                <div class="device-type-picker" role="radiogroup" aria-labelledby="new-order-device-type-label">
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="Phone" checked required>
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--phone" aria-hidden="true"></span>
                                            <span class="device-type-option__title"><?php echo __('Phone'); ?></span>
                                        </span>
                                    </label>
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="Notebook">
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--notebook" aria-hidden="true"></span>
                                            <span class="device-type-option__title"><?php echo __('Notebook'); ?></span>
                                        </span>
                                    </label>
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="PC">
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--pc" aria-hidden="true"></span>
                                            <span class="device-type-option__title">PC</span>
                                        </span>
                                    </label>
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="Tablet">
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--tablet" aria-hidden="true"></span>
                                            <span class="device-type-option__title"><?php echo __('Tablet'); ?></span>
                                        </span>
                                    </label>
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="HDD">
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--hdd" aria-hidden="true"></span>
                                            <span class="device-type-option__title"><?php echo __('HDD'); ?></span>
                                        </span>
                                    </label>
                                    <label class="device-type-option">
                                        <input type="radio" name="device_type" value="Other">
                                        <span class="device-type-option__surface">
                                            <span class="device-type-icon device-type-icon--other" aria-hidden="true"></span>
                                            <span class="device-type-option__title"><?php echo __('Other'); ?></span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label"><?php echo __('warranty_type'); ?></label>
                                <select name="order_type" class="form-select" required>
                                    <option value="Non-Warranty"><?php echo __('warranty_no'); ?></option>
                                    <option value="Warranty"><?php echo __('warranty_yes'); ?></option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label" for="newOrderBrand"><?php echo __('device_brand'); ?></label>
                                <select name="device_brand" id="newOrderBrand" class="form-select select2-brand" style="width: 100%;" required>
                                    <?php echo crmBrandOptions('APPLE'); ?>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6 col-md-3">
                                <label class="form-label" for="deviceModelSelect"><?php echo __('device_model'); ?></label>
                                <select name="device_model" id="deviceModelSelect" class="form-select" style="width: 100%;" required>
                                    <option value=""><?php echo __('model_placeholder'); ?></option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><?php echo __('serial'); ?></label>
                                <input type="text" name="serial_number" class="form-control sn-uppercase">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><?php echo __('serial_2'); ?></label>
                                <input type="text" name="serial_number_2" class="form-control sn-uppercase">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><?php echo __('pin'); ?></label>
                                <input type="text" name="pin_code" class="form-control">
                            </div>
                            <div class="col-12">
                                <label class="form-label"><?php echo __('appearance'); ?></label>
                                <input type="text" name="appearance" class="form-control">
                            </div>
                        </div>
                    </div>

                    <hr class="border-secondary my-3 opacity-50">

                    <!-- ═══ 3. ПРОБЛЕМА ═══ -->
                    <div class="mb-2">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-exclamation-triangle text-warning me-2"></i>
                            <span class="fw-semibold small text-uppercase"><?php echo __('section_problem'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label"><?php echo __('priority'); ?></label>
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" name="priority" value="High" id="priorityHighOrders">
                                    <label class="form-check-label" for="priorityHighOrders"><?php echo __('high'); ?></label>
                                </div>
                            </div>
                            <?php if (!empty($order_templates)): ?>
                            <div class="col-md-<?php echo !empty($order_note_templates) ? '4' : '9'; ?>">
                                <label class="form-label"><?php echo __('templates'); ?></label>
                                <select class="form-select order-template-select" data-target="problem_description">
                                    <option value=""><?php echo __('template_select'); ?></option>
                                    <?php foreach ($order_templates as $tpl): ?>
                                        <option value="<?php echo e($tpl); ?>"><?php echo e($tpl); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($order_note_templates)): ?>
                            <div class="col-md-<?php echo !empty($order_templates) ? '5' : '9'; ?>">
                                <label class="form-label"><?php echo __('templates_notes'); ?></label>
                                <select class="form-select order-template-select" data-target="technician_notes">
                                    <option value=""><?php echo __('template_select'); ?></option>
                                    <?php foreach ($order_note_templates as $tpl): ?>
                                        <option value="<?php echo e($tpl); ?>"><?php echo e($tpl); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <div class="col-12">
                                <label class="form-label" for="newOrderProblem"><?php echo __('problem'); ?></label>
                                <textarea name="problem_description" id="newOrderProblem" class="form-control" rows="2" required></textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label"><?php echo __('notes'); ?> <?php echo __('comment_suffix'); ?></label>
                                <textarea name="technician_notes" class="form-control" rows="2" placeholder="<?php echo __('notes_placeholder'); ?>"></textarea>
                            </div>
                        </div>
                    </div>

                    <hr class="border-secondary my-3 opacity-50">

                    <!-- ═══ 4. ФИНАНСЫ ═══ -->
                    <div class="mb-2">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-coins text-success me-2"></i>
                            <span class="fw-semibold small text-uppercase"><?php echo __('section_financial'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label"><?php echo __('cost_est'); ?></label>
                                <div class="input-group">
                                    <input type="number" name="estimated_cost" class="form-control" step="0.01">
                                    <span class="input-group-text"><?php echo e(get_setting('currency', 'Kč')); ?></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <hr class="border-secondary my-3 opacity-50">

                    <!-- ═══ 5. ИСПОЛНИТЕЛЬ ═══ -->
                    <div class="mb-0">
                        <div class="d-flex align-items-center mb-2">
                            <i class="fas fa-user-cog text-secondary me-2"></i>
                            <span class="fw-semibold small text-uppercase"><?php echo __('section_execution'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label"><?php echo __('technician'); ?></label>
                                <select name="technician_id" class="form-select">
                                    <option value="">-- <?php echo __('technician'); ?> --</option>
                                    <?php
                                    // FIX #5: use pre-loaded $techs_list instead of re-querying
                                    foreach ($techs_list as $t): ?>
                                        <option value="<?php echo (int)$t['id']; ?>" <?php echo (($_SESSION['role'] ?? '') !== 'admin' && $t['id'] == ($_SESSION['tech_id'] ?? 0)) ? 'selected' : ''; ?>><?php echo e($t['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label"><?php echo __('media_files'); ?></label>
                                <input type="file" name="files[]" class="form-control" multiple accept="image/*,video/*">
                                <div class="form-text"><?php echo __('upload_multiple_hint'); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-dark bg-opacity-25 border-secondary">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>


<?php require 'includes/partials/handover_modal.php'; ?>

<!-- Invoice Modal -->
<div class="modal fade" id="invoiceModal" tabindex="-1" aria-labelledby="ordersInvoiceModalTitle">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="invoiceForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="order_id" id="invoiceOrderId">
                <div class="modal-header">
                    <h5 class="modal-title" id="ordersInvoiceModalTitle"><?php echo __('invoice'); ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="row mb-3 border-bottom pb-2">
                        <div class="col-md-6">
                            <label class="form-label text-white-75 small"><?php echo __('client'); ?></label>
                            <div id="invoiceCustomerName" class="fw-bold"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-white-75 small"><?php echo __('hint_problem_notes'); ?></label>
                            <div class="small text-danger" id="orderProblemHint"></div>
                            <div class="small text-white-75 italic" id="orderNotesHint"></div>
                        </div>
                    </div>
                    
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('invoice_number'); ?></label>
                            <input type="text" name="invoice_number" id="invoiceNumber" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('variable_symbol'); ?></label>
                            <input type="text" name="variable_symbol" id="variableSymbol" class="form-control">
                        </div>
                        
                        <div class="col-12 mt-3 mb-1">
                            <label class="form-label fw-bold"><?php echo __('invoice_items_label'); ?></label>
                            <div id="dynamic-items-container">
                                <!-- Dynamic rows here -->
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('date_issue'); ?></label>
                            <input type="date" name="date_issue" id="dateIssue" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('date_tax'); ?></label>
                            <input type="date" name="date_tax" id="dateTax" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('date_due'); ?></label>
                            <input type="date" name="date_due" id="dateDue" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('total_to_pay'); ?></label>
                            <div class="input-group">
                                <input type="number" id="totalAmount" class="form-control" step="0.01" readonly aria-readonly="true"><?php /* Display only: the server totals the item lines. */ ?>
                                <span class="input-group-text"><?php echo e(get_setting('currency', 'Kč')); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="button" id="saveInvoiceBtn" class="btn btn-success"><?php echo __('create_invoice'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Language Selection for Reception Act Modal -->
<div class="modal fade" id="receptionLangModal" tabindex="-1" aria-labelledby="receptionLangModalTitle">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark bg-opacity-25 border-secondary border-0">
                <h6 class="modal-title fw-bold" id="receptionLangModalTitle"><?php echo __('select_print_language'); ?></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="langOrderId">
                <div class="d-grid gap-3">
                    <button type="button" class="btn btn-outline-primary py-3 btn-lang-select" data-lang="ru">
                        <span class="lang-code me-2" aria-hidden="true">RU</span> <?php echo __('lang_ru'); ?>
                    </button>
                    <button type="button" class="btn btn-outline-primary py-3 btn-lang-select" data-lang="cs">
                        <span class="lang-code me-2" aria-hidden="true">CZ</span> <?php echo __('lang_cs'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>



<?php require_once __DIR__ . '/includes/partials/orders_scripts.php'; ?>
<script nonce="<?= e(crmCspNonce()) ?>" src="assets/js/orders.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/orders.js') ?>"></script>
<?php require_once 'includes/footer.php'; ?>
