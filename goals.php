<?php
$page_title = "Financial Goals";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;

Bootstrap::init();
use App\Helpers\AuditHelper;
use App\Helpers\SecurityHelper;
use App\Helpers\Html;
use App\Helpers\Flash;
use App\Helpers\Layout;
use App\Helpers\ReminderHelper;

$user_id = $_SESSION['user_id'];

const GOAL_MAX_AMOUNT = 99999999.99;

/** Parse an amount rounded to 2 decimals (may be negative), or null when it is not a number or too large. */
function goal_amount($raw): ?float
{
    $v = filter_var($raw, FILTER_VALIDATE_FLOAT);
    if ($v === false || abs($v) > GOAL_MAX_AMOUNT) {
        return null;
    }
    return round($v, 2);
}

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    // Permission Check
    if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
        Flash::redirect('goals.php', 'error', 'Unauthorized: Read-only access');
    }

    if ($_POST['action'] == 'add_goal') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $target = goal_amount($_POST['target_amount'] ?? null);
        $saved = goal_amount(($_POST['current_saved'] ?? '') === '' ? 0 : $_POST['current_saved']);
        $date = (string) ($_POST['target_date'] ?? '');
        $category = in_array($_POST['category'] ?? '', ['General', 'Travel', 'Automobile', 'Electronics', 'Emergency', 'Investments', 'Other'], true) ? $_POST['category'] : 'General';
        $d = DateTime::createFromFormat('!Y-m-d', $date);

        if ($name === '' || mb_strlen($name) > 100 || $target === null || $target <= 0 || $saved === null || $saved < 0 || !$d || $d->format('Y-m-d') !== $date) {
            Flash::redirect('goals.php', 'error', 'Please enter a name (up to 100 characters), a target amount (up to 99,999,999.99) and a valid target date.');
        }

        $stmt = $pdo->prepare("INSERT INTO sinking_funds (user_id, tenant_id, name, target_amount, current_saved, target_date, category) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $_SESSION['tenant_id'], $name, $target, $saved, $date, $category]);

        AuditHelper::log($pdo, 'add_goal', "Created Goal: $name (Target: $target AED)");
        Flash::redirect('goals.php', 'success', 'Goal created');
    } elseif ($_POST['action'] == 'add_funds') {
        $id = (int) ($_POST['goal_id'] ?? 0);
        $amount = goal_amount($_POST['amount'] ?? null);

        if ($id <= 0 || $amount === null || $amount == 0) {
            Flash::redirect('goals.php', 'error', 'Please enter a valid amount.');
        }

        // Goals are shared by the family (listed per tenant), so any editor in the tenant may update them
        // A withdrawal can only take what is saved: current_saved never goes below 0
        $stmt = $pdo->prepare("UPDATE sinking_funds SET current_saved = current_saved + ? WHERE id = ? AND tenant_id = ? AND current_saved + ? BETWEEN 0 AND 99999999.99");
        $stmt->execute([$amount, $id, $_SESSION['tenant_id'], $amount]);
        if ($stmt->rowCount() === 0) {
            Flash::redirect('goals.php', 'error', 'Goal not found, or the amount is more than is saved or allowed.');
        }

        if ($amount < 0) {
            AuditHelper::log($pdo, 'add_goal_funds', 'Withdrew ' . abs($amount) . " AED from Goal ID: $id");
            Flash::redirect('goals.php', 'success', 'Funds withdrawn');
        }
        AuditHelper::log($pdo, 'add_goal_funds', "Added $amount AED to Goal ID: $id");
        Flash::redirect('goals.php', 'success', 'Funds added');
    } elseif ($_POST['action'] == 'delete_goal') {
        $id = (int) ($_POST['goal_id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM sinking_funds WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$id, $_SESSION['tenant_id']]);

        AuditHelper::log($pdo, 'delete_goal', "Deleted Goal ID: $id");
        Flash::redirect('goals.php', 'success', 'Goal deleted');
    }
}

// Fetch Goals
$stmt = $pdo->prepare("SELECT * FROM sinking_funds WHERE tenant_id = ? ORDER BY target_date ASC");
$stmt->execute([$_SESSION['tenant_id']]);
$goals = $stmt->fetchAll(PDO::FETCH_ASSOC);

$total_saved = array_sum(array_column($goals, 'current_saved'));
$total_target = array_sum(array_column($goals, 'target_amount'));

Layout::header();
Layout::sidebar();
?>


<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">Financial Goals</h1>
        <p class="text-muted mb-0">Sinking Funds & Big Purchases</p>
    </div>
    <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
        <button class="btn btn-primary fw-bold" data-bs-toggle="modal" data-bs-target="#addGoalModal">
            <i class="fa-solid fa-plus me-2"></i> New Goal
        </button>
    <?php endif; ?>
</div>

<!-- Summary Row -->
<div class="row g-4 mb-5">
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Total Saved</h6>
            <h3 class="fw-bold text-success mb-0">AED <span class="blur-sensitive">
                    <?php echo number_format($total_saved, 2); ?>
                </span></h3>
        </div>
    </div>
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Total Target</h6>
            <h3 class="fw-bold text-primary mb-0">AED <span class="blur-sensitive">
                    <?php echo number_format($total_target, 2); ?>
                </span></h3>
        </div>
    </div>
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Active Goals</h6>
            <h3 class="fw-bold text-body mb-0">
                <?php echo count($goals); ?>
            </h3>
        </div>
    </div>
</div>

<!-- Goals Grid -->
<div class="row g-4">
    <?php if (empty($goals)): ?>
        <div class="col-12 text-center py-5">
            <i class="fa-solid fa-bullseye empty-state-icon"></i>
            <h5 class="fw-bold text-muted">No goals set yet</h5>
            <p class="text-muted mb-4">Start saving for that dream car, house, or vacation!</p>
            <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
                <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addGoalModal">Create
                    Goal</button>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php foreach ($goals as $goal): ?>
            <?php
            $pct = ($goal['target_amount'] > 0) ? ($goal['current_saved'] / $goal['target_amount']) * 100 : 0;
            $pct = min(100, $pct);

            // Days left
            $days_left = ReminderHelper::daysBetween(date('Y-m-d'), $goal['target_date']);
            $status_color = ($days_left < 30 && $pct < 100) ? 'text-danger' : 'text-muted';

            // Monthly contribution needed
            $needed = $goal['target_amount'] - $goal['current_saved'];
            $months_left = max(1, ceil($days_left / 30));
            $monthly_contrib = ($needed > 0) ? $needed / $months_left : 0;
            ?>
            <div class="col-md-6 col-xl-4">
                <div class="glass-panel p-4 h-100 position-relative">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="rounded-circle bg-primary-subtle p-3 text-primary">
                                <i class="fa-solid <?php echo htmlspecialchars($goal['icon'] ?? 'fa-bullseye'); ?> fa-lg"></i>
                            </div>
                            <div>
                                <h5 class="fw-bold mb-0">
                                    <?php echo htmlspecialchars($goal['name']); ?>
                                </h5>
                                <div class="small text-muted">
                                    <span
                                        class="badge bg-light text-body border me-1"><?php echo htmlspecialchars($goal['category'] ?? 'General'); ?></span>
                                    <?php echo $days_left > 0 ? $days_left . ($days_left === 1 ? ' day left' : ' days left') : ($days_left === 0 ? 'Due today' : 'Due Passed'); ?>
                                </div>
                            </div>
                        </div>
                        <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
                            <div class="dropdown">
                                <button type="button" class="btn btn-icon btn-link text-muted" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?php echo Html::e('Options for ' . $goal['name']); ?>">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end border-0 shadow">
                                    <li>
                                        <form method="POST"
                                            data-confirm="<?php echo Html::e('Delete goal: ' . $goal['name'] . ' (Target: AED ' . number_format($goal['target_amount'], 2) . ')?'); ?>">
                                            <input type="hidden" name="csrf_token"
                                                value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                            <input type="hidden" name="action" value="delete_goal">
                                            <input type="hidden" name="goal_id" value="<?php echo $goal['id']; ?>">
                                            <button type="submit" class="dropdown-item text-danger"><i
                                                    class="fa-solid fa-trash me-2"></i> Delete</button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        <?php else: ?>
                            <i class="fa-solid fa-lock text-muted small" title="Read Only"></i>
                        <?php endif; ?>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between small fw-bold mb-1">
                            <span class="text-primary">AED
                                <span class="blur-sensitive"><?php echo number_format($goal['current_saved'], 2); ?></span>
                            </span>
                            <span class="text-muted">of AED
                                <span class="blur-sensitive"><?php echo number_format($goal['target_amount'], 2); ?></span>
                            </span>
                        </div>
                        <div class="progress-wrapper">
                            <progress class="w-100" aria-label="<?php echo Html::e($goal['name'] . ' progress'); ?>" value="<?php echo $pct; ?>" max="100"></progress>
                        </div>
                    </div>

                    <?php if ($pct < 100): ?>
                        <div class="alert alert-light border-0 small mb-3 p-2 text-center text-muted">
                            <i class="fa-solid fa-piggy-bank me-1 text-success"></i> Save <b>AED
                                <span class="blur-sensitive"><?php echo number_format($monthly_contrib, 2); ?></span>/mo
                            </b> to hit goal
                        </div>

                    <?php else: ?>
                        <div class="alert alert-success border-0 small mb-3 text-center fw-bold">
                            <i class="fa-solid fa-check-circle me-1"></i> Goal Achieved!
                        </div>
                    <?php endif; ?>

                    <?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
                        <form method="POST" class="d-flex gap-2">
                            <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                            <input type="hidden" name="action" value="add_funds">
                            <input type="hidden" name="goal_id" value="<?php echo $goal['id']; ?>">
                            <input type="number" name="amount" step="0.01" class="form-control form-control-sm" placeholder="Add Amount"
                                aria-label="Amount to add, or a minus amount to withdraw" required>
                            <button type="submit" class="btn btn-sm btn-success px-3" title="Save amount" aria-label="<?php echo Html::e('Save amount for ' . $goal['name']); ?>"><i class="fa-solid fa-plus"></i></button>
                        </form>
                        <div class="form-text small">To withdraw, enter a minus amount, e.g. -50.</div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php if (($_SESSION['permission'] ?? 'edit') !== 'read_only'): ?>
<!-- Add Goal Modal -->
<div class="modal fade" id="addGoalModal" tabindex="-1" aria-labelledby="addGoalModalLabel">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-panel border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="addGoalModalLabel">New Financial Goal</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" value="add_goal">
                    <div class="mb-3">
                        <label for="goalName" class="form-label">Goal Name</label>
                        <input type="text" name="name" id="goalName" class="form-control" maxlength="100"
                            placeholder="e.g. New Car, Europe Trip..." required>
                    </div>
                    <div class="mb-3">
                        <label for="goalCategory" class="form-label">Category</label>
                        <select name="category" id="goalCategory" class="form-select">
                            <option value="General">General Savings</option>
                            <option value="Travel">Travel</option>
                            <option value="Automobile">Automobile</option>
                            <option value="Electronics">Electronics</option>
                            <option value="Emergency">Emergency Fund</option>
                            <option value="Investments">Investments</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label for="targetAmount" class="form-label">Target Amount</label>
                            <input type="number" step="0.01" min="0.01" max="99999999.99" name="target_amount" id="targetAmount" class="form-control"
                                placeholder="10000" required>
                        </div>
                        <div class="col-6">
                            <label for="currentSaved" class="form-label">Already Saved</label>
                            <input type="number" step="0.01" min="0" max="99999999.99" name="current_saved" id="currentSaved" class="form-control" value="0">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="targetDate" class="form-label">Target Date</label>
                        <input type="date" name="target_date" id="targetDate" class="form-control" required>
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary fw-bold py-2">Create Goal</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php Layout::footer(); ?>
