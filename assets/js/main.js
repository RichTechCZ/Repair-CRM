/**
 * CRM Main JavaScript
 */

// Global modal instances
let globalPreviewModal = null;
let globalAlertModal = null;
let globalConfirmModal = null;
let globalPromptModal = null;
let activePreviewUrl = null;
let sidebarOpener = null;

// Initialize when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
    const sidebar = document.getElementById('sidebar');
    const sidebarCollapse = document.getElementById('sidebarCollapse');
    const sidebarBackdrop = document.getElementById('sidebarBackdrop');
    const sidebarClose = sidebar?.querySelector('.sidebar-close');
    const mobileTabMore = document.querySelector('.ios-tabbar [data-tab-action="more"]');

    [sidebarCollapse, mobileTabMore].forEach(function(button) {
        button?.addEventListener('click', function() {
            sidebarOpener = button;
            setSidebarOpen(true);
        });
    });
    sidebarClose?.addEventListener('click', function() {
        closeSidebar(true);
    });

    if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener('click', function() {
            closeSidebar(true);
        });
    }

    // Close drawer after choosing a destination (full navigation still unloads the page).
    if (sidebar) {
        sidebar.addEventListener('click', function(event) {
            const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
            if (link && isCompactSidebar() && document.body.classList.contains('sidebar-open')) {
                closeSidebar(false);
            }
        });
    }

    document.addEventListener('keydown', function(event) {
        if (!document.body.classList.contains('sidebar-open')) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeSidebar(true);
        } else if (event.key === 'Tab') {
            const first = sidebarClose;
            const last = sidebar.querySelector('.sidebar-foot button[type="submit"]');
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last?.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first?.focus();
            }
        }
    });

    window.matchMedia('(max-width: 991.98px)').addEventListener('change', function() {
        setSidebarOpen(false);
    });
    setSidebarOpen(false);

    prepareSharedAccessibility();
    initDeclarativeActions();
    initFormGuards();
    enhanceMobileChrome();
    initPhoneQrPopover();

    // Fix for aria-hidden on focusable elements inside modals (Accessibility)
    $(document).on('show.bs.modal shown.bs.modal', '.modal', function() {
        this.removeAttribute('aria-hidden');
        // Extra safety for some Bootstrap versions that re-add it during animation
        setTimeout(() => this.removeAttribute('aria-hidden'), 0);
    });

    // Initialize Global Modals
    initGlobalModals();

    // Select2 Global Initialization
    if (typeof $.fn.select2 === 'function') {
        $('.select2').select2({ width: '100%' });
        
        $('.select2-tags').select2({
            tags: true,
            width: '100%'
        });
    }

    // Fancybox: the single global binding for every [data-fancybox] gallery.
    if (typeof Fancybox !== 'undefined') {
        Fancybox.bind('[data-fancybox]', {
            dragToClose: false,
            Image: {
                zoom: true,
            },
        });
    }
});

function callPageAction(name, ...args) {
    if (typeof window[name] === 'function') {
        return window[name](...args);
    }
    return undefined;
}

