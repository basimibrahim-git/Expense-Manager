<?php
$page_title = "Monthly Income";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;
use App\Helpers\Layout;
use App\Helpers\Html;
use App\Helpers\ExchangeRateHelper;
use App\Helpers\Flash;
use App\Helpers\Categories;

Bootstrap::init();

$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');


// Handle Bulk Category Change (before any output so the redirect works)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_change_category') {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    // Permission Check
    if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
        Flash::redirect("monthly_income.php?month=$month&year=$year", 'error', 'Unauthorized: Read-only access');
    }

    $ids = array_slice(array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))), 0, 500);
    $new_category = (string) ($_POST['new_category'] ?? '');

    if (!empty($ids) && Categories::isIncome($new_category)) {
        $ids_placeholder = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE income SET category = ? WHERE id IN ($ids_placeholder) AND tenant_id = ?");
        $stmt->execute(array_merge([$new_category], $ids, [$_SESSION['tenant_id']]));

        AuditHelper::log($pdo, 'bulk_income_edit', "Changed category for " . count($ids) . " items to $new_category");
        Flash::redirect("monthly_income.php?month=$month&year=$year", 'success', 'Bulk update successful');
    }
    Flash::redirect("monthly_income.php?month=$month&year=$year", 'error', 'Nothing to update');
}

// Fetch Records
$stmt = $pdo->prepare("SELECT id, description AS source, category, amount, COALESCE(currency, 'AED') AS currency, income_date FROM income WHERE tenant_id = ? AND MONTH(income_date) = ? AND YEAR(income_date) = ? ORDER BY income_date DESC");
$stmt->execute([$_SESSION['tenant_id'], $month, $year]);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Income is stored in its entered currency; total it in AED
$rates = ['AED' => 1.0];
$total_income = 0;
foreach ($records as $record) {
    $cur = strtoupper($record['currency']);
    $rates[$cur] = $rates[$cur] ?? ExchangeRateHelper::getRate($cur, 'AED', $pdo);
    $total_income += (float) $record['amount'] * $rates[$cur];
}

// Previous/next month for the header arrows, kept inside the years the page accepts
$can_edit = ($_SESSION['permission'] ?? 'edit') !== 'read_only';
$month_ts = mktime(0, 0, 0, $month, 1, $year);
$prev_ts = ($month === 1 && $year === 2000) ? null : mktime(0, 0, 0, $month - 1, 1, $year);
$next_ts = ($month === 12 && $year === 2100) ? null : mktime(0, 0, 0, $month + 1, 1, $year);

