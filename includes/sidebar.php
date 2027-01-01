<?php
$role    = $_SESSION['role'] ?? '';
$is_root = $role === 'root_admin';
$is_mgmt = $is_root || $role === 'family_admin'; // role check of every page in the Administration group

// Groups of the side menu. Link: [page, icon, label, pages that also mark it active].
// A link is left out while its page does not exist.
$menu = [
    'Daily' => [
        ['dashboard.php', 'fa-house', 'Dashboard'],
        ['expenses.php', 'fa-receipt', 'Expenses', ['add_expense.php', 'edit_expense.php', 'monthly_expenses.php']],
        ['income.php', 'fa-sack-dollar', 'Income', ['add_income.php', 'edit_income.php', 'monthly_income.php']],
        ['search.php', 'fa-magnifying-glass', 'Search'],
        ['expense_presets.php', 'fa-bookmark', 'Saved Spends'],
        ['calendar.php', 'fa-calendar-days', 'Calendar'],
        ['reminders.php', 'fa-bell', 'Reminders'],
    ],
    'Accounts' => [
        ['my_cards.php', 'fa-credit-card', 'My Cards', ['add_card.php', 'edit_card.php', 'view_card.php', 'pay_card.php']],
        ['my_banks.php', 'fa-building-columns', 'My Banks', ['add_bank.php', 'edit_bank.php']],
        ['bank_balances.php', 'fa-coins', 'Bank Balances', ['add_balance.php', 'monthly_balances.php']],
        ['transfers.php', 'fa-right-left', 'Transfers'],
        ['installments.php', 'fa-file-invoice-dollar', 'Loans & Instalments'],
        ['lean_accounts.php', 'fa-link', 'Open Banking', ['lean_transactions.php', 'lean_connect.php']],
        ['net_worth.php', 'fa-scale-balanced', 'Net Worth'],
    ],
    'Planning' => [
        ['budget.php', 'fa-chart-pie', 'Budget', ['manage_budgets.php']],
        ['goals.php', 'fa-bullseye', 'Goals'],
        ['subscriptions.php', 'fa-repeat', 'Subscriptions'],
        ['family_split.php', 'fa-people-arrows', 'Family Split'],
        ['reports_advanced.php', 'fa-chart-column', 'Advanced Reports'],
    ],
    'Trackers' => [
        ['company_tracker.php', 'fa-briefcase', 'Incentive Tracker', ['monthly_incentives.php']],
        ['zakath_tracker.php', 'fa-hand-holding-heart', 'Zakath Tracker', ['zakath_calculator.php', 'zakath_settings.php']],
        ['interest_tracker.php', 'fa-percent', 'Interest Tracker', ['monthly_interest.php']],
        ['sadaqa_tracker.php', 'fa-heart', 'Sadaqa Tracker', ['monthly_sadaqa.php']],
        ['lending_tracker.php', 'fa-handshake', 'Money Lending'],
        ['travel_planner.php', 'fa-plane', 'Travel Planner'],
    ],
    'Settings' => [
        ['notifications.php', 'fa-mobile-screen', 'Phone Notifications'],
        ['audit_log.php', 'fa-clipboard-list', $is_mgmt || $role === 'admin' ? 'Activity Log' : 'My Activity'],
    ],
];
if ($is_mgmt) {
    $menu['Settings'][] = ['backup.php', 'fa-box-archive', 'Backup'];
    $menu['Administration'] = [
        ['family_management.php', 'fa-users-gear', 'Family Settings'],
        ['security_audit.php', 'fa-shield-halved', 'Security Audit'],
    ];
}
if ($is_root) {
    array_push(
        $menu['Administration'],
        ['admin/index.php', 'fa-gauge', 'Root Dashboard'],
        ['admin/manage_tenants.php', 'fa-building-user', 'Manage Tenants'],
        ['error_logs.php', 'fa-bug', 'Error Logs']
    );
}
$open_groups = ['Daily', 'Accounts']; // the others open when they hold the current page
?>
<!-- Side menu -->
<nav class="sidebar" id="appSidebar" aria-label="Main menu" tabindex="-1">
    <div class="brand-logo">
        <i class="fa-solid fa-wallet" aria-hidden="true"></i> Expense Manager
    </div>

    <div class="sidebar-nav">
        <?php foreach ($menu as $group => $links):
            $links = array_filter($links, fn($link) => file_exists(__DIR__ . '/../' . $link[0]));
            $pages = [];
            foreach ($links as $link) {
                array_push($pages, $link[0], ...($link[3] ?? []));
            }
            $is_open  = in_array($group, $open_groups, true) || in_array($current_page, $pages, true);
            $group_id = 'menu' . $group;
            ?>
            <button type="button" class="nav-link nav-group <?php echo $is_open ? '' : 'collapsed'; ?>"
                data-bs-toggle="collapse" data-bs-target="#<?php echo $group_id; ?>" aria-controls="<?php echo $group_id; ?>"
                aria-expanded="<?php echo $is_open ? 'true' : 'false'; ?>">
                <?php echo $group; ?>
                <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
            </button>
            <div class="collapse <?php echo $is_open ? 'show' : ''; ?>" id="<?php echo $group_id; ?>">
                <?php foreach ($links as $link):
                    $is_active = $current_page === $link[0] || in_array($current_page, $link[3] ?? [], true);
                    ?>
                    <a href="<?php echo BASE_URL . $link[0]; ?>" class="nav-link <?php echo $is_active ? 'active' : ''; ?>"<?php echo $is_active ? ' aria-current="page"' : ''; ?>>
                        <i class="fa-solid <?php echo $link[1]; ?>" aria-hidden="true"></i> <?php echo htmlspecialchars($link[2]); ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="mt-auto px-2 pt-3 pb-3">
        <a href="<?php echo BASE_URL; ?>profile.php"
            class="btn btn-outline-secondary w-100 border-0 text-start bg-light hover-shadow mb-2 <?php echo $current_page == 'profile.php' ? 'fw-bold' : ''; ?>">
            <i class="fa-solid fa-user-gear me-2"></i>
            <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'My Profile'); ?>
        </a>

        <form action="<?php echo BASE_URL; ?>settings_actions.php" method="POST" class="mb-2">
            <input type="hidden" name="csrf_token"
                value="<?php echo App\Helpers\SecurityHelper::generateCsrfToken(); ?>">

            <input type="hidden" name="action" value="toggle_currency">
            <button type="submit" class="btn btn-outline-secondary w-100 border-0 text-start bg-light hover-shadow">
                <i class="fa-solid fa-coins me-2"></i>
                Switch to <?php echo ($_SESSION['preferences']['base_currency'] ?? 'AED') == 'AED' ? 'INR' : 'AED'; ?>
            </button>
        </form>

        <div class="d-flex gap-2 mb-2">
            <button type="button" id="themeToggleBtn" data-onclick="toggleTheme"
                class="btn btn-outline-secondary flex-grow-1 border-0 text-start bg-light hover-shadow px-2 text-nowrap"
                title="Switch between light and dark">
                <i class="fa-solid fa-moon me-1" aria-hidden="true"></i> Dark Mode
            </button>
            <button type="button" id="privacyBtn" data-onclick="togglePrivacy" aria-pressed="false"
                class="btn btn-outline-secondary flex-grow-1 border-0 text-start bg-light hover-shadow px-2 text-nowrap"
                title="Hide amounts">
                <i class="fa-solid fa-eye me-1" aria-hidden="true"></i> Visible
            </button>
            <script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">syncDisplayButtons();</script>
        </div>

        <form method="POST" action="<?php echo BASE_URL; ?>logout.php" class="mt-2">
            <input type="hidden" name="csrf_token" value="<?php echo App\Helpers\SecurityHelper::generateCsrfToken(); ?>">
            <button type="submit" class="btn btn-outline-danger w-100 border-0 text-start bg-light hover-shadow">
                <i class="fa-solid fa-right-from-bracket me-2"></i> Logout
            </button>
        </form>
    </div>
</nav>

<button type="button" class="sidebar-overlay" data-onclick="toggleSidebar" aria-label="Close menu" tabindex="-1"></button>

<!-- Main Content Wrapper -->
<main class="main-content">
    <!-- Top Bar -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <button type="button" class="btn btn-white shadow-sm mobile-toggle-btn border text-primary fw-bold" id="menuButton"
            data-onclick="toggleSidebar" aria-controls="appSidebar" aria-expanded="false">
            <i class="fa-solid fa-bars me-2" aria-hidden="true"></i> Menu
        </button>

        <div class="ms-auto glass-panel px-3 py-2 border-0 shadow-sm">
            <i class="fa-regular fa-calendar-check me-2 text-primary"></i>
            <span id="liveDateTime" class="fw-bold text-muted small" style="letter-spacing: 0.5px;">Loading...</span>
        </div>
    </div>

    <script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
        function updateLiveClock() {
            const now = new Date();
            const options = {
                weekday: 'short',
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'
            };
            document.getElementById('liveDateTime').innerText = now.toLocaleString('en-US', options);
        }
        setInterval(updateLiveClock, 1000);
        updateLiveClock();
    </script>

    <div class="container-fluid">
        <?php echo App\Helpers\Flash::render(); ?>
