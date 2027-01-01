<?php
$page_title = "Subscriptions";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\Layout;
use App\Helpers\Html;
use App\Helpers\SubscriptionHelper;

Bootstrap::init();
Layout::header();
Layout::sidebar();
echo '<link rel="stylesheet" href="' . BASE_URL . 'assets/css/expenses.css?v=' . (int) @filemtime(__DIR__ . '/assets/css/expenses.css') . '">';

// One row per active subscription ("Stop Tracking" clears the flag), with its due date and status.
// SubscriptionHelper explains which due date a payment counts for.
$templates = SubscriptionHelper::load($pdo, (int) $_SESSION['tenant_id'], date('Y-m-d'));
$can_edit = ($_SESSION['permission'] ?? 'edit') !== 'read_only';
$cycle_ready = SubscriptionHelper::hasExpenseColumn($pdo, 'billing_cycle');

// Monthly burn: every subscription's average cost per month at its current price
$monthly_burn = array_sum(array_column($templates, 'monthly_equivalent'));
$yearly_burn = $monthly_burn * 12;
?>

<div class="d-flex justify-content-between align-items-center mb-5">
    <div>
        <h1 class="h3 fw-bold mb-1">Subscriptions</h1>
        <p class="text-muted mb-0">Manage your recurring expenses and auto-draft logs</p>
    </div>
    <div class="text-end">
        <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
            <a href="add_expense.php?subscription=true" class="btn btn-primary fw-bold px-4">
                <i class="fa-solid fa-plus me-2"></i> Add New Subscription
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Stats Row -->
<div class="row g-4 mb-5">
    <!-- Monthly Burn -->
    <div class="col-md-6">
        <div class="glass-panel p-4 h-100 position-relative overflow-hidden">
            <div class="d-flex justify-content-between align-items-start mb-4">
                <div class="rounded-circle bg-danger-subtle p-3 text-danger">
                    <i class="fa-solid fa-fire fa-xl"></i>
                </div>
            </div>
            <h3 class="fw-bold mb-1">AED <span class="blur-sensitive">
                    <?php echo number_format($monthly_burn, 2); ?>
                </span></h3>
            <span class="text-muted small">Total Monthly Commitment<?php echo $cycle_ready ? ' (average, all billing cycles)' : ''; ?></span>
        </div>
    </div>

    <!-- Yearly Burn -->
    <div class="col-md-6">
        <div class="glass-panel p-4 h-100 position-relative overflow-hidden">
            <div class="d-flex justify-content-between align-items-start mb-4">
                <div class="rounded-circle bg-warning-subtle p-3 text-warning">
                    <i class="fa-solid fa-calendar-check fa-xl"></i>
                </div>
            </div>
            <h3 class="fw-bold mb-1">AED <span class="blur-sensitive">
                    <?php echo number_format($yearly_burn, 2); ?>
                </span></h3>
            <span class="text-muted small">Estimated Annual Cost at current prices</span>
        </div>
    </div>
</div>

