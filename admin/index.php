<?php
// admin/index.php
$current_page = 'admin/index.php';
require_once __DIR__ . '/../autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Html;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;

Bootstrap::init();


// Root Admin Authorization
SecurityHelper::requireRole(['root_admin']);

// Fetch System Metrics
$error = "";
$tenantCount = 0;
$userCount = 0;
$expenseTotal = 0;
$recentTenants = [];
$recentActivity = [];
try {
    $tenantCount = $pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
    $userCount = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $expenseTotal = $pdo->query("SELECT SUM(amount) FROM expenses")->fetchColumn() ?: 0;

    // Recent Tenants
    $recentTenants = $pdo->query("SELECT * FROM tenants ORDER BY created_at DESC LIMIT 5")->fetchAll();

    // Recent Activity (all tenants)
    $recentActivity = $pdo->query("
        SELECT al.action, al.context, al.created_at,
               u.name  AS user_name,
               t.family_name AS tenant_name
        FROM audit_logs al
        LEFT JOIN users   u ON al.user_id   = u.id
        LEFT JOIN tenants t ON al.tenant_id = t.id
        ORDER BY al.created_at DESC
        LIMIT 20
    ")->fetchAll();

} catch (PDOException $e) {
    error_log("Admin metrics failed: " . $e->getMessage());
    $error = "System Error: Unable to fetch system metrics.";
}

$page_title = 'Root Admin';
Layout::header();
Layout::sidebar();
?>
    <style>
        .admin-stat-card {
            background: var(--glass-bg);
            border-radius: 15px;
            padding: 20px;
            border-left: 5px solid var(--primary-color);
        }
    </style>

    <div class="container-fluid py-4">
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-4">
            <div>
                <h1 class="h3 fw-bold mb-1">Root Command Center</h1>
                <p class="text-muted">Global system overview and tenant management</p>
            </div>
            <div class="badge bg-danger p-2 px-3 rounded-pill shadow-sm">
                <i class="fa-solid fa-shield-halved me-1"></i> Root Access Enabled
            </div>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger shadow-sm border-0" role="alert">
                <i class="fa-solid fa-circle-exclamation me-2"></i><?php echo Html::e($error); ?>
            </div>
        <?php endif; ?>

        <div class="row g-4 mb-5">
            <div class="col-md-4">
                <div class="admin-stat-card shadow-sm">
                    <div class="text-muted small fw-bold text-uppercase mb-1">Total Families</div>
                    <div class="h3 fw-bold mb-0">
                        <?php echo number_format($tenantCount); ?>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="admin-stat-card shadow-sm" style="border-left-color: #2ecc71;">
                    <div class="text-muted small fw-bold text-uppercase mb-1">Total Users</div>
                    <div class="h3 fw-bold mb-0">
                        <?php echo number_format($userCount); ?>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="admin-stat-card shadow-sm" style="border-left-color: #f1c40f;">
                    <div class="text-muted small fw-bold text-uppercase mb-1">Global Volume (AED)</div>
                    <div class="h3 fw-bold mb-0 blur-sensitive">
                        <?php echo number_format($expenseTotal, 2); ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="glass-panel p-4 h-100">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="fw-bold mb-0">Recent Families Registered</h5>
                        <a href="<?php echo BASE_URL; ?>admin/manage_tenants.php"
                            class="btn btn-sm btn-outline-primary rounded-pill">View All</a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead class="bg-light">
                                <tr>
                                    <th>Family Name</th>
                                    <th>Registered</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentTenants as $tenant): ?>
                                    <tr>
                                        <td class="fw-bold">
                                            <?php echo htmlspecialchars($tenant['family_name']); ?>
                                        </td>
                                        <td><small class="text-muted">
                                                <?php echo date('d M Y', strtotime($tenant['created_at'])); ?>
                                            </small></td>
                                        <td class="text-end">
                                            <a href="manage_tenants.php?view_members=<?php echo (int) $tenant['id']; ?>"
                                                class="btn btn-outline-secondary btn-sm rounded-pill" aria-label="<?php echo Html::e('Manage ' . $tenant['family_name']); ?>">Manage</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="glass-panel p-4 h-100 bg-dark text-white">
                    <h5 class="fw-bold mb-4"><i class="fa-solid fa-terminal me-2 text-success"></i>System Health</h5>
                    <div class="d-flex justify-content-between mb-3 border-bottom border-secondary pb-2">
                        <span>Database</span>
                        <span class="text-success"><i class="fa-solid fa-circle-check me-1"></i> Online</span>
                    </div>
                    <div class="d-flex justify-content-between mb-3 border-bottom border-secondary pb-2">
                        <span>PHP Version</span>
                        <span>
                            <?php echo PHP_VERSION; ?>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between mb-3">
                        <span>Tenant Isolation</span>
                        <span class="text-info"><i class="fa-solid fa-lock me-1"></i> Enabled</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="row mt-4">
            <div class="col-12">
                <div class="glass-panel p-4 shadow-sm rounded-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0">
                            <i class="fa-solid fa-clipboard-list me-2 text-primary"></i>Recent Activity
                        </h5>
                        <a href="<?php echo BASE_URL; ?>audit_log.php"
                           class="btn btn-sm btn-outline-primary rounded-pill">View Full Log</a>
                    </div>
                    <?php if (empty($recentActivity)): ?>
                        <p class="text-center text-muted py-4 mb-0">No activity recorded yet.</p>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light">
                                <tr>
                                    <th>Date / Time</th>
                                    <th class="d-none d-md-table-cell">Family</th>
                                    <th class="d-none d-md-table-cell">User</th>
                                    <th class="d-none d-md-table-cell">Action</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentActivity as $entry): ?>
                                    <?php
                                        $action_label = ucfirst(str_replace('_', ' ', $entry['action']));
                                        $badge_class  = 'bg-secondary';
                                        if (str_contains($entry['action'], 'delete'))                                       $badge_class = 'bg-danger';
                                        elseif (str_contains($entry['action'], 'add') || str_contains($entry['action'], 'create')) $badge_class = 'bg-success';
                                        elseif (str_contains($entry['action'], 'login'))                                    $badge_class = 'bg-primary';
                                        elseif (str_contains($entry['action'], 'update') || str_contains($entry['action'], 'edit')) $badge_class = 'text-bg-warning';
                                        $context_short = mb_strlen($entry['context'] ?? '') > 80
                                            ? mb_substr($entry['context'], 0, 80) . '…'
                                            : ($entry['context'] ?? '—');
                                    ?>
                                    <tr>
                                        <td class="text-nowrap">
                                            <small class="text-muted">
                                                <?php echo htmlspecialchars(date('d M Y, H:i', strtotime($entry['created_at']))); ?>
                                            </small>
                                        </td>
                                        <td class="d-none d-md-table-cell">
                                            <small class="fw-bold">
                                                <?php echo htmlspecialchars($entry['tenant_name'] ?? '—'); ?>
                                            </small>
                                        </td>
                                        <td class="d-none d-md-table-cell">
                                            <small><?php echo htmlspecialchars($entry['user_name'] ?? 'Unknown'); ?></small>
                                        </td>
                                        <td class="d-none d-md-table-cell">
                                            <span class="badge <?php echo $badge_class; ?> rounded-pill px-2">
                                                <?php echo htmlspecialchars($action_label); ?>
                                            </span>
                                        </td>
                                        <td class="text-muted small text-break">
                                            <div class="d-md-none mb-1">
                                                <span class="badge <?php echo $badge_class; ?> rounded-pill px-2"><?php echo Html::e($action_label); ?></span>
                                                <?php echo Html::e(($entry['user_name'] ?? 'Unknown') . ' · ' . ($entry['tenant_name'] ?? '—')); ?>
                                            </div>
                                            <?php // Details can contain amounts, so privacy mode hides them ?>
                                            <span class="blur-sensitive"><?php echo htmlspecialchars($context_short); ?></span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div><!-- /.container-fluid -->

    <?php Layout::footer(); // loads the Bootstrap JS bundle + app.js ?>
