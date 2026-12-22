<?php
/**
 * Single source of truth for invoice VAT treatment and invoice numbering.
 *
 * VAT rule (binding, see root AGENTS.md):
 * - The customer charge (order final_cost / invoice total) is the amount the customer pays.
 * - Non-VAT-payer (acc_is_vat_payer = 0, the current business setup): VAT is 0 and
 *   item prices equal the amounts paid.
 * - VAT payer: total_amount stays the amount paid (gross); VAT is extracted from it and
 *   invoice_items.price is stored WITHOUT VAT, which is what print_invoice.php and the
 *   MyInvoice sync (unit_price_without_vat) expect.
 * - The VAT status is snapshotted on the invoice (invoices.is_vat_payer); documents are
 *   rendered from that snapshot, never from the current setting.
 */

/**
 * @return array{payer:bool,rate:float}
 */
function crmInvoiceVatPolicy(): array
{
    $payer = get_setting('acc_is_vat_payer', '0') === '1';
    $rate = $payer ? max(0.0, min(100.0, (float)get_setting('acc_vat_rate', '21'))) : 0.0;
    return ['payer' => $payer, 'rate' => $rate];
}

/**
 * Split the amount the customer pays into net / VAT under the current policy.
 *
 * @return array{total:float,net:float,vat:float,payer:bool,rate:float}
 */
function crmInvoiceAmountsFromCustomerTotal(float $customerTotal, ?array $policy = null): array
{
    $policy = $policy ?? crmInvoiceVatPolicy();
    $total = round($customerTotal, 2);
    if (!$policy['payer'] || $policy['rate'] <= 0) {
        return ['total' => $total, 'net' => $total, 'vat' => 0.0, 'payer' => $policy['payer'], 'rate' => $policy['payer'] ? $policy['rate'] : 0.0];
    }
    $net = round($total / (1 + $policy['rate'] / 100), 2);
    return ['total' => $total, 'net' => $net, 'vat' => round($total - $net, 2), 'payer' => true, 'rate' => $policy['rate']];
}

/**
 * Formats a regular invoice number from the configured prefix and a sequence.
 */
function crmFormatInvoiceNumber(int $sequence, ?string $prefix = null): string
{
    $prefix = $prefix ?? (string)get_setting('acc_invoice_prefix', date('Y'));
    return $prefix . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT);
}

/**
 * Reserve the next regular invoice number. Must run inside the caller's transaction:
 * the counter row is locked FOR UPDATE, so concurrent creators never get the same number.
 */
function crmReserveInvoiceNumber(PDO $pdo): string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Invoice numbers must be reserved inside a transaction.');
    }
    $pdo->prepare(
        "INSERT INTO system_settings (setting_key, setting_value) VALUES ('acc_invoice_next_number', '1')
         ON DUPLICATE KEY UPDATE setting_key = setting_key"
    )->execute();
    $lock = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'acc_invoice_next_number' FOR UPDATE");
    $lock->execute();
    $next = max(1, (int)$lock->fetchColumn());

    $prefix = (string)get_setting('acc_invoice_prefix', date('Y'));
    $dupe = $pdo->prepare('SELECT 1 FROM invoices WHERE invoice_number = ? LIMIT 1');
    do {
        $number = crmFormatInvoiceNumber($next, $prefix);
        $dupe->execute([$number]);
        $taken = (bool)$dupe->fetchColumn();
        if ($taken) {
            $next++;
        }
    } while ($taken);

    $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'acc_invoice_next_number'")
        ->execute([(string)($next + 1)]);
    return $number;
}

/**
 * A manually typed number in the regular series (prefix + digits) moves the counter past it,
 * so the next reserved number cannot collide. Call inside the saving transaction.
 */
function crmAdvanceInvoiceCounterPast(PDO $pdo, string $invoiceNumber): void
{
    $prefix = (string)get_setting('acc_invoice_prefix', date('Y'));
    if ($prefix === '' || !str_starts_with($invoiceNumber, $prefix)) {
        return;
    }
    $suffix = substr($invoiceNumber, strlen($prefix));
    if ($suffix === '' || !ctype_digit($suffix)) {
        return;
    }
    $pdo->prepare(
        "INSERT INTO system_settings (setting_key, setting_value) VALUES ('acc_invoice_next_number', ?)
         ON DUPLICATE KEY UPDATE setting_value = GREATEST(CAST(setting_value AS UNSIGNED), CAST(VALUES(setting_value) AS UNSIGNED))"
    )->execute([(string)((int)$suffix + 1)]);
}