<!-- Subscriptions List -->
<?php if (empty($templates)): ?>
    <div class="glass-panel p-5 text-center">
        <div class="mb-3 text-muted opacity-50">
            <i class="fa-solid fa-repeat fa-4x"></i>
        </div>
        <h5 class="fw-bold">No Subscriptions Found</h5>
        <p class="text-muted mb-4">Track recurring payments like Netflix, Gym, or Rent here.</p>
        <?php if ($can_edit): ?>
            <a href="add_expense.php?subscription=true" class="btn btn-outline-primary px-4">Add First Subscription</a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="glass-panel p-0 overflow-hidden">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light">
                    <tr>
                        <th class="ps-4 py-3">Service</th>
                        <th>Status</th>
                        <th>Next Due</th>
                        <?php if ($cycle_ready): ?><th>Billing Cycle</th><?php endif; ?>
                        <th class="text-end pe-4">Cost</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($templates as $sub): ?>
                        <?php
                        $is_logged = $sub['is_logged'];
                        $is_past = $sub['is_overdue'];
                        $days = abs($sub['days_left']);
                        $days_text = $days . ' ' . ($days === 1 ? 'day' : 'days');
                        ?>
                        <tr class="<?php echo $is_logged ? 'opacity-75' : ''; ?>">
                            <td class="ps-4">
                                <span class="fw-bold d-block">
                                    <?php echo htmlspecialchars($sub['description']); ?>
                                </span>
                                <small class="text-muted"><?php echo htmlspecialchars($sub['category']); ?></small>
                            </td>
                            <td>
                                <?php if ($is_logged): ?>
                                    <span class="badge bg-success-subtle text-success">
                                        <i class="fa-solid fa-check-circle me-1"></i> Logged
                                    </span>
                                <?php else: ?>
                                    <span
                                        class="badge bg-<?php echo $is_past ? 'danger' : 'warning'; ?>-subtle text-<?php echo $is_past ? 'danger' : 'warning'; ?>">
                                        <i class="fa-solid fa-clock me-1"></i> <?php echo $is_past ? 'Overdue' : 'Pending'; ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="text-muted small">
                                    <strong><?php echo date('d M Y', strtotime($sub['next_due'])); ?></strong>
                                    <span class="d-block x-small">
                                        <?php echo $days === 0 ? 'Today' : ($is_past ? $days_text . ' late' : 'in ' . $days_text); ?>
                                    </span>
                                </div>
                            </td>
                            <?php if ($cycle_ready): ?>
                                <td>
                                    <?php if ($can_edit): ?>
                                        <form action="expense_actions.php" method="POST">
                                            <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                            <input type="hidden" name="action" value="update_subscription_cycle">
                                            <input type="hidden" name="id" value="<?php echo (int) $sub['id']; ?>">
                                            <select name="billing_cycle" class="form-select form-select-sm" style="min-width: 110px; max-width: 140px;"
                                                aria-label="<?php echo Html::e('Billing cycle of ' . $sub['description']); ?>" data-autosubmit>
                                                <?php echo SubscriptionHelper::cycleOptions($sub['cycle']); ?>
                                            </select>
                                        </form>
                                    <?php else: ?>
                                        <span class="small text-muted"><?php echo Html::e(SubscriptionHelper::CYCLES[$sub['cycle']]); ?></span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td class="text-end pe-4 fw-bold">
                                AED <span class="blur-sensitive">
                                    <?php echo number_format($sub['amount'], 2); ?>
                                </span>
                                <?php if ($sub['cycle'] !== 'monthly'): ?>
                                    <span class="d-block x-small text-muted fw-normal">
                                        &asymp; AED <span class="blur-sensitive"><?php echo number_format($sub['monthly_equivalent'], 2); ?></span> / month
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end pe-3">
                                <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
                                    <div class="d-flex gap-2 justify-content-end">
                                        <?php if (!$is_logged): ?>
                                            <form action="expense_actions.php" method="POST">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                                <input type="hidden" name="action" value="log_subscription">
                                                <input type="hidden" name="template_id" value="<?php echo (int) $sub['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-success rounded-pill px-3 fw-bold">
                                                    Log & Pay
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <form action="expense_actions.php" method="POST"
                                            data-confirm="<?php echo Html::e('Stop tracking ' . $sub['description'] . '?'); ?>" data-confirm-btn="Stop Tracking">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                            <input type="hidden" name="action" value="delete_auto_expense">
                                            <input type="hidden" name="id" value="<?php echo (int) $sub['id']; ?>">
                                            <button type="submit" class="btn btn-sm text-muted border-0 exp-icon-btn btn-icon" title="Stop Tracking" aria-label="<?php echo Html::e('Stop tracking ' . $sub['description']); ?>">
                                                <i class="fa-solid fa-ban"></i>
                                            </button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <i class="fa-solid fa-lock text-muted small" title="Read Only"></i>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php Layout::footer(); ?>