function readActionId(element) {
    const id = Number.parseInt(element.dataset.crmId || '', 10);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/**
 * Form-level guards that replace inline onsubmit/onclick handlers (blocked by CSP):
 * - data-confirm on the submit button or the form asks via showConfirm() first;
 * - data-crm-once disables submit buttons after a valid submit (no duplicate records).
 */
/**
 * fetch() wrapper for JSON endpoints: rejects on HTTP errors, non-JSON bodies
 * (login redirects, PHP fatals) and {success:false}, with a user-safe message.
 */
function crmFetchJson(url, options) {
    const fallback = window.LANG_NETWORK_ERROR || 'Network error';
    return fetch(url, Object.assign({ credentials: 'same-origin' }, options || {}))
        .then(function(response) {
            return response.text().then(function(body) {
                let data = null;
                try { data = JSON.parse(body); } catch (error) { data = null; }
                if (!data || typeof data !== 'object') throw new Error(fallback);
                if (!response.ok || data.success === false) {
                    throw new Error(data.message || data.error || fallback);
                }
                return data;
            });
        });
}
window.crmFetchJson = crmFetchJson;

/**
 * Explain a failed jQuery request in words the operator can act on. Raw response bodies are never shown.
 * retry repeats the same request after a lost connection.
 */
function crmShowRequestError(xhr, retry) {
    if (xhr.status === 401) {
        crmAskToSignIn();
        return;
    }
    let body = xhr.responseJSON;
    if (!body && xhr.responseText) {
        try { body = JSON.parse(xhr.responseText); } catch (error) { body = null; }
    }
    if (body && body.message) {
        showAlert(String(body.message));
    } else if (xhr.status) {
        showAlert(window.LANG_SERVER_ERROR);
    } else if (typeof retry === 'function') {
        showConfirm(window.LANG_CONNECTION_LOST, retry, window.LANG_NETWORK_ERROR, undefined, window.LANG_RETRY);
    } else {
        showAlert(window.LANG_CONNECTION_LOST, window.LANG_NETWORK_ERROR);
    }
}
window.crmShowRequestError = crmShowRequestError;

let waitingForSignIn = false;

/** Sign in from another tab, then continue here with everything that was typed. */
function crmAskToSignIn() {
    showConfirm(window.LANG_SESSION_EXPIRED, function() {
        window.open('login.php', '_blank', 'noopener');
    }, window.LANG_SESSION_EXPIRED_TITLE, undefined, window.LANG_SIGN_IN);
    if (waitingForSignIn) return;
    waitingForSignIn = true;

    let checking = false;
    async function resume() {
        if (checking || document.visibilityState !== 'visible') return;
        checking = true;
        const session = await crmFetchJson('api/session_token.php').catch(() => null);
        checking = false;
        if (!session || !session.csrf_token || !waitingForSignIn) return;
        waitingForSignIn = false;
        window.removeEventListener('focus', resume);
        document.removeEventListener('visibilitychange', resume);
        const account = document.querySelector('meta[name="crm-account"]');
        if (!account || account.content !== session.account) {
            // Another person signed in: this page belongs to the previous account.
            window.location.reload();
            return;
        }
        document.querySelector('meta[name="csrf-token"]').content = session.csrf_token;
        document.querySelectorAll('input[name="csrf_token"]').forEach(input => { input.value = session.csrf_token; });
        crmHideModal(document.getElementById('globalConfirmModal'));
        showAlert(window.LANG_SESSION_RESTORED);
    }
    window.addEventListener('focus', resume);
    document.addEventListener('visibilitychange', resume);
}

/** List customers that already use the phone number: pick one of them or create a new one anyway. */
function crmShowCustomerDuplicates(box, customers, onPick, onCreate) {
    const message = document.createElement('p');
    message.textContent = window.LANG_CUSTOMER_PHONE_EXISTS;
    const buttons = customers.map(function(customer) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-primary btn-sm';
        button.textContent = customer.label;
        button.addEventListener('click', function() {
            box.hidden = true;
            onPick(customer);
        });
        return button;
    });
    const create = document.createElement('button');
    create.type = 'button';
    create.className = 'btn btn-outline-secondary btn-sm';
    create.textContent = window.LANG_CUSTOMER_CREATE_ANYWAY;
    create.addEventListener('click', function() {
        box.hidden = true;
        onCreate();
    });
    box.replaceChildren(message, ...buttons, create);
    box.hidden = false;
    buttons[0]?.focus();
}
window.crmShowCustomerDuplicates = crmShowCustomerDuplicates;

function initFormGuards() {
    document.addEventListener('submit', function(event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.getAttribute('action') === 'logout.php') {
            // Order drafts hold customer data: signing out removes them from the browser.
            window.crmDraftsClosed = true;
            try {
                Object.keys(sessionStorage).filter(key => key.startsWith('crm-order-draft:'))
                    .forEach(key => sessionStorage.removeItem(key));
            } catch (error) { /* storage is blocked: nothing was saved */ }
        }
        const submitter = event.submitter || null;
        const message = (submitter && submitter.dataset.confirm) || form.dataset.confirm || '';

        if (message && form.dataset.crmConfirmed !== '1') {
            event.preventDefault();
            showConfirm(message, function() {
                form.dataset.crmConfirmed = '1';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
                    // If constraint validation blocked the submit, the next attempt must confirm again.
                    delete form.dataset.crmConfirmed;
                } else {
                    if (submitter && submitter.name) {
                        const carrier = document.createElement('input');
                        carrier.type = 'hidden';
                        carrier.name = submitter.name;
                        carrier.value = submitter.value;
                        form.appendChild(carrier);
                    }
                    form.submit();
                }
            });
            return;
        }
        delete form.dataset.crmConfirmed;

        if (form.hasAttribute('data-crm-once')) {
            if (form.dataset.crmSubmitting === '1') {
                event.preventDefault();
                return;
            }
            form.dataset.crmSubmitting = '1';
            // Defer so the submitter's name/value is still part of this submission.
            setTimeout(function() {
                if (event.defaultPrevented) {
                    // A later handler cancelled the submit (e.g. AJAX or validation): stay usable.
                    delete form.dataset.crmSubmitting;
                    return;
                }
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function(button) {
                    button.disabled = true;
                    button.setAttribute('aria-busy', 'true');
                });
            }, 0);
        }
    }, true);

    // bfcache restores (Back button) must not leave the form permanently locked.
    window.addEventListener('pageshow', function() {
        document.querySelectorAll('form[data-crm-once]').forEach(function(form) {
            delete form.dataset.crmSubmitting;
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function(button) {
                button.disabled = false;
                button.removeAttribute('aria-busy');
            });
        });
    });
}

/**
 * Shared replacement for inline event attributes. Keeping the action
 * allowlist here lets CSP enforce script-src-attr 'none' without breaking
 * dynamically rendered controls.
 */
