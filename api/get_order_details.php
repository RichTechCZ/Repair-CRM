<?php
require_once __DIR__ . '/../includes/api_bootstrap.php';
require_once __DIR__ . '/../includes/upload_security.php';
api_bootstrap([
    'post' => false,
    'csrf' => false,
    'rate' => 'get_order_details',
]);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    api_json_exit(['success' => false, 'message' => __('missing_id')], 400);
}

try {
    $admin = hasPermission('admin_access');
    $sql = "SELECT o.*, c.first_name, c.last_name, c.phone, t.name AS tech_name
            FROM orders o
            JOIN customers c ON o.customer_id = c.id
            LEFT JOIN technicians t ON o.technician_id = t.id
            WHERE o.id = ?";
    $params = [$id];
    if (!$admin) {
        $sql .= ' AND o.technician_id = ?';
        $params[] = currentTechnicianId();
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $order = $stmt->fetch();
    if (!$order) {
        api_json_exit(['success' => false, 'message' => __('order_not_found')], 404);
    }

    unset($order['pin_code'], $order['pin_code_encrypted']);

    // Fetch attachments
    $stmt = $pdo->prepare("SELECT * FROM order_attachments WHERE order_id = ? ORDER BY created_at DESC");
    $stmt->execute([$id]);
    // Raw storage paths stay server-side; the browser gets the authorized media URL.
    $attachments = array_map(static function (array $file): array {
        return [
            'id' => (int)$file['id'],
            'file_type' => (string)$file['file_type'],
            'file_name' => (string)$file['file_name'],
            'url' => crmOrderAttachmentUrl((int)$file['id']),
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    // Fetch parts
    $stmt = $pdo->prepare(
        "SELECT oi.*, COALESCE(NULLIF(oi.part_name, ''), i.part_name) AS part_name
         FROM order_items oi
         LEFT JOIN inventory i ON oi.inventory_id = i.id
         WHERE oi.order_id = ?"
    );
    $stmt->execute([$id]);
    $items = $stmt->fetchAll();
    if (!$admin) {
        unset($order['extra_expenses']);
        foreach ($items as $index => $item) {
            unset($items[$index]['cost_price']);
        }
    }

    echo json_encode([
        'success' => true,
        'order' => $order,
        'attachments' => $attachments,
        'items' => $items,
        'role' => $admin ? 'admin' : 'technician'
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => publicExceptionMessage($e)]);
}
?>

