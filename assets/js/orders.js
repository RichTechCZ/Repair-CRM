/** Handover dialog (directory and order card) and the New Order draft kept in this browser tab. */
$(function() {
    initHandoverDialog();
    initOrderDraft();
});

function initHandoverDialog() {
    const modalEl = document.getElementById('handoverModal');
    const form = document.getElementById('handoverForm');
    if (!modalEl || !form) return;
    const fields = form.elements;
    const estimateBox = document.getElementById('handoverEstimate');
    const hint = document.getElementById('handoverCostHint');
    const submit = form.querySelector('[type="submit"]');
    let reclamation = false;

    // Same rule as OrderStatusService::issuedRequiresFinalCost(); the server checks it again.
    function syncCostRule() {
        const required = !reclamation && fields.shipping_method.value !== 'Self Pickup';
        fields.final_cost.required = required;
        fields.final_cost.min = required ? '0.01' : '0';
        hint.textContent = required ? hint.dataset.required : (fields.final_cost.value === '' ? hint.dataset.optional : '');
    }

    $(document).on('click', '.order-handover-btn', function() {
        const order = this.dataset;
        form.reset();
        fields.order_id.value = order.id;
        fields.order_version.value = order.version;
        reclamation = order.reclamation === '1';
        document.getElementById('handoverNumber').textContent = '#' + order.id;
        document.getElementById('handoverClient').textContent = order.client;
        document.getElementById('handoverDevice').textContent = order.device;
        const known = Array.from(fields.shipping_method.options).some(option => option.value === order.shipping);
        fields.shipping_method.value = known ? order.shipping : 'Self Pickup';
        fields.final_cost.value = order.final;
        // An estimate becomes the final price only when the operator accepts it.
        estimateBox.hidden = order.final !== '' || order.estimate === '';
        document.getElementById('handoverEstimateValue').textContent = order.estimate;
        document.getElementById('handoverUseEstimate').dataset.estimate = order.estimate;
        syncCostRule();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    document.getElementById('handoverUseEstimate').addEventListener('click', function() {
        fields.final_cost.value = this.dataset.estimate;
        syncCostRule();
        fields.final_cost.focus();
    });
    form.addEventListener('input', syncCostRule);
    form.addEventListener('change', syncCostRule);

    function send() {
        if (submit.disabled) return;
        submit.disabled = true;
        $.post('api/update_order_status.php', $(form).serialize(), null, 'json').done(function(res) {
            if (res && res.success) {
                window.location.reload();
                return;
            }
            submit.disabled = false;
            showAlert((res && res.message) || window.LANG_SERVER_ERROR);
        }).fail(function(xhr) {
            submit.disabled = false;
            crmShowRequestError(xhr, send);
        });
    }
    form.addEventListener('submit', function(event) {
        event.preventDefault();
        send();
    });
}

/**
 * Unsaved New Order fields survive leaving the page or signing in again. They stay in sessionStorage
 * of this tab under the signed-in account. The device PIN and files are never stored.
 */
function initOrderDraft() {
    const modalEl = document.getElementById('newOrderModal');
    const form = modalEl && modalEl.querySelector('form');
    if (!form || !modalEl.dataset.draftAccount) return;
    const PREFIX = 'crm-order-draft:';
    const KEY = PREFIX + modalEl.dataset.draftAccount;
    const MAX_AGE_MS = 12 * 60 * 60 * 1000;
    const SAVE_DELAY_MS = 300;
    const ORDER_FIELDS = ['customer_id', 'device_type', 'order_type', 'device_brand', 'device_model', 'serial_number',
        'serial_number_2', 'appearance', 'problem_description', 'technician_notes', 'estimated_cost', 'technician_id'];
    const CUSTOMER_FIELDS = ['last_name', 'phone', 'inline_email', 'address', 'ico', 'company_name', 'dic', 'first_name', 'customer_type'];
    // Fields that hold a default value do not make a draft on their own.
    const DEFAULTED = ['device_type', 'order_type', 'device_brand', 'technician_id', 'first_name', 'customer_type'];
    const notice = document.getElementById('orderDraftNotice');
    let timer = null;

    function storage(action) {
        try { return action(window.sessionStorage); } catch (error) { return null; }
    }
    function value(name) {
        const field = form.elements[name];
        return field ? String(field.value || '') : '';
    }

    function save() {
        clearTimeout(timer);
        timer = null;
        if (window.crmDraftsClosed) return;
        const names = ORDER_FIELDS.concat(CUSTOMER_FIELDS);
        if (!names.some(name => !DEFAULTED.includes(name) && value(name).trim() !== '')) {
            storage(store => store.removeItem(KEY));
            return;
        }
        const data = Object.fromEntries(names.map(name => [name, value(name)]));
        data.priority = form.elements.priority.checked ? 'High' : 'Normal';
        data.customer_label = data.customer_id ? $(form.elements.customer_id).find('option:selected').text() : '';
        storage(store => store.setItem(KEY, JSON.stringify({ savedAt: Date.now(), data: data })));
    }

    function read() {
        const saved = storage(store => JSON.parse(store.getItem(KEY) || 'null'));
        return saved && saved.data && Date.now() - saved.savedAt < MAX_AGE_MS ? saved.data : null;
    }

    function restore(data) {
        window.crmFillNewOrderForm(data);
        if (!data.last_name && !data.phone) return;
        const type = form.querySelector('[name="customer_type"][value="' + (data.customer_type === 'company' ? 'company' : 'private') + '"]');
        $(type).prop('checked', true).trigger('change');
        CUSTOMER_FIELDS.filter(name => name !== 'customer_type').forEach(function(name) {
            if (form.elements[name]) form.elements[name].value = data[name] || '';
        });
        bootstrap.Collapse.getOrCreateInstance('#inlineNewCustomerPanel', { toggle: false }).show();
    }

    storage(function(store) {
        Object.keys(store).filter(key => key.startsWith(PREFIX) && key !== KEY).forEach(key => store.removeItem(key));
    });
    if (modalEl.dataset.draftDone === '1') storage(store => store.removeItem(KEY));

    const draft = modalEl.dataset.draftSkip === '1' ? null : read();
    if (draft) {
        restore(draft);
        notice.hidden = false;
    }

    // jQuery binding: Select2 reports its changes only through jQuery events.
    $(form).on('input change', function() {
        clearTimeout(timer);
        timer = setTimeout(save, SAVE_DELAY_MS);
    });
    window.addEventListener('pagehide', function() {
        if (timer !== null) save();
    });
    document.getElementById('orderDraftDiscard').addEventListener('click', function() {
        window.crmReplaceOrderDraft({});
        notice.hidden = true;
        save();
    });
}