function initDeclarativeActions() {
    document.addEventListener('click', function(event) {
        const element = event.target instanceof Element
            ? event.target.closest('[data-crm-action]')
            : null;
        if (!element) return;

        const action = element.dataset.crmAction;
        const id = readActionId(element);
        let handled = true;

        switch (action) {
            case 'show-new-invoice':
                callPageAction('showNewInvoiceModal');
                break;
            case 'open-preview':
                callPageAction('openUniversalPreview', element.dataset.previewUrl || '', element.dataset.previewTitle || '');
                break;
            case 'open-reception-language':
                if (id !== null) callPageAction('openReceptionLangModal', id);
                break;
            case 'edit-invoice':
                if (id !== null) callPageAction('editInvoice', id);
                break;
            case 'create-credit-note':
                if (id !== null) callPageAction('createCreditNote', id);
                break;
            case 'export-pohoda':
                if (id !== null) callPageAction('exportPohoda', id);
                break;
            case 'export-s3':
                if (id !== null) callPageAction('exportS3', id);
                break;
            case 'delete-invoice':
                if (id !== null) callPageAction('deleteInvoice', id);
                break;
            case 'toggle-customer-override':
                callPageAction('toggleCustomerOverride');
                break;
            case 'load-from-order':
                callPageAction('loadFromOrder');
                break;
            case 'add-invoice-item':
                callPageAction('addInvItem');
                break;
            case 'remove-invoice-item':
                element.closest('tr')?.remove();
                callPageAction('calcTotals');
                break;
            case 'show-customer-orders':
                if (id !== null) {
                    if (typeof window.openCustomerCard === 'function') {
                        window.openCustomerCard(id, 'repairs', element.dataset.customerName || '');
                    } else {
                        callPageAction('showCustomerOrders', id, element.dataset.customerName || '');
                    }
                }
                break;
            case 'open-customer-card':
                if (id !== null) {
                    callPageAction('openCustomerCard', id, element.dataset.crmTab || 'repairs', element.dataset.customerName || '');
                }
                break;
            case 'delete-customer':
                if (id !== null) callPageAction('deleteCustomer', id);
                break;
            case 'delete-media':
                if (id !== null) callPageAction('deleteMedia', id);
                break;
            case 'delete-order':
                if (id !== null) callPageAction('deleteOrder', id);
                break;
            case 'delete-part':
                if (id !== null) callPageAction('deletePart', id);
                break;
            case 'show-report-orders':
                if (id !== null) {
                    callPageAction(
                        'showOrdersModal',
                        id,
                        element.dataset.reportType || '',
                        element.dataset.reportTitle || ''
                    );
                }
                break;
            case 'test-technician-telegram':
                if (id !== null) callPageAction('testTechTG', id);
                break;
            case 'run-backup':
                callPageAction('runBackup');
                break;
            case 'check-updates':
                callPageAction('checkForUpdates', true);
                break;
            case 'edit-order-part':
                try {
                    callPageAction('openEditPartModal', JSON.parse(element.dataset.crmItem || '{}'));
                } catch (error) {
                    console.error('Invalid order-item action payload.', error);
                }
                break;
            case 'go-to-shipping':
                callPageAction('goToShipping');
                break;
            case 'open-preview-new-tab':
                callPageAction('openPreviewInNewTab');
                break;
            case 'print-preview':
                callPageAction('printUniversalPreview');
                break;
            case 'print-window':
                window.print();
                break;
            case 'close-window':
                window.close();
                break;
            case 'navigate-back': {
                // Prefer same-origin history when there was no safe ?return= URL.
                // Always keep a real href (orders.php / return) so CSP and no-JS still work.
                const explicitReturn = element.dataset.crmExplicitReturn === '1';
                if (!explicitReturn && window.history.length > 1 && document.referrer) {
                    try {
                        const referrer = new URL(document.referrer);
                        if (referrer.origin === window.location.origin) {
                            window.history.back();
                            break;
                        }
                    } catch (error) {
                        // Fall through to the safe href navigation.
                    }
                }
                handled = false;
                break;
            }
            default:
                handled = false;
        }

        if (handled) {
            event.preventDefault();
        }
    });

    document.addEventListener('change', function(event) {
        const element = event.target instanceof Element
            ? event.target.closest('[data-crm-change-action]')
            : null;
        if (!element) return;

        if (element.dataset.crmChangeAction === 'calc-totals') {
            callPageAction('calcTotals');
        } else if (element.dataset.crmChangeAction === 'submit-form' && element.form) {
            element.form.requestSubmit();
        }
    });

    document.addEventListener('submit', function(event) {
        const form = event.target;
        if (
            form instanceof HTMLFormElement &&
            form.dataset.crmSubmitAction === 'confirm-catalog-update' &&
            callPageAction('confirmCatalogUpdate', form) === false
        ) {
            event.preventDefault();
        }
    });
}

