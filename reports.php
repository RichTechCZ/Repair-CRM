<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/reports_stats.php';
require_once 'includes/header.php';

// Filter by a bounded, strictly parsed date range.
$defaultStartDate = date('Y-m-d', strtotime('monday this week'));
$defaultEndDate = date('Y-m-d', strtotime('sunday this week'));
$start_date = (string)($_GET['start_date'] ?? $defaultStartDate);
$end_date = (string)($_GET['end_date'] ?? $defaultEndDate);
$startDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $start_date);
$endDateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $end_date);
$invalidPeriod = (
    $startDateObject === false ||
    $endDateObject === false ||
    $startDateObject->format('Y-m-d') !== $start_date ||
    $endDateObject->format('Y-m-d') !== $end_date ||
    $endDateObject < $startDateObject ||
    $startDateObject->diff($endDateObject)->days > 366
);
if ($invalidPeriod) {
    $start_date = $defaultStartDate;
    $end_date = $defaultEndDate;
}
$active_tab = (string)($_GET['tab'] ?? 'staff_stats');
if (!in_array($active_tab, ['staff_stats', 'general_stats', 'individual_stats'], true)) {
    $active_tab = 'staff_stats';
}
$selected_tech_id = filter_var($_GET['tech_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

$is_admin = hasPermission('admin_access');
$is_tech = ($_SESSION['role'] ?? '') == 'technician';

// If technician, force them to see only their own stats and only the individual tab
if (!$is_admin && $is_tech) {
    $active_tab = 'individual_stats';
    $selected_tech_id = (int)($_SESSION['tech_id'] ?? 0);
}

$approvalError = null;
$isSystemAdmin = ($_SESSION['role'] ?? '') === 'admin';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$isSystemAdmin || $invalidPeriod || !$selected_tech_id || $active_tab !== 'individual_stats'
            || !validateCsrfToken($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException(__('unauthorized'));
        }
        crmApprovePayroll($pdo, (int)$selected_tech_id, $start_date, $end_date, (string)($_POST['preview_hash'] ?? ''));
    } catch (Throwable $e) {
        error_log('Payroll approval failed: ' . $e->getMessage());
        $approvalError = __('update_error');
    }
}
$reportStatsBatch = getDetailedStatsBatch($pdo, $start_date, $end_date, $is_admin ? null : (int)$selected_tech_id);
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="page-header__copy">
            <div class="page-kicker"><?php echo e(get_setting('company_name', 'Repair CRM')); ?></div>
            <h1><?php echo __('reports'); ?></h1>
            <p class="page-subtitle"><?php echo e(date('d.m.Y', strtotime($start_date))); ?> — <?php echo e(date('d.m.Y', strtotime($end_date))); ?></p>
        </div>
        <form class="page-actions report-period">
            <input type="hidden" name="tab" value="<?php echo e($active_tab); ?>">
            <?php if($selected_tech_id): ?><input type="hidden" name="tech_id" value="<?php echo (int)$selected_tech_id; ?>"><?php endif; ?>
            <label><span><?php echo e(__('statistics_start_date')); ?></span><input type="date" name="start_date" class="form-control form-control-sm" value="<?php echo e($start_date); ?>"></label>
            <label><span><?php echo e(__('statistics_end_date')); ?></span><input type="date" name="end_date" class="form-control form-control-sm" value="<?php echo e($end_date); ?>"></label>
            <button type="submit" class="btn btn-sm btn-primary px-3"><?php echo __('update_btn'); ?></button>
        </form>
    </div>

    <?php if ($is_admin): ?>
    <!-- Tab Navigation -->
    <ul class="nav nav-pills mb-4 glass-panel p-2 ui-ready">
        <li class="nav-item">
            <a class="nav-link <?php echo $active_tab == 'staff_stats' ? 'active' : 'text-white'; ?>" href="?tab=staff_stats&start_date=<?php echo $start_date; ?>&end_date=<?php echo $end_date; ?>">
                <i class="fas fa-users-cog me-2"></i><?php echo __('staff_stats'); ?>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $active_tab == 'general_stats' ? 'active' : 'text-white'; ?>" href="?tab=general_stats&start_date=<?php echo $start_date; ?>&end_date=<?php echo $end_date; ?>">
                <i class="fas fa-chart-pie me-2"></i><?php echo __('general_stats'); ?>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $active_tab == 'individual_stats' ? 'active' : 'text-white'; ?>" href="?tab=individual_stats&start_date=<?php echo $start_date; ?>&end_date=<?php echo $end_date; ?>">
                <i class="fas fa-user me-2"></i><?php echo __('individual_stats'); ?>
            </a>
        </li>
    </ul>
    <?php endif; ?>

    <div class="tab-content glass-panel p-4 ui-ready">
        
        <!-- STAFF STATS TAB -->
        <?php if ($active_tab == 'staff_stats'): ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle table-mobile-cards">
                    <thead class="table-dark">
                        <tr>
                            <th><?php echo __('technician'); ?></th>
                            <th class="text-center"><?php echo __('repaired_count'); ?></th>
                            <th class="text-end"><?php echo __('total_revenue'); ?></th>
                            <th class="text-end text-muted small"><?php echo __('parts_cost'); ?></th>
                            <th class="text-end text-muted small"><?php echo __('expenses_label'); ?></th>
                            <th class="text-end"><?php echo __('earned'); ?></th>
                            <th class="text-end"><?php echo __('sc_income'); ?></th>
                            <th class="text-center" style="width:60px">%</th>
                            <th class="text-end pe-3" style="width:48px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $allTechRows = $pdo->query("SELECT id, name, is_active FROM technicians ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
                        $techMetaById = [];
                        $staffEntries = [];
                        foreach ($allTechRows as $tRow) {
                            $tid = (int)$tRow['id'];
                            $techMetaById[$tid] = $tRow;
                            if ((int)($tRow['is_active'] ?? 1) === 1) {
                                $staffEntries[$tid] = [
                                    'id' => $tid,
                                    'name' => (string)$tRow['name'],
                                    'is_active' => true,
                                ];
                            }
                        }
                        foreach (($reportStatsBatch['by_technician'] ?? []) as $tidKey => $tStats) {
                            $tid = (int)$tidKey;
                            $hasActivity = ((int)$tStats['received'] + (int)$tStats['in_progress'] + (int)$tStats['completed'] + (int)$tStats['cancelled'] + (int)$tStats['finance_orders']) > 0
                                || abs((float)$tStats['revenue']) > 0.001
                                || abs((float)$tStats['parts_cost']) > 0.001
                                || abs((float)$tStats['expenses']) > 0.001;
                            if (!isset($staffEntries[$tid]) && $hasActivity) {
                                $meta = $techMetaById[$tid] ?? null;
                                $staffEntries[$tid] = [
                                    'id' => $tid,
                                    'name' => $meta ? (string)$meta['name'] : '---',
                                    'is_active' => $meta ? ((int)($meta['is_active'] ?? 1) === 1) : false,
                                ];
                            }
                        }
                        $totals = [
                            'received' => 0, 'in_progress' => 0, 'completed' => 0, 'cancelled' => 0,
                            'revenue' => 0, 'parts_cost' => 0, 'expenses' => 0,
                            'earnings' => 0, 'sc_income' => 0
                        ];

                        foreach ($staffEntries as $t):
                            $tid = (int)$t['id'];
                            $s = $reportStatsBatch['by_technician'][$tid]
                                ?? crmEmptyDetailedStats($reportStatsBatch['rates'][$tid] ?? ($tid === 0 ? 0.0 : 50.0));
                            $totals['received'] += $s['received'];
                            $totals['in_progress'] += $s['in_progress'];
                            $totals['completed'] += $s['completed'];
                            $totals['cancelled'] += $s['cancelled'];
                            $totals['revenue'] += $s['revenue'];
                            $totals['parts_cost'] += $s['parts_cost'];
                            $totals['expenses'] += $s['expenses'];
                            $totals['earnings'] += $s['earnings'];
                            $totals['sc_income'] += $s['sc_income'];
                            $payrollUrl = 'print_payroll_thermal.php?tech_id=' . $tid
                                . '&start_date=' . rawurlencode($start_date)
                                . '&end_date=' . rawurlencode($end_date);
                            $payrollTitle = __('payroll_statement') . ' — ' . $t['name'];
                        ?>
                        <tr>
                            <td data-label="<?php echo e(__('technician')); ?>">
                                <strong><?php echo e($t['name']); ?></strong>
                                <?php if ($tid > 0 && !$t['is_active']): ?>
                                    <span class="status-pill status-pill--closed ms-1"><?php echo e(__('inactive_status')); ?></span>
                                <?php endif; ?>
                                <?php if ($tid > 0): ?>
                                    <a href="?tab=individual_stats&tech_id=<?php echo $tid; ?>&start_date=<?php echo e($start_date); ?>&end_date=<?php echo e($end_date); ?>" class="ms-2 small text-primary" aria-label="<?php echo e(__('individual_stats') . ': ' . $t['name']); ?>"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a>
                                <?php endif; ?>
                            </td>
                            <td class="text-center" data-label="<?php echo e(__('repaired_count')); ?>">
                                <?php if ($tid > 0): ?>
                                    <a href="#" data-crm-action="show-report-orders"
                                       data-crm-id="<?php echo $tid; ?>"
                                       data-report-type="completed"
                                       data-report-title="<?php echo e(__('repaired_count')); ?>"
                                       class="status-pill status-pill--ready text-decoration-none">
                                        <?php echo (int)$s['completed']; ?>
                                    </a>
                                <?php else: ?>
                                    <span class="status-pill status-pill--closed"><?php echo (int)$s['completed']; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end" data-label="<?php echo e(__('total_revenue')); ?>"><?php echo e(formatMoney($s['revenue'])); ?></td>
                            <td class="text-end text-muted small" data-label="<?php echo e(__('parts_cost')); ?>"><?php echo $s['parts_cost'] > 0 ? '-'.e(formatMoney($s['parts_cost'])) : '—'; ?></td>
                            <td class="text-end text-muted small" data-label="<?php echo e(__('expenses_label')); ?>"><?php echo $s['expenses'] > 0 ? '-'.e(formatMoney($s['expenses'])) : '—'; ?></td>
                            <td class="text-end fw-bold text-primary" data-label="<?php echo e(__('earned')); ?>"><?php echo e(formatMoney($s['earnings'])); ?></td>
                            <td class="text-end text-success fw-bold" data-label="<?php echo e(__('sc_income')); ?>"><?php echo e(formatMoney($s['sc_income'])); ?></td>
                            <td class="text-center" data-label="%"><span class="status-pill status-pill--closed"><?php echo $s['engineer_rate'] === null ? '—' : e($s['engineer_rate']) . '%'; ?></span></td>
                            <td class="text-end pe-3" data-label="">
                                <?php if ($tid > 0): ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary"
                                        title="<?php echo e(__('print_payroll')); ?>"
                                        aria-label="<?php echo e(__('print_payroll') . ': ' . $t['name']); ?>"
                                        data-crm-action="open-preview"
                                        data-preview-url="<?php echo e($payrollUrl); ?>"
                                        data-preview-title="<?php echo e($payrollTitle); ?>">
                                    <i class="fas fa-receipt" aria-hidden="true"></i>
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-dark fw-bold border-top-2">
                        <tr>
                            <td><?php echo __('total_period'); ?></td>
                            <td class="text-center"><?php echo $totals['completed']; ?></td>
                            <td class="text-end"><?php echo e(formatMoney($totals['revenue'])); ?></td>
                            <td class="text-end text-muted small">-<?php echo e(formatMoney($totals['parts_cost'])); ?></td>
                            <td class="text-end text-muted small">-<?php echo e(formatMoney($totals['expenses'])); ?></td>
                            <td class="text-end text-primary"><?php echo e(formatMoney($totals['earnings'])); ?></td>
                            <td class="text-end text-success"><?php echo e(formatMoney($totals['sc_income'])); ?></td>
                            <td></td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>

        <!-- GENERAL STATS TAB -->
        <?php if ($active_tab == 'general_stats'): 
            $gs = $reportStatsBatch['all'];
        ?>
            <?php
            $general_cards = [
                ['tone' => 'warm', 'label' => __('received_devices'), 'value' => (int)$gs['received']],
                ['tone' => 'success', 'label' => __('repaired'), 'value' => (int)$gs['completed']],
                ['tone' => 'danger', 'label' => __('cancelled_rejected'), 'value' => (int)$gs['cancelled']],
                ['tone' => 'info', 'label' => __('efficiency'), 'value' => ($gs['received'] > 0 ? round(($gs['completed'] / $gs['received']) * 100) : 0) . '%'],
            ];
            ?>
            <section class="statistics-kpi-grid mb-5" aria-label="<?php echo e(__('general_stats')); ?>">
                <?php foreach ($general_cards as $card): ?>
                    <article class="statistics-kpi statistics-kpi--<?php echo e($card['tone']); ?>">
                        <div class="statistics-kpi__label"><?php echo e($card['label']); ?></div>
                        <div class="statistics-kpi__value financial-number"><?php echo e((string)$card['value']); ?></div>
                    </article>
                <?php endforeach; ?>
            </section>

            <div class="row g-4">
                <div class="col-md-6">
                    <h5 class="mb-3 border-bottom pb-2"><?php echo __('financial_result'); ?></h5>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between px-0">
                            <span><?php echo __('total_revenue'); ?>:</span>
                            <span class="fw-bold"><?php echo e(formatMoney($gs['revenue'])); ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between px-0">
                            <span><?php echo __('parts_costs'); ?>:</span>
                            <span class="text-danger">- <?php echo e(formatMoney($gs['parts_cost'])); ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between px-0">
                            <span><?php echo __('extra_expenses'); ?>:</span>
                            <span class="text-danger">- <?php echo e(formatMoney($gs['expenses'])); ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between px-0 bg-transparent p-2 mt-2 border-top">
                            <span class="fw-bold text-white"><?php echo __('net_profit'); ?>:</span>
                            <span class="text-success fw-bold fs-5"><?php echo e(formatMoney($gs['net_profit'])); ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between px-0 small text-muted">
                            <span><?php echo __('engineer_payouts'); ?>:</span>
                            <span><?php echo e(formatMoney($gs['earnings'])); ?></span>
                        </li>
                    </ul>
                </div>
                <div class="col-md-6">
                    <h5 class="mb-3 border-bottom pb-2"><?php echo __('device_types_stats'); ?></h5>
                    <?php
                    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(device_type), ''), 'Other') AS device_type, COUNT(*) as count FROM orders WHERE (created_at BETWEEN ? AND ?) GROUP BY COALESCE(NULLIF(TRIM(device_type), ''), 'Other') ORDER BY count DESC");
                    $stmt->execute([$start_date . ' 00:00:00', $end_date . ' 23:59:59']);
                    $types = $stmt->fetchAll();
                    foreach ($types as $t):
                        $percent = $gs['received'] > 0 ? ($t['count'] / $gs['received']) * 100 : 0;
                    ?>
                    <div class="mb-3">
                        <div class="d-flex justify-content-between small mb-1">
                            <span><?php echo htmlspecialchars(__($t['device_type'])); ?></span>
                            <span class="fw-bold"><?php echo $t['count']; ?></span>
                        </div>
                        <div class="progress" style="height: 8px;">
                            <div class="progress-bar bg-primary" style="width: <?php echo $percent; ?>%"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- INDIVIDUAL STATS TAB -->
        <?php if ($active_tab == 'individual_stats'): ?>
            <?php if ($is_admin): ?>
            <div class="row mb-4">
                <div class="col-md-4">
                    <form method="GET">
                        <input type="hidden" name="tab" value="individual_stats">
                        <input type="hidden" name="start_date" value="<?php echo $start_date; ?>">
                        <input type="hidden" name="end_date" value="<?php echo $end_date; ?>">
                        <label class="form-label small text-muted"><?php echo __('select_employee_label'); ?></label>
                        <select name="tech_id" class="form-select" data-crm-change-action="submit-form">
                            <option value=""><?php echo __('select_employee_option'); ?></option>
                            <?php 
                            $techs_list = getActiveTechnicians();
                            foreach($techs_list as $tl): ?>
                                <option value="<?php echo $tl['id']; ?>" <?php echo $selected_tech_id == $tl['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($tl['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($selected_tech_id): 
                $payroll = crmGetTechnicianPayroll($pdo, (int)$selected_tech_id, $start_date, $end_date);
                $is = $reportStatsBatch['by_technician'][(int)$selected_tech_id]
                    ?? crmEmptyDetailedStats($reportStatsBatch['rates'][(int)$selected_tech_id] ?? 50.0);
                $is['earnings'] = $payroll['totals']['earnings'];
                $is['sc_income'] = $payroll['totals']['sc_income'];
                $is['engineer_rate'] = $payroll['rate'];
                $individualPayrollUrl = 'print_payroll_thermal.php?tech_id=' . (int)$selected_tech_id
                    . '&start_date=' . rawurlencode($start_date)
                    . '&end_date=' . rawurlencode($end_date);
                $individualTechName = '';
                if ($is_admin) {
                    $nameStmt = $pdo->prepare('SELECT name FROM technicians WHERE id = ? LIMIT 1');
                    $nameStmt->execute([(int)$selected_tech_id]);
                    $individualTechName = (string)($nameStmt->fetchColumn() ?: '');
                } else {
                    $individualTechName = (string)($_SESSION['full_name'] ?? $_SESSION['tech_name'] ?? '');
                }
                $individualPayrollTitle = __('payroll_statement')
                    . ($individualTechName !== '' ? ' — ' . $individualTechName : '');
            ?>
                <?php if ($approvalError): ?>
                    <div class="alert alert-danger" role="alert"><?php echo e($approvalError); ?></div>
                <?php endif; ?>
                <div class="d-flex flex-wrap align-items-center justify-content-end gap-2 mb-3">
                    <span class="me-auto">
                        <?php echo e($payroll['approved_at'] ? __('payroll_approved') . ' · ' . $payroll['approved_at']
                            : ($payroll['overlaps'] ? __('payroll_overlap') : __('payroll_preview'))); ?>
                    </span>
                    <?php if ($isSystemAdmin && crmPayrollAvailable() && !$payroll['overlaps'] && $payroll['orders'] && $end_date < date('Y-m-d')): ?>
                        <form method="post" data-confirm="<?php echo e(__('confirm_payroll')); ?>">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="preview_hash" value="<?php echo e(crmPayrollHash($payroll)); ?>">
                            <button type="submit" class="btn btn-sm btn-primary"><?php echo e(__('approve_payroll')); ?></button>
                        </form>
                    <?php endif; ?>
                    <button type="button"
                            class="btn btn-sm btn-outline-primary"
                            data-crm-action="open-preview"
                            data-preview-url="<?php echo e($individualPayrollUrl); ?>"
                            data-preview-title="<?php echo e($individualPayrollTitle); ?>">
                        <i class="fas fa-receipt me-1" aria-hidden="true"></i><?php echo e(__('print_payroll')); ?>
                    </button>
                </div>
                <div class="row g-4 mb-4">
                    <div class="col-md-3">
                        <div class="card p-3 border shadow-none text-center">
                            <div class="small text-muted mb-1"><?php echo __('repairs_done'); ?></div>
                            <h3 class="mb-0 text-success"><?php echo $is['completed']; ?></h3>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card p-3 border shadow-none text-center">
                            <div class="small text-muted mb-1"><?php echo __('cancellations'); ?></div>
                            <h3 class="mb-0 text-danger"><?php echo $is['cancelled']; ?></h3>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card p-3 border shadow-none text-center">
                            <div class="small text-muted mb-1"><?php echo __('engineer_earnings'); ?> <span class="status-pill status-pill--closed"><?php echo $is['engineer_rate'] === null ? '—' : e($is['engineer_rate']) . '%'; ?></span></div>
                            <h3 class="mb-0 text-primary"><?php echo e(formatMoney($is['earnings'])); ?></h3>
                        </div>
                    </div>
                    <?php if ($is_admin): ?>
                    <div class="col-md-3">
                        <div class="card p-3 border shadow-none text-center">
                            <div class="small text-muted mb-1"><?php echo __('sc_net_income'); ?></div>
                            <h3 class="mb-0 text-success"><?php echo e(formatMoney($is['sc_income'])); ?></h3>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <h5 class="mb-3 mt-5"><?php echo __('completed_works_list'); ?></h5>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle table-mobile-cards">
                        <thead class="table-dark">
                            <tr>
                                <th><?php echo __('order_id'); ?></th>
                                <th><?php echo __('issue_date'); ?></th>
                                <th><?php echo __('device'); ?></th>
                                <th><?php echo __('client'); ?></th>
                                <th class="text-end"><?php echo __('sum'); ?></th>
                                <th class="text-end text-muted small"><?php echo __('parts_cost'); ?></th>
                                <th class="text-end"><?php echo __('profit'); ?></th>
                                <th class="text-end"><?php echo __('earnings_col'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $current_url = urlencode($_SERVER['REQUEST_URI']);
                            // Same query and formulas as the summary cards and the 80 mm payroll print.
                            foreach (array_reverse($payroll['orders']) as $r):
                            ?>
                            <tr>
                                <td data-label="<?php echo e(__('order_id')); ?>"><a href="view_order.php?id=<?php echo (int)$r['id']; ?>&return=<?php echo $current_url; ?>" class="fw-bold">#<?php echo (int)$r['id']; ?></a></td>
                                <td data-label="<?php echo e(__('issue_date')); ?>"><?php echo $r['finance_date'] ? date('d.m.Y', strtotime($r['finance_date'])) : '—'; ?></td>
                                <td data-label="<?php echo e(__('device')); ?>"><?php echo e($r['device']); ?></td>
                                <td data-label="<?php echo e(__('client')); ?>"><?php echo e($r['customer']); ?></td>
                                <td class="text-end fw-bold" data-label="<?php echo e(__('sum')); ?>"><?php echo e(formatMoney($r['customer_total'])); ?></td>
                                <td class="text-end text-muted small" data-label="<?php echo e(__('parts_cost')); ?>"><?php echo $r['parts_cost'] > 0 ? '-' . e(formatMoney($r['parts_cost'])) : '—'; ?></td>
                                <td class="text-end <?php echo $r['net_profit'] < 0 ? 'text-danger' : ''; ?>" data-label="<?php echo e(__('profit')); ?>"><?php echo e(formatMoney($r['net_profit'])); ?></td>
                                <td class="text-end fw-bold text-primary" data-label="<?php echo e(__('earnings_col')); ?>"><?php echo e(formatMoney($r['earnings'])); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-user-tie fa-3x mb-3 opacity-25"></i>
                    <p><?php echo __('select_tech_prompt'); ?></p>
                </div>
            <?php endif; ?>
        <?php endif; ?>

    </div>
</div>

<!-- Modal for Report Orders List -->
<div class="modal fade" id="reportOrdersModal" tabindex="-1" aria-labelledby="reportOrdersModalTitle">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content glass-panel border-0 shadow-lg">
            <div class="modal-header border-bottom-0 py-3">
                <h5 class="modal-title fw-bold text-white" id="reportOrdersModalTitle"><?php echo __('orders_title'); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?php echo e(__('close')); ?>"></button>
            </div>
            <div class="modal-body p-0">
                <div id="modalLoading" class="text-center py-5">
                    <div class="spinner-border text-primary" role="status"></div>
                    <p class="mt-2 text-muted"><?php echo __('loading_data'); ?></p>
                </div>
                <div id="modalTableWrapper" class="table-responsive d-none">
                    <table class="table table-hover align-middle mb-0 text-white table-mobile-cards">
                        <thead class="table-dark">
                            <tr>
                                <th class="ps-4">ID</th>
                                <th><?php echo __('device'); ?></th>
                                <th><?php echo __('client'); ?></th>
                                <th><?php echo __('status'); ?></th>
                                <th class="text-end pe-4"><?php echo __('sum'); ?></th>
                            </tr>
                        </thead>
                        <tbody id="reportOrdersTableBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top-0 py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?php echo __('close'); ?></button>
            </div>
        </div>
    </div>
</div>

<script nonce="<?php echo e(crmCspNonce()); ?>">
let reportOrdersRequest = 0;
function showOrdersModal(techId, type, title) {
    const request = ++reportOrdersRequest;
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('reportOrdersModal'));
    document.getElementById('reportOrdersModalTitle').innerText = title + ' <?php echo crmJsText(__('detailed_suffix')); ?>';
    document.getElementById('modalLoading').classList.remove('d-none');
    document.getElementById('modalTableWrapper').classList.add('d-none');
    
    modal.show();

    const startDate = "<?php echo $start_date; ?>";
    const endDate = "<?php echo $end_date; ?>";
    const currentUrl = encodeURIComponent(window.location.href);

    crmFetchJson(`api/get_orders_for_report.php?tech_id=${techId}&type=${type}&start_date=${startDate}&end_date=${endDate}`)
        .then(res => {
            // A slower earlier request must not replace the list opened last.
            if (request !== reportOrdersRequest) return;
            document.getElementById('modalLoading').classList.add('d-none');
            const tbody = document.getElementById('reportOrdersTableBody');
            tbody.innerHTML = '';

            if (res.data.length > 0) {
                res.data.forEach(order => {
                    const row = document.createElement('tr');
                    const cost = (order.final_cost !== null && order.final_cost !== undefined && order.final_cost !== '')
                        ? Number(order.final_cost)
                        : Number(order.estimated_cost || 0);
                    
                    const tdId = document.createElement('td');
                    tdId.className = 'ps-4';
                    tdId.setAttribute('data-label', 'ID');
                    const aId = document.createElement('a');
                    aId.href = 'view_order.php?id=' + order.id + '&return=' + currentUrl;
                    aId.className = 'fw-bold text-decoration-none';
                    aId.textContent = '#' + order.id;
                    tdId.appendChild(aId);

                    const tdDevice = document.createElement('td');
                    tdDevice.setAttribute('data-label', <?php echo json_encode(__('device'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
                    const strong = document.createElement('strong');
                    strong.textContent = order.device_brand || '';
                    tdDevice.appendChild(strong);
                    tdDevice.append(' ' + (order.device_model || ''));

                    const tdClient = document.createElement('td');
                    tdClient.setAttribute('data-label', <?php echo json_encode(__('client'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
                    tdClient.textContent = (order.first_name || '') + ' ' + (order.last_name || '');

                    const tdStatus = document.createElement('td');
                    tdStatus.setAttribute('data-label', <?php echo json_encode(__('status'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
                    const badge = document.createElement('span');
                    badge.className = 'status-pill ' + getStatusPillClass(order.status);
                    badge.textContent = getStatusLabel(order.status);
                    tdStatus.appendChild(badge);

                    const tdSum = document.createElement('td');
                    tdSum.className = 'text-end pe-4 fw-bold';
                    tdSum.setAttribute('data-label', <?php echo json_encode(__('sum'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
                    tdSum.textContent = parseFloat(cost).toFixed(2) + ' <?php echo crmJsText(get_setting('currency', 'Kč')); ?>';

                    row.appendChild(tdId);
                    row.appendChild(tdDevice);
                    row.appendChild(tdClient);
                    row.appendChild(tdStatus);
                    row.appendChild(tdSum);
                    tbody.appendChild(row);
                });
                document.getElementById('modalTableWrapper').classList.remove('d-none');
            } else {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-muted"><?php echo crmJsText(__('no_orders_found')); ?></td></tr>';
                document.getElementById('modalTableWrapper').classList.remove('d-none');
            }
        })
        .catch(err => {
            if (request !== reportOrdersRequest) return;
            console.error(err);
            // Close modal if error to prevent stuck state
            const modalEl = document.getElementById('reportOrdersModal');
            const modalInstance = bootstrap.Modal.getInstance(modalEl);
            if (modalInstance) modalInstance.hide();
            showAlert('<?php echo crmJsText(__('error_loading_data')); ?>');
        });
}

function getStatusPillClass(status) {
    switch(status) {
        case 'Accepted':
        case 'New': return 'status-pill--accepted';
        case 'Diagnostics': return 'status-pill--diagnostics';
        case 'Approval':
        case 'Pending Approval': return 'status-pill--approval';
        case 'In Repair':
        case 'In Progress': return 'status-pill--repair';
        case 'Waiting for Parts': return 'status-pill--waiting';
        case 'Ready':
        case 'Completed': return 'status-pill--ready';
        case 'Issued':
        case 'Collected': return 'status-pill--issued';
        case 'Issued Without Repair':
        case 'Repair Cancelled':
        case 'Cancelled': return 'status-pill--cancelled';
        default: return 'status-pill--closed';
    }
}

function getStatusLabel(status) {
    const labels = {
        'Accepted': '<?php echo crmJsText(getStatusLabel('Accepted')); ?>',
        'Diagnostics': '<?php echo crmJsText(getStatusLabel('Diagnostics')); ?>',
        'Approval': '<?php echo crmJsText(getStatusLabel('Approval')); ?>',
        'In Repair': '<?php echo crmJsText(getStatusLabel('In Repair')); ?>',
        'Ready': '<?php echo crmJsText(getStatusLabel('Ready')); ?>',
        'Issued': '<?php echo crmJsText(getStatusLabel('Issued')); ?>',
        'Issued Without Repair': '<?php echo crmJsText(getStatusLabel('Issued Without Repair')); ?>',
        'Repair Cancelled': '<?php echo crmJsText(getStatusLabel('Repair Cancelled')); ?>',
        'New': '<?php echo crmJsText(getStatusLabel('New')); ?>',
        'Pending Approval': '<?php echo crmJsText(getStatusLabel('Pending Approval')); ?>',
        'In Progress': '<?php echo crmJsText(getStatusLabel('In Progress')); ?>',
        'Waiting for Parts': '<?php echo crmJsText(getStatusLabel('Waiting for Parts')); ?>',
        'Completed': '<?php echo crmJsText(getStatusLabel('Completed')); ?>',
        'Collected': '<?php echo crmJsText(getStatusLabel('Collected')); ?>',
        'Cancelled': '<?php echo crmJsText(getStatusLabel('Cancelled')); ?>'
    };
    return labels[status] || status;
}

// Reload page if returned from order edit to ensure fresh data
window.addEventListener('pageshow', function(event) {
    if (event.persisted || (window.performance && window.performance.navigation.type === 2)) {
        location.reload();
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>

