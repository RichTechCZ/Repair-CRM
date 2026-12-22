<?php
/** Orders page scripts (PHP-rendered i18n). Included from orders.php */
?>
<?php /* Phone QR popover is initialized by assets/js/main.js -> initPhoneQrPopover(). */ ?>

<script nonce="<?php echo e(crmCspNonce()); ?>">
// ── IMEI Duplicate Badge Handler ──────────────────────────────────────────
(function () {
    var imeiModal = null;
    let imeiRequest = 0;

    function getImeiModal() {
        if (!imeiModal) {
            imeiModal = new bootstrap.Modal(document.getElementById('imeiDuplicatesModal'));
        }
        return imeiModal;
    }

    document.addEventListener('click', function (e) {
        var badge = e.target.closest('.imei-dup-badge');
        if (!badge) return;
        e.stopPropagation();

        var sn = badge.dataset.sn || '';
        if (!sn) return;

        document.getElementById('imeiModalSn').textContent = sn;
        const body = document.getElementById('imeiModalBody');
        const request = ++imeiRequest;
        body.setAttribute('role', 'status');
        body.textContent = "<?php echo crmJsText(__('loading_text')); ?>";
        getImeiModal().show();

        window.crmFetchJson('api/get_imei_duplicates.php?sn=' + encodeURIComponent(sn))
            .then(function (data) {
                if (request === imeiRequest) renderImeiDuplicates(data.orders, sn);
            })
            .catch(function () {
                if (request !== imeiRequest) return;
                body.setAttribute('role', 'alert');
                body.textContent = "<?php echo crmJsText(__('error_loading_data')); ?>";
            });
    });

    function renderImeiDuplicates(orders, sn) {
        var body = document.getElementById('imeiModalBody');
        if (!orders || !orders.length) {
            body.innerHTML = '<div class="alert alert-info">' + escHtml(<?php echo json_encode(__('no_orders_found'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>) + '</div>';
            return;
        }

        var statusVariants = {
            'Accepted': 'accepted',
            'Diagnostics': 'diagnostics',
            'Approval': 'approval',
            'In Repair': 'repair',
            'Ready': 'ready',
            'Issued': 'issued',
            'Issued Without Repair': 'closed',
            'Repair Cancelled': 'cancelled',
            'New': 'accepted',
            'Pending Approval': 'approval',
            'In Progress': 'repair',
            'Waiting for Parts': 'waiting',
            'Completed': 'ready',
            'Collected': 'issued',
            'Cancelled': 'cancelled'
        };
        var statusLabels = <?php echo json_encode([
            'Accepted' => getStatusLabel('Accepted'),
            'Diagnostics' => getStatusLabel('Diagnostics'),
            'Approval' => getStatusLabel('Approval'),
            'In Repair' => getStatusLabel('In Repair'),
            'Ready' => getStatusLabel('Ready'),
            'Issued' => getStatusLabel('Issued'),
            'Issued Without Repair' => getStatusLabel('Issued Without Repair'),
            'Repair Cancelled' => getStatusLabel('Repair Cancelled'),
            'New' => getStatusLabel('New'),
            'Pending Approval' => getStatusLabel('Pending Approval'),
            'In Progress' => getStatusLabel('In Progress'),
            'Waiting for Parts' => getStatusLabel('Waiting for Parts'),
            'Completed' => getStatusLabel('Completed'),
            'Collected' => getStatusLabel('Collected'),
            'Cancelled' => getStatusLabel('Cancelled'),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        var html = '<div class="table-responsive">'
            + '<table class="table table-hover align-middle mb-0">'
            + '<thead><tr>'
            + '<th>#</th><th><?php echo crmJsText(e(__('created'))); ?></th><th><?php echo crmJsText(e(__('client'))); ?></th>'
            + '<th><?php echo crmJsText(e(__('device'))); ?></th><th><?php echo crmJsText(e(__('serial'))); ?></th><th><?php echo crmJsText(e(__('status'))); ?></th>'
            + '</tr></thead><tbody>';

        orders.forEach(function (o) {
            var variant = statusVariants[o.status] || 'closed';
            var statusText = statusLabels[o.status] || o.status;

            var sns = [];
            if (o.serial_number)   sns.push({ val: o.serial_number,   match: o.serial_number === sn });
            if (o.serial_number_2) sns.push({ val: o.serial_number_2, match: o.serial_number_2 === sn });

            var snHtml = sns.map(function (s) {
                return s.match
                    ? '<span class="fw-bold text-warning font-monospace">' + escHtml(s.val) + '</span>'
                    : '<span class="font-monospace">' + escHtml(s.val) + '</span>';
            }).join('<br>');

            var dateStr = o.created_at ? o.created_at.substring(0, 10) : '';

            html += '<tr>'
                + '<td><a href="view_order.php?id=' + parseInt(o.id, 10) + '" class="fw-bold text-decoration-none" target="_blank">#' + parseInt(o.id, 10) + '</a></td>'
                + '<td class="small">' + escHtml(dateStr) + '</td>'
                + '<td>' + escHtml(o.first_name + ' ' + o.last_name) + '</td>'
                + '<td class="small">' + escHtml(o.device_brand + ' ' + o.device_model) + '</td>'
                + '<td class="small">' + snHtml + '</td>'
                + '<td><span class="status-pill status-pill--' + variant + '">' + escHtml(statusText) + '</span></td>'
                + '</tr>';
        });

        html += '</tbody></table></div>';
        body.innerHTML = html;
    }

    function escHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
}());
</script>

<script nonce="<?php echo e(crmCspNonce()); ?>">
// FIX #3: escHTML prevents XSS when injecting data into innerHTML/template literals
function escHTML(str) {
    if (str === null || str === undefined) return '';
    const d = document.createElement('div');
    d.appendChild(document.createTextNode(String(str)));
    return d.innerHTML;
}

/** Bootstrap 5 has no jQuery modal plugin — always use the native API. */
function showBsModal(elementId) {
    const el = document.getElementById(elementId);
    if (!el || typeof bootstrap === 'undefined') return null;
    const instance = bootstrap.Modal.getOrCreateInstance(el);
    instance.show();
    return instance;
}

function hideBsModal(elementId) {
    const el = document.getElementById(elementId);
    if (!el || typeof bootstrap === 'undefined') return;
    const instance = bootstrap.Modal.getInstance(el) || bootstrap.Modal.getOrCreateInstance(el);
    instance.hide();
}

window.showBsModal = showBsModal;
window.hideBsModal = hideBsModal;

$(document).ready(function() {
    let currentCustomerSearch = '';
    function escapeHtml(text) {
        return $('<div>').text(text).html();
    }
    function highlightMatch(text, term) {
        const words = (term || '').split(/[\s,;]+/).filter(Boolean);
        if (!words.length) return escapeHtml(text);
        const re = new RegExp('(' + words.map(word => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'i');
        // Escape each fragment after splitting, so a match never lands inside an entity such as &amp;.
        return String(text).split(re).map((part, index) =>
            index % 2 ? '<span class="match">' + escapeHtml(part) + '</span>' : escapeHtml(part)).join('');
    }

    $('.select2-customer').select2({
        dropdownParent: $('#newOrderModal'),
        placeholder: "<?php echo crmJsText(__('search_client_placeholder')); ?>",
        allowClear: true,
        minimumInputLength: 0,
        ajax: {
            url: 'api/search_customers.php',
            dataType: 'json',
            delay: 250,
            data: function(params) {
                currentCustomerSearch = params.term || '';
                return { q: params.term, page: params.page || 1 };
            },
            processResults: function(data, params) {
                params.page = params.page || 1;
                return { results: data.results, pagination: { more: data.pagination.more } };
            }
        },
        templateResult: function(item) {
            if (item.loading) return item.text;
            const name = item.name || item.text || '';
            const phone = item.phone || '';
            const title = highlightMatch(name, currentCustomerSearch);
            const meta = phone ? '<span class="meta">' + highlightMatch(phone, currentCustomerSearch) + '</span>' : '';
            return $('<div class="customer-option"><div>' + title + '</div>' + meta + '</div>');
        },
        templateSelection: function(item) {
            // escapeMarkup is a no-op (templateResult returns pre-escaped nodes), so the
            // selection must be a text node: customer names are user-controlled.
            return $('<span>').text(item.text || item.name || '');
        },
        escapeMarkup: function(markup) { return markup; }
    });

    $('.select2-brand').select2({
        dropdownParent: $('#newOrderModal'),
        placeholder: "<?php echo crmJsText(__('brand')); ?>",
        tags: true
    });

    // ── Model autocomplete (Select2 AJAX) ──
    $('#deviceModelSelect').select2({
        dropdownParent: $('#newOrderModal'),
        placeholder: "<?php echo crmJsText(__('model_placeholder')); ?>",
        allowClear: true,
        tags: true,
        minimumInputLength: 1,
        ajax: {
            url: 'api/get_device_models.php',
            dataType: 'json',
            delay: 250,
            data: function(params) {
                return {
                    term: params.term,
                    brand: $('select[name="device_brand"]').val() || ''
                };
            },
            processResults: function(data) {
                return { results: data.results };
            }
        }
    });

    // Reset model when brand changes
    $('select[name="device_brand"]').on('change', function() {
        $('#deviceModelSelect').val(null).trigger('change');
    });

    // ── S/N / IMEI uppercase ──
    $(document).on('input', '.sn-uppercase', function() {
        const pos = this.selectionStart;
        this.value = this.value.toUpperCase();
        this.setSelectionRange(pos, pos);
    });

    // Give phone users the choice to search, copy, or add a customer before opening the keyboard.
    $('#newOrderModal').on('shown.bs.modal', function() {
        if (window.matchMedia('(max-width: 767.98px)').matches) return;
        setTimeout(function() {
            if (!$('#newOrderModal .select2-customer').val()) {
                $('#newOrderModal .select2-customer').select2('open');
            }
        }, 100);
    });

    const $newOrder = $('#newOrderModal form');
    let draftRevision = 0;

    // Only a confirmed copy replaces the draft. Customer prefill and failed-save
    // restoration must keep their normal defaults and never restore a PIN or files.
    function replaceOrderDraft(order) {
        draftRevision++;
        $newOrder[0].reset();
        // AJAX Select2 options may have been appended with defaultSelected=true.
        // Resetting the native form alone can therefore restore an earlier client.
        $newOrder.find('.select2-customer, #deviceModelSelect').each(function() {
            $(this).find('option').filter(function() { return this.value !== ''; }).remove();
            $(this).val('').trigger('change');
        });
        $newOrder.find('#newOrderBrand').val('').trigger('change');
        $('#inline_company_fields').addClass('d-none');
        bootstrap.Collapse.getOrCreateInstance('#inlineNewCustomerPanel', { toggle: false }).hide();
        fillNewOrderForm(order);
    }

    function fillNewOrderForm(o) {
        if (o.customer_id) {
            const custLabel = o.customer_label || ((o.first_name || '') + ' ' + (o.last_name || '')).trim();
            $newOrder.find('.select2-customer').append(new Option(custLabel, o.customer_id, false, true)).trigger('change');
        }
        if (o.device_type) {
            $newOrder.find('input[name="device_type"]').filter(function() {
                return this.value === o.device_type;
            }).prop('checked', true);
        }
        if (o.order_type) $newOrder.find('[name="order_type"]').val(o.order_type);
        if (o.device_brand) {
            const $brand = $newOrder.find('#newOrderBrand');
            if (!$brand.find('option').filter(function() { return this.value === o.device_brand; }).length) {
                $brand.append(new Option(o.device_brand, o.device_brand, false, true));
            }
            $brand.val(o.device_brand).trigger('change');
        }
        if (o.device_model) {
            $newOrder.find('#deviceModelSelect').append(new Option(o.device_model, o.device_model, false, true)).trigger('change');
        }
        for (const name of ['serial_number', 'serial_number_2']) {
            if (o[name]) $newOrder.find('[name="' + name + '"]').val(String(o[name]).toUpperCase());
        }
        for (const name of ['appearance', 'problem_description', 'technician_notes', 'estimated_cost']) {
            if (o[name] != null) $newOrder.find('[name="' + name + '"]').val(o[name]);
        }
        $newOrder.find('#priorityHighOrders').prop('checked', o.priority === 'High');
        // A technician can only assign the new order to themselves.
        const $tech = $newOrder.find('[name="technician_id"]');
        if (<?php echo json_encode(($_SESSION['role'] ?? '') === 'admin'); ?> && o.technician_id
            && $tech.find('option').filter(function() { return this.value === String(o.technician_id); }).length) {
            $tech.val(o.technician_id);
        }
    }
    window.crmFillNewOrderForm = fillNewOrderForm;

<?php if (!empty($order_form_old)): ?>
    // A failed save returns the operator to the form with what they typed (PIN and files are never kept).
    fillNewOrderForm(<?php echo json_encode($order_form_old, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
    showBsModal('newOrderModal');
<?php elseif (!empty($order_prefill_customer) || !empty($open_new_order_modal)): ?>
    <?php if (!empty($order_prefill_customer)): ?>
    fillNewOrderForm(<?php echo json_encode($order_prefill_customer, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>);
    <?php endif; ?>
    <?php if (!empty($open_new_order_modal)): ?>
    showBsModal('newOrderModal');
    <?php endif; ?>
<?php endif; ?>
<?php if (isset($_GET['new_order']) || isset($_GET['created_order_id']) || isset($_GET['customer_id'])): ?>
    if (window.history && typeof window.history.replaceState === 'function') {
        try {
            const cleanUrl = new URL(window.location.href);
            cleanUrl.searchParams.delete('new_order');
            cleanUrl.searchParams.delete('created_order_id');
            cleanUrl.searchParams.delete('customer_id');
            window.history.replaceState(null, '', cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
        } catch (e) { /* ignore */ }
    }
<?php endif; ?>

    // ── Copy Order # ──
    $('#copyOrderBtn').on('click', function() {
        const orderId = parseInt($('#copyOrderIdInput').val(), 10);
        if (!orderId || orderId < 1) {
            showAlert('<?php echo crmJsText(__('copy_order_enter_id')); ?>');
            return;
        }
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

        $.get('api/copy_order.php', { id: orderId }, function(res) {
            btn.prop('disabled', false).html('<i class="fas fa-copy me-1"></i><?php echo crmJsText(__('copy_order_btn')); ?>');
            if (!res.success) {
                showAlert(res.message || '<?php echo crmJsText(__('copy_order_not_found')); ?>');
                return;
            }
            const o = res.order;

            // Build confirmation message
            let info = '<?php echo crmJsText(__('copy_order_confirm')); ?>\n\n';
            info += '<?php echo crmJsText(__('client')); ?>: ' + (o.first_name || '') + ' ' + (o.last_name || '') + '\n';
            info += '<?php echo crmJsText(__('device_brand')); ?>: ' + (o.device_brand || '') + '\n';
            info += '<?php echo crmJsText(__('device_model')); ?>: ' + (o.device_model || '') + '\n';
            info += 'S/N: ' + (o.serial_number || '') + '\n';
            info += 'IMEI 2: ' + (o.serial_number_2 || '') + '\n';
            info += '<?php echo crmJsText(__('problem')); ?>: ' + (o.problem_description || '') + '\n';

            showConfirm(info, function() {
                replaceOrderDraft(o);
            });
        }, 'json').fail(function() {
            btn.prop('disabled', false).html('<i class="fas fa-copy me-1"></i><?php echo crmJsText(__('copy_order_btn')); ?>');
            showAlert('<?php echo crmJsText(__('error')); ?>');
        });
    });

    // Allow Enter in copy order input
    $('#copyOrderIdInput').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $('#copyOrderBtn').trigger('click');
        }
    });

    $('.order-template-select').on('change', function() {
        const value = $(this).val();
        if (!value) return;
        const targetName = $(this).data('target');
        const $area = $(this).closest('form').find('textarea[name="' + targetName + '"]');
        if (!$area.length) return;
        const current = $area.val().trim();
        $area.val(current ? (current + "\n" + value) : value).trigger('input');
        $(this).val('');
    });

    function showQuickToast(message, type) {
        const toastEl = document.getElementById('quickStatusToast');
        const toastBody = document.getElementById('quickStatusToastBody');
        if (!toastEl || !toastBody) return showAlert(message);
        toastEl.classList.remove('crm-toast--success', 'crm-toast--danger');
        toastEl.classList.add(type === 'success' ? 'crm-toast--success' : 'crm-toast--danger');
        toastEl.setAttribute('role', type === 'success' ? 'status' : 'alert');
        toastBody.textContent = message;
        const toast = new bootstrap.Toast(toastEl);
        toast.show();
    }

    function performQuickStatusUpdate(id, status, btn, cancellationReason) {
        $.post('api/update_order_status.php', {
            order_id: id,
            status: status,
            cancellation_reason: cancellationReason || '',
            csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'
        }, function(res) {
            if (res.success) {
                showQuickToast('<?php echo crmJsText(__('updated_success')); ?>', 'success');
                setTimeout(() => window.location.reload(), 300);
            } else {
                if (btn) btn.prop('disabled', false);
                showQuickToast(res.message || '<?php echo crmJsText(__('error')); ?>', 'danger');
            }
        }, 'json').fail(function() {
            if (btn) btn.prop('disabled', false);
            showQuickToast('<?php echo crmJsText(__('error')); ?>', 'danger');
        });
    }

    // Delegate: status items live inside Bootstrap dropdowns and must not rely on inline handlers.
    $(document).on('click', '.quick-status-btn', function(e) {
        e.preventDefault();
        const id = $(this).data('id');
        const status = $(this).data('status');
        if (!id || !status) return;
        const btn = $(this);
        btn.prop('disabled', true);

        if (status === 'Repair Cancelled') {
            // The button stays enabled if the operator dismisses the dialog without a reason.
            btn.prop('disabled', false);
            return showPrompt('<?php echo crmJsText(__('cancellation_reason')); ?>', function(reason) {
                btn.prop('disabled', true);
                performQuickStatusUpdate(id, status, btn, reason);
            });
        }

        performQuickStatusUpdate(id, status, btn);
    });

    // Inline New Customer: company/private toggle
    $('input[name="customer_type"]').on('change', function() {
        if ($(this).val() === 'company') {
            $('#inline_company_fields').removeClass('d-none');
            $('#inline_first_name').val('Firma');
            $('#inline_last_name').val('');
        } else {
            $('#inline_company_fields').addClass('d-none');
            $('#inline_first_name').val('');
            $('#inline_last_name').val('');
        }
    });

    // Inline New Customer: ARES fetch
    $('#inline_btn_fetch_ares').on('click', function() {
        const requestRevision = draftRevision;
        const ico = $('#inline_ico_input').val().trim();
        if (!ico) return showAlert('<?php echo crmJsText(__('enter_ico')); ?>');
        
        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');

        $.ajax({
            url: `https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/${encodeURIComponent(ico)}`,
            method: 'GET',
            dataType: 'json',
            success: function(data) {
                btn.prop('disabled', false).html('<i class="fas fa-search me-1"></i> <?php echo crmJsText(__('fetch_ares')); ?>');
                if (requestRevision !== draftRevision) return;
                if (data && data.obchodniJmeno) {
                    $('#inline_ares_name').val(data.obchodniJmeno);
                    $('#inline_last_name').val(data.obchodniJmeno);
                    $('#inline_first_name').val('Firma');
                    
                    if (data.dic) {
                        $('#inline_ares_dic').val(data.dic);
                    }

                    if (data.sidlo) {
                        const s = data.sidlo;
                        const addr = `${s.nazevUlice || ''} ${s.cisloDomovni || ''}${s.cisloOrientacni ? '/' + s.cisloOrientacni : ''}, ${s.psc || ''} ${s.nazevObce || ''}`;
                        $('#inline_address').val(addr.trim());
                    }
                } else {
                    showAlert('<?php echo crmJsText(__('ares_data_not_found')); ?>');
                }
            },
            error: function() {
                btn.prop('disabled', false).html('<i class="fas fa-search me-1"></i> <?php echo crmJsText(__('fetch_ares')); ?>');
                showAlert('<?php echo crmJsText(__('ares_fetch_error')); ?>');
            }
        });
    });

    // Inline New Customer: AJAX submit and bind to New Order select
    $('#saveNewCustomerBtn').on('click', function() {
        const requestRevision = draftRevision;
        const $panel = $('#newCustomerInlineForm');
        const firstName = String($('#inline_first_name').val() || '').trim();
        const lastName = String($('#inline_last_name').val() || '').trim();
        const phone = String($('#inline_phone').val() || '').trim();

        if (!firstName || !lastName || !phone) {
            showAlert('<?php echo crmJsText(__('fill_required_fields')); ?>');
            return;
        }

        const btn = $(this);
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> <?php echo crmJsText(__('saving')); ?>...');

        const csrfFromForm = String($panel.closest('form').find('input[name="csrf_token"]').val() || '');
        const csrfFromMeta = String($('meta[name="csrf-token"]').attr('content') || '');
        const formData = {
            first_name: firstName,
            last_name: lastName,
            phone: phone,
            email: $panel.find('input[name="inline_email"]').val() || '',
            address: $('#inline_address').val() || '',
            customer_type: $panel.find('input[name="customer_type"]:checked').val() || 'private',
            ico: $('#inline_ico_input').val() || '',
            company_name: $('#inline_ares_name').val() || '',
            dic: $('#inline_ares_dic').val() || '',
            response_format: 'json',
            csrf_token: csrfFromForm || csrfFromMeta
        };

        $.ajax({
            url: 'api/add_customer.php',
            method: 'POST',
            dataType: 'json',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            data: formData
        }).done(function(res) {
            if (requestRevision !== draftRevision) return;
            const id = Number(res && res.id);
            if (res && res.success && Number.isInteger(id) && id > 0) {
                const label = (lastName + ' ' + firstName).trim() + (phone ? ' (' + phone + ')' : '');
                const $select = $('.select2-customer');
                if ($select.length) {
                    const newOption = new Option(label, id, true, true);
                    $select.append(newOption).trigger('change');
                }
                // Reset inline form fields
                $('#inline_first_name, #inline_last_name, #inline_phone, #inline_ares_name, #inline_ares_dic, #inline_ico_input').val('');
                $panel.find('input[name="inline_email"]').val('');
                $('#inline_address').val('');
                $('#inline_company_fields').addClass('d-none');
                $panel.find('#inline_type_private').prop('checked', true);
                // Collapse the panel
                const collapseEl = document.getElementById('inlineNewCustomerPanel');
                if (collapseEl && window.bootstrap) {
                    bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false }).hide();
                }
            } else {
                showAlert((res && res.message) || '<?php echo crmJsText(__('add_client_error')); ?>');
            }
        }).fail(function(xhr) {
            let message = xhr.responseJSON && xhr.responseJSON.message;
            if (!message && xhr.responseText) {
                try {
                    const parsed = JSON.parse(xhr.responseText);
                    if (parsed && parsed.message) {
                        message = parsed.message;
                    }
                } catch (e) { /* non-JSON body (empty 500, HTML login, etc.) */ }
            }
            if (!message && xhr.status === 403) {
                message = '<?php echo crmJsText(__('csrf_token_invalid')); ?>';
            } else if (!message && xhr.status === 401) {
                message = '<?php echo crmJsText(__('unauthorized')); ?>';
            }
            showAlert(message || '<?php echo crmJsText(__('network_error_client')); ?>');
        }).always(function() {
            btn.prop('disabled', false).html('<i class="fas fa-check me-2"></i><?php echo crmJsText(__('save')); ?>');
        });
    });

    // Accounting Modal Logic
    $(document).on('click', '.accounting-btn', function(e) {
        e.preventDefault();
        const orderId = $(this).data('id');
        if (!orderId) return;

        showBsModal('invoiceModal');
        $('#invoiceForm').trigger('reset');
        $('#invoiceOrderId').val(orderId);
        $('#dynamic-items-container').html(`
            <div class="row g-2 mb-2 item-row">
                <div class="col-8">
                    <input type="text" name="item_name[]" class="form-control form-control-sm" value="<?php echo crmJsText(__('repair_service')); ?> #${orderId}" required>
                </div>
                <div class="col-3">
                    <input type="number" name="item_price[]" class="form-control form-control-sm item-price" step="0.01" required>
                </div>
                <div class="col-1">
                    <button type="button" class="btn btn-sm btn-outline-primary add-item-btn"><i class="fas fa-plus"></i></button>
                </div>
            </div>
        `);
        
        $.get('api/get_invoice_data.php', {order_id: orderId}, function(res) {
            if (res.success) {
                // Next number of the shared invoice series (reserved again under lock on save).
                $('#invoiceNumber').val(res.next_invoice_number);
                $('#variableSymbol').val(res.variable_symbol);
                $('#dateIssue').val(res.date_issue);
                $('#dateTax').val(res.date_tax);
                $('#dateDue').val(res.date_due);
                $('#totalAmount').val(res.total_amount);
                $('#invoiceCustomerName').text(res.order.company || (res.order.first_name + ' ' + res.order.last_name));
                
                // Show hints
                $('#orderProblemHint').text(res.order.problem_description);
                $('#orderNotesHint').text(res.order.technician_notes || '---');
                
                // Set initial price to total amount
                $('.item-price').val(res.total_amount);
            } else {
                showAlert(res.message);
                hideBsModal('invoiceModal');
            }
        }).fail(function() {
            showAlert('<?php echo crmJsText(__('error')); ?>');
            hideBsModal('invoiceModal');
        });
    });

    // Dynamic items logic
    $(document).on('click', '.add-item-btn', function() {
        const newRow = `
            <div class="row g-2 mb-2 item-row">
                <div class="col-8">
                    <input type="text" name="item_name[]" class="form-control form-control-sm" placeholder="<?php echo crmJsText(__('invoice_item_placeholder')); ?>" required>
                </div>
                <div class="col-3">
                    <input type="number" name="item_price[]" class="form-control form-control-sm item-price" step="0.01" required>
                </div>
                <div class="col-1">
                    <button type="button" class="btn btn-sm btn-outline-danger remove-item-btn"><i class="fas fa-minus"></i></button>
                </div>
            </div>
        `;
        $('#dynamic-items-container').append(newRow);
    });

    $(document).on('click', '.remove-item-btn', function() {
        $(this).closest('.item-row').remove();
        calculateInvoiceTotal();
    });

    $(document).on('input', '.item-price', function() {
        calculateInvoiceTotal();
    });

    function calculateInvoiceTotal() {
        let total = 0;
        $('.item-price').each(function() {
            total += parseFloat($(this).val()) || 0;
        });
        $('#totalAmount').val(total.toFixed(2));
    }

    $('#saveInvoiceBtn').on('click', function() {
        const form = document.getElementById('invoiceForm');
        if (form && typeof form.reportValidity === 'function' && !form.reportValidity()) {
            return;
        }

        let formData = $('#invoiceForm').serialize();
        const csrf = $('meta[name="csrf-token"]').attr('content') || '';
        if (csrf && formData.indexOf('csrf_token=') === -1) {
            formData += (formData ? '&' : '') + 'csrf_token=' + encodeURIComponent(csrf);
        }

        const saveBtn = $(this);
        saveBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
        const invoiceWindow = window.open('', '_blank', 'noopener,noreferrer');

        $.post('api/create_invoice.php', formData, function(res) {
            if (res && res.success) {
                if (invoiceWindow) {
                    invoiceWindow.location.href = 'print_invoice.php?id=' + encodeURIComponent(res.id);
                }
                location.reload();
            } else {
                if (invoiceWindow && !invoiceWindow.closed) invoiceWindow.close();
                showAlert((res && res.message) || '<?php echo crmJsText(__('error')); ?>');
                saveBtn.prop('disabled', false).text('<?php echo crmJsText(__('create_invoice')); ?>');
            }
        }, 'json').fail(function(xhr) {
            if (invoiceWindow && !invoiceWindow.closed) invoiceWindow.close();
            const message = (xhr.responseJSON && xhr.responseJSON.message) || '<?php echo crmJsText(__('error')); ?>';
            showAlert(message);
            saveBtn.prop('disabled', false).text('<?php echo crmJsText(__('create_invoice')); ?>');
        });
    });
});
</script>

<script nonce="<?php echo e(crmCspNonce()); ?>">
function openReceptionLangModal(orderId) {
    $('#langOrderId').val(orderId);
    showBsModal('receptionLangModal');
}

// Keep page-action dispatcher (data-crm-action) able to call this handler.
window.openReceptionLangModal = openReceptionLangModal;

$(document).ready(function() {
    $(document).on('click', '.btn-lang-select', function() {
        const lang = $(this).data('lang');
        const orderId = $('#langOrderId').val();
        hideBsModal('receptionLangModal');
        
        // Client reception act only; workshop uses print_workshop.php (work order).
        const url = `print_reception_thermal.php?id=${orderId}&lang=${lang}`;
        openUniversalPreview(url, `<?php echo crmJsText(__('reception_act_thermal')); ?> #${orderId}`);
    });
});

function deleteOrder(id) {
    showConfirm('<?php echo crmJsText(__('confirm_delete_order_full')); ?>', function() {
        $.post('api/delete_order.php', {id: id}, function(res) {
            if (res.success) {
                location.reload();
            } else {
                showAlert((res && res.message) || '<?php echo e(__('error')); ?>');
            }
        }).fail(function() {
            showAlert(window.LANG_NETWORK_ERROR || '<?php echo e(__('error')); ?>');
        });
    }, undefined, 'danger');
}
</script>