function isCompactSidebar() {
    return window.matchMedia('(max-width: 991.98px)').matches;
}

function setSidebarOpen(shouldOpen, restoreFocus = false) {
    const sidebar = document.getElementById('sidebar');
    const content = document.getElementById('content');
    const sidebarCollapse = document.getElementById('sidebarCollapse');
    const tabbar = document.querySelector('.ios-tabbar');
    const mobileTabMore = tabbar?.querySelector('[data-tab-action="more"]');
    const compact = isCompactSidebar();
    const isOpen = compact && shouldOpen;

    document.body.classList.toggle('sidebar-open', isOpen);
    document.body.classList.toggle('sidebar-drawer-mode', compact);
    if (sidebar) {
        sidebar.classList.toggle('active', isOpen);
        sidebar.toggleAttribute('inert', compact && !isOpen);
        if (compact && !isOpen) {
            sidebar.setAttribute('aria-hidden', 'true');
        } else {
            sidebar.removeAttribute('aria-hidden');
        }
        if (isOpen) {
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-modal', 'true');
        } else {
            sidebar.removeAttribute('role');
            sidebar.removeAttribute('aria-modal');
        }
    }
    content?.toggleAttribute('inert', isOpen);
    tabbar?.toggleAttribute('inert', isOpen);
    if (sidebarCollapse) {
        sidebarCollapse.setAttribute('aria-expanded', String(isOpen));
        sidebarCollapse.setAttribute(
            'aria-label',
            isOpen ? (window.LANG_CLOSE_NAVIGATION || 'Close navigation') : (window.LANG_OPEN_NAVIGATION || 'Open navigation')
        );
    }
    mobileTabMore?.setAttribute('aria-expanded', String(isOpen));

    if (isOpen && sidebar) {
        sidebar.querySelector('.sidebar-close')?.focus({ preventScroll: true });
    } else {
        if (restoreFocus) {
            const trigger = sidebarOpener?.getClientRects().length ? sidebarOpener : mobileTabMore;
            trigger?.focus({ preventScroll: true });
        }
        sidebarOpener = null;
    }
}

function closeSidebar(restoreFocus = false) {
    setSidebarOpen(false, restoreFocus);
}

/**
 * Phone/tablet affordances that do not change desktop layout.
 *
 * Do NOT inject Bootstrap's modal-dialog-scrollable / modal-fullscreen-sm-down:
 * several CRM modals wrap header/body/footer in a <form>, and Bootstrap's
 * scrollable/fullscreen flex rules then collapse the dialog (New Order broke).
 * Mobile modal sizing is handled in CSS instead.
 */
function enhanceMobileChrome() {
    const isCoarse = window.matchMedia('(pointer: coarse)').matches
        || window.matchMedia('(hover: none)').matches;
    document.documentElement.classList.toggle('input-coarse', isCoarse);

    // Strip classes injected by older main.js builds if still present in markup.
    document.querySelectorAll('.modal-dialog.modal-lg, .modal-dialog.modal-xl').forEach(function(dialog) {
        dialog.classList.remove('modal-fullscreen-sm-down');
        // Keep author-declared scrollable only when the dialog was designed for it.
        if (dialog.dataset.crmKeepScrollable !== '1'
            && dialog.querySelector(':scope > .modal-content > form > .modal-body')) {
            dialog.classList.remove('modal-dialog-scrollable');
        }
    });
}

function prepareSharedAccessibility() {
    const closeLabel = window.LANG_CLOSE || 'Close';

    document.querySelectorAll('.btn-close:not([aria-label])').forEach(function(button) {
        button.setAttribute('aria-label', closeLabel);
    });

    document.querySelectorAll('.modal').forEach(function(modal) {
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');

        if (!modal.hasAttribute('aria-labelledby')) {
            const title = modal.querySelector('.modal-title');
            if (title) {
                if (!title.id) {
                    title.id = modal.id ? modal.id + 'Title' : 'modalTitle';
                }
                modal.setAttribute('aria-labelledby', title.id);
            }
        }
    });

    let generatedFieldId = 0;
    document.querySelectorAll('label.form-label:not([for])').forEach(function(label) {
        const controls = label.parentElement
            ? Array.from(label.parentElement.querySelectorAll('input:not([type="hidden"]), select, textarea'))
            : [];

        if (controls.length !== 1) {
            return;
        }

        const control = controls[0];
        if (!control.id) {
            do {
                generatedFieldId += 1;
                control.id = 'crm-field-' + generatedFieldId;
            } while (document.querySelectorAll('#' + control.id).length > 1);
        }
        label.htmlFor = control.id;
    });

    document.querySelectorAll('a[title]:not([aria-label]), button[title]:not([aria-label])').forEach(function(control) {
        if (control.textContent.trim() === '') {
            control.setAttribute('aria-label', control.getAttribute('title'));
        }
    });
}

/**
 * Initialize global modal objects safely
 */
