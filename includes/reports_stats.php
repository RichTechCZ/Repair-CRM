<?php
/**
 * Financial / operational reporting helpers.
 *
 * Binding formulas (root AGENTS.md User Preferences):
 * - customer revenue = latest non-credit invoice total; fallback final_cost, then estimated_cost
 * - parts purchase cost = Σ qty × order_items.cost_price snapshot (then inventory.cost_price, then order_items.price)
 * - never add order_items.price to an invoice total
 * - net profit = customer revenue − parts cost − extra expenses
 * - engineer payout = max(0, customer revenue − parts cost − extra expenses) × rate%
 * - SC income = net profit − engineer payouts
 */

/**
 * SQL for the purchase cost of order lines. Uses the order_items.cost_price snapshot (migration 008)
 * once the column exists, and falls back to the live inventory cost on a not-yet-migrated schema,
 * so reports keep working during a rollout.
 */
function crmOrderItemCostSql(): string
{
    $snapshot = function_exists('tableColumnExists') && tableColumnExists('order_items', 'cost_price')
        ? 'oi.cost_price, '
        : '';
    return 'SUM(oi.quantity * COALESCE(' . $snapshot . 'i.cost_price, oi.price, 0))';
}

function crmPayrollAvailable(): bool
{
    return tableColumnExists('payroll_periods', 'id') && tableColumnExists('payroll_lines', 'order_id');
}

