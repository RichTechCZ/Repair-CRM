<?php
require_once __DIR__ . '/functions.php';

// Ensure CSP helpers exist even when an older config.php is still on the host.
if (!function_exists('crmCspNonce')) {
    $crmCspFile = __DIR__ . '/content_security_policy.php';
    if (is_file($crmCspFile)) {
        require_once $crmCspFile;
    }
}
if (function_exists('crmStartContentSecurityPolicy')) {
    crmStartContentSecurityPolicy();
}
if (!function_exists('crmCspNonce')) {
    function crmCspNonce(): string
    {
        return '';
    }
}

// Check if user is logged in
if (!isset($_SESSION['user_id']) && basename($_SERVER['SCRIPT_NAME']) != 'login.php') {
    header("Location: login.php");
    exit;
}

// Access Control based on permissions.
// SCRIPT_NAME, not PHP_SELF: PHP_SELF includes PATH_INFO, so /edit_inventory.php/x would yield "x"
// and skip the permission map while still executing edit_inventory.php.
$page = basename($_SERVER['SCRIPT_NAME']);

// Pages that require specific permissions
$permission_pages = [
    'customers.php' => 'edit_customers',
    'edit_customer.php' => 'edit_customers',
    'inventory.php' => 'admin_access',
    'edit_inventory.php' => 'admin_access',
    // 'reports.php' => 'admin_access', // Handled specially below
];

if ($page == 'reports.php') {
    if (!hasPermission('admin_access') && (($_SESSION['role'] ?? '') != 'technician')) {
        header("Location: index.php");
        exit;
    }
} elseif ($page == 'statistics.php') {
    if (!hasPermission('admin_access') && !isTechnicianScoped()) {
        header("Location: index.php");
        exit;
    }
} elseif (isset($permission_pages[$page]) && !hasPermission($permission_pages[$page])) {
    header("Location: index.php");
    exit;
}
?>
<?php

$searchValue = $_GET['search'] ?? '';
if (!crmValidSearchTerm($searchValue)) {
    http_response_code(400);
    exit(e(__('invalid_request')));
}
$searchValue = normalizeSearchQuery($searchValue);

// Resolve page title early so <title> is contextual (Trunk Test / browser tabs).
$company_name = (string)get_setting('company_name', 'Repair CRM');
$current_page = basename($_SERVER['SCRIPT_NAME']);
$nav_current = match ($current_page) {
    'view_order.php', 'edit_order.php' => 'orders.php',
    'edit_customer.php' => 'customers.php',
    'edit_inventory.php' => 'inventory.php',
    default => $current_page,
};
$page_titles = [
    'index.php' => __('dashboard'),
    'orders.php' => __('orders'),
    'customers.php' => __('customers'),
    'inventory.php' => __('inventory'),
    'reports.php' => __('reports'),
    'statistics.php' => __('statistics'),
    'accounting.php' => __('accounting'),
    'settings.php' => __('settings'),
    'view_order.php' => __('order'),
    'edit_order.php' => __('edit'),
    'edit_customer.php' => __('customers'),
    'edit_inventory.php' => __('inventory'),
    'login.php' => __('login'),
];
$page_title = $page_titles[$current_page] ?? $company_name;