function initGlobalModals() {
    if (typeof bootstrap === 'undefined') return;

    const previewEl = document.getElementById('universalPreviewModal');
    if (previewEl && !globalPreviewModal) {
        globalPreviewModal = bootstrap.Modal.getOrCreateInstance(previewEl);
        
        // Clean up when hidden
        previewEl.addEventListener('hidden.bs.modal', function() {
            document.getElementById('universalPreviewContent').innerHTML = '';
            activePreviewUrl = null;
            // Reset footer buttons
            const printBtn = document.getElementById('previewPrintBtn');
            if (printBtn) printBtn.disabled = true;
        });
    }

    const alertEl = document.getElementById('globalAlertModal');
    if (alertEl && !globalAlertModal) {
        globalAlertModal = bootstrap.Modal.getOrCreateInstance(alertEl);
    }

    const confirmEl = document.getElementById('globalConfirmModal');
    if (confirmEl && !globalConfirmModal) {
        globalConfirmModal = bootstrap.Modal.getOrCreateInstance(confirmEl);
    }

    const promptEl = document.getElementById('globalPromptModal');
    if (promptEl && !globalPromptModal) {
        globalPromptModal = bootstrap.Modal.getOrCreateInstance(promptEl);
        promptEl.addEventListener('shown.bs.modal', function() {
            document.getElementById('globalPromptInput').focus();
        });
    }
}

/**
 * Ask for a required line of text in the shared modal (never window.prompt).
 * onSubmit receives the trimmed value; closing the dialog cancels.
 */
// Bootstrap ignores hide() while a modal is still opening. Finish opening, then close.
const openingModals = new WeakSet();
document.addEventListener('show.bs.modal', event => {
    if (!event.defaultPrevented) openingModals.add(event.target);
});
document.addEventListener('shown.bs.modal', event => openingModals.delete(event.target));
document.addEventListener('click', event => {
    const trigger = event.target.closest?.('[data-bs-dismiss="modal"]');
    const modalEl = trigger && trigger.closest('.modal');
    if (modalEl && openingModals.has(modalEl)) crmHideModal(modalEl);
});

function crmHideModal(modalEl) {
    const hide = () => bootstrap.Modal.getInstance(modalEl)?.hide();
    if (openingModals.has(modalEl)) {
        modalEl.addEventListener('shown.bs.modal', hide, { once: true });
    } else {
        hide();
    }
}

function showPrompt(label, onSubmit, title) {
    if (!globalPromptModal) initGlobalModals();
    if (!globalPromptModal) return;

    const form = document.getElementById('globalPromptForm');
    const input = document.getElementById('globalPromptInput');
    document.getElementById('globalPromptTitle').innerText = title || window.LANG_CONFIRM || 'Confirm';
    document.getElementById('globalPromptLabel').textContent = label;
    input.value = '';
    input.classList.remove('is-invalid');

    // Replace the form listener from a previous prompt.
    const freshForm = form.cloneNode(true);
    delete freshForm.dataset.submitted;
    form.parentNode.replaceChild(freshForm, form);
    const freshInput = freshForm.querySelector('#globalPromptInput');
    freshForm.addEventListener('submit', function(event) {
        event.preventDefault();
        const value = freshInput.value.trim();
        if (!value) {
            freshInput.classList.add('is-invalid');
            freshInput.focus();
            return;
        }
        if (freshForm.dataset.submitted) return;
        freshForm.dataset.submitted = '1';
        crmHideModal(document.getElementById('globalPromptModal'));
        if (typeof onSubmit === 'function') onSubmit(value);
    });
    globalPromptModal.show();
}
window.showPrompt = showPrompt;

/**
 * Show a global alert
 */
function showAlert(message, title = window.LANG_NOTICE || 'Notice', onHidden = null) {
    if (!globalAlertModal) initGlobalModals();
    const alertEl = document.getElementById('globalAlertModal');

    document.getElementById('globalAlertTitle').innerText = title;
    document.getElementById('globalAlertBody').textContent = message;
    announceStatus(message);

    if (globalAlertModal && alertEl) {
        if (typeof onHidden === 'function') {
            alertEl.addEventListener('hidden.bs.modal', function handleAlertHidden() {
                onHidden();
            }, { once: true });
        }
        crmShowModal(globalAlertModal, document.getElementById('globalAlertModal'));
    } else {
        alert(message);
        if (typeof onHidden === 'function') {
            onHidden();
        }
    }
}

/** Bootstrap ignores show() while the same dialog is still closing: open it once it is hidden. */
function crmShowModal(modal, element) {
    const isClosing = element.style.display === 'block' && !element.classList.contains('show');
    if (isClosing) {
        element.addEventListener('hidden.bs.modal', () => modal.show(), { once: true });
        return;
    }
    modal.show();
}

/**
 * Show a global confirmation.
 * tone: omitted/'primary' for ordinary confirmations, 'danger' for destructive actions.
 * okLabel: optional verb for the confirming button.
 */
