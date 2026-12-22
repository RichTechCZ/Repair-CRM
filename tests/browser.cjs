const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const assert = require('node:assert/strict');

const baseURL = 'http://127.0.0.1:34973';
const password = randomBytes(24).toString('hex');

// Only use the disposable database already populated by integration_mysql.php.
function fixture(code) {
    return execFileSync('php', ['-r', [
        "if (getenv('CRM_INTEGRATION_DB') !== '1') exit(1);",
        "define('CRM_ISOLATED_TEST', true); define('CRM_STATELESS', true);",
        "require 'tests/integration_guard.php'; $target = crmIntegrationTarget();",
        "require 'includes/config.php'; crmAssertIntegrationConnection($pdo, $target);",
        code,
    ].join('\n')], { encoding: 'utf8', env: { ...process.env, CRM_QA_PASSWORD: password } }).trim();
}

function readRow(query) {
    return JSON.parse(fixture('echo json_encode($pdo->query(' + JSON.stringify(query) + ')->fetch());'));
}

async function checkSearch(page, role) {
    await page.goto('/index.php?lang=ru');
    await page.fill('#globalSearch', '#401');
    await Promise.all([page.waitForNavigation(), page.press('#globalSearch', 'Enter')]);
    assert.deepEqual(await page.locator('.work-queue-table .mobile-order-link').allTextContents(), ['#401']);
    await page.goto('/orders.php?search=%23401&filter=Ready&p=999');
    assert.equal(await page.locator('.order-list-table .empty-state').count(), 1);
    await page.locator('a.summary-chip').click();
    assert.equal(await page.inputValue('#ordersSearch'), '#401');
    assert.deepEqual(await page.locator('.order-list-table .mobile-order-link').allTextContents(), ['#401']);
    await page.goto('/orders.php?search=%23101');
    assert.equal(await page.locator('.order-list-table .mobile-order-link').count(), role === 'admin' ? 1 : 0);
    for (const path of ['orders.php?search[]=x', 'api/search_customers.php?q[]=x',
        'api/get_device_models.php?term[]=x', 'api/search_inventory.php?page=999999999999999999999']) {
        assert.equal((await page.request.get('/' + path)).status(), 400, path);
    }
    const details = await page.request.get('/api/get_order_details.php?id=101');
    assert.equal(details.status(), role === 'admin' ? 200 : 404);
    const own = await (await page.request.get('/api/get_order_details.php?id=401')).json();
    assert.ok(own.success && !('pin_code' in own.order));
    assert.equal('extra_expenses' in own.order, role === 'admin');
    const picker = await page.request.get('/api/search_customers.php?q=%25');
    assert.deepEqual((await picker.json()).results, []);
    await page.goto('/settings.php?tab=system');
    assert.equal(await page.locator('[name=clear_logs]').count(), role === 'admin' ? 1 : 0);
    assert.equal(await page.locator('[name=update_integrations]').count(), role === 'admin' ? 1 : 0);
    const invalid = await page.request.post('/api/backup_db.php', { form: { 'csrf_token[]': 'x' } });
    assert.equal(invalid.status(), 403);
    // Clicks landing while the dialog is still opening run the action once and close it.
    for (const button of ['globalConfirmOk', 'globalConfirmCancel']) {
        const calls = await page.evaluate(async id => {
            let count = 0;
            const dialog = document.getElementById('globalConfirmModal');
            showConfirm('fixture', () => { count++; });
            while (!dialog.classList.contains('show')) await new Promise(requestAnimationFrame);
            document.getElementById(id).click();
            document.getElementById(id).click();
            return count;
        }, button);
        assert.equal(calls, button === 'globalConfirmOk' ? 1 : 0);
        await page.locator('#globalConfirmModal').waitFor({ state: 'hidden' });
    }
    if (role === 'tech') return;

    await page.goto('/customers.php?type=private&sort=recent&activity=active&search=' + 'W'.repeat(190));
    for (const width of [320, 375, 768, 1440]) {
        await page.setViewportSize({ width, height: 812 });
        await page.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth);
    }
    await page.fill('#globalSearch', 'novak');
    await Promise.all([page.waitForNavigation(), page.press('#globalSearch', 'Enter')]);
    const query = new URL(page.url()).searchParams;
    assert.deepEqual(['type', 'sort', 'activity'].map(key => query.get(key)), ['private', 'recent', 'active']);
    fixture(`$pdo->exec("UPDATE customers SET company='AT&T' WHERE id=1");`);
    await page.setViewportSize({ width: 1440, height: 812 });
    await page.goto('/orders.php?new_order=1');
    await page.locator('.select2-container--open .select2-search__field').fill('t');
    const option = page.locator('.customer-option', { hasText: 'AT&T' }).first();
    await option.waitFor();
    assert.doesNotMatch(await option.innerText(), /amp;/);
    fixture(`$pdo->exec("UPDATE customers SET company=NULL WHERE id=1");`);
    await page.goto('/customers.php?customer_id=1&lang=ru');
    const repairs = page.locator('#ccRepairsList');
    await repairs.locator('.customer-repair-item').first().waitFor();
    await page.route('**/api/get_customer_orders.php?*section=repairs*', route => route.abort(), { times: 1 });
    await page.fill('#ccRepairSearchInput', '#401');
    await repairs.locator('[role=alert]').waitFor();
    await repairs.getByRole('button', { name: 'Повторить' }).click();
    await repairs.locator('.customer-repair-item').first().waitFor();
    assert.equal(await repairs.locator('.customer-repair-item').count(), 1);
    assert.match(await repairs.innerText(), /#401/);
    // Deliver the older response last. It must not replace the results of the newer query.
    let release;
    const delayed = new Promise(resolve => { release = resolve; });
    const slowRoute = '**/api/get_customer_orders.php?*section=repairs*q=*403*';
    await page.route(slowRoute, async route => {
        await delayed;
        await route.continue();
    }, { times: 1 });
    const started = page.waitForRequest(slowRoute);
    await page.fill('#ccRepairSearchInput', '#403');
    await started;
    await page.fill('#ccRepairSearchInput', '#101');
    await repairs.getByText('#101', { exact: true }).first().waitFor();
    const finished = page.waitForResponse(slowRoute);
    release();
    await (await finished).finished();
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    assert.match(await repairs.innerText(), /#101/);
    assert.doesNotMatch(await repairs.innerText(), /#403/);
    await page.goto('/inventory.php?min_price=0&max_price=1000&search=0');
    await page.setViewportSize({ width: 768, height: 812 });
    await page.waitForFunction(() => document.documentElement.scrollWidth <= innerWidth);
    assert.equal(await page.locator('#filterPanel.show').count(), 1);
    await page.fill('#globalSearch', '1');
    await Promise.all([page.waitForNavigation(), page.press('#globalSearch', 'Enter')]);
    assert.equal(await page.inputValue('#inventory_min_price'), '0');
    assert.match(await page.locator('tbody').first().innerText(), /Display/);
}

// Another device signed in to the same account must lose access when the password changes.
async function checkSessionRevocation(browser, role) {
    const table = role === 'admin' ? 'users' : 'technicians';
    const setHash = expr => fixture(`$pdo->prepare("UPDATE ${table} SET password = ? WHERE username = 'fixture_${role}'")
        ->execute([password_hash(${expr}, PASSWORD_DEFAULT)]);`);
    const original = readRow(`SELECT password FROM ${table} WHERE username='fixture_${role}'`).password;
    const context = await browser.newContext({ baseURL });
    try {
        const page = await context.newPage();
        await page.goto('/login.php');
        await page.fill('#login_username', 'fixture_' + role);
        await page.fill('#login_password', password);
        await Promise.all([page.waitForURL(/index\.php/), page.click('button[type=submit]')]);
        setHash("'another-' . getenv('CRM_QA_PASSWORD')");
        assert.equal((await context.request.get('/api/search_customers.php')).status(), 401, role + ' session outlived its password');
    } finally {
        fixture(`$pdo->prepare("UPDATE ${table} SET password = ? WHERE username = 'fixture_${role}'")
            ->execute([${JSON.stringify(original).replaceAll('$', '\\$')}]);`);
        await context.close();
    }
}

async function run() {
    fixture(`
        $hash = password_hash(getenv('CRM_QA_PASSWORD'), PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (username, password, role) VALUES ('fixture_admin', ?, 'admin')
            ON DUPLICATE KEY UPDATE password = VALUES(password)")->execute([$hash]);
        $pdo->prepare("UPDATE technicians SET username = 'fixture_tech', password = ? WHERE id = 2")->execute([$hash]);
        $pdo->exec("UPDATE orders SET device_brand = 'QA Brand' WHERE id = 401");
        $pdo->exec("UPDATE orders SET device_brand = '' WHERE id = 402");
        $pdo->exec("UPDATE orders SET device_brand = 'Acer' WHERE id = 403");
        $pdo->exec("UPDATE orders SET final_cost = 0, estimated_cost = 400, shipping_method = 'Self Pickup' WHERE id = 103");
    `);
    const browser = await chromium.launch({ executablePath: process.env.CRM_QA_CHROME || undefined });
    try {
        for (const role of ['admin', 'tech']) {
            const page = await browser.newPage({ baseURL });
            const errors = [];
            page.setDefaultTimeout(15000);
            page.on('requestfailed', req => {
                if (['stylesheet', 'script'].includes(req.resourceType())) console.error(req.url(), req.failure());
            });
            page.on('pageerror', error => errors.push(error.message));
            await page.goto('/login.php');
            await page.fill('#login_username', 'fixture_' + role);
            await page.fill('#login_password', password);
            await Promise.all([page.waitForURL(/index\.php/), page.click('button[type=submit]')]);
            await checkSearch(page, role);
            await checkSessionRevocation(browser, role);
            console.log('Search, filters and settings access passed for ' + role);
            await require('./order-copy.cjs')(page, role);
            for (const lang of ['ru', 'cs']) {
                for (const path of ['edit_order.php?id=401', ...(role === 'admin' ? ['inventory.php?'] : [])]) {
                    await page.goto('/' + path + '&lang=' + lang);
                    await page.waitForSelector('.mobile-action-header');
                    for (const width of [320, 375, 390, 768, 1440]) {
                        await page.setViewportSize({ width, height: 812 });
                        await page.waitForFunction(() => window.innerWidth >= 992 ||
                            getComputedStyle(document.documentElement).getPropertyValue('--tap-min').trim() !== '');
                        const bounds = await page.evaluate(async () => {
                            await document.fonts.ready;
                            const shell = document.getElementById('content');
                            await Promise.all(shell.getAnimations().map(anim => anim.finished));
                            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                            const root = document.documentElement;
                            return [root.scrollWidth, ...Array.from(document.querySelectorAll('.mobile-action-header .btn'), btn => {
                                const box = btn.getBoundingClientRect();
                                return box.width && box.left >= 0 ? box.right : Infinity;
                            })];
                        });
                        assert.ok(bounds.every(x => x <= width + 1), [role, lang, path, width, ...bounds].join(' '));
                    }
                }
                await page.setViewportSize({ width: 375, height: 812 });
                await page.goto('/orders.php?new_order=1&lang=' + lang);
                await page.waitForSelector('#newOrderModal.show');
                const heights = await page.locator('#copyOrderBtn, #toggleNewCustomerPanelBtn, #newOrderModal .modal-footer .btn')
                    .evaluateAll(buttons => buttons.map(btn => btn.offsetHeight));
                assert.ok(heights.length >= 4 && heights.every(h => h >= 44), String(heights));
                await page.click('#newOrderModal .new-order-modal__close');
                await page.waitForSelector('#newOrderModal', { state: 'hidden' });
                const next = page.locator('.pagination .page-link[aria-label]').last();
                assert.doesNotMatch(await next.getAttribute('href'), /new_order|created_order_id|customer_id/);
                await next.click();
                await page.waitForSelector('.pagination [aria-current=page]');
                assert.equal(await page.locator('#newOrderModal.show').count(), 0);
            }
            console.log('Layout, navigation and touch targets passed for ' + role);
            if (role === 'admin') {
                for (const [id, brand] of [[401, 'QA Brand'], [402, ''], [403, 'Acer']]) {
                    await page.goto('/edit_order.php?id=' + id);
                    assert.equal(await page.inputValue('[name=device_brand]'), brand);
                    await page.fill('[name=technician_notes]', 'fixture note');
                    await Promise.all([page.waitForNavigation(), page.click('form:has([name=device_brand]) button[type=submit]')]);
                    assert.deepEqual(readRow('SELECT device_brand, technician_notes FROM orders WHERE id=' + id),
                        { device_brand: brand, technician_notes: 'fixture note' });
                }
                await page.goto('/edit_order.php?id=401');
                fixture("$pdo->exec(\"UPDATE orders SET technician_notes = 'parallel edit' WHERE id = 401\");");
                await page.fill('[name=technician_notes]', 'stale form');
                await Promise.all([page.waitForNavigation(), page.click('form:has([name=device_brand]) button[type=submit]')]);
                assert.equal(readRow('SELECT technician_notes FROM orders WHERE id=401').technician_notes, 'parallel edit');
                await page.goto('/view_order.php?id=404');
                const invoice = page.locator('#expressInvoiceForm');
                await invoice.locator('[name=status]').selectOption('paid');
                await invoice.locator('[name=payment_method]').selectOption('cash');
                const saveInvoice = async () => {
                    await Promise.all([
                        page.waitForNavigation(),
                        invoice.locator('[type=submit]').click(),
                    ]);
                };
                await saveInvoice();
                const sql = 'SELECT id, status, payment_method, payment_date FROM invoices WHERE order_id=404';
                const paid = readRow(sql);
                assert.equal(paid.status, 'paid');
                assert.equal(paid.payment_method, 'cash');
                assert.ok(paid.payment_date);
                fixture("$pdo->exec(\"UPDATE invoices SET payment_date = '2024-05-01' WHERE order_id=404\");");
                await saveInvoice();
                assert.equal(readRow(sql).payment_date, '2024-05-01');

                // A second line added while the express form is open must survive the stale save.
                fixture(`$pdo->exec("INSERT INTO invoice_items (invoice_id, item_name, quantity, unit, price, vat_rate)
                    SELECT id, 'Detail', 2, 'ks', 30, 0 FROM invoices WHERE order_id=404");`);
                const stale = page.waitForResponse(/create_express_invoice/);
                await invoice.locator('[type=submit]').click();
                assert.equal((await (await stale).json()).success, false);
                assert.equal(Number(readRow('SELECT COUNT(*) AS n FROM invoice_items WHERE invoice_id=' + paid.id).n), 2);
                await page.reload();
                assert.equal(await invoice.count(), 0);
                await page.click('a[href*="accounting.php?edit_invoice="]');
                await page.waitForSelector('#invoiceModal.show');
                assert.equal(await page.inputValue('#inv_id'), String(paid.id));
                await page.goto('/view_order.php?id=410');
                await saveInvoice();
                assert.deepEqual(readRow('SELECT status, payment_date FROM invoices WHERE order_id=410'),
                    { status: 'issued', payment_date: null });
                const payrollLabel = readRow("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='payroll_lines'").n > 0
                    ? 'Ведомость утверждена' : 'Предварительный расчёт';
                const payrollQuery = 'tech_id=1&start_date=2024-10-01&end_date=2024-10-31';
                await page.goto('/reports.php?tab=individual_stats&lang=ru&' + payrollQuery);
                await page.getByText(payrollLabel, { exact: false }).first().waitFor();
                await page.goto('/print_payroll_thermal.php?lang=ru&' + payrollQuery);
                await page.getByText(payrollLabel, { exact: false }).first().waitFor();
                // A status-only save must not promote an estimate to a final price.
                await page.goto('/view_order.php?id=401&lang=ru');
                const amount = page.locator('#statusForm [name=final_cost]');
                const useEstimate = page.locator('#useEstimateAsFinal');
                const saveStatus = async () => {
                    await page.locator('#statusForm [type=submit]').click();
                    await Promise.all([page.waitForNavigation(), page.click('#confirmStatusBtn')]);
                };
                assert.equal(await amount.inputValue(), '');
                assert.match(await page.locator('#statusEstimate').innerText(), /400/);
                await page.selectOption('#orderStatus', 'In Repair');
                await saveStatus();
                const orderPrice = 'SELECT status, final_cost FROM orders WHERE id=401';
                assert.deepEqual(readRow(orderPrice), { status: 'In Repair', final_cost: null });
                const issue = await page.request.post('/api/update_order_status.php', {
                    form: {
                        csrf_token: await page.locator('meta[name=csrf-token]').getAttribute('content'),
                        order_id: 401, status: 'Issued', shipping_method: 'PPL', final_cost: '',
                    },
                });
                assert.equal((await issue.json()).success, false, 'carrier requires a confirmed final price');
                assert.deepEqual(readRow(orderPrice), { status: 'In Repair', final_cost: null });
                await useEstimate.click();
                assert.equal(Number(await amount.inputValue()), 400);
                assert.equal(readRow(orderPrice).final_cost, null, 'accepting an estimate must not auto-submit');
                await saveStatus();
                assert.equal(Number(readRow(orderPrice).final_cost), 400);
                assert.equal(await useEstimate.count(), 0);

                // The part form must open filled: an empty one wipes the SKU and both prices on save.
                const part = readRow('SELECT id, part_name, sku FROM inventory ORDER BY id LIMIT 1');
                await page.goto('/edit_inventory.php?id=' + part.id);
                assert.equal(await page.locator('main [name=part_name]').inputValue(), part.part_name);
                assert.equal(await page.locator('main [name=sku]').inputValue(), part.sku || '');

                // Leaving an edited order asks first; a clean one does not.
                await page.goto('/view_order.php?id=103');
                const leavePrompt = () => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
                assert.equal(await leavePrompt(), false);
                await amount.fill('5');
                assert.equal(await leavePrompt(), true);
                await amount.fill('0.00');
                assert.equal(await leavePrompt(), false);
                assert.equal(await amount.inputValue(), '0.00');
                assert.equal(await useEstimate.count(), 0);
                await amount.fill('123.45');
                assert.ok(await amount.evaluate(field => field.checkValidity()));
                const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
                for (const action of ['update_shipping', 'update_order_status', 'update_order_full']) {
                    const response = await page.request.post('/api/' + action + '.php', {
                        form: { csrf_token: csrf, order_id: 103, status: 'Issued', final_cost: '0', shipping_method: 'PPL' },
                    });
                    assert.equal((await response.json()).success, false, action);
                    assert.equal(readRow('SELECT shipping_method FROM orders WHERE id=103').shipping_method, 'Self Pickup');
                }
                console.log('Brand, express payment, multi-line protection and shipping checks passed');
            }
            assert.deepEqual(errors, []);
            await page.close();
        }
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