/**
 * Next number to pre-fill in the UI (not reserved; the save path re-checks uniqueness).
 */
function crmSuggestInvoiceNumber(PDO $pdo): string
{
    $next = max(1, (int)get_setting('acc_invoice_next_number', '1'));
    $prefix = (string)get_setting('acc_invoice_prefix', date('Y'));
    $dupe = $pdo->prepare('SELECT 1 FROM invoices WHERE invoice_number = ? LIMIT 1');
    for ($i = 0; $i < 1000; $i++) {
        $number = crmFormatInvoiceNumber($next + $i, $prefix);
        $dupe->execute([$number]);
        if (!$dupe->fetchColumn()) {
            return $number;
        }
    }
    return crmFormatInvoiceNumber($next, $prefix);
}

/** Choose by issue date and ID. A late payment never promotes an older document. */
function crmOrderInvoice(PDO $pdo, int $orderId, bool $includeCancelled = false): ?array
{
    $active = $includeCancelled ? '' : " AND status <> 'cancelled'";
    $stmt = $pdo->prepare(
        "SELECT id, invoice_number, date_issue, date_due, payment_date, payment_method, status, total_amount, invoice_type
         FROM invoices WHERE order_id = ? AND (invoice_type IS NULL OR invoice_type <> 'credit_note') $active
         ORDER BY (status = 'cancelled') ASC, date_issue DESC, id DESC LIMIT 1"
    );
    $stmt->execute([$orderId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * An issued invoice past its due date is overdue wherever it is shown. The stored status does not change:
 * edit forms and the MyInvoice sync keep reading invoices.status. Credit notes are never overdue.
 */
function crmInvoiceDisplayStatus(array $invoice): string
{
    $status = (string)($invoice['status'] ?? '');
    $isLate = $status === 'issued'
        && ($invoice['invoice_type'] ?? 'invoice') !== 'credit_note'
        && !empty($invoice['date_due'])
        && (string)$invoice['date_due'] < date('Y-m-d');
    return $isLate ? 'overdue' : $status;
}

/** SQL twin of crmInvoiceDisplayStatus(). Expects the invoices alias i. */
function crmInvoiceDisplayStatusSql(): string
{
    $today = date('Y-m-d');
    return "(CASE WHEN i.status = 'issued' AND COALESCE(i.invoice_type, 'invoice') <> 'credit_note'
                   AND i.date_due < '{$today}' THEN 'overdue' ELSE i.status END)";
}

/** Whole days after the due date of an overdue invoice, otherwise 0. */
function crmInvoiceDaysOverdue(array $invoice): int
{
    if (crmInvoiceDisplayStatus($invoice) !== 'overdue' || empty($invoice['date_due'])) {
        return 0;
    }
    $days = (new DateTimeImmutable($invoice['date_due']))->diff(new DateTimeImmutable('today'));
    return $days->invert ? 0 : (int)$days->days;
}

/**
 * Invoice list condition: status tile plus search by number, variable symbol, buyer, IČO, phone or order ID.
 * Expects aliases i (invoices) and c (customers).
 *
 * @return array{0:string,1:list<string|int>}
 */
function crmInvoiceListCondition(string $status, string $search): array
{
    $where = ['1 = 1'];
    $params = [];
    if ($status !== '') {
        $where[] = crmInvoiceDisplayStatusSql() . ' = ?';
        $params[] = $status;
    }
    if ($search !== '') {
        [$sql, $searchParams] = crmTokenSearchCondition($search, [
            'i.invoice_number', 'i.variable_symbol', 'i.cust_name_override', 'c.first_name', 'c.last_name', 'c.company', 'c.ico',
        ]);
        $digits = crmPhoneQueryDigits($search);
        if (strlen($digits) >= 6) {
            $sql .= ' OR ' . crmPhoneDigitsSql('c.phone') . ' LIKE ?';
            $searchParams[] = '%' . $digits . '%';
        }
        if (preg_match('/^#?(\d{1,10})$/D', $search, $match)) {
            $sql .= ' OR i.order_id = ?';
            $searchParams[] = (int)$match[1];
        }
        $where[] = '(' . $sql . ')';
        array_push($params, ...$searchParams);
    }
    return [implode(' AND ', $where), $params];
}