function showConfirm(message, onConfirm, title, tone, okLabel) {
    if (!globalConfirmModal) initGlobalModals();

    document.getElementById('globalConfirmTitle').innerText = title || window.LANG_CONFIRM || 'Confirm';
    document.getElementById('globalConfirmBody').textContent = message;

    const okBtn = document.getElementById('globalConfirmOk');

    // Replace the button to drop listeners from a previous confirmation.
    const newOk = okBtn.cloneNode(true);
    newOk.dataset.defaultLabel = okBtn.dataset.defaultLabel || okBtn.textContent;
    newOk.textContent = okLabel || newOk.dataset.defaultLabel;
    newOk.classList.toggle('btn-danger', tone === 'danger');
    newOk.classList.toggle('btn-primary', tone !== 'danger');
    okBtn.parentNode.replaceChild(newOk, okBtn);
    
    newOk.addEventListener('click', function() {
        crmHideModal(document.getElementById('globalConfirmModal'));
        if (typeof onConfirm === 'function') onConfirm();
    }, { once: true });
    
    if (globalConfirmModal) {
        crmShowModal(globalConfirmModal, document.getElementById('globalConfirmModal'));
    } else {
        if (confirm(message)) onConfirm();
    }
}

/**
 * Open universal preview modal with an iframe
 */
function openUniversalPreview(url, title = window.LANG_PREVIEW || 'Preview') {
    if (!globalPreviewModal) initGlobalModals();

    let safeUrl;
    try {
        safeUrl = new URL(String(url), window.location.href);
        if (safeUrl.origin !== window.location.origin || !['http:', 'https:'].includes(safeUrl.protocol)) {
            throw new Error('Cross-origin document previews are not allowed.');
        }
    } catch (error) {
        console.error('Blocked unsafe preview URL', error);
        return;
    }

    activePreviewUrl = safeUrl.href;
    const titleEl = document.getElementById('universalPreviewTitle');
    const contentEl = document.getElementById('universalPreviewContent');
    const printBtn = document.getElementById('previewPrintBtn');
    const openTabBtn = document.getElementById('previewOpenTabBtn');
    
    if (titleEl) titleEl.innerText = title;
    if (printBtn) printBtn.disabled = true;
    if (openTabBtn) {
        openTabBtn.href = safeUrl.href;
        openTabBtn.rel = 'noopener noreferrer';
    }
    
    if (contentEl) {
        contentEl.innerHTML = '';
    }
    
    if (!globalPreviewModal) {
        // Fallback if modal initialization failed
        window.open(safeUrl.href, '_blank', 'noopener,noreferrer');
        return;
    }

    // Determine if this is a thermal/receipt document (narrow) or A4
    const isThermal = safeUrl.pathname.includes('thermal') || safeUrl.pathname.includes('reception');
    
    // Create iframe FIRST, add to DOM, THEN set src
    const iframe = document.createElement('iframe');
    iframe.id = 'previewIframe';
    iframe.style.width = '100%';
    iframe.style.minHeight = isThermal ? '60vh' : '80vh';
    iframe.style.height = isThermal ? '60vh' : '80vh';
    iframe.style.border = 'none';
    iframe.style.background = '#fff';
    iframe.style.display = 'none'; // Hidden until loaded
    
    // Add spinner placeholder
    const spinner = document.createElement('div');
    spinner.id = 'previewSpinner';
    spinner.className = 'text-center py-5';
    spinner.innerHTML = '<div class="spinner-border text-primary" aria-hidden="true"></div><p class="mt-2 text-white-75 small" role="status"></p>';
    spinner.querySelector('p').textContent = window.LANG_PREVIEW_LOADING || 'Loading document...';
    
    contentEl.appendChild(spinner);
    contentEl.appendChild(iframe);
    
    // Handle load event
    iframe.onload = function() {
        const spinnerEl = document.getElementById('previewSpinner');
        if (spinnerEl) spinnerEl.remove();
        iframe.style.display = 'block';

        // Auto-resize iframe to fit content
        try {
            const doc = iframe.contentDocument || iframe.contentWindow.document;
            if (doc && doc.body) {
                const h = doc.body.scrollHeight + 40;
                if (h > 200) {
                    iframe.style.height = Math.min(h, window.innerHeight * 0.85) + 'px';
                }
            }
        } catch(e) {
            // cross-origin, ignore
        }

        if (printBtn) printBtn.disabled = false;
    };

    iframe.onerror = function() {
        const spinnerEl = document.getElementById('previewSpinner');
        if (spinnerEl) {
            renderPreviewNotice(spinnerEl, 'alert-warning', 'fa-exclamation-triangle',
                window.LANG_PREVIEW_FAILED || 'Could not load the preview.', safeUrl.href);
        }
    };
    
    // Set timeout fallback - if iframe doesn't load in 8 seconds
    const loadTimeout = setTimeout(function() {
        const spinnerEl = document.getElementById('previewSpinner');
        if (spinnerEl && iframe.style.display === 'none') {
            renderPreviewNotice(spinnerEl, 'alert-info', 'fa-info-circle',
                window.LANG_PREVIEW_SLOW || 'Loading is taking longer than usual...', safeUrl.href);
        }
    }, 8000);

    // Clean timeout on successful load
    const origOnload = iframe.onload;
    iframe.onload = function() {
        clearTimeout(loadTimeout);
        origOnload.call(this);
    };

    // Now set source - iframe is already in DOM so onload will fire
    // Add parameter to prevent auto-print when inside iframe
    safeUrl.searchParams.set('embed', '1');
    iframe.src = safeUrl.href;

    globalPreviewModal.show();
}

