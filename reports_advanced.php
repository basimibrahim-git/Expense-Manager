<?php
$page_title = "Advanced Reports";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Layout;
use App\Helpers\Html;
use App\Helpers\CardCycleHelper;

Bootstrap::init();

Layout::header();
Layout::sidebar();

$user_id = $_SESSION['user_id'];
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
$prev_year = $year - 1;

// The current year is still running: compare it with the same period of the previous year
$is_ytd = $year === (int) date('Y');
$year_to = $is_ytd ? date('Y-m-d') : "$year-12-31";
$prev_year_to = $is_ytd ? CardCycleHelper::clampedDate($prev_year, (int) date('n'), (int) date('j')) : "$prev_year-12-31";

// Years for the filter: 2023 to now, years that have expenses, and the selected year
$stmt = $pdo->prepare("SELECT DISTINCT YEAR(expense_date) FROM expenses WHERE tenant_id = ?");
$stmt->execute([$_SESSION['tenant_id']]);
$year_options = array_unique(array_merge(range(2023, (int) date('Y')), [$year], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
rsort($year_options);

// 1. Fetch YoY Category Data
$stmt = $pdo->prepare("
    SELECT category,
           SUM(CASE WHEN expense_date BETWEEN ? AND ? THEN amount ELSE 0 END) as current_year,
           SUM(CASE WHEN expense_date BETWEEN ? AND ? THEN amount ELSE 0 END) as previous_year
    FROM expenses
    WHERE tenant_id = ?
    AND expense_date BETWEEN ? AND ?
    GROUP BY category
    ORDER BY current_year DESC
");
$stmt->execute(["$year-01-01", $year_to, "$prev_year-01-01", $prev_year_to, $_SESSION['tenant_id'], "$prev_year-01-01", $year_to]);
$yoy_data = $stmt->fetchAll(PDO::FETCH_ASSOC);
// Leave out categories without spending in either period (e.g. only later in the previous year)
$yoy_data = array_values(array_filter($yoy_data, fn($r) => $r['current_year'] != 0 || $r['previous_year'] != 0));

// 2. Heatmap Data: spending by Day of Week (1-7) vs Month (1-12) for the selected year
$stmt = $pdo->prepare("
    SELECT DAYOFWEEK(expense_date) as dow,
           MONTH(expense_date) as month,
           SUM(amount) as total
    FROM expenses
    WHERE tenant_id = ? AND YEAR(expense_date) = ?
    GROUP BY dow, month
");
$stmt->execute([$_SESSION['tenant_id'], $year]);
$heatmap_month_dow = $stmt->fetchAll(PDO::FETCH_ASSOC);

$heatmap_data = [];
$max_val = 0;
foreach ($heatmap_month_dow as $row) {
    $heatmap_data[$row['month']][$row['dow']] = $row['total'];
    if ($row['total'] > $max_val) {
        $max_val = $row['total'];
    }

}
?>

<div class="d-flex flex-wrap gap-3 justify-content-between align-items-center mb-5">
    <div>
        <h1 class="h3 fw-bold mb-1">Advanced Reporting</h1>
        <p class="text-muted mb-0">Deep dive into your financial habits</p>
    </div>
    <div class="dropdown">
        <button class="btn btn-white shadow-sm dropdown-toggle fw-bold" type="button" data-bs-toggle="dropdown">
            Year:
            <?php echo $year; ?>
        </button>
        <ul class="dropdown-menu border-0 shadow">
            <?php foreach ($year_options as $i): ?>
                <li><a class="dropdown-item" href="?year=<?php echo $i; ?>">
                        <?php echo $i; ?>
                    </a></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>

<!-- YoY Summary Cards -->
<div class="row g-4 mb-5">
    <div class="col-md-6">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-3">Year-on-Year Growth</h6>
            <canvas id="yoyChart" role="img" aria-label="Spending by category, <?php echo (int) $prev_year; ?> and <?php echo (int) $year; ?>" style="max-height: 300px;"></canvas>
        </div>
    </div>
    <div class="col-md-6">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-3">Spending Intensity (Heatmap)</h6>
            <div class="table-responsive">
                <table class="table table-sm table-borderless text-center mb-0" style="font-size: 0.75rem;">
                    <thead>
                        <tr>
                            <th><span class="visually-hidden">Month</span></th>
                            <th>Sun</th>
                            <th>Mon</th>
                            <th>Tue</th>
                            <th>Wed</th>
                            <th>Thu</th>
                            <th>Fri</th>
                            <th>Sat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $weekdays = [1 => 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                        for ($m = 1; $m <= 12; $m++): ?>
                            <tr>
                                <th scope="row" class="fw-bold text-muted text-start">
                                    <?php echo $months[$m - 1]; ?>
                                </th>
                                <?php for ($d = 1; $d <= 7; $d++):
                                    $val = $heatmap_data[$m][$d] ?? 0;
                                    $opacity = ($max_val > 0) ? max(0, min(1, $val / $max_val)) : 0; // refunds can make a total negative
                                    $color = $val > 0 ? "rgba(220, 53, 69, $opacity)" : "var(--bs-tertiary-bg, #f8f9fa)";
                                    ?>
                                    <td style="background: <?php echo $color; ?>; width: 30px; height: 30px; border: 2px solid var(--bs-border-color, #dee2e6);"
                                        class="heat-cell" data-label="<?php echo $months[$m - 1] . ', ' . $weekdays[$d]; ?>">
                                        <span class="visually-hidden heat-amount">AED <?php echo number_format($val); ?></span>
                                    </td>
                                <?php endfor; ?>
                            </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>
            <div class="d-flex justify-content-between x-small text-muted mt-2">
                <span>Less Intensity</span>
                <span>Higher Intensity</span>
            </div>
        </div>
    </div>
</div>

<!-- Category YoY Table -->
<div class="glass-panel p-4 mb-5">
    <h5 class="fw-bold mb-4">Category Analysis (
        <?php echo $year; ?> vs
        <?php echo $prev_year; ?>)
    </h5>
    <?php if ($is_ytd): ?>
        <p class="text-muted small">Both years are counted from 1 January to the same day as <?php echo date('d M Y', strtotime($year_to)); ?>.</p>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead class="bg-light">
                <tr>
                    <th class="ps-1 ps-md-4">Category</th>
                    <th class="text-end d-none d-md-table-cell">
                        <?php echo $prev_year; ?>
                    </th>
                    <th class="text-end">
                        <?php echo $year; ?>
                    </th>
                    <th class="text-center d-none d-md-table-cell">Trend</th>
                    <th class="text-end pe-1 pe-md-4">Change</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($yoy_data as $row):
                    if ($row['current_year'] == 0 && $row['previous_year'] == 0) {
                        continue;
                    }
                    $diff = $row['current_year'] - $row['previous_year'];
                    // Without spending last year (or with more refunds than spending) there is no base for a percentage
                    $is_new = $row['previous_year'] == 0 && $diff > 0;
                    $pct = ($row['previous_year'] > 0) ? ($diff / $row['previous_year']) * 100 : ($is_new ? 100 : null);
                    $color = ($diff > 0) ? 'text-danger' : 'text-success';
                    $icon = ($diff > 0) ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down';
                    if ($is_new) {
                        $icon = 'fa-plus';
                    }

                    ?>
                    <tr>
                        <td class="ps-1 ps-md-4 fw-bold text-break">
                            <?php echo htmlspecialchars($row['category']); ?>
                        </td>
                        <td class="text-end text-muted text-nowrap d-none d-md-table-cell"><span class="blur-sensitive">AED
                            <?php echo number_format($row['previous_year'], 2); ?></span>
                        </td>
                        <td class="text-end fw-bold"><span class="blur-sensitive text-nowrap">AED
                            <?php echo number_format($row['current_year'], 2); ?></span>
                            <div class="d-md-none small fw-normal text-muted"><?php echo $prev_year; ?>: <span class="blur-sensitive text-nowrap">AED <?php echo number_format($row['previous_year'], 2); ?></span></div>
                        </td>
                        <td class="text-center d-none d-md-table-cell">
                            <i aria-hidden="true" class="fa-solid <?php echo $icon; ?> <?php echo $color; ?>"></i>
                        </td>
                        <td class="text-end pe-1 pe-md-4 fw-bold <?php echo $color; ?>">
                            <?php echo $pct === null ? 'n/a' : ($diff > 0 ? '+' : '') . number_format($pct, 1) . '%'; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    // Heatmap tooltips: the amount is left out while privacy mode is on
    document.querySelectorAll('.heat-cell').forEach(function (cell) {
        cell.addEventListener('mouseenter', function () {
            const hidden = document.body.classList.contains('privacy-mode');
            cell.title = cell.dataset.label + (hidden ? '' : ': ' + cell.querySelector('.heat-amount').textContent);
        });
    });

    const yoyCtx = document.getElementById('yoyChart').getContext('2d');
    new Chart(yoyCtx, {
        type: 'bar',
        data: {
            labels: <?php echo Html::json(array_column($yoy_data, 'category')); ?>,
            datasets: [
                {
                    label: '<?php echo (int) $prev_year; ?>',
                    data: <?php echo Html::json(array_column($yoy_data, 'previous_year')); ?>,
                    backgroundColor: 'rgba(108, 117, 125, 0.5)',
                    borderRadius: 4
                },
                {
                    label: '<?php echo (int) $year; ?>',
                    data: <?php echo Html::json(array_column($yoy_data, 'current_year')); ?>,
                    backgroundColor: 'rgba(13, 110, 253, 0.8)',
                    borderRadius: 4
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom' }
            },
            scales: {
                y: { beginAtZero: true, grid: { borderDash: [5, 5] } },
                x: { grid: { display: false } }
            }
        }
    });
</script>

<?php Layout::footer(); ?>