// Years for the filter: last year to next year, years that have income, and the selected year
$stmt = $pdo->prepare("SELECT DISTINCT YEAR(income_date) FROM income WHERE tenant_id = ?");
$stmt->execute([$_SESSION['tenant_id']]);
$this_year = (int) date('Y');
$year_options = array_unique(array_merge([$this_year - 1, $this_year, $this_year + 1, $year], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
sort($year_options);

Layout::header();
Layout::sidebar();
?>
<link rel="stylesheet" href="assets/css/income.css?v=<?php echo (int) @filemtime(__DIR__ . '/assets/css/income.css'); ?>">

<!-- Premium Header Banner -->
<div class="row mb-4">
    <div class="col-12">
        <div class="gradient-card-success p-4 rounded-4 hover-lift position-relative overflow-hidden shadow-sm" style="border-radius: 16px;">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <a href="income.php?year=<?php echo $year; ?>" class="text-decoration-none text-white-50 small mb-1 d-inline-block">
                        <i class="fa-solid fa-arrow-left"></i> Back to Yearly Map
                    </a>
                    <h1 class="h2 fw-bold text-white mb-0"><?php echo date('F Y', $month_ts); ?> Deposits</h1>
                    <p class="text-white-50 mb-0">Overview of income streams, salary deposits, and investments.</p>
                </div>
                <div class="income-month-nav">
                    <?php if ($prev_ts): ?>
                        <a href="?month=<?php echo date('n', $prev_ts); ?>&amp;year=<?php echo date('Y', $prev_ts); ?>" class="income-nav-prev btn btn-light btn-icon rounded-circle"
                            aria-label="Previous month, <?php echo date('F Y', $prev_ts); ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a>
                    <?php endif; ?>
                    <form class="income-nav-form" method="GET">
                        <select name="month" class="form-select form-select-sm rounded-pill ps-3" aria-label="Month">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <option value="<?php echo $m; ?>" <?php echo $month == $m ? 'selected' : ''; ?>>
                                    <?php echo date('F', mktime(0, 0, 0, $m, 1)); ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                        <select name="year" class="form-select form-select-sm rounded-pill ps-3" aria-label="Year">
                            <?php foreach ($year_options as $y): ?>
                                <option value="<?php echo $y; ?>" <?php echo $year == $y ? 'selected' : ''; ?>>
                                    <?php echo $y; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-sm btn-light rounded-pill px-3" aria-label="Go to the chosen month">Go</button>
                    </form>
                    <?php if ($next_ts): ?>
                        <a href="?month=<?php echo date('n', $next_ts); ?>&amp;year=<?php echo date('Y', $next_ts); ?>" class="income-nav-next btn btn-light btn-icon rounded-circle"
                            aria-label="Next month, <?php echo date('F Y', $next_ts); ?>"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
                    <?php endif; ?>
                    <?php if ($can_edit): ?>
                        <a href="add_income.php?month=<?php echo $month; ?>&amp;year=<?php echo $year; ?>" class="income-nav-add btn btn-light text-success fw-bold rounded-pill px-3 shadow-sm">
                            <i class="fa-solid fa-plus me-1"></i> Add
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-md-4">
        <div class="glass-panel-premium p-4 h-100 position-relative overflow-hidden" style="border-left: 5px solid var(--success-color);">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Total Monthly Revenue</h6>
            <h2 class="fw-bold text-success mb-0">
                <small style="font-size: 0.6em">AED</small>
                <span class="blur-sensitive"><?php echo number_format($total_income, 2); ?></span>
            </h2>
            <p class="text-muted small mb-0 mt-2">Sum of all active cash inflows.</p>
        </div>
    </div>
</div>

<?php if (empty($records)): ?>
<div class="glass-panel-premium text-center py-5 px-3">
    <i class="fa-solid fa-money-bill-trend-up fa-3x mb-3 d-block text-muted opacity-25" aria-hidden="true"></i>
    <p class="text-muted mb-0">No income entries logged for this month.</p>
    <?php if ($can_edit): ?>
        <a href="add_income.php?month=<?php echo $month; ?>&amp;year=<?php echo $year; ?>" class="btn btn-success rounded-pill px-4 mt-3">
            <i class="fa-solid fa-plus me-1" aria-hidden="true"></i> Add income
        </a>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="glass-panel-premium overflow-hidden border-0 shadow-sm">
    <form id="bulkActionForm" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
        <input type="hidden" name="action" value="bulk_change_category">
        <input type="hidden" name="new_category" id="bulkCategoryInput">

        <div class="table-responsive">
            <table class="income-table table table-hover align-middle mb-0" aria-label="Income for <?php echo date('F Y', $month_ts); ?>">
                <thead>
                    <tr>
                        <?php if ($can_edit): ?>
                            <th scope="col" class="income-cell-check ps-4 py-3">
                                <input type="checkbox" class="form-check-input" id="selectAll" aria-label="Select all income entries">
                                <label for="selectAll" class="income-select-all" aria-hidden="true">Select all</label>
                            </th>
                        <?php endif; ?>
                        <th scope="col" class="py-3<?php echo $can_edit ? '' : ' ps-4'; ?>">Source</th>
                        <th scope="col">Category</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Received On</th>
                        <th scope="col" class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                        <?php foreach ($records as $record): ?>
                            <tr class="hover-lift-row<?php echo $can_edit ? '' : ' income-row-readonly'; ?>">
                                <?php if ($can_edit): ?>
                                    <td class="income-cell-check ps-4">
                                        <input type="checkbox" name="ids[]" value="<?php echo (int) $record['id']; ?>" class="form-check-input row-checkbox"
                                            aria-label="<?php echo Html::e('Select ' . $record['source']); ?>">
                                    </td>
                                <?php endif; ?>
                                <td class="income-cell-source fw-bold text-body<?php echo $can_edit ? '' : ' ps-4'; ?>">
                                    <?php echo htmlspecialchars($record['source']); ?>
                                </td>
                                <td class="income-cell-category">
                                    <?php
                                    $badge_style = "bg-primary-subtle text-primary";
                                    if (stripos($record['category'], 'salary') !== false) $badge_style = "bg-success-subtle text-success";
                                    if (stripos($record['category'], 'bonus') !== false) $badge_style = "bg-warning-subtle text-warning";
                                    if (stripos($record['category'], 'investment') !== false) $badge_style = "bg-info-subtle text-info";
                                    if (stripos($record['category'], 'freelance') !== false) $badge_style = "bg-secondary-subtle text-secondary";
                                    ?>
                                    <span class="badge rounded-pill <?php echo $badge_style; ?> px-3 py-2 fw-semibold">
                                        <?php echo htmlspecialchars($record['category'] ?? 'General'); ?>
                                    </span>
                                </td>
                                <td class="income-cell-amount fw-bold text-success">
                                    <span><?php echo Html::e($record['currency']); ?></span>
                                    <span class="blur-sensitive"><?php echo number_format($record['amount'], 2); ?></span>
                                    <?php if (strtoupper($record['currency']) !== 'AED'): ?>
                                        <div class="small text-muted fw-normal" style="font-size: 0.75em;">
                                            (≈ AED <span class="blur-sensitive"><?php echo number_format((float) $record['amount'] * $rates[strtoupper($record['currency'])], 2); ?></span>)
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="income-cell-date text-muted small">
                                    <?php echo date('d M Y', strtotime($record['income_date'])); ?>
                                </td>
                                <td class="income-cell-actions text-end pe-4">
                                    <?php if ($can_edit): ?>
                                        <div class="d-inline-flex">
                                            <a href="edit_income.php?id=<?php echo (int) $record['id']; ?>" class="btn btn-sm btn-link btn-icon text-muted" aria-label="<?php echo Html::e('Edit ' . $record['source']); ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
                                            <button type="button" class="btn btn-sm btn-link btn-icon text-danger" aria-label="<?php echo Html::e('Delete ' . $record['source']); ?>" data-onclick="confirmDelete" data-args="<?php echo Html::args((int) $record['id'], $record['source']); ?>">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <i class="fa-solid fa-lock text-muted small" role="img" aria-label="Read only" title="Read Only"></i>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </form>
</div>
<?php endif; ?>

<!-- Bulk Action Floating Bar -->
<?php if ($can_edit): ?>
    <div id="bulkActionBar" role="region" aria-label="Actions for selected income" class="income-bulk-bar position-fixed bottom-0 start-50 translate-middle-x mb-4 shadow-lg glass-panel-premium p-3 d-none animate__animated animate__fadeInUp" style="z-index: 1050;">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 gap-md-4 px-2">
            <div>
                <span id="selectedCount" class="badge bg-success rounded-pill me-2">0</span>
                <span class="fw-bold small">Selected</span>
            </div>
            <div class="d-flex gap-2">
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-success dropdown-toggle rounded-pill" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        Change Category
                    </button>
                    <ul class="dropdown-menu border-0 shadow">
                        <?php foreach (Categories::INCOME as $bulk_cat => $bulk_label): ?>
                            <li><button class="dropdown-item" type="button" data-onclick="submitBulkChange" data-args="<?php echo Html::args($bulk_cat); ?>"><?php echo Html::e($bulk_label); ?></button></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <button type="button" class="btn btn-sm btn-light rounded-pill px-3" data-onclick="clearSelection">Cancel</button>
            </div>
        </div>
    </div>
<?php endif; ?>

<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    const selectAll = document.getElementById('selectAll');
    const checkboxes = document.querySelectorAll('.row-checkbox');
    const bulkActionBar = document.getElementById('bulkActionBar');
    const selectedCount = document.getElementById('selectedCount');
    const bulkCategoryInput = document.getElementById('bulkCategoryInput');
    const bulkActionForm = document.getElementById('bulkActionForm');

    function updateBulkBar() {
        if (!bulkActionBar) return; // read-only view has no bulk bar
        const checkedCount = document.querySelectorAll('.row-checkbox:checked').length;
        document.body.classList.toggle('bulk-bar-open', checkedCount > 0);
        if (checkedCount > 0) {
            bulkActionBar.classList.remove('d-none');
            selectedCount.textContent = checkedCount;
        } else {
            bulkActionBar.classList.add('d-none');
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', () => {
            checkboxes.forEach(cb => cb.checked = selectAll.checked);
            updateBulkBar();
        });
    }

    checkboxes.forEach(cb => {
        cb.addEventListener('change', updateBulkBar);
    });
    updateBulkBar(); // the browser may restore ticked boxes on reload

    function clearSelection() {
        checkboxes.forEach(cb => cb.checked = false);
        if (selectAll) selectAll.checked = false;
        updateBulkBar();
    }

    // The shared dialog from assets/js/app.js, or the browser's own when that file did not load
    function askFirst(message, buttonLabel, onConfirm) {
        if (typeof window.askConfirm === 'function') {
            window.askConfirm(message, buttonLabel, onConfirm);
        } else if (window.confirm(message)) {
            onConfirm();
        }
    }

    function submitBulkChange(category) {
        const count = document.querySelectorAll('.row-checkbox:checked').length;
        if (count === 0) return;
        askFirst(`Change category to "${category}" for ${count} selected ${count === 1 ? 'entry' : 'entries'}?`, 'Change', function () {
            bulkCategoryInput.value = category;
            bulkActionForm.submit();
        });
    }

    function confirmDelete(id, source) {
        askFirst(`Are you sure you want to delete income from "${source}"? This cannot be undone.`, 'Delete', function () {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteForm').submit();
        });
    }
</script>

<form id="deleteForm" action="income_actions.php" method="POST" class="d-none">
    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
    <input type="hidden" name="action" value="delete_income">
    <input type="hidden" name="id" id="deleteId">
    <input type="hidden" name="month" value="<?php echo (int) $month; ?>">
    <input type="hidden" name="year" value="<?php echo (int) $year; ?>">
</form>

<?php Layout::footer(); ?>