/**
 * Replace the preview spinner with a notice and an "open in new tab" link.
 * All text goes through textContent; the URL was validated as same-origin.
 */
function renderPreviewNotice(container, alertClass, iconClass, message, href) {
    const notice = document.createElement('div');
    notice.className = 'alert m-3 ' + alertClass;
    notice.setAttribute('role', 'status');

    const icon = document.createElement('i');
    icon.className = 'fas me-2 ' + iconClass;
    icon.setAttribute('aria-hidden', 'true');

    const link = document.createElement('a');
    link.className = 'alert-link';
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.href = href;
    link.textContent = window.LANG_OPEN_NEW_TAB || 'Open in a new tab';

    notice.append(icon, document.createTextNode(message + ' '), link);
    container.replaceChildren(notice);
}

/**
 * Print the content of the universal preview (directly from iframe)
 */
function printUniversalPreview() {
    if (!activePreviewUrl) return;
    
    const iframe = document.getElementById('previewIframe');
    
    if (iframe && iframe.contentWindow) {
        try {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
        } catch(e) {
            // Cross-origin fallback: open in new tab for printing
            const w = window.open(activePreviewUrl, '_blank');
            if (w) {
                w.onload = function() { w.print(); };
            }
        }
    } else {
        // No iframe available
        const w = window.open(activePreviewUrl, '_blank');
        if (w) {
            w.onload = function() { w.print(); };
        }
    }
}

/**
 * Open preview URL in a new tab
 */
function openPreviewInNewTab() {
    if (activePreviewUrl) {
        window.open(activePreviewUrl, '_blank');
    }
}

function announceStatus(message) {
    const liveRegion = document.getElementById('appStatusLive');
    if (!liveRegion || !message) return;

    liveRegion.textContent = '';
    window.setTimeout(function() {
        liveRegion.textContent = message;
    }, 25);
}

/**
 * Shared phone QR popover controller for links in the CRM shell and customer cards.
 * Hover, click, and keyboard open the same local SVG QR; Escape restores focus.
 */
