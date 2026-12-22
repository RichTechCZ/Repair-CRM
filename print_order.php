<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';

if (!isset($_SESSION['user_id'])) die(__("unauthorized"));
if (!isset($_GET['id']) && !isset($_GET['order_id'])) die("ID zakázky není zadáno");

$id = $_GET['id'] ?? $_GET['order_id'];

if (!currentUserCanViewOrder($id)) {
    http_response_code(403);
    die(__("unauthorized"));
}

$stmt = $pdo->prepare("SELECT o.*, c.first_name, c.last_name, c.phone, c.address, c.company, c.customer_type 
                       FROM orders o 
                       JOIN customers c ON o.customer_id = c.id 
                       WHERE o.id = ?");
$stmt->execute([$id]);
$order = $stmt->fetch();

if (!$order) die(__("print_not_found"));
if (function_exists('crmDecryptDevicePinInRow')) {
    crmDecryptDevicePinInRow($order);
}

// Fetch items (parts) used
$stmt = $pdo->prepare("SELECT oi.*, COALESCE(NULLIF(oi.part_name, ''), i.part_name) AS part_name FROM order_items oi LEFT JOIN inventory i ON oi.inventory_id = i.id WHERE oi.order_id = ? ORDER BY oi.id");
$stmt->execute([$id]);
$items = $stmt->fetchAll();

require_once __DIR__ . '/models/InvoicePolicy.php';
$invoice = crmOrderInvoice($pdo, (int)$order['id']);
$order_total = (float)($invoice['total_amount'] ?? $order['final_cost'] ?? $order['estimated_cost'] ?? 0);

$target_lang = in_array($_GET['lang'] ?? 'cs', ['cs', 'ru'], true) ? $_GET['lang'] : 'cs';
function _l($key) {
    global $target_lang; return __($key, $target_lang);
}
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($target_lang, ENT_QUOTES, 'UTF-8'); ?>">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars((string)_l('order_receipt_doc'), ENT_QUOTES, 'UTF-8'); ?> #<?php echo (int)$order['id']; ?></title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 14px; line-height: 1.6; color: #333; margin: 0; padding: 20px; }
        .receipt-box { max-width: 800px; margin: auto; border: 1px solid #eee; padding: 30px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.15); }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #333; padding-bottom: 20px; margin-bottom: 20px; }
        .header h1 { margin: 0; color: #333; }
        .info-row { display: flex; justify-content: space-between; margin-bottom: 10px; }
        .info-col { flex: 1; }
        .table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        .table th, .table td { border: 1px solid #ddd; padding: 10px; text-align: left; }
        .table th { background-color: #f2f2f2; }
        .total { text-align: right; font-size: 18px; font-weight: bold; margin-top: 20px; }
        .footer { margin-top: 50px; border-top: 1px solid #eee; padding-top: 20px; font-size: 12px; }
        .signatures { display: flex; justify-content: space-between; margin-top: 40px; }
        .sig-line { border-top: 1px solid #333; width: 200px; text-align: center; margin-top: 20px; }
        @media print {
            .no-print { display: none; }
            .receipt-box { box-shadow: none; border: none; }
        }
    </style>
</head>
<body>

<div class="no-print" style="text-align: center; margin-bottom: 20px;">
    <button data-print-action="print" style="padding: 10px 20px; cursor: pointer; background: #007bff; color: white; border: none; border-radius: 4px;"><?php echo _l('print'); ?></button>
</div>

<div class="receipt-box">
    <div class="header">
        <div>
            <h1><?php echo htmlspecialchars((string)get_setting('company_name', 'Repair CRM'), ENT_QUOTES, 'UTF-8'); ?></h1>
            <p><?php echo nl2br(htmlspecialchars((string)get_setting('company_address', ''), ENT_QUOTES, 'UTF-8')); ?><br>
               <?php echo _l('phone'); ?>: <?php echo htmlspecialchars((string)get_setting('company_phone', ''), ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
        <div style="text-align: right;">
            <h2><?php echo mb_strtoupper(_l('order')); ?> <?php echo htmlspecialchars((string)_l('order_number_short'), ENT_QUOTES, 'UTF-8'); ?> <?php echo (int)$order['id']; ?></h2>
            <p><?php echo _l('created'); ?>: <?php echo date('d.m.Y', strtotime($order['created_at'])); ?></p>
        </div>
    </div>

    <div class="info-row">
        <div class="info-col">
            <strong><?php echo mb_strtoupper(_l('client')); ?>:</strong><br>
            <?php
                $printCustomer = crmCustomerDisplayName($order);
                $printContact = trim(($order['last_name'] ?? '') . ' ' . ($order['first_name'] ?? ''));
            ?>
            <?php echo e($printCustomer); ?><br>
            <?php if ($printContact !== '' && $printContact !== $printCustomer): ?><?php echo e($printContact); ?><br><?php endif; ?>
            <?php if (trim((string)($order['phone'] ?? '')) !== ''): ?><?php echo _l('phone'); ?>: <?php echo e($order['phone']); ?><br><?php endif; ?>
            <?php echo htmlspecialchars((string)($order['address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
        </div>
        <div class="info-col" style="text-align: right;">
            <strong><?php echo mb_strtoupper(_l('device_model')); ?>:</strong><br>
            <?php echo htmlspecialchars(trim((string)($order['device_brand'] ?? '') . ' ' . (string)($order['device_model'] ?? '')), ENT_QUOTES, 'UTF-8'); ?><br>
            <?php echo e(_l((string)($order['device_type'] ?? ''))); ?> | S/N: <?php echo htmlspecialchars((string)($order['serial_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
            <?php if(!empty($order['serial_number_2'])): ?><br><?php echo _l('serial_2'); ?>: <?php echo htmlspecialchars((string)$order['serial_number_2'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
        </div>
    </div>

    <div style="margin-top: 20px;">
        <strong><?php echo _l('problem'); ?>:</strong><br>
        <?php echo nl2br(htmlspecialchars((string)($order['problem_description'] ?? ''), ENT_QUOTES, 'UTF-8')); ?>
    </div>

    <?php if(!empty($order['appearance'])): ?>
    <div style="margin-top: 10px;">
        <strong><?php echo _l('appearance'); ?>:</strong><br>
        <?php echo htmlspecialchars((string)$order['appearance'], ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php endif; ?>

    <table class="table">
        <thead>
            <tr>
                <th><?php echo _l('part_name'); ?></th>
                <th><?php echo _l('quantity'); ?></th>
                <th><?php echo _l('price'); ?></th>
                <th><?php echo _l('sum'); ?></th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><?php echo _l('repair_total_incl_parts'); ?></td>
                <td>1</td>
                <td><?php echo e(formatMoney($order_total)); ?></td>
                <td><?php echo e(formatMoney($order_total)); ?></td>
            </tr>
            <?php foreach ($items as $item): ?>
            <tr>
                <td><?php echo htmlspecialchars((string)$item['part_name']); ?></td>
                <td><?php echo (int)$item['quantity']; ?></td>
                <td colspan="2"><em><?php echo _l('included_in_price'); ?></em></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="total">
        <?php echo mb_strtoupper(_l('total_pay')); ?>: <?php 
            echo e(formatMoney($order_total));
        ?>
    </div>

    <div class="signatures">
        <div>
            <div class="sig-line"><?php echo htmlspecialchars((string)_l('customer_signature'), ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <div>
            <div class="sig-line"><?php echo htmlspecialchars((string)_l('received_signature'), ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
    </div>

    <div class="footer">
        <p><?php echo htmlspecialchars((string)_l('order_warranty_footer'), ENT_QUOTES, 'UTF-8'); ?></p>
    </div>
</div>

<script nonce="<?php echo e(crmCspNonce()); ?>" src="assets/js/print.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/print.js'); ?>"></script>
</body>
</html>
