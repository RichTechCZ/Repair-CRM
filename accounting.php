<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'models/InvoicePolicy.php';
$invoice_filter = is_string($_GET['status'] ?? null)
    && in_array($_GET['status'], ['paid', 'issued', 'overdue', 'draft', 'cancelled'], true) ? $_GET['status'] : '';
$searchFilters = ['status' => $invoice_filter]; // kept by the top bar search
require_once 'includes/header.php';

// Check admin access
if (!hasPermission('admin_access')) {
    echo '<div class="container-fluid"><div class="alert alert-danger order-created-feedback" role="alert">' . e(__('access_denied')) . '</div></div>';
    require_once 'includes/footer.php';
    exit;
}

// Handle Settings Update
$settings_saved = false;
$settings_error = '';
if (isset($_POST['save_acc_settings'])) {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $settings_error = 'Security token invalid.';
    } else {
        $acc_prefix = preg_replace('/[^A-Za-z0-9_\/-]/', '', trim((string)($_POST['acc_invoice_prefix'] ?? date('Y')))) ?: date('Y');
        $acc_vat_rate = (string)max(0.0, min(100.0, (float)($_POST['acc_vat_rate'] ?? 21)));
        $country_id = (string)max(1, (int)($_POST['myinvoice_default_country_id'] ?? 1));
        $fallback_email = trim((string)($_POST['myinvoice_fallback_email'] ?? ''));
        if ($fallback_email !== '' && !filter_var($fallback_email, FILTER_VALIDATE_EMAIL)) {
            $fallback_email = '';
        }

        set_setting('acc_company_name', trim((string)($_POST['acc_company_name'] ?? '')));
        set_setting('acc_address', trim((string)($_POST['acc_address'] ?? '')));
        set_setting('acc_ico', trim((string)($_POST['acc_ico'] ?? '')));
        set_setting('acc_dic', trim((string)($_POST['acc_dic'] ?? '')));
        set_setting('acc_bank_name', trim((string)($_POST['acc_bank_name'] ?? '')));
        set_setting('acc_bank_account', trim((string)($_POST['acc_bank_account'] ?? '')));
        set_setting('acc_iban', trim((string)($_POST['acc_iban'] ?? '')));
        set_setting('acc_swift', trim((string)($_POST['acc_swift'] ?? '')));
        set_setting('acc_trade_register', trim((string)($_POST['acc_trade_register'] ?? '')));
        set_setting('acc_invoice_prefix', $acc_prefix);
        set_setting('acc_auto_create_invoice', isset($_POST['acc_auto_create_invoice']) ? 1 : 0);
        set_setting('acc_is_vat_payer', isset($_POST['acc_is_vat_payer']) ? 1 : 0);
        set_setting('acc_vat_rate', $acc_vat_rate);
        set_setting('myinvoice_enabled', isset($_POST['myinvoice_enabled']) ? 1 : 0);
        set_setting('myinvoice_auto_issue', isset($_POST['myinvoice_auto_issue']) ? 1 : 0);
        set_setting('myinvoice_default_country_id', $country_id);
        set_setting('myinvoice_default_street', trim((string)($_POST['myinvoice_default_street'] ?? '-')));
        set_setting('myinvoice_default_city', trim((string)($_POST['myinvoice_default_city'] ?? 'Praha')));
        set_setting('myinvoice_default_zip', trim((string)($_POST['myinvoice_default_zip'] ?? '11000')));
        set_setting('myinvoice_fallback_email', $fallback_email);
        $settings_saved = true;
    }
}

// Invoice list: one page at a time (the full history grows without bound).
const CRM_INVOICES_PER_PAGE = 50;
[$invoice_where, $invoice_params] = crmInvoiceListCondition($invoice_filter, $searchValue);
$count_stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices i JOIN customers c ON i.customer_id = c.id WHERE $invoice_where");
$count_stmt->execute($invoice_params);
$invoice_rows = (int)$count_stmt->fetchColumn();
$invoice_pages = max(1, (int)ceil($invoice_rows / CRM_INVOICES_PER_PAGE));
$invoice_page = min($invoice_pages, max(1, (int)filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT)));
$stmt = $pdo->prepare("SELECT i.*, c.first_name, c.last_name, c.company
    FROM invoices i JOIN customers c ON i.customer_id = c.id
    WHERE $invoice_where
    ORDER BY " . ($invoice_filter === 'overdue' ? 'i.date_due ASC, ' : '') . "i.created_at DESC, i.id DESC
    LIMIT " . CRM_INVOICES_PER_PAGE . " OFFSET " . (($invoice_page - 1) * CRM_INVOICES_PER_PAGE));
$stmt->execute($invoice_params);
$invoices = $stmt->fetchAll();
$invoiceUrl = static function (array $change) use ($invoice_filter, $searchValue): string {
    $query = array_filter(
        array_merge(['status' => $invoice_filter, 'search' => $searchValue], $change),
        static fn($value) => $value !== '' && $value !== null
    );
    return 'accounting.php' . ($query ? '?' . http_build_query($query) : '');
};

// Item names for the visible page only (instead of a correlated subquery per row).
if ($invoices) {
    $invoiceIds = array_map(static fn($row) => (int)$row['id'], $invoices);
    $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
    $itemStmt = $pdo->prepare("SELECT invoice_id, item_name FROM invoice_items WHERE invoice_id IN ($placeholders) ORDER BY id");
    $itemStmt->execute($invoiceIds);
    $itemNames = [];
    foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $itemRow) {
        $itemNames[(int)$itemRow['invoice_id']][] = $itemRow['item_name'];
    }
    foreach ($invoices as &$invoiceRow) {
        $invoiceRow['item_names'] = implode(', ', $itemNames[(int)$invoiceRow['id']] ?? []);
    }
    unset($invoiceRow);
}

