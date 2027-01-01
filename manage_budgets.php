<?php
// manage_budgets.php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;
use App\Helpers\Html;
use App\Helpers\Flash;
use App\Helpers\Categories;
use App\Helpers\BudgetAlertHelper;
use App\Helpers\BudgetHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

// Permission Check
if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
    Flash::redirect('budget.php', 'error', 'Unauthorized: Read-only access');
}

$tenant_id = $_SESSION['tenant_id'];
$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');

// If copying from a previous month, load those values as defaults (but keep current month in the form)
$copy_month = filter_input(INPUT_GET, 'copy_month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$copy_year  = filter_input(INPUT_GET, 'copy_year',  FILTER_VALIDATE_INT, ['options' => ['min_range' => 1999, 'max_range' => 2100]]);

// The carry-over switch is hidden until the migration that adds budgets.rollover was run
$can_rollover = BudgetHelper::rolloverAvailable($pdo);
$budget_columns = 'category, amount, currency' . ($can_rollover ? ', rollover' : '');

$auto_carried = false;
$unsaved = false; // values shown in the form come from another month and are not saved yet

if ($copy_month && $copy_year) {
    $stmt = $pdo->prepare("SELECT $budget_columns FROM budgets WHERE tenant_id = ? AND month = ? AND year = ?");
    $stmt->execute([$tenant_id, $copy_month, $copy_year]);
    $existing_budgets = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $unsaved = !empty($existing_budgets);

    // Keep this month's own budgets for categories the other month did not have (all of them when
    // there is nothing to copy), because saving a blank field removes that budget
    $stmt->execute([$tenant_id, $month, $year]);
    $existing_budgets += $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    if (!$unsaved) {
        Flash::error('No budgets found for ' . date('F Y', mktime(0, 0, 0, $copy_month, 1, $copy_year)) . ', so nothing was pre-filled.');
    }
} else {
    $stmt = $pdo->prepare("SELECT $budget_columns FROM budgets WHERE tenant_id = ? AND month = ? AND year = ?");
    $stmt->execute([$tenant_id, $month, $year]);
    $existing_budgets = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    // Auto-carry forward: if no budgets set for this month, pre-fill from previous month
    if (empty($existing_budgets)) {
        $prev_month = $month == 1 ? 12 : $month - 1;
        $prev_year  = $month == 1 ? $year - 1 : $year;
        $stmt = $pdo->prepare("SELECT $budget_columns FROM budgets WHERE tenant_id = ? AND month = ? AND year = ?");
        $stmt->execute([$tenant_id, $prev_month, $prev_year]);
        $carried = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        if (!empty($carried)) {
            $existing_budgets = $carried;
            $auto_carried = true;
            $unsaved = true;
        }
    }
}

// Unused amounts coming in from the previous month, per category
$carried_over = $can_rollover ? BudgetHelper::carriedInto($pdo, (int) $tenant_id, $month, $year) : [];
// The previous month is still running (or has not started): its unused amount can still change
$carry_is_final = ($year * 12 + $month) <= ((int) date('Y') * 12 + (int) date('n'));

// Years for the filter: last year to next year, years that have budgets, and the selected year
$stmt = $pdo->prepare("SELECT DISTINCT year FROM budgets WHERE tenant_id = ?");
$stmt->execute([$tenant_id]);
$this_year = (int) date('Y');
$year_options = array_unique(array_merge([$this_year - 1, $this_year, $this_year + 1, $year], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
sort($year_options);

// Budgetable categories = the expense categories
$categories = Categories::EXPENSE;

// Budget alert settings (family_admin / root_admin can change them)
$alert_settings = BudgetAlertHelper::settings($pdo, (int) $tenant_id);
$can_edit_alerts = in_array($_SESSION['role'] ?? '', ['family_admin', 'root_admin'], true);

Layout::header();
Layout::sidebar();
?>

<div class="container-fluid py-4">
    <!-- Header Section -->
    <div class="row mb-4 align-items-center justify-content-between g-3">
        <div class="col-md-6">
            <h2 class="fw-bold mb-1 text-dark">🎯 Configure Budgets</h2>
            <p class="text-muted mb-0">Define target boundaries for automated expenditure analytics</p>
        </div>
        <div class="col-md-6">
            <form class="d-flex gap-2 justify-content-md-end" method="GET">
                <select name="month" class="form-select rounded-pill px-3" style="max-width: 140px; border: 1px solid rgba(0,0,0,0.1);">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?php echo $m; ?>" <?php echo $month == $m ? 'selected' : ''; ?>>
                            <?php echo date('F', mktime(0, 0, 0, $m, 1)); ?>
                        </option>
                    <?php endfor; ?>
                </select>
                <select name="year" class="form-select rounded-pill px-3" style="max-width: 120px; border: 1px solid rgba(0,0,0,0.1);">
                    <?php foreach ($year_options as $y): ?>
                        <option value="<?php echo $y; ?>" <?php echo $year == $y ? 'selected' : ''; ?>>
                            <?php echo $y; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary rounded-pill px-4 shadow-sm">
                    Filter <i class="fa-solid fa-arrow-right ms-1"></i>
                </button>
            </form>
        </div>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="glass-panel-premium shadow-sm border-0 rounded-4 overflow-hidden mb-4 p-0">
                <?php if ($auto_carried): ?>
                    <div class="alert alert-info mb-0 rounded-0 border-0 py-3 px-4 d-flex align-items-center">
                        <i class="fa-solid fa-circle-info me-2 fa-lg text-info"></i>
                        <span>No targets found for <strong><?php echo date('F Y', mktime(0, 0, 0, $month, 1, $year)); ?></strong>. Carried forward values from last active period.</span>
                    </div>
                <?php endif; ?>
                
                <div class="p-4 border-bottom border-light bg-light bg-opacity-50 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0 fw-bold text-dark">
                        Targets for <?php echo date('F Y', mktime(0, 0, 0, $month, 1, $year)); ?>
                    </h5>
                    <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3 shadow-sm hover-lift" data-onclick="copyLastMonth">
                        <i class="fa-solid fa-copy me-1"></i> Pre-fill Last Month
                    </button>
                </div>
                
                <div class="p-4">
                    <form action="budget_actions.php" method="POST">
                        <input type="hidden" name="action" value="save_budgets">
                        <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                        <input type="hidden" name="month" value="<?php echo $month; ?>">
                        <input type="hidden" name="year" value="<?php echo $year; ?>">

                        <div class="table-responsive">
                            <table class="table table-borderless align-middle">
                                <thead>
                                    <tr class="text-muted small text-uppercase" style="border-bottom: 1px solid rgba(0,0,0,0.05);">
                                        <th class="pb-3">Category</th>
                                        <th class="pb-3" style="width: 280px;">Monthly limit</th>
                                        <?php if ($can_rollover): ?>
                                            <th class="pb-3">Carry unused amount to next month</th>
                                        <?php endif; ?>
                                        <th class="pb-3 text-end">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $cat => $cat_label): ?>
                                        <tr style="border-bottom: 1px solid rgba(0,0,0,0.03);">
                                            <td class="py-3">
                                                <div class="d-flex align-items-center">
                                                    <div class="category-icon me-3 rounded-circle d-flex align-items-center justify-content-center"
                                                         style="width: 42px; height: 42px; background: rgba(var(--primary-rgb, 99, 102, 241), 0.06); color: var(--primary-color);">
                                                        <i class="fa-solid <?php
                                                        echo match ($cat) {
                                                            'Grocery' => 'fa-cart-shopping',
                                                            'Food' => 'fa-utensils',
                                                            'Medical' => 'fa-heart-pulse',
                                                            'Shopping' => 'fa-bag-shopping',
                                                            'Utilities' => 'fa-bolt',
                                                            'Transport' => 'fa-car',
                                                            'Travel' => 'fa-plane',
                                                            'Entertainment' => 'fa-clapperboard',
                                                            'Education' => 'fa-graduation-cap',
                                                            default => 'fa-tag'
                                                        };
                                                        ?>"></i>
                                                    </div>
                                                    <span class="fw-bold text-dark-emphasis">
                                                        <?php echo Html::e($cat_label); ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="input-group">
                                                    <span class="input-group-text bg-light text-muted border-end-0" style="border-top-left-radius: 12px; border-bottom-left-radius: 12px;">AED</span>
                                                    <input type="number" step="0.01" name="budgets[<?php echo Html::e($cat); ?>]"
                                                           class="form-control bg-white" placeholder="0.00" style="border-top-right-radius: 12px; border-bottom-right-radius: 12px;"
                                                           value="<?php echo Html::e($existing_budgets[$cat]['amount'] ?? ''); ?>">
                                                </div>
                                                <?php if (isset($carried_over[$cat])): ?>
                                                    <div class="form-text">
                                                        <span class="blur-sensitive">+AED <?php echo number_format($carried_over[$cat], 2); ?></span> carried over<?php echo $carry_is_final ? '' : ' so far'; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <?php if ($can_rollover): ?>
                                                <td>
                                                    <div class="form-check form-switch mb-0">
                                                        <input class="form-check-input" type="checkbox" role="switch" name="rollover[<?php echo Html::e($cat); ?>]" value="1"
                                                            aria-label="Carry unused <?php echo Html::e($cat_label); ?> amount to next month"
                                                            <?php echo !empty($existing_budgets[$cat]['rollover']) ? 'checked' : ''; ?>>
                                                    </div>
                                                </td>
                                            <?php endif; ?>
                                            <td class="text-end">
                                                <?php if (isset($existing_budgets[$cat]) && $unsaved): ?>
                                                    <span class="badge bg-warning-subtle text-warning px-2 py-1 rounded-pill fw-bold">
                                                        <i class="fa-solid fa-pen me-1"></i> Not saved yet
                                                    </span>
                                                <?php elseif (isset($existing_budgets[$cat])): ?>
                                                    <span class="badge bg-success-subtle text-success px-2 py-1 rounded-pill fw-bold">
                                                        <i class="fa-solid fa-check me-1"></i> Active
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-muted px-2 py-1 rounded-pill">
                                                        Not Configured
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($can_rollover): ?>
                            <p class="text-muted small mt-3 mb-0">
                                With the switch on, what is left of a category's budget at the end of <?php echo date('F', mktime(0, 0, 0, $month, 1, $year)); ?> is added to the next month's budget for that category.
                                Overspending is not carried. The next month needs its own budget for the category, and amounts carry for up to <?php echo BudgetHelper::MAX_MONTHS_BACK; ?> months.
                            </p>
                        <?php endif; ?>

                        <div class="mt-4 pt-3 border-top d-flex flex-wrap gap-2 justify-content-between align-items-center">
                            <a href="budget.php" class="btn btn-light rounded-pill px-4 hover-lift">Cancel</a>
                            <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm hover-lift">
                                Save Configuration <i class="fa-solid fa-floppy-disk ms-2"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Budget alerts -->
            <div id="alerts" class="glass-panel-premium shadow-sm border-0 rounded-4 overflow-hidden mb-4 p-0">
                <div class="p-4 border-bottom border-light bg-light bg-opacity-50 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h5 class="mb-1 fw-bold text-dark"><i class="fa-solid fa-bell me-2 text-primary"></i>Budget Alerts</h5>
                        <p class="text-muted small mb-0">Email the family when a category reaches its warning or over-budget threshold (once per category per month).</p>
                    </div>
                    <?php if ($alert_settings['enabled']): ?>
                        <span class="badge bg-success-subtle text-success px-3 py-2 rounded-pill fw-bold"><i class="fa-solid fa-bell me-1"></i> On</span>
                    <?php else: ?>
                        <span class="badge bg-light text-muted px-3 py-2 rounded-pill fw-bold"><i class="fa-solid fa-bell-slash me-1"></i> Off</span>
                    <?php endif; ?>
                </div>

                <div class="p-4">
                    <?php if ($can_edit_alerts): ?>
                        <form action="budget_actions.php" method="POST" id="alertSettingsForm">
                            <input type="hidden" name="action" value="save_alert_settings">
                            <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">

                            <div class="row g-4">
                                <div class="col-md-6">
                                    <div class="form-check form-switch mb-3">
                                        <input class="form-check-input" type="checkbox" role="switch" id="alertEnabled" name="enabled" value="1" <?php echo $alert_settings['enabled'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-semibold" for="alertEnabled">Send budget alert emails</label>
                                    </div>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" role="switch" id="alertInstant" name="instant" value="1" <?php echo $alert_settings['instant'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-semibold" for="alertInstant">Instant alerts</label>
                                        <div class="form-text">Send as soon as an expense crosses a threshold. When off, alerts go out with the daily 9 AM check.</div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label for="warnPct" class="form-label small fw-semibold text-muted text-uppercase">Warn at</label>
                                    <div class="input-group mb-3">
                                        <input type="number" class="form-control" id="warnPct" name="warn_pct" required
                                               min="<?php echo BudgetAlertHelper::WARN_MIN; ?>" max="<?php echo BudgetAlertHelper::WARN_MAX; ?>" step="1"
                                               value="<?php echo (int) $alert_settings['warn_pct']; ?>" data-oninput="checkAlertThresholds">
                                        <span class="input-group-text">% of budget</span>
                                    </div>
                                    <label for="overPct" class="form-label small fw-semibold text-muted text-uppercase">Over budget at</label>
                                    <div class="input-group">
                                        <input type="number" class="form-control" id="overPct" name="over_pct" required
                                               min="<?php echo BudgetAlertHelper::OVER_MIN; ?>" max="<?php echo BudgetAlertHelper::OVER_MAX; ?>" step="1"
                                               value="<?php echo (int) $alert_settings['over_pct']; ?>" data-oninput="checkAlertThresholds">
                                        <span class="input-group-text">% of budget</span>
                                    </div>
                                    <div class="form-text">Warning: <?php echo BudgetAlertHelper::WARN_MIN; ?>–<?php echo BudgetAlertHelper::WARN_MAX; ?>%. Over budget: <?php echo BudgetAlertHelper::OVER_MIN; ?>–<?php echo BudgetAlertHelper::OVER_MAX; ?>%, and higher than the warning.</div>
                                </div>
                            </div>

                            <div class="mt-4 pt-3 border-top d-flex justify-content-end">
                                <button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm hover-lift">
                                    Save Alerts <i class="fa-solid fa-floppy-disk ms-2"></i>
                                </button>
                            </div>
                        </form>
                    <?php else: ?>
                        <p class="mb-2">
                            Alerts are <strong><?php echo $alert_settings['enabled'] ? 'on' : 'off'; ?></strong><?php if ($alert_settings['enabled']): ?>:
                            warning at <strong><?php echo (int) $alert_settings['warn_pct']; ?>%</strong>,
                            over budget at <strong><?php echo (int) $alert_settings['over_pct']; ?>%</strong>,
                            instant alerts <strong><?php echo $alert_settings['instant'] ? 'on' : 'off'; ?></strong><?php endif; ?>.
                        </p>
                        <p class="text-muted small mb-0"><i class="fa-solid fa-lock me-1"></i> Only the family admin can change alert settings.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    function copyLastMonth() {
        if (confirm('This will pre-fill values from the previous month. The form will still save to <?php echo date('F Y', mktime(0,0,0,$month,1,$year)); ?>. Continue?')) {
            const copyMonth = <?php echo $month == 1 ? 12 : $month - 1; ?>;
            const copyYear  = <?php echo $month == 1 ? $year - 1 : $year; ?>;
            window.location.href = `manage_budgets.php?month=<?php echo $month; ?>&year=<?php echo $year; ?>&copy_month=${copyMonth}&copy_year=${copyYear}`;
        }
    }

    // Budget alerts: the warning threshold must stay below the over-budget threshold.
    function checkAlertThresholds() {
        const warn = document.getElementById('warnPct');
        const over = document.getElementById('overPct');
        if (!warn || !over) return;
        const w = parseInt(warn.value, 10);
        const o = parseInt(over.value, 10);
        over.setCustomValidity(!isNaN(w) && !isNaN(o) && w >= o ? 'Must be higher than the warning threshold.' : '');
    }
</script>

<?php Layout::footer(); ?>
