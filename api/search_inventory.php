<?php
/**
 * Paged inventory search for the "add part" picker (Select2 AJAX format).
 * Any signed-in user may add parts to orders they can edit, so the catalogue is readable
 * to all authenticated users; purchase prices are not returned.
 */
require_once __DIR__ . '/../includes/api_bootstrap.php';
api_bootstrap([
    'post' => false,
    'csrf' => false,
    'rate' => ['action' => 'search_inventory', 'max' => 120, 'window' => 60],
]);

const CRM_INVENTORY_SEARCH_PAGE = 30;

$term = api_search_term();
$offset = api_search_offset(CRM_INVENTORY_SEARCH_PAGE);

$where = '';
$params = [];
$order_by = 'part_name ASC, id ASC';
if ($term !== '') {
    [$condition, $params] = crmInventorySearchCondition($term);
    $where = 'WHERE ' . $condition;
    // Names that start with the typed text come first.
    $order_by = 'part_name LIKE ? DESC, ' . $order_by;
    $params[] = addcslashes($term, '\\%_') . '%';
}

try {
    $stmt = $pdo->prepare(
        "SELECT id, part_name, sku, quantity FROM inventory $where
         ORDER BY $order_by
         LIMIT " . (CRM_INVENTORY_SEARCH_PAGE + 1) . ' OFFSET ' . $offset
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > CRM_INVENTORY_SEARCH_PAGE;

    $results = [];
    foreach (array_slice($rows, 0, CRM_INVENTORY_SEARCH_PAGE) as $row) {
        $label = (string)$row['part_name'] . ((string)($row['sku'] ?? '') !== '' ? ' · ' . $row['sku'] : '');
        $results[] = [
            'id' => (int)$row['id'],
            'text' => $label . ' (' . __('in_stock') . ': ' . (int)$row['quantity'] . ')',
            'stock' => (int)$row['quantity'],
        ];
    }
    api_json_exit(['results' => $results, 'pagination' => ['more' => $more]]);
} catch (Throwable $e) {
    error_log('search_inventory: ' . $e->getMessage());
    api_json_exit(['results' => [], 'pagination' => ['more' => false]], 500);
}