/** Live reports follow the current invoice and handover. Approved payroll is read separately for reprints. */
function crmFinanceRows(PDO $pdo, string $start, string $end, ?int $techId, bool $details = false): array
{
    $liveScope = $techId === null ? '' : ' AND o.technician_id = ?';
    $params = $techId === null ? [$start, $end] : [$start, $end, $techId];
    $columns = $details ? ', info.device_brand, info.device_model, c.first_name AS customer_first_name,
        c.last_name AS customer_last_name, c.company AS customer_company' : '';
    $joins = $details ? 'LEFT JOIN orders info ON info.id = f.id AND info.technician_id = f.technician_id
        LEFT JOIN customers c ON c.id = info.customer_id' : '';
    $snapshots = crmPayrollAvailable();
    $payrollJoins = $snapshots ? 'LEFT JOIN payroll_lines frozen ON frozen.order_id = o.id
            LEFT JOIN payroll_periods p ON p.id = frozen.period_id AND p.technician_id = o.technician_id' : '';
    $periodId = $snapshots ? 'frozen.period_id' : 'NULL';
    $rate = $snapshots ? 'p.engineer_rate, ' : '';
    $cost = $snapshots ? 'frozen.inventory_cost, ' : '';
    // Same invoice as ORDER BY date_issue DESC, id DESC. Derived tables, not WITH or
    // window functions: the production MySQL server rejects both.
    $activeInvoice = "(invoice_type IS NULL OR invoice_type <> 'credit_note') AND status <> 'cancelled'";
    $sql = "
        SELECT f.* $columns FROM (
            SELECT o.id, o.technician_id,
                o.device_type, $periodId AS period_id,
                COALESCE({$rate}t.engineer_rate, 50) AS engineer_rate,
                COALESCE(inv.total_amount, o.final_cost, o.estimated_cost, 0) AS customer_total,
                COALESCE(o.extra_expenses, 0) AS extra_expenses, COALESCE({$cost}parts.inventory_cost, 0) AS inventory_cost,
                COALESCE(inv.paid_at, DATE(o.shipping_date)) AS finance_date
            FROM orders o
            LEFT JOIN technicians t ON t.id = o.technician_id
            LEFT JOIN (
                SELECT chosen.order_id, chosen.total_amount,
                    CASE WHEN chosen.status = 'paid' THEN chosen.payment_date END AS paid_at
                FROM invoices chosen
                INNER JOIN (
                    SELECT eligible.order_id, MAX(eligible.id) AS id
                    FROM invoices eligible
                    INNER JOIN (
                        SELECT order_id, MAX(date_issue) AS date_issue
                        FROM invoices
                        WHERE $activeInvoice
                        GROUP BY order_id
                    ) latest_date ON latest_date.order_id = eligible.order_id
                        AND (latest_date.date_issue = eligible.date_issue
                            OR (latest_date.date_issue IS NULL AND eligible.date_issue IS NULL))
                    WHERE (eligible.invoice_type IS NULL OR eligible.invoice_type <> 'credit_note')
                        AND eligible.status <> 'cancelled'
                    GROUP BY eligible.order_id
                ) latest_id ON latest_id.order_id = chosen.order_id AND latest_id.id = chosen.id
            ) inv ON inv.order_id = o.id
            LEFT JOIN (
                SELECT oi.order_id, " . crmOrderItemCostSql() . " AS inventory_cost
                FROM order_items oi LEFT JOIN inventory i ON i.id = oi.inventory_id
                GROUP BY oi.order_id
            ) parts ON parts.order_id = o.id
            $payrollJoins
            WHERE o.status IN ('Issued','Collected')
                AND COALESCE(inv.paid_at, DATE(o.shipping_date)) BETWEEN ? AND ? $liveScope
            LIMIT 18446744073709551615 -- materialize so f.finance_date stays visible
        ) f
        $joins
        ORDER BY f.finance_date, f.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Serialize approvals per technician. A stale preview must be reviewed again. */
function crmApprovePayroll(PDO $pdo, int $techId, string $start, string $end, string $previewHash): void
{
    if (($_SESSION['role'] ?? '') !== 'admin' || empty($_SESSION['user_id']) || !crmPayrollAvailable() || $end >= date('Y-m-d')) {
        throw new RuntimeException(__('unauthorized'));
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM technicians WHERE id = ? FOR UPDATE');
        $lock->execute([$techId]);
        if (!$lock->fetchColumn()) {
            throw new RuntimeException(__('not_found'));
        }
        $payroll = crmGetTechnicianPayroll($pdo, $techId, $start, $end);
        if ($payroll['approved_at']) {
            $pdo->rollBack();
            return;
        }
        if ($payroll['overlaps'] || !$payroll['orders'] || !hash_equals(crmPayrollHash($payroll), $previewHash)) {
            throw new RuntimeException(__('update_error'));
        }
        $pdo->prepare('INSERT INTO payroll_periods (technician_id, start_date, end_date, engineer_rate, approved_by)
            VALUES (?, ?, ?, ?, ?)')->execute([$techId, $start, $end, $payroll['rate'], $_SESSION['user_id']]);
        $periodId = $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO payroll_lines (order_id, period_id, finance_date, device_type,
            customer_total, inventory_cost, extra_expenses) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($payroll['orders'] as $line) {
            $insert->execute([$line['id'], $periodId, $line['finance_date'], $line['device_type'],
                $line['customer_total'], $line['parts_cost'], $line['extra_expenses']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function crmPayrollHash(array $payroll): string
{
    return hash('sha256', json_encode($payroll, JSON_THROW_ON_ERROR));
}

function crmEmptyDetailedStats(float $engineerRate = 50.0): array
{
    return [
        'received' => 0,
        'in_progress' => 0,
        'completed' => 0,
        'cancelled' => 0,
        'revenue' => 0.0,
        'finance_orders' => 0,
        'expenses' => 0.0,
        'parts_cost' => 0.0,
        'net_profit' => 0.0,
        'engineer_rate' => $engineerRate,
        'earnings' => 0.0,
        'sc_income' => 0.0,
    ];
}

function crmFinalizeDetailedStats(array $stats): array
{
    $stats['net_profit'] = $stats['revenue'] - $stats['parts_cost'] - $stats['expenses'];
    $stats['sc_income'] = $stats['net_profit'] - $stats['earnings'];
    return $stats;
}

/**
 * Loads every technician and the overall total in a constant number of
 * queries. Status metrics use immutable status-transition timestamps rather
 * than orders.updated_at, so later edits cannot move historical work.
 *
 * @return array{
 *   all:array,
 *   by_technician:array<int,array>,
 *   by_device_type:array<string,array{revenue:float,finance_orders:int}>,
 *   rates:array<int,float>
 * }
 *
 * @param int|null $scopeTechnicianId Optional server-resolved technician scope.
 */
function getDetailedStatsBatch(PDO $pdo, string $start, string $end, ?int $scopeTechnicianId = null): array
{
    $startAt = $start . ' 00:00:00';
    $endAt = $end . ' 23:59:59';

    $rates = [];
    $byTechnician = [];
    if ($scopeTechnicianId === null) {
        $rateRows = $pdo->query('SELECT id, engineer_rate FROM technicians')->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rateStmt = $pdo->prepare('SELECT id, engineer_rate FROM technicians WHERE id = ? LIMIT 1');
        $rateStmt->execute([$scopeTechnicianId]);
        $rateRows = $rateStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($rateRows as $row) {
        $technicianId = (int)$row['id'];
        $rate = (float)($row['engineer_rate'] ?? 50);
        $rates[$technicianId] = $rate;
        $byTechnician[$technicianId] = crmEmptyDetailedStats($rate);
    }
    $all = crmEmptyDetailedStats();
    $byDeviceType = [];

    $statusScopeSql = '';
    $statusScopeParams = [];
    if ($scopeTechnicianId !== null) {
        $statusScopeSql = ' WHERE o.technician_id = ?';
        $statusScopeParams[] = $scopeTechnicianId;
    }

    $statusSql = "
        SELECT
            o.technician_id,
            SUM(CASE WHEN o.created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS received,
            SUM(CASE
                WHEN o.status IN ('Diagnostics','In Repair','In Progress','Waiting for Parts')
                 AND status_dates.in_progress_at BETWEEN ? AND ?
                THEN 1 ELSE 0 END) AS in_progress,
            SUM(CASE
                WHEN o.status IN ('Ready','Issued','Completed','Collected')
                 AND status_dates.completed_at BETWEEN ? AND ?
                THEN 1 ELSE 0 END) AS completed,
            SUM(CASE
                WHEN o.status IN ('Issued Without Repair','Repair Cancelled','Cancelled')
                 AND status_dates.cancelled_at BETWEEN ? AND ?
                THEN 1 ELSE 0 END) AS cancelled
        FROM orders o
        LEFT JOIN (
            SELECT
                order_id,
                MAX(CASE
                    WHEN new_status IN ('Diagnostics','In Repair','In Progress','Waiting for Parts')
                    THEN changed_at END) AS in_progress_at,
                MAX(CASE
                    WHEN new_status IN ('Ready','Issued','Completed','Collected')
                    THEN changed_at END) AS completed_at,
                MAX(CASE
                    WHEN new_status IN ('Issued Without Repair','Repair Cancelled','Cancelled')
                    THEN changed_at END) AS cancelled_at
            FROM order_status_log
            GROUP BY order_id
        ) status_dates ON status_dates.order_id = o.id
        " . $statusScopeSql . "
        GROUP BY o.technician_id
    ";
    $statusStmt = $pdo->prepare($statusSql);
    $statusStmt->execute(array_merge([
        $startAt, $endAt,
        $startAt, $endAt,
        $startAt, $endAt,
        $startAt, $endAt,
    ], $statusScopeParams));

    foreach ($statusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $technicianId = (int)($row['technician_id'] ?? 0);
        if (!isset($byTechnician[$technicianId])) {
            $byTechnician[$technicianId] = crmEmptyDetailedStats($rates[$technicianId] ?? 50.0);
        }
        foreach (['received', 'in_progress', 'completed', 'cancelled'] as $metric) {
            $value = (int)($row[$metric] ?? 0);
            $byTechnician[$technicianId][$metric] += $value;
            $all[$metric] += $value;
        }
    }

    $financeRows = crmFinanceRows($pdo, $start, $end, $scopeTechnicianId);
    $periodRates = [];
    foreach ($financeRows as $order) {
        $technicianId = (int)($order['technician_id'] ?? 0);
        $rate = (float)$order['engineer_rate'];
        $periodRates[$technicianId][(string)$rate] = true;
        if (!isset($byTechnician[$technicianId])) {
            $byTechnician[$technicianId] = crmEmptyDetailedStats($rate);
        }

        $customerTotal = (float)($order['customer_total'] ?? 0);
        $extraExpenses = (float)($order['extra_expenses'] ?? 0);
        $partsCost = (float)($order['inventory_cost'] ?? 0);
        $earnings = max(0.0, $customerTotal - $partsCost - $extraExpenses) * ($rate / 100);

        $deviceType = trim((string)($order['device_type'] ?? ''));
        if ($deviceType === '') {
            $deviceType = 'Other';
        }
        if (!isset($byDeviceType[$deviceType])) {
            $byDeviceType[$deviceType] = ['revenue' => 0.0, 'finance_orders' => 0];
        }
        $byDeviceType[$deviceType]['revenue'] += $customerTotal;
        $byDeviceType[$deviceType]['finance_orders']++;

        foreach ([$technicianId, null] as $targetId) {
            if ($targetId === null) {
                $all['revenue'] += $customerTotal;
                $all['finance_orders']++;
                $all['expenses'] += $extraExpenses;
                $all['parts_cost'] += $partsCost;
                $all['earnings'] += $earnings;
            } else {
                $byTechnician[$targetId]['revenue'] += $customerTotal;
                $byTechnician[$targetId]['finance_orders']++;
                $byTechnician[$targetId]['expenses'] += $extraExpenses;
                $byTechnician[$targetId]['parts_cost'] += $partsCost;
                $byTechnician[$targetId]['earnings'] += $earnings;
            }
        }
    }

    foreach ($byTechnician as $technicianId => $stats) {
        if (isset($periodRates[$technicianId])) {
            $stats['engineer_rate'] = count($periodRates[$technicianId]) === 1
                ? (float)array_key_first($periodRates[$technicianId]) : null;
        }
        $byTechnician[$technicianId] = crmFinalizeDetailedStats($stats);
    }
    $all = crmFinalizeDetailedStats($all);

    return [
        'all' => $all,
        'by_technician' => $byTechnician,
        'by_device_type' => $byDeviceType,
        'rates' => $rates,
    ];
}

/**
 * Backwards-compatible reporting entry point.
 */
function getDetailedStats(PDO $pdo, string $start, string $end, $tech_id = null): array
{
    $batch = getDetailedStatsBatch($pdo, $start, $end, $tech_id === null || $tech_id === '' ? null : (int)$tech_id);
    if ($tech_id === null || $tech_id === '') {
        return $batch['all'];
    }

    $technicianId = (int)$tech_id;
    return $batch['by_technician'][$technicianId]
        ?? crmEmptyDetailedStats($batch['rates'][$technicianId] ?? 50.0);
}

/**
 * Per-order payroll lines for one technician in a finance period.
 * Uses the same revenue/parts/expenses/earnings formulas as getDetailedStatsBatch().
 *
 * @return array{
 *   technician: ?array{id:int,name:string},
 *   rate: ?float,
 *   orders: list<array{
 *     id:int,finance_date:?string,device:string,customer_total:float,
 *     parts_cost:float,extra_expenses:float,net_profit:float,earnings:float
 *   }>,
 *   totals: array{
 *     count:int,revenue:float,parts_cost:float,expenses:float,
 *     net_profit:float,earnings:float,sc_income:float
 *   }
 * }
 */
function crmGetTechnicianPayroll(PDO $pdo, int $technicianId, string $start, string $end): array
{
    $rate = 50.0;
    $techName = null;
    $techStmt = $pdo->prepare('SELECT id, name, engineer_rate FROM technicians WHERE id = ? LIMIT 1');
    $techStmt->execute([$technicianId]);
    $techRow = $techStmt->fetch(PDO::FETCH_ASSOC);
    if ($techRow) {
        $techName = (string)($techRow['name'] ?? '');
        $rate = (float)($techRow['engineer_rate'] ?? 50.0);
    }

    $periods = [];
    if (crmPayrollAvailable()) {
        $period = $pdo->prepare('SELECT id, start_date, end_date, approved_at, engineer_rate FROM payroll_periods
            WHERE technician_id = ? AND start_date <= ? AND end_date >= ? ORDER BY start_date');
        $period->execute([$technicianId, $end, $start]);
        $periods = $period->fetchAll(PDO::FETCH_ASSOC);
    }
    $approved = count($periods) === 1 && $periods[0]['start_date'] === $start && $periods[0]['end_date'] === $end;
    if ($approved) {
        $rate = (float)$periods[0]['engineer_rate'];
        $snapshot = $pdo->prepare('SELECT l.*, l.order_id AS id, p.engineer_rate,
                info.device_brand, info.device_model, c.first_name AS customer_first_name,
                c.last_name AS customer_last_name, c.company AS customer_company
            FROM payroll_lines l JOIN payroll_periods p ON p.id = l.period_id
            LEFT JOIN orders info ON info.id = l.order_id AND info.technician_id = p.technician_id
            LEFT JOIN customers c ON c.id = info.customer_id
            WHERE l.period_id = ? AND p.technician_id = ? ORDER BY l.finance_date, l.order_id');
        $snapshot->execute([$periods[0]['id'], $technicianId]);
        $rows = $snapshot->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = crmFinanceRows($pdo, $start, $end, $technicianId, true);
        $lineRates = array_unique(array_column($rows, 'engineer_rate'));
        if ($lineRates) {
            $rate = count($lineRates) === 1 ? (float)reset($lineRates) : null;
        }
    }

    // A reissued order can move to another live period but can only be approved once.
    $alreadyApproved = !$approved && (bool)array_filter(array_column($rows, 'period_id'));
    $orders = [];
    $totals = [
        'count' => 0,
        'revenue' => 0.0,
        'parts_cost' => 0.0,
        'expenses' => 0.0,
        'net_profit' => 0.0,
        'earnings' => 0.0,
        'sc_income' => 0.0,
    ];

    foreach ($rows as $row) {
        $customerTotal = (float)($row['customer_total'] ?? 0);
        $partsCost = (float)($row['inventory_cost'] ?? 0);
        $extra = (float)($row['extra_expenses'] ?? 0);
        $net = $customerTotal - $partsCost - $extra;
        $earn = max(0.0, $customerTotal - $partsCost - $extra) * ((float)$row['engineer_rate'] / 100);
        $device = trim((string)($row['device_brand'] ?? '') . ' ' . (string)($row['device_model'] ?? ''));

        $orders[] = [
            'id' => (int)$row['id'],
            'finance_date' => $row['finance_date'] ?? null,
            'device_type' => $row['device_type'] ?? 'Other',
            'rate' => (float)$row['engineer_rate'],
            'device' => $device,
            'customer' => trim((string)($row['customer_company'] ?? '')) !== ''
                ? (string)$row['customer_company']
                : trim(($row['customer_first_name'] ?? '') . ' ' . ($row['customer_last_name'] ?? '')),
            'customer_total' => $customerTotal,
            'parts_cost' => $partsCost,
            'extra_expenses' => $extra,
            'net_profit' => $net,
            'earnings' => $earn,
        ];

        $totals['count']++;
        $totals['revenue'] += $customerTotal;
        $totals['parts_cost'] += $partsCost;
        $totals['expenses'] += $extra;
        $totals['net_profit'] += $net;
        $totals['earnings'] += $earn;
    }
    $totals['sc_income'] = $totals['net_profit'] - $totals['earnings'];

    return [
        'start_date' => $start,
        'end_date' => $end,
        'technician' => $techRow
            ? ['id' => (int)$techRow['id'], 'name' => $techName ?? '']
            : null,
        'approved_at' => $approved ? $periods[0]['approved_at'] : null,
        'overlaps' => (bool)$periods || $alreadyApproved,
        'rate' => $rate,
        'orders' => $orders,
        'totals' => $totals,
    ];
}