function initPhoneQrPopover() {
    const popover = document.getElementById('phoneQrPopover');
    const qrContainer = document.getElementById('qrContainer');
    const phoneLabel = document.getElementById('qrPhoneLabel');
    const callBtn = document.getElementById('qrCallBtn');
    if (!popover || !qrContainer || !phoneLabel || !callBtn) return;
    if (popover.dataset.crmQrInit === '1') return;
    popover.dataset.crmQrInit = '1';

    const popoverHome = popover.parentElement;
    let hideTimeout;
    let activePhone = '';
    let activeTrigger = null;
    let activated = false;
    let restoringFocus = false;

    function isPopoverOpen() {
        return popover.style.display === 'block';
    }

    function setExpanded(trigger, expanded) {
        if (!trigger) return;
        trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    }

    function hidePopover(options) {
        const restoreFocus = options && options.restoreFocus;
        const trigger = activeTrigger;
        clearTimeout(hideTimeout);
        popover.style.display = 'none';
        popover.setAttribute('aria-hidden', 'true');
        setExpanded(trigger, false);
        activeTrigger = null;
        activated = false;
        if (popover.parentElement !== popoverHome) popoverHome.appendChild(popover);
        if (restoreFocus && trigger) {
            restoringFocus = true;
            trigger.focus({ preventScroll: true });
            restoringFocus = false;
        }
    }

    function positionPopover(trigger) {
        const rect = trigger.getBoundingClientRect();
        const gap = 12;
        const pad = 8;
        const pw = popover.offsetWidth || 160;
        const ph = popover.offsetHeight || 200;
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const isNarrow = vw < 768;

        let left = isNarrow ? rect.left : (rect.right + gap);
        let top = isNarrow ? (rect.bottom + gap) : rect.top;

        if (left + pw > vw - pad) {
            left = Math.max(pad, rect.right - pw);
        }
        if (top + ph > vh - pad) {
            top = Math.max(pad, rect.top - gap - ph);
        }

        left = Math.min(Math.max(pad, left), Math.max(pad, vw - pw - pad));
        top = Math.min(Math.max(pad, top), Math.max(pad, vh - ph - pad));

        popover.style.left = left + 'px';
        popover.style.top = top + 'px';
    }

    function renderQr(phone) {
        if (activePhone === phone && qrContainer.querySelector('img')) return;

        activePhone = phone;
        const image = document.createElement('img');
        image.src = 'api/qr.php?d=' + encodeURIComponent('tel:' + phone);
        image.width = 120;
        image.height = 120;
        image.alt = 'QR: ' + phone;
        image.decoding = 'async';
        image.referrerPolicy = 'no-referrer';
        image.addEventListener('error', function() {
            if (activePhone !== phone) return;
            qrContainer.replaceChildren();
            const message = document.createElement('span');
            message.className = 'small text-white-75';
            message.textContent = window.LANG_NETWORK_ERROR || 'Error';
            qrContainer.appendChild(message);
        });
        qrContainer.replaceChildren(image);
    }

    function focusIsInsidePopoverOrTrigger() {
        const active = document.activeElement;
        if (!active) return false;
        if (popover.contains(active)) return true;
        if (activeTrigger && (active === activeTrigger || activeTrigger.contains(active))) return true;
        return false;
    }

    function scheduleHide() {
        clearTimeout(hideTimeout);
        hideTimeout = setTimeout(function() {
            if (focusIsInsidePopoverOrTrigger()) return;
            hidePopover();
        }, 180);
    }

    function showPopover(trigger, { activate = false, focusCall = false } = {}) {
        clearTimeout(hideTimeout);
        const phone = trigger.dataset.phone || '';
        if (!phone) return;

        if (activeTrigger !== trigger) {
            setExpanded(activeTrigger, false);
            activated = false;
        }
        activated = activated || activate;

        // Keep the Call link inside Bootstrap's focus trap for a phone in a modal.
        const container = trigger.closest('.modal.show') || popoverHome;
        if (popover.parentElement !== container) container.appendChild(popover);

        renderQr(phone);
        phoneLabel.textContent = phone;
        callBtn.href = 'tel:' + phone;
        activeTrigger = trigger;
        setExpanded(trigger, true);
        popover.style.display = 'block';
        popover.setAttribute('aria-hidden', 'false');
        positionPopover(trigger);

        if (focusCall) {
            callBtn.focus({ preventScroll: true });
        }
    }

    const canHover = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    function bindTriggers(root) {
        const scope = (root && typeof root.querySelectorAll === 'function') ? root : document;
        scope.querySelectorAll('.phone-qr-trigger').forEach(function(el) {
            if (el.dataset.crmQrBound === '1') return;
            el.dataset.crmQrBound = '1';
            el.setAttribute('aria-controls', 'phoneQrPopover');
            el.setAttribute('aria-haspopup', 'dialog');
            if (!el.hasAttribute('aria-expanded')) {
                el.setAttribute('aria-expanded', 'false');
            }

            el.addEventListener('click', function(event) {
                event.preventDefault();
                event.stopPropagation();
                if (activeTrigger === this && activated && isPopoverOpen()) {
                    hidePopover();
                    return;
                }
                showPopover(this, { activate: true });
            });

            if (canHover) {
                el.addEventListener('mouseenter', function() {
                    showPopover(this);
                });
                el.addEventListener('mouseleave', scheduleHide);
            }

            el.addEventListener('focusin', function() {
                if (!restoringFocus) showPopover(this);
            });
            el.addEventListener('focusout', scheduleHide);
            el.addEventListener('keydown', function(event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    showPopover(this, { activate: true, focusCall: true });
                }
            });
        });
    }

    window.crmBindPhoneQrTriggers = bindTriggers;
    window.crmHidePhoneQrPopover = hidePopover;
    bindTriggers(document);

    if (canHover) {
        popover.addEventListener('mouseenter', function() {
            clearTimeout(hideTimeout);
        });
        popover.addEventListener('mouseleave', scheduleHide);
    }
    popover.addEventListener('focusin', function() {
        clearTimeout(hideTimeout);
    });
    popover.addEventListener('focusout', scheduleHide);
    popover.addEventListener('click', function(event) {
        event.stopPropagation();
    });

    document.addEventListener('click', function(event) {
        if (!isPopoverOpen()) return;
        const target = event.target;
        if (!(target instanceof Element)) return;
        if (popover.contains(target)) return;
        if (activeTrigger && (activeTrigger === target || activeTrigger.contains(target))) return;
        hidePopover();
    });

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape' && isPopoverOpen()) {
            event.preventDefault();
            event.stopPropagation();
            hidePopover({ restoreFocus: true });
        }
    }, true);
    document.addEventListener('hide.bs.modal', function(event) {
        if (activeTrigger && event.target instanceof Element && event.target.contains(activeTrigger)) {
            hidePopover();
        }
    });
    window.addEventListener('resize', function() {
        if (activeTrigger && isPopoverOpen()) {
            positionPopover(activeTrigger);
        }
    });
    window.addEventListener('scroll', function() {
        if (activeTrigger && isPopoverOpen()) {
            hidePopover();
        }
    }, { passive: true, capture: true });
}