?>
<!DOCTYPE html>
<html lang="<?php echo e($_SESSION['lang'] ?? 'ru'); ?>" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#0f1115">
    <meta name="color-scheme" content="dark">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?php echo e($company_name); ?>">
    <title><?php echo e($company_name); ?> - <?php echo e($page_title); ?></title>
    <!-- CSRF token for AJAX requests -->
    <meta name="csrf-token" content="<?php echo e($_SESSION['csrf_token'] ?? ''); ?>">
    <meta name="crm-account" content="<?= e($_SESSION['user_id'] ?? '') ?>">
    <!-- Integrity-pinned third-party dependencies -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net">
    <link rel="preconnect" href="https://cdnjs.cloudflare.com">

    <!-- Bootstrap 5.3.3 CSS (Dark Theme fixes) -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"
          integrity="sha384-iw3OoTErCYJJB9mCa8LNS2hbsQ7M3C0EpIsO/H5+EGAkPGc6rk+V8i04oW/K5xq0"
          crossorigin="anonymous" referrerpolicy="no-referrer">
    <!-- Fancybox 5.0.36 CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5.0.36/dist/fancybox/fancybox.css"
          integrity="sha384-qlUhevqmCF5AxtnfkF0zXJClBzA6GJuX/UrLejCfE61bBGt+zo/My0AJ+ojVmUSb"
          crossorigin="anonymous">
    <!-- Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet"
          integrity="sha384-OXVF05DQEe311p6ohU11NwlnX08FzMCsyoXzGOaL+83dKAb3qS17yZJxESl8YrJQ"
          crossorigin="anonymous">
    <!-- Custom CSS -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo (int)filemtime(__DIR__ . '/../assets/css/style.css'); ?>">

    <!-- Phone / iPhone layer -->
    <link rel="stylesheet" href="assets/css/mobile.css?v=<?php echo (int)@filemtime(__DIR__ . '/../assets/css/mobile.css'); ?>" media="(max-width: 991.98px)">

    <!-- jQuery 4.0.0, self-hosted (sha256 matches releases.jquery.com) -->
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="assets/js/jquery-4.0.0.min.js"
            integrity="sha256-OaVG6prZf4v69dPg6PhVattBXkcOWQB62pdZ3ORyrao="></script>
    <!-- Bootstrap 5 JS Bundle -->
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
            integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz"
            crossorigin="anonymous"></script>
    <!-- Custom JS (filemtime busts browser cache after deploys) -->
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="assets/js/main.js?v=<?php echo (int)@filemtime(__DIR__ . '/../assets/js/main.js'); ?>"></script>
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="assets/js/mobile.js?v=<?php echo (int)@filemtime(__DIR__ . '/../assets/js/mobile.js'); ?>" defer></script>
    <!-- Select2 JS -->
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"
            integrity="sha384-d3UHjPdzJkZuk5H3qKYMLRyWLAQBJbby2yr2Q58hXXtAGF8RSNO9jpLDlKKPv5v3"
            crossorigin="anonymous"></script>
    <!-- Fancybox 5.0.36 JS -->
    <script nonce="<?php echo e(crmCspNonce()); ?>" src="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5.0.36/dist/fancybox/fancybox.umd.js"
            integrity="sha384-BodKYo5iRmFaqEaP1o8AAu9hCHqLvNhSWEg12QF1IjPnl1SgsrwQMSMKUB4POJ18"
            crossorigin="anonymous"></script>
    <script nonce="<?php echo e(crmCspNonce()); ?>">
    // Automatically attach CSRF token to every jQuery AJAX POST request
    $(function() {
        $.ajaxPrefilter(function(options, originalOptions) {
            // Read on every request: signing in again in another tab replaces the token.
            var csrfToken = $('meta[name="csrf-token"]').attr('content');
            var method = String(options.type || options.method || 'GET').toUpperCase();
            var data = originalOptions.data !== undefined ? originalOptions.data : options.data;

            // Never hand the session CSRF token to another origin.
            if (method !== 'POST' || !csrfToken || options.crossDomain) {
                return;
            }

            if (data instanceof FormData) {
                // Replace missing or empty tokens; empty values still "has()" and would skip CSRF.
                var existingFormToken = data.has('csrf_token') ? String(data.get('csrf_token') || '') : '';
                if (existingFormToken === '') {
                    if (data.has('csrf_token')) {
                        data.delete('csrf_token');
                    }
                    data.append('csrf_token', csrfToken);
                }
                options.data = data;
                options.processData = false;
                options.contentType = false;
                return;
            }

            if (data && typeof data === 'object') {
                var payload = $.extend(true, {}, data);
                payload.csrf_token = csrfToken;
                options.data = $.param(payload);
                options.processData = true;
                return;
            }

            if (typeof data === 'string') {
                if (!/(^|&)csrf_token=/.test(data) || /(?:^|&)csrf_token=(?:&|$)/.test(data)) {
                    // Missing token, or present but empty (csrf_token=).
                    var withoutEmpty = data.replace(/(^|&)csrf_token=(?:&|$)/g, function(match, sep) {
                        return sep === '&' ? '&' : '';
                    }).replace(/&$/g, '');
                    options.data = withoutEmpty
                        ? (withoutEmpty + '&csrf_token=' + encodeURIComponent(csrfToken))
                        : ('csrf_token=' + encodeURIComponent(csrfToken));
                }
                return;
            }

            options.data = 'csrf_token=' + encodeURIComponent(csrfToken);
        });
    });
    </script>
    <script nonce="<?php echo e(crmCspNonce()); ?>">
    window.LANG_NOTICE = '<?php echo crmJsText(__('notice_title')); ?>';
    window.LANG_CONFIRM = '<?php echo crmJsText(__('confirm_title')); ?>';
    window.LANG_PREVIEW = '<?php echo crmJsText(__('preview_btn')); ?>';
    window.LANG_CLOSE = '<?php echo crmJsText(__('close')); ?>';
    window.LANG_OPEN_NAVIGATION = '<?php echo crmJsText(__('open_navigation')); ?>';
    window.LANG_CLOSE_NAVIGATION = '<?php echo crmJsText(__('close_navigation')); ?>';
    window.LANG_NETWORK_ERROR = <?php echo json_encode(__('network_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
    </script>
</head>
<body class="app-page app-page--<?php echo e(preg_replace('/[^a-z0-9_-]/i', '', pathinfo(basename($_SERVER['SCRIPT_NAME']), PATHINFO_FILENAME))); ?>">
<?php
$company_name = (string)get_setting('company_name', 'Repair CRM');
$current_page = basename($_SERVER['SCRIPT_NAME']);
$page_titles = [
    'index.php' => __('dashboard'),
    'orders.php' => __('orders'),
    'customers.php' => __('customers'),
    'inventory.php' => __('inventory'),
    'reports.php' => __('reports'),
    'statistics.php' => __('statistics'),
    'accounting.php' => __('accounting'),
    'settings.php' => __('settings'),
    'view_order.php' => __('order'),
    'edit_order.php' => __('edit'),
    'edit_customer.php' => __('customers'),
    'edit_inventory.php' => __('inventory'),
];
$page_title = $page_titles[$current_page] ?? $company_name;

$search_action = 'index.php';
$search_placeholder = __('search_placeholder');
$show_search = true;

// Dashboard topbar and Orders page search use the same order-search contract:
// same target fields, same GET key, same engine (searchOrdersList).
$order_search_placeholder = __('orders') . ' (#ID, ' . __('client') . ', ' . __('phone') . ', ' . __('device_model') . ', ' . __('serial') . '...)';

if ($current_page == 'index.php' || $current_page == 'orders.php') {
    $search_action = ($current_page == 'orders.php') ? 'orders.php' : 'index.php';
    $search_placeholder = $order_search_placeholder;
} elseif ($current_page == 'customers.php') {
    $search_action = 'customers.php';
    $search_placeholder = __('customers') . ' (ID, ' . __('client') . ', ' . __('phone') . ', ' . __('ico') . '...)';
} elseif ($current_page == 'inventory.php') {
    $search_action = 'inventory.php';
    $search_placeholder = __('inventory') . ' (ID, ' . __('part_name') . ', ' . __('sku') . '...)';
} elseif ($current_page == 'accounting.php') {
    $search_action = 'accounting.php';
    $search_placeholder = __('invoices_list') . ' (' . __('invoice_number') . ', ' . __('customer') . ', ' . __('ico') . ', ' . __('order') . ' #...)';
} elseif ($current_page == 'settings.php') {
    $show_search = false;
}

// Orders keeps its search next to the page context and primary action.
$show_topbar_search = $show_search && $current_page !== 'orders.php';

$nav_items = [
    [
        'href' => 'index.php',
        'label' => __('dashboard'),
        'icon' => 'dashboard',
        'visible' => true,
    ],
    [
        'href' => 'orders.php',
        'label' => __('orders'),
        'icon' => 'orders',
        'visible' => true,
    ],
    [
        'href' => 'customers.php',
        'label' => __('customers'),
        'icon' => 'customers',
        'visible' => hasPermission('edit_customers'),
    ],
    [
        'href' => 'inventory.php',
        'label' => __('inventory'),
        'icon' => 'inventory',
        'visible' => hasPermission('admin_access'),
    ],
    [
        'href' => 'reports.php',
        'label' => __('reports'),
        'icon' => 'reports',
        'visible' => hasPermission('admin_access') || (($_SESSION['role'] ?? '') === 'technician'),
    ],
    [
        'href' => 'statistics.php',
        'label' => __('statistics'),
        'icon' => 'reports',
        'visible' => hasPermission('admin_access') || isTechnicianScoped(),
    ],
    [
        'href' => 'accounting.php',
        'label' => __('accounting'),
        'icon' => 'accounting',
        'visible' => hasPermission('admin_access'),
    ],
    [
        'href' => 'settings.php',
        'label' => __('settings'),
        'icon' => 'settings',
        'visible' => true,
    ],
];

$user_initial = mb_strtoupper(mb_substr((string)($_SESSION['full_name'] ?? 'U'), 0, 1));
?>

<a class="skip-link" href="#main-content">Skip to main content</a>
<div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

<aside id="sidebar" class="app-sidebar" aria-label="Primary navigation">
    <div class="sidebar-brand">
        <div class="brand-mark" aria-hidden="true">
            <span></span>
            <span></span>
            <span></span>
        </div>
        <div class="brand-copy flex-grow-1">
            <strong><?php echo e($company_name); ?></strong>
        </div>
        <button class="btn-close sidebar-close d-lg-none" type="button" aria-label="<?php echo e(__('close_navigation')); ?>"></button>
    </div>

    <nav class="nav flex-column app-nav">
        <?php foreach ($nav_items as $nav_item): ?>
            <?php if (!$nav_item['visible']) continue; ?>
            <?php $is_active = $nav_current === $nav_item['href']; ?>
            <a class="nav-link <?php echo $is_active ? 'active' : ''; ?>" href="<?php echo e($nav_item['href']); ?>"<?php if ($is_active): ?> aria-current="<?php echo $current_page === $nav_current ? 'page' : 'location'; ?>"<?php endif; ?>>
                <span class="nav-mark nav-mark--<?php echo e($nav_item['icon']); ?>" aria-hidden="true"></span>
                <span><?php echo e($nav_item['label']); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-foot">
        <div class="sidebar-user">
            <span class="sidebar-user__avatar" aria-hidden="true"><?php echo e($user_initial); ?></span>
            <div class="sidebar-user__copy">
                <strong><?php echo e($_SESSION['full_name'] ?? __('technician')); ?></strong>
                <span><?php echo e((($_SESSION['role'] ?? '') === 'admin') ? __('administrator') : __('technician')); ?></span>
            </div>
        </div>
        <form method="post" action="logout.php" class="m-0">
            <?php echo csrfField(); ?>
            <button type="submit" class="btn btn-outline-secondary btn-sm w-100"><?php echo __('logout'); ?></button>
        </form>
    </div>
</aside>

<div id="content" class="app-content">
    <nav class="navbar navbar-expand-lg topbar-shell <?php echo $show_topbar_search ? '' : 'topbar-shell--searchless'; ?> mb-4" aria-label="Header">
        <div class="container-fluid topbar-main">
            <div class="topbar-navigation">
                <button class="btn btn-outline-secondary topbar-menu d-lg-none" id="sidebarCollapse" type="button" aria-label="<?php echo e(__('open_navigation')); ?>" aria-controls="sidebar" aria-expanded="false">
                    <span class="menu-bars" aria-hidden="true"></span>
                </button>
            </div>

            <?php if ($show_topbar_search): ?>
            <form action="<?php echo e($search_action); ?>" method="GET" class="topbar-search" role="search">
                <label for="globalSearch" class="visually-hidden"><?php echo e(__('search_placeholder')); ?></label>
                <?php foreach ($searchFilters ?? [] as $key => $value): ?>
                    <?php if ($value !== ''): ?>
                        <input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
                <div class="search-shell">
                    <span class="search-shell__icon" aria-hidden="true"></span>
                    <input id="globalSearch" type="search" name="search" maxlength="512" class="form-control" placeholder="<?php echo e($search_placeholder); ?>" value="<?php echo e($searchValue); ?>">
                    <button class="btn btn-primary btn-sm px-3" type="submit" aria-label="<?php echo e(__('search_btn')); ?>"><i class="fas fa-arrow-right" aria-hidden="true"></i></button>
                </div>
            </form>
            <?php elseif (!$show_search): ?>
                <div class="topbar-search topbar-search--empty" aria-hidden="true"></div>
            <?php endif; ?>

            <div class="topbar-actions">
                <div class="topbar-user-chip">
                    <span class="topbar-user-chip__avatar" aria-hidden="true"><?php echo e($user_initial); ?></span>
                <div class="topbar-user-chip__copy">
                    <strong><?php echo e($_SESSION['full_name'] ?? __('technician')); ?></strong>
                </div>
            </div>
            </div>
        </div>
    </nav>

    <main id="main-content" class="content-shell" tabindex="-1">