// Summary metrics for overview strip
$invoice_stats = $pdo->query(
    'SELECT ' . crmInvoiceDisplayStatusSql() . ' AS status, COUNT(*) AS count, COALESCE(SUM(i.total_amount), 0) AS total
     FROM invoices i GROUP BY 1'
)->fetchAll(PDO::FETCH_ASSOC);
$stats_by_status = [];
$invoice_total_count = 0;
$invoice_total_amount = 0.0;
foreach ($invoice_stats as $row) {
    $stats_by_status[$row['status']] = $row;
    $invoice_total_count += (int)$row['count'];
    if ($row['status'] !== 'cancelled') {
        $invoice_total_amount += (float)$row['total'];
    }
}
$metric_order = ['paid', 'issued', 'overdue', 'draft', 'cancelled'];
$accounting_currency = (string)get_setting('currency', 'Kč');
$active_tab = ($_GET['tab'] ?? 'list') === 'stats' ? 'stats' : 'list';
?>

<div class="container-fluid accounting-page">
    <div class="page-header">
        <div class="page-header__copy">
            <div class="page-kicker"><?php echo e(get_setting('company_name', 'Repair CRM')); ?></div>
            <h1><?php echo __('accounting'); ?></h1>
            <p class="page-subtitle">
                <?php echo e(__('invoices_list')); ?>:
                <strong class="financial-number"><?php echo (int)$invoice_total_count; ?></strong>
                ·
                <?php echo e(__('active_invoice_amount')); ?>
                <span class="financial-number text-nowrap"><?php echo e(formatMoney($invoice_total_amount)); ?></span>
            </p>
        </div>
        <div class="page-actions">
            <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#accSettingsModal" title="<?php echo e(__('acc_settings')); ?>">
                <i class="fas fa-cog" aria-hidden="true"></i>
                <span><?php echo __('acc_settings'); ?></span>
            </button>
            <button type="button" class="btn btn-primary" data-crm-action="show-new-invoice">
                <i class="fas fa-plus" aria-hidden="true"></i>
                <span><?php echo __('new_invoice'); ?></span>
            </button>
        </div>
    </div>

    <?php if ($settings_saved): ?>
        <div class="alert alert-success order-created-feedback" role="status"><?php echo e(__('settings_saved')); ?></div>
    <?php elseif ($settings_error !== ''): ?>
        <div class="alert alert-danger order-created-feedback" role="alert"><?php echo e($settings_error); ?></div>
    <?php endif; ?>

    <section class="workspace-overview workspace-overview--accounting ui-ready" aria-label="<?php echo e(__('invoice_summary')); ?>">
        <div class="workspace-overview__metrics workspace-overview__metrics--five">
            <?php
            $overview_statuses = [
                'paid' => __('status_paid'),
                'issued' => __('status_invoice_issued'),
                'overdue' => __('status_overdue'),
                'draft' => __('status_draft'),
                'cancelled' => __('status_cancelled'),
            ];
            foreach ($overview_statuses as $status_key => $status_label):
                $row = $stats_by_status[$status_key] ?? ['count' => 0, 'total' => 0];
            ?>
            <?php $is_current = $invoice_filter === $status_key; ?>
            <a class="workspace-overview__metric <?= $is_current ? 'is-active' : '' ?>" href="<?= e($invoiceUrl(['status' => $is_current ? '' : $status_key])) ?>"<?= $is_current ? ' aria-current="true"' : '' ?>>
                <span class="workspace-overview__metric-label"><?php echo e($status_label); ?></span>
                <span class="workspace-overview__metric-data">
                    <strong class="workspace-overview__metric-value financial-number"><?php echo (int)$row['count']; ?></strong>
                </span>
                <span class="workspace-overview__metric-note financial-number">
                    <?php echo e(formatMoney($row['total'])); ?>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <ul class="nav nav-pills mb-4 glass-panel p-2 ui-ready" id="accTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link <?php echo $active_tab === 'list' ? 'active' : ''; ?>" id="list-tab" data-bs-toggle="tab" data-bs-target="#list-pane" type="button" role="tab" aria-controls="list-pane" aria-selected="<?php echo $active_tab === 'list' ? 'true' : 'false'; ?>">
                <i class="fas fa-file-invoice me-2" aria-hidden="true"></i><?php echo __('invoices_list'); ?>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?php echo $active_tab === 'stats' ? 'active' : ''; ?>" id="stats-tab" data-bs-toggle="tab" data-bs-target="#stats-pane" type="button" role="tab" aria-controls="stats-pane" aria-selected="<?php echo $active_tab === 'stats' ? 'true' : 'false'; ?>">
                <i class="fas fa-chart-pie me-2" aria-hidden="true"></i><?php echo __('invoice_summary'); ?>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade <?php echo $active_tab === 'list' ? 'show active' : ''; ?>" id="list-pane" role="tabpanel" aria-labelledby="list-tab">
            <?php if ($invoice_filter !== '' || $searchValue !== ''): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <?php if ($invoice_filter !== ''): ?>
                    <a class="summary-chip" href="<?= e($invoiceUrl(['status' => ''])) ?>" aria-label="<?= e(__('clear_filter') . ': ' . $overview_statuses[$invoice_filter]) ?>"><?= e($overview_statuses[$invoice_filter]) ?> <span aria-hidden="true">×</span></a>
                <?php endif; ?>
                <?php if ($searchValue !== ''): ?>
                    <a class="summary-chip" href="<?= e($invoiceUrl(['search' => ''])) ?>" aria-label="<?= e(__('reset_search') . ': ' . $searchValue) ?>"><?= e($searchValue) ?> <span aria-hidden="true">×</span></a>
                <?php endif; ?>
                <span class="text-white-75 small" role="status"><?= e(__('list_found')) ?>: <?= $invoice_rows ?></span>
            </div>
            <?php endif; ?>
            <div class="card glass-card ui-ready">
                <div class="card-body p-0">
                    <div class="table-responsive table-scroll-touch accounting-table-wrap">
                        <table class="table table-hover align-middle mb-0 accounting-table table-mobile-cards">
                            <thead>
                                <tr>
                                    <th class="ps-4"><?php echo __('invoice_number'); ?></th>
                                    <th><?php echo __('date_issue'); ?></th>
                                    <th><?php echo __('customer'); ?></th>
                                    <th class="accounting-items-cell"><?php echo __('item_name'); ?></th>
                                    <th><?php echo __('status'); ?></th>
                                    <th class="text-end"><?php echo __('amount'); ?></th>
                                    <th class="text-end pe-4"><?php echo __('action'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($invoices)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-white-75">
                                            <i class="fas fa-file-invoice fa-3x mb-3 d-block opacity-25" aria-hidden="true"></i>
                                            <?php echo e(__($invoice_filter !== '' || $searchValue !== '' ? 'invoices_not_found' : 'no_invoices')); ?>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($invoices as $inv): ?>
                                    <?php
                                        $inv_id = (int)$inv['id'];
                                        $inv_number = (string)$inv['invoice_number'];
                                        $inv_customer = $inv['company'] ?: trim(($inv['first_name'] ?? '') . ' ' . ($inv['last_name'] ?? ''));
                                        $preview_title = e(__('invoice') . ' ' . $inv_number);
                                    ?>
                                    <tr>
                                        <td class="ps-4 cell-half" data-label="<?php echo e(__('invoice_number')); ?>">
                                            <a href="#"
                                               class="accounting-invoice-link"
                                               data-crm-action="open-preview"
                                               data-preview-url="print_invoice.php?id=<?php echo $inv_id; ?>"
                                               data-preview-title="<?php echo $preview_title; ?>">
                                                <?php echo htmlspecialchars($inv_number); ?>
                                            </a>
                                            <?php if (!empty($inv['order_id'])): ?>
                                                <div class="small text-white-75">
                                                    <i class="fas fa-link me-1" aria-hidden="true"></i>
                                                    <a href="view_order.php?id=<?php echo (int)$inv['order_id']; ?>" class="text-white-75">
                                                        #<?php echo (int)$inv['order_id']; ?>
                                                    </a>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-nowrap cell-half" data-label="<?php echo e(__('date_issue')); ?>"><?php echo date('d.m.Y', strtotime($inv['date_issue'])); ?></td>
                                        <td data-label="<?php echo e(__('customer')); ?>"><?php echo htmlspecialchars($inv_customer); ?></td>
                                        <td class="accounting-items-cell<?php echo empty($inv['item_names']) ? ' cell-empty' : ''; ?>" data-label="<?php echo e(__('item_name')); ?>">
                                            <span class="text-white-75" title="<?php echo e($inv['item_names'] ?: ''); ?>">
                                                <?php echo htmlspecialchars($inv['item_names'] ?: '—'); ?>
                                            </span>
                                        </td>
                                        <td class="cell-half" data-label="<?php echo e(__('status')); ?>">
                                            <?php echo getInvoiceStatusBadge(crmInvoiceDisplayStatus($inv)); ?>
                                            <?php if (($days_overdue = crmInvoiceDaysOverdue($inv)) > 0): ?>
                                                <div class="small text-white-75 mt-1 text-nowrap"><?= e(sprintf(__('invoice_days_overdue'), $days_overdue)) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap cell-half" data-label="<?php echo e(__('amount')); ?>">
                                            <strong class="financial-number">
                                                <?php echo number_format((float)$inv['total_amount'], 2, '.', ' '); ?>
                                            </strong>
                                            <span class="text-white-75 small"><?php echo htmlspecialchars($inv['currency'] ?? $accounting_currency); ?></span>
                                        </td>
                                        <td class="text-end pe-4 mobile-row-actions" data-label="">
                                            <div class="btn-group btn-group-sm accounting-row-actions" role="group" aria-label="<?php echo e(__('action')); ?>">
                                                <button type="button"
                                                        class="btn btn-outline-secondary"
                                                        data-crm-action="open-preview"
                                                        data-preview-url="print_invoice.php?id=<?php echo $inv_id; ?>"
                                                        data-preview-title="<?php echo $preview_title; ?>"
                                                        title="<?php echo e(__('preview_btn')); ?>"
                                                        aria-label="<?php echo e(__('preview_btn')); ?>">
                                                    <i class="fas fa-eye" aria-hidden="true"></i><span class="row-action-label"><?php echo e(__('open_btn')); ?></span>
                                                </button>
                                                <button type="button"
                                                        class="btn btn-outline-secondary"
                                                        data-crm-action="edit-invoice"
                                                        data-crm-id="<?php echo $inv_id; ?>"
                                                        title="<?php echo e(__('edit')); ?>"
                                                        aria-label="<?php echo e(__('edit')); ?>">
                                                    <i class="fas fa-edit" aria-hidden="true"></i><span class="row-action-label"><?php echo e(__('edit_short')); ?></span>
                                                </button>
                                                <div class="btn-group btn-group-sm" role="group">
                                                    <button type="button"
                                                            class="btn btn-outline-secondary dropdown-toggle"
                                                            data-bs-toggle="dropdown"
                                                            data-bs-popper-config='{"strategy":"fixed"}'
                                                            aria-expanded="false"
                                                            title="<?php echo e(__('more_actions')); ?>"
                                                            aria-label="<?php echo e(__('more_actions')); ?>">
                                                        <i class="fas fa-ellipsis-h" aria-hidden="true"></i>
                                                    </button>
                                                    <ul class="dropdown-menu dropdown-menu-end shadow">
                                                        <li>
                                                            <button type="button" class="dropdown-item" data-crm-action="open-preview" data-preview-url="print_invoice.php?id=<?php echo $inv_id; ?>" data-preview-title="<?php echo $preview_title; ?>">
                                                                <i class="fas fa-print me-2 text-white-75" aria-hidden="true"></i><?php echo __('print_invoice_btn'); ?>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button type="button" class="dropdown-item" data-crm-action="open-preview" data-preview-url="print_invoice_thermal.php?id=<?php echo $inv_id; ?>" data-preview-title="<?php echo e(__('thermal_receipt') . ' ' . $inv_number); ?>">
                                                                <i class="fas fa-receipt me-2 text-white-75" aria-hidden="true"></i><?php echo __('thermal_receipt'); ?>
                                                            </button>
                                                        </li>
                                                        <li><hr class="dropdown-divider"></li>
                                                        <li>
                                                            <button type="button" class="dropdown-item" data-crm-action="create-credit-note" data-crm-id="<?php echo $inv_id; ?>">
                                                                <i class="fas fa-undo me-2 text-white-75" aria-hidden="true"></i><?php echo __('create_credit_note'); ?>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button type="button" class="dropdown-item" data-crm-action="export-pohoda" data-crm-id="<?php echo $inv_id; ?>">
                                                                <i class="fas fa-file-export me-2 text-white-75" aria-hidden="true"></i><?php echo __('export_pohoda'); ?>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <button type="button" class="dropdown-item" data-crm-action="export-s3" data-crm-id="<?php echo $inv_id; ?>">
                                                                <i class="fas fa-file-csv me-2 text-white-75" aria-hidden="true"></i><?php echo __('export_s3'); ?>
                                                            </button>
                                                        </li>
                                                        <li><hr class="dropdown-divider"></li>
                                                        <li>
                                                            <button type="button" class="dropdown-item text-danger" data-crm-action="delete-invoice" data-crm-id="<?php echo $inv_id; ?>">
                                                                <i class="fas fa-trash me-2" aria-hidden="true"></i><?php echo __('delete'); ?>
                                                            </button>
                                                        </li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                        <?php if ($invoice_pages > 1): ?>
                        <nav class="p-3" aria-label="<?php echo e(__('invoices_list')); ?>">
                            <ul class="pagination justify-content-center mb-0">
                                <li class="page-item <?php echo $invoice_page <= 1 ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?= e($invoiceUrl(['p' => max(1, $invoice_page - 1)])) ?>" aria-label="&laquo;">&laquo;</a>
                                </li>
                                <li class="page-item active" aria-current="page"><span class="page-link"><?php echo $invoice_page; ?> / <?php echo $invoice_pages; ?></span></li>
                                <li class="page-item <?php echo $invoice_page >= $invoice_pages ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?= e($invoiceUrl(['p' => min($invoice_pages, $invoice_page + 1)])) ?>" aria-label="&raquo;">&raquo;</a>
                                </li>
                            </ul>
                        </nav>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="tab-pane fade <?php echo $active_tab === 'stats' ? 'show active' : ''; ?>" id="stats-pane" role="tabpanel" aria-labelledby="stats-tab">
            <div class="row g-3">
                <?php if (empty($invoice_stats)): ?>
                    <div class="col-12">
                        <div class="glass-panel p-5 text-center text-white-75">
                            <i class="fas fa-chart-pie fa-3x mb-3 d-block opacity-25" aria-hidden="true"></i>
                            <?php echo e(__('no_invoices')); ?>
                        </div>
                    </div>
                <?php else: ?>
                    <?php foreach ($metric_order as $status_key):
                        if (!isset($stats_by_status[$status_key])) {
                            continue;
                        }
                        $s = $stats_by_status[$status_key];
                    ?>
                    <div class="col-sm-6 col-xl-3">
                        <div class="metric-card metric-card--accounting">
                            <div class="metric-label"><?php echo e(__('status_' . ($status_key === 'issued' ? 'invoice_issued' : $status_key))); ?></div>
                            <div class="metric-value financial-number">
                                <?php echo number_format((float)$s['total'], 2, '.', ' '); ?>
                                <small class="metric-currency"><?php echo e($accounting_currency); ?></small>
                            </div>
                            <div class="metric-meta">
                                <?php echo getInvoiceStatusBadge($status_key); ?>
                                <span class="ms-2"><?php echo (int)$s['count']; ?> <?php echo e(__('pcs_short')); ?></span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php foreach ($invoice_stats as $s):
                        if (in_array($s['status'], $metric_order, true)) {
                            continue;
                        }
                    ?>
                    <div class="col-sm-6 col-xl-3">
                        <div class="metric-card metric-card--accounting">
                            <div class="metric-label"><?php echo e(__('status_' . $s['status'])); ?></div>
                            <div class="metric-value financial-number">
                                <?php echo number_format((float)$s['total'], 2, '.', ' '); ?>
                                <small class="metric-currency"><?php echo e($accounting_currency); ?></small>
                            </div>
                            <div class="metric-meta">
                                <?php echo getInvoiceStatusBadge($s['status']); ?>
                                <span class="ms-2"><?php echo (int)$s['count']; ?> <?php echo e(__('pcs_short')); ?></span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Invoice Modal (Create/Edit) -->
<div class="modal fade" id="invoiceModal" tabindex="-1" aria-labelledby="invModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content glass-card border-secondary text-white">
            <form id="invoiceForm" method="POST">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="save_invoice">
                <input type="hidden" name="id" id="inv_id">
                <input type="hidden" name="order_id" id="inv_order_id">
                <input type="hidden" name="is_vat_payer" id="inv_is_vat_payer">
                <div class="modal-header">
                    <h5 class="modal-title" id="invModalTitle"><?php echo __('new_invoice'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label class="form-label" for="inv_number"><?php echo __('invoice_number'); ?></label>
                            <input type="text" name="invoice_number" id="inv_number" class="form-control" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="inv_customer"><?php echo __('customer'); ?></label>
                            <div class="input-group">
                                <?php /* Customers are searched via api/search_customers.php instead of rendering every customer. */ ?>
                                <select name="customer_id" id="inv_customer" class="form-select" required>
                                    <option value=""><?php echo __('search_placeholder'); ?></option>
                                </select>
                                <button type="button" class="btn btn-outline-secondary" data-crm-action="toggle-customer-override" title="<?php echo e(__('edit')); ?>">
                                    <i class="fas fa-user-edit" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div id="customer_override_fields" class="col-12 accounting-override-panel" hidden>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="inv_cust_name">Customer Name (Override)</label>
                                    <input type="text" name="cust_name" id="inv_cust_name" class="form-control">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label" for="inv_cust_ico">ICO (Override)</label>
                                    <input type="text" name="cust_ico" id="inv_cust_ico" class="form-control">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label" for="inv_cust_dic">DIC (Override)</label>
                                    <input type="text" name="cust_dic" id="inv_cust_dic" class="form-control">
                                </div>
                                <div class="col-md-12">
                                    <label class="form-label" for="inv_cust_address">Address (Override)</label>
                                    <textarea name="cust_address" id="inv_cust_address" class="form-control" rows="2"></textarea>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="from_order_id">Create from Order ID</label>
                            <div class="input-group">
                                <input type="number" id="from_order_id" class="form-control" placeholder="Order ID">
                                <button type="button" class="btn btn-outline-secondary" data-crm-action="load-from-order" title="Load">
                                    <i class="fas fa-download" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label" for="inv_date_issue"><?php echo __('date_issue'); ?></label>
                            <input type="date" name="date_issue" id="inv_date_issue" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="inv_date_tax"><?php echo __('date_tax'); ?></label>
                            <input type="date" name="date_tax" id="inv_date_tax" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="inv_date_due"><?php echo __('date_due'); ?></label>
                            <input type="date" name="date_due" id="inv_date_due" class="form-control" value="<?php echo date('Y-m-d', strtotime('+14 days')); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="inv_status"><?php echo __('status'); ?></label>
                            <select name="status" id="inv_status" class="form-select">
                                <option value="draft"><?php echo __('status_draft'); ?></option>
                                <option value="issued" selected><?php echo __('status_invoice_issued'); ?></option>
                                <option value="paid"><?php echo __('status_paid'); ?></option>
                                <option value="overdue"><?php echo __('status_overdue'); ?></option>
                                <option value="cancelled"><?php echo __('status_cancelled'); ?></option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="inv_payment_method"><?php echo __('payment_method'); ?></label>
                            <select name="payment_method" id="inv_payment_method" class="form-select">
                                <option value="bank_transfer"><?php echo __('bank_transfer'); ?></option>
                                <option value="cash"><?php echo __('cash'); ?></option>
                                <option value="card"><?php echo __('card'); ?></option>
                                <option value="cod"><?php echo __('cod_payment'); ?></option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3 d-flex justify-content-between align-items-center">
                        <h6 class="section-kicker mb-0"><?php echo __('parts_list'); ?></h6>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-crm-action="add-invoice-item">
                            <i class="fas fa-plus" aria-hidden="true"></i> <?php echo __('add_part'); ?>
                        </button>
                    </div>

                    <div class="table-responsive accounting-items-table-wrap">
                        <table class="table align-middle mb-0 table-mobile-cards" id="itemsTable">
                            <thead>
                                <tr>
                                    <th><?php echo __('item_name'); ?></th>
                                    <th data-col="qty"><?php echo __('quantity'); ?></th>
                                    <th data-col="unit"><?php echo __('unit_label'); ?></th>
                                    <th data-col="price"><?php echo __('price_no_vat'); ?></th>
                                    <th data-col="vat"><?php echo __('vat_rate'); ?></th>
                                    <th data-col="actions"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Items will be added here -->
                            </tbody>
                        </table>
                    </div>

                    <div class="row mt-3 g-3">
                        <div class="col-md-8">
                            <label class="form-label" for="inv_notes"><?php echo e(__('invoice_notes')); ?></label>
                            <textarea name="notes" id="inv_notes" class="form-control" rows="3"></textarea>
                        </div>
                        <div class="col-md-4">
                            <div class="accounting-totals-card">
                                <div class="d-flex justify-content-between mb-2">
                                    <span class="text-white-75"><?php echo __('subtotal'); ?></span>
                                    <span id="subtotal_val" class="financial-number"><?php echo e(formatMoney(0)); ?></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span class="text-white-75"><?php echo e(__('vat_short')); ?></span>
                                    <span id="vat_val" class="financial-number"><?php echo e(formatMoney(0)); ?></span>
                                </div>
                                <hr class="my-2 border-secondary opacity-25">
                                <div class="d-flex justify-content-between align-items-baseline">
                                    <span class="fw-bold"><?php echo __('total_amount'); ?></span>
                                    <span id="total_val" class="financial-number fs-5 fw-bold"><?php echo e(formatMoney(0)); ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php echo __('save'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Accounting Settings Modal -->
<div class="modal fade" id="accSettingsModal" tabindex="-1" aria-labelledby="accSettingsTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content glass-card border-secondary text-white">
            <form method="POST">
                <?php echo csrfField(); ?>
                <div class="modal-header">
                    <h5 class="modal-title" id="accSettingsTitle"><?php echo __('acc_settings'); ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('company_name'); ?></label>
                            <input type="text" name="acc_company_name" class="form-control" value="<?php echo e(get_setting('acc_company_name')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo __('ico'); ?></label>
                            <input type="text" name="acc_ico" class="form-control" value="<?php echo e(get_setting('acc_ico')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?php echo __('dic'); ?></label>
                            <input type="text" name="acc_dic" class="form-control" value="<?php echo e(get_setting('acc_dic')); ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?php echo __('address'); ?></label>
                            <textarea name="acc_address" class="form-control" rows="2"><?php echo e(get_setting('acc_address')); ?></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?php echo __('trade_register'); ?></label>
                            <input type="text" name="acc_trade_register" class="form-control" value="<?php echo e(get_setting('acc_trade_register')); ?>" placeholder="<?php echo e(__('trade_register_placeholder')); ?>">
                        </div>
                        <div class="col-12"><hr class="border-secondary opacity-25 my-1"></div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('bank_label'); ?></label>
                            <input type="text" name="acc_bank_name" class="form-control" value="<?php echo e(get_setting('acc_bank_name')); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?php echo __('account_number'); ?></label>
                            <input type="text" name="acc_bank_account" class="form-control" value="<?php echo e(get_setting('acc_bank_account')); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">IBAN</label>
                            <input type="text" name="acc_iban" class="form-control" value="<?php echo e(get_setting('acc_iban')); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">SWIFT</label>
                            <input type="text" name="acc_swift" class="form-control" value="<?php echo e(get_setting('acc_swift')); ?>">
                        </div>
                        <div class="col-12"><hr class="border-secondary opacity-25 my-1"></div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('invoice_prefix'); ?></label>
                            <input type="text" name="acc_invoice_prefix" class="form-control" value="<?php echo e(get_setting('acc_invoice_prefix', date('Y'))); ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?php echo __('vat_rate'); ?></label>
                            <input type="number" name="acc_vat_rate" class="form-control" value="<?php echo e(get_setting('acc_vat_rate', '21')); ?>">
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="acc_is_vat_payer" value="1" id="vatPayerCheck" <?php echo get_setting('acc_is_vat_payer', '0') == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="vatPayerCheck"><?php echo __('vat_payer'); ?></label>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-text small mt-0 mb-2">
                                <i class="fas fa-info-circle me-1" aria-hidden="true"></i> <?php echo e(__('vat_info')); ?>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="acc_auto_create_invoice" value="1" id="autoCreateInv" <?php echo get_setting('acc_auto_create_invoice', '0') == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="autoCreateInv">
                                    <?php echo __('auto_invoice_completed'); ?>
                                </label>
                            </div>
                        </div>
                        <div class="col-12"><hr class="border-secondary opacity-25 my-1"></div>
                        <div class="col-12">
                            <div class="section-kicker mb-1">MyInvoice.cz API</div>
                            <div class="form-text">API token and base URL are read from <code>MYINVOICE_API_TOKEN</code> / <code>MYINVOICE_API_BASE_URL</code> in <code>.env</code>.</div>
                            <?php if (get_setting('myinvoice_enabled', '0') === '1' && (trim((string)getenv('MYINVOICE_API_BASE_URL')) === '' || trim((string)getenv('MYINVOICE_API_TOKEN')) === '')): ?>
                                <div class="alert alert-warning small mt-2 mb-0" role="status">MyInvoice: <code>MYINVOICE_API_BASE_URL</code> / <code>MYINVOICE_API_TOKEN</code> — <?php echo e(__('missing_data')); ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">API base URL</label>
                            <input type="url" class="form-control" value="<?php echo e((string)(getenv('MYINVOICE_API_BASE_URL') ?: '')); ?>" readonly aria-describedby="myinvoiceBaseUrlHelp">
                            <div class="form-text" id="myinvoiceBaseUrlHelp">MYINVOICE_API_BASE_URL (.env)</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Country ID</label>
                            <input type="number" name="myinvoice_default_country_id" class="form-control" min="1" value="<?php echo e(get_setting('myinvoice_default_country_id', getenv('MYINVOICE_DEFAULT_COUNTRY_ID') ?: '1')); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Fallback ZIP</label>
                            <input type="text" name="myinvoice_default_zip" class="form-control" value="<?php echo e(get_setting('myinvoice_default_zip', getenv('MYINVOICE_DEFAULT_ZIP') ?: '11000')); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Fallback street</label>
                            <input type="text" name="myinvoice_default_street" class="form-control" value="<?php echo e(get_setting('myinvoice_default_street', getenv('MYINVOICE_DEFAULT_STREET') ?: '-')); ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Fallback city</label>
                            <input type="text" name="myinvoice_default_city" class="form-control" value="<?php echo e(get_setting('myinvoice_default_city', getenv('MYINVOICE_DEFAULT_CITY') ?: 'Praha')); ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Fallback email</label>
                            <input type="email" name="myinvoice_fallback_email" class="form-control" value="<?php echo e(get_setting('myinvoice_fallback_email', getenv('MYINVOICE_FALLBACK_EMAIL') ?: '')); ?>">
                            <div class="form-text">Used only when a CRM customer has no email. Leave empty to fail safely instead of creating invoices with a placeholder address.</div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="myinvoice_enabled" value="1" id="myinvoiceEnabled" <?php echo get_setting('myinvoice_enabled', '1') == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="myinvoiceEnabled">Sync auto-created invoices to MyInvoice.cz</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="myinvoice_auto_issue" value="1" id="myinvoiceAutoIssue" <?php echo get_setting('myinvoice_auto_issue', '1') == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="myinvoiceAutoIssue">Issue invoice after draft creation</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?php echo __('cancel_btn'); ?></button>
                    <button type="submit" name="save_acc_settings" class="btn btn-primary"><?php echo __('save_btn'); ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?php echo e(crmCspNonce()); ?>">
let invModal;

function initInvoiceCustomerSelect() {
    if (typeof jQuery === 'undefined' || !jQuery.fn.select2) return;
    const asText = item => jQuery('<span>').text(item.text || item.name || '');
    jQuery('#inv_customer').select2({
        width: '100%',
        dropdownParent: jQuery('#invoiceModal'),
        placeholder: <?php echo json_encode(__('search_placeholder'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>,
        minimumInputLength: 0,
        ajax: {
            url: 'api/search_customers.php',
            dataType: 'json',
            delay: 250,
            data: params => ({ q: params.term, page: params.page || 1 }),
            processResults: data => ({ results: data.results || [], pagination: { more: !!(data.pagination && data.pagination.more) } })
        },
        templateResult: item => item.loading ? item.text : asText(item),
        templateSelection: asText
    });
}

// Select a customer in the AJAX picker, adding the option when it is not loaded yet.
function setInvoiceCustomer(id, data) {
    const select = document.getElementById('inv_customer');
    if (!select || !id) return;
    const label = (data && (data.company || [data.first_name, data.last_name].filter(Boolean).join(' '))) || ('#' + id);
    if (!select.querySelector('option[value="' + Number(id) + '"]')) {
        select.appendChild(new Option(label, String(Number(id)), true, true));
    }
    select.value = String(Number(id));
    if (typeof jQuery !== 'undefined') jQuery(select).trigger('change');
}

document.addEventListener('DOMContentLoaded', function() {
    const invModalEl = document.getElementById('invoiceModal');
    if (invModalEl) {
        invModal = new bootstrap.Modal(invModalEl);
    }
    initInvoiceCustomerSelect();
    
    // UI reaction to VAT payer toggle in settings (if modal is open)
    const vatToggle = document.getElementById('vatPayerCheck');
    if (vatToggle) {
        vatToggle.addEventListener('change', function() {
            // This only affects the settings modal view if needed, 
            // but the main logic is in calcTotals which runs when invoice modal opens
        });
    }

    document.getElementById('invoiceForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const formData = new FormData(this);
        
        // Serialize items
        const items = [];
        document.querySelectorAll('#itemsTable tbody tr').forEach(tr => {
            const nameEl = tr.querySelector('.item-name');
            const qtyEl = tr.querySelector('.item-qty');
            const unitEl = tr.querySelector('.item-unit');
            const priceEl = tr.querySelector('.item-price');
            const vatEl = tr.querySelector('.item-vat');
            
            if (nameEl && qtyEl) {
                items.push({
                    name: nameEl.value,
                    quantity: qtyEl.value,
                    unit: unitEl ? unitEl.value : 'ks',
                    price: priceEl ? priceEl.value : 0,
                    vat_rate: vatEl ? vatEl.value : 0
                });
            }
        });
        formData.append('items', JSON.stringify(items));

        // One request at a time: a double click must not create two invoices.
        const submitBtn = this.querySelector('[type="submit"]');
        if (submitBtn) {
            if (submitBtn.disabled) return;
            submitBtn.disabled = true;
        }
        crmFetchJson('accounting_actions.php', { method: 'POST', body: formData })
            .then(() => location.reload())
            .catch(error => {
                if (submitBtn) submitBtn.disabled = false;
                showAlert(error.message);
            });
    });
});

// VAT treatment follows the invoice's own snapshot (hidden field), never the unsaved settings checkbox.
function invoiceIsVatPayer() {
    const flag = document.getElementById('inv_is_vat_payer');
    return !!flag && (flag.value === '1' || flag.value === 'true');
}

function showNewInvoiceModal() {
    document.getElementById('invoiceForm').reset();
    if (typeof jQuery !== 'undefined') jQuery('#inv_customer').val('').trigger('change');
    document.getElementById('invoiceForm').dataset.invoiceType = 'invoice';
    document.querySelector('#invoiceForm [name="action"]').value = 'save_invoice';
    document.getElementById('inv_id').value = '';
    document.getElementById('inv_order_id').value = '';
    document.getElementById('inv_is_vat_payer').value = <?php echo json_encode(get_setting('acc_is_vat_payer', '0') == '1' ? '1' : '0'); ?>;
    document.getElementById('invModalTitle').innerText = "<?php echo __('new_invoice'); ?>";
    document.querySelector('#itemsTable tbody').innerHTML = '';
    
    // Auto-generate number
    // Suggestion from the shared invoice counter; the server reserves/advances it under lock on save.
    document.getElementById('inv_number').value = <?php echo json_encode(crmSuggestInvoiceNumber($pdo), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    
    addInvItem();
    invModal.show();
}

function addInvItem(data = {}) {
    const table = document.getElementById('itemsTable');
    const tr = document.createElement('tr');
    const isVatPayer = invoiceIsVatPayer();
    const defaultVatRate = <?php echo json_encode((string)get_setting('acc_vat_rate', '21')); ?>;
    
    tr.innerHTML = `
        <td><input type="text" class="form-control form-control-sm item-name" required></td>
        <td><input type="number" step="0.01" min="0.01" class="form-control form-control-sm item-qty" data-crm-change-action="calc-totals"></td>
        <td><input type="text" class="form-control form-control-sm item-unit"></td>
        <td><input type="number" step="0.01" min="0" class="form-control form-control-sm item-price" data-crm-change-action="calc-totals"></td>
        <td><input type="number" min="0" max="100" class="form-control form-control-sm item-vat" data-crm-change-action="calc-totals"></td>
        <td><button type="button" class="btn btn-sm btn-link text-danger" data-crm-action="remove-invoice-item"><i class="fas fa-times" aria-hidden="true"></i></button></td>
    `;
    const labels = table.tHead.rows[0].cells;
    Array.from(tr.cells).forEach((cell, index) => {
        const label = labels[index].textContent.trim();
        cell.dataset.label = label;
        cell.firstElementChild.setAttribute('aria-label', label || '<?php echo crmJsText(__('delete')); ?>');
    });
    tr.querySelector('.item-name').value = data.name || data.item_name || '';
    tr.querySelector('.item-qty').value = data.quantity || '1';
    tr.querySelector('.item-unit').value = data.unit || 'ks';
    const isCreditNote = document.getElementById('invoiceForm').dataset.invoiceType === 'credit_note'
        || Number(data.price) < 0;
    tr.querySelector('.item-price').value = data.price || '0';
    if (isCreditNote) {
        tr.querySelector('.item-price').removeAttribute('min');
        tr.querySelector('.item-price').setAttribute('max', '0');
    }
    tr.querySelector('.item-vat').value = data.vat_rate ?? defaultVatRate;
    tr.querySelector('.item-vat').closest('td').style.display = isVatPayer ? '' : 'none';
    table.tBodies[0].appendChild(tr);
    calcTotals();
}

function calcTotals() {
    let subtotal = 0;
    let vatTotal = 0;
    const isVatPayer = invoiceIsVatPayer();
    
    document.querySelectorAll('#itemsTable tbody tr').forEach(tr => {
        const qty = parseFloat(tr.querySelector('.item-qty').value) || 0;
        const price = parseFloat(tr.querySelector('.item-price').value) || 0;
        const vatRate = isVatPayer ? (parseFloat(tr.querySelector('.item-vat').value) || 0) : 0;
        
        const lineSub = qty * price;
        const lineVat = lineSub * (vatRate / 100);
        
        subtotal += lineSub;
        vatTotal += lineVat;
    });
    
    const accountingCurrency = ' ' + <?php echo json_encode($accounting_currency, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    document.getElementById('subtotal_val').innerText = subtotal.toFixed(2) + accountingCurrency;
    document.getElementById('vat_val').innerText = (isVatPayer ? vatTotal.toFixed(2) : '0.00') + accountingCurrency;
    document.getElementById('total_val').innerText = (subtotal + (isVatPayer ? vatTotal : 0)).toFixed(2) + accountingCurrency;
    
    // Hide/Show VAT columns in modal
    const vatTh = document.querySelector('#itemsTable thead th:nth-child(5)');
    if (vatTh) vatTh.style.display = isVatPayer ? '' : 'none';
    
    document.querySelectorAll('#itemsTable tbody tr').forEach(tr => {
        const vatTd = tr.querySelector('.item-vat').closest('td');
        if (vatTd) vatTd.style.display = isVatPayer ? '' : 'none';
    });
    
    // Hide VAT rows in total card
    const vatRow = document.getElementById('vat_val').closest('.d-flex');
    if (vatRow) vatRow.style.display = isVatPayer ? 'flex' : 'none';
    const subtotalRow = document.getElementById('subtotal_val').closest('.d-flex');
    if (subtotalRow) subtotalRow.style.display = isVatPayer ? 'flex' : 'none';
}

function editInvoice(id) {
    fetch('accounting_actions.php?action=get_invoice&id=' + id)
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            const data = res.data;
            document.getElementById('invoiceForm').reset();
            document.getElementById('invoiceForm').dataset.invoiceType = data.invoice_type || 'invoice';
            
            // Re-set action because reset() clears it
            document.querySelector('#invoiceForm [name="action"]').value = 'save_invoice';
            
            document.getElementById('inv_id').value = data.id;
            document.getElementById('inv_order_id').value = data.order_id || '';
            document.getElementById('inv_is_vat_payer').value = (data.is_vat_payer == 1 || data.is_vat_payer === true || data.is_vat_payer === '1') ? '1' : '0';
            document.getElementById('inv_number').value = data.invoice_number;
            setInvoiceCustomer(data.customer_id, data);

            document.getElementById('inv_date_issue').value = data.date_issue;
            document.getElementById('inv_date_tax').value = data.date_tax;
            document.getElementById('inv_date_due').value = data.date_due;
            document.getElementById('inv_status').value = data.status;
            document.getElementById('inv_payment_method').value = data.payment_method || 'bank_transfer';
            
            // Set overrides if any
            document.getElementById('inv_cust_name').value = data.cust_name_override || '';
            document.getElementById('inv_cust_ico').value = data.cust_ico_override || '';
            document.getElementById('inv_cust_dic').value = data.cust_dic_override || '';
            document.getElementById('inv_cust_address').value = data.cust_address_override || '';
            document.getElementById('inv_notes').value = data.notes || '';
            
            const overridePanel = document.getElementById('customer_override_fields');
            if (overridePanel) {
                overridePanel.hidden = !(data.cust_name_override || data.cust_ico_override || data.cust_address_override);
            }

            if (data.order_id) {
                document.getElementById('from_order_id').value = data.order_id;
            } else {
                document.getElementById('from_order_id').value = '';
            }
            
            const tbody = document.querySelector('#itemsTable tbody');
            tbody.innerHTML = '';
            data.items.forEach(item => addInvItem(item));
            
            document.getElementById('invModalTitle').innerText = "<?php echo __('edit_invoice'); ?>";
            invModal.show();
        } else {
            showAlert(res.error || res.message || '<?php echo e(__('error')); ?>');
        }
    })
    .catch(() => showAlert('<?php echo e(__('network_error')); ?>'));
}

function loadFromOrder() {
    const orderId = document.getElementById('from_order_id').value;
    if (!orderId) return;
    
    fetch('accounting_actions.php?action=get_order_data&order_id=' + orderId)
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            setInvoiceCustomer(res.data.customer_id, res.data);
            document.getElementById('inv_order_id').value = orderId;
            document.getElementById('inv_is_vat_payer').value = res.data.is_vat_payer ? '1' : '0';

            const tbody = document.querySelector('#itemsTable tbody');
            tbody.innerHTML = '';
            res.data.items.forEach(item => addInvItem({
                item_name: item.name,
                quantity: item.quantity,
                unit: item.unit,
                price: item.price,
                vat_rate: item.vat_rate
            }));
        } else {
            showAlert(res.error);
        }
    });
}

