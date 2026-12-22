<?php
require_once __DIR__ . '/../includes/api_bootstrap.php';
api_bootstrap([
    'auth' => true,
    'post' => false,
    'csrf' => false,
    'rate' => ['action' => 'search_customers', 'max' => 60, 'window' => 60],
    'json' => true,
]);

$term = api_search_term();
$per_page = 20;
$offset = api_search_offset($per_page);

$params = [];
$where_parts = [];
$order_by = 'created_at DESC, id DESC';

if ($term !== '') {
    [$where_parts[], $params] = crmCustomerSearchCondition($term);
    $order_by = 'last_name ASC, first_name ASC, id DESC';
}

// Technicians only search customers who have at least one order assigned to them.
if (isTechnicianScoped()) {
    $where_parts[] = 'EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = customers.id AND o.technician_id = ?)';
    $params[] = currentTechnicianId();
}

$where = $where_parts ? ('WHERE ' . implode(' AND ', $where_parts)) : '';

try {
    // Select2 needs only a continuation flag. Avoid a COUNT scan on each keystroke.
    $fetch_limit = $per_page + 1;
    $sql = "SELECT id, first_name, last_name, phone, company FROM customers $where ORDER BY $order_by LIMIT $fetch_limit OFFSET $offset";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $more = count($rows) > $per_page;
    if ($more) {
        array_pop($rows);
    }
    $results = [];
    foreach ($rows as $r) {
        $name = trim(($r['last_name'] ?? '') . ' ' . ($r['first_name'] ?? ''));
        $company = trim($r['company'] ?? '');
        if ($company !== '') {
            $name = $company . ($name !== '' ? ' (' . $name . ')' : '');
        }
        $phone = $r['phone'] ?? '';
        $text = $name . ($phone !== '' ? ' (' . $phone . ')' : '');
        $results[] = [
            'id' => (int)$r['id'],
            'text' => $text,
            'name' => $name,
            'phone' => $phone
        ];
    }

    api_json_exit([
        'results' => $results,
        'pagination' => ['more' => $more]
    ]);
} catch (Exception $e) {
    error_log('search_customers: ' . $e->getMessage());
    api_json_exit(['results' => [], 'pagination' => ['more' => false]], 500);
}
