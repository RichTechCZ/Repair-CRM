const assert = require('node:assert/strict');

// Uses the disposable browser.cjs fixture; never submit the form.
module.exports = async function checkCopy(page, role) {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/orders.php?new_order=1&customer_id=1&lang=ru');
    const modal = page.locator('#newOrderModal.show');
    await modal.waitFor();
    const form = modal.locator('form');
    const fill = (name, value) => form.locator('[name="' + name + '"]').fill(value);
    await fill('serial_number_2', 'DRAFT-A');
    await fill('pin_code', 'fixture PIN');
    await fill('technician_notes', 'Previous draft');
    await fill('problem_description', 'Old problem');
    await fill('estimated_cost', '900');
    await form.locator('#priorityHighOrders').check();
    await form.locator('input[type=file]').setInputFiles({
        name: 'draft.png', mimeType: 'image/png', buffer: Buffer.from('fixture')
    });

    async function copy(accept) {
        await modal.locator('#copyOrderIdInput').fill('404');
        await modal.locator('#copyOrderBtn').click();
        await page.locator('#globalConfirmModal.show ' + (accept ? '#globalConfirmOk' : '#globalConfirmCancel')).click();
        await page.locator('#globalConfirmModal').waitFor({ state: 'hidden' });
    }
    await copy(false);
    assert.equal(await form.locator('[name=pin_code]').inputValue(), 'fixture PIN');
    assert.equal(await form.locator('input[type=file]').evaluate(el => el.files.length), 1);
    await copy(true);
    const values = await form.evaluate(el => {
        const data = new FormData(el);
        return ['customer_id', 'device_model', 'serial_number_2', 'pin_code', 'technician_notes',
            'problem_description', 'priority', 'estimated_cost', 'technician_id'].map(key => data.get(key));
    });
    assert.deepEqual(values, ['2', 'X', '', '', '', '', null, '400.00', '2']);
    assert.equal(await form.locator('input[type=file]').evaluate(el => el.files.length), 0);
    assert.ok(await form.locator('[name=csrf_token]').inputValue());
    console.log('Confirmed copy replaces the draft; declining preserves it for ' + role);
};