function deleteInvoice(id) {
    showConfirm('<?php echo e(__('delete_confirm')); ?>', function() {
        const formData = new FormData();
        formData.append('action', 'delete_invoice');
        formData.append('id', id);
        formData.append('csrf_token', '<?php echo e(generateCsrfToken()); ?>');
        crmFetchJson('accounting_actions.php', { method: 'POST', body: formData })
            .then(() => location.reload())
            .catch(error => showAlert(error.message));
    }, undefined, 'danger');
}

function createCreditNote(id) {
    showConfirm(<?php echo json_encode(__('credit_note_confirm'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>, function() {
        const formData = new FormData();
        formData.append('action', 'create_credit_note');
        formData.append('id', id);
        formData.append('csrf_token', '<?php echo e(generateCsrfToken()); ?>');
        crmFetchJson('accounting_actions.php', { method: 'POST', body: formData })
            .then(() => location.reload())
            .catch(error => showAlert(error.message));
    });
}

function toggleCustomerOverride() {
    const div = document.getElementById('customer_override_fields');
    if (!div) return;
    div.hidden = !div.hidden;
}

// Exports arrive in the authenticated POST response; temp/ is web-denied by design.
function downloadExport(res) {
    const bytes = Uint8Array.from(atob(res.content), c => c.charCodeAt(0));
    const url = URL.createObjectURL(new Blob([bytes], { type: res.mime || 'application/octet-stream' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = res.filename || 'export';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function exportPohoda(id) {
    const formData = new FormData();
    formData.append('action', 'export_pohoda');
    formData.append('id', id);
    formData.append('csrf_token', '<?php echo e(generateCsrfToken()); ?>');

    fetch('accounting_actions.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(res => {
        if (res.success) downloadExport(res);
        else showAlert(res.error || '<?php echo e(__('error')); ?>');
    })
    .catch(() => showAlert('<?php echo e(__('error')); ?>'));
}

function exportS3(id) {
    const formData = new FormData();
    formData.append('action', 'export_s3money');
    formData.append('id', id);
    formData.append('csrf_token', '<?php echo e(generateCsrfToken()); ?>');

    fetch('accounting_actions.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(res => {
        if (res.success) downloadExport(res);
        else showAlert(res.error || '<?php echo e(__('error')); ?>');
    })
    .catch(() => showAlert('<?php echo e(__('error')); ?>'));
}

// Expose page actions for shared data-crm-action delegation in main.js
window.showNewInvoiceModal = showNewInvoiceModal;
window.addInvItem = addInvItem;
window.calcTotals = calcTotals;
window.editInvoice = editInvoice;
const requestedInvoice = Number(new URLSearchParams(location.search).get('edit_invoice'));
if (Number.isSafeInteger(requestedInvoice) && requestedInvoice > 0) {
    document.addEventListener('DOMContentLoaded', () => editInvoice(requestedInvoice));
}
window.loadFromOrder = loadFromOrder;
window.deleteInvoice = deleteInvoice;
window.createCreditNote = createCreditNote;
window.toggleCustomerOverride = toggleCustomerOverride;
window.exportPohoda = exportPohoda;
window.exportS3 = exportS3;
</script>

<?php require_once 'includes/footer.php'; ?>

