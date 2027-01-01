<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Html;
use App\Helpers\ExchangeRateHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized");
}

// Standalone page (no Layout::header), so send the same CSP as the rest of the app
$csp_nonce = base64_encode(random_bytes(16));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self' cdn.jsdelivr.net 'nonce-{$csp_nonce}'; style-src 'self' cdn.jsdelivr.net 'unsafe-inline'; font-src 'self' cdn.jsdelivr.net; img-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self';");

$tenant_id = $_SESSION['tenant_id'];
$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
$month_name = date("F", mktime(0, 0, 0, $month, 10));

// Same filters as monthly_expenses.php
$category_filter = filter_input(INPUT_GET, 'category') ?: null;
$payment_filter = filter_input(INPUT_GET, 'payment_method') ?: null;
$card_filter = filter_input(INPUT_GET, 'card_id', FILTER_VALIDATE_INT) ?: null;
$start_date = filter_input(INPUT_GET, 'start', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^\d{4}-\d{2}-\d{2}$/']]) ?: null;
$end_date = filter_input(INPUT_GET, 'end', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^\d{4}-\d{2}-\d{2}$/']]) ?: null;
$filter_query = array_filter([
    'category'       => $category_filter,
    'payment_method' => $payment_filter,
    'card_id'        => $card_filter,
    'start'          => $start_date,
    'end'            => $end_date,
], fn($v) => $v !== null && $v !== '');

$expense_where = "tenant_id = ? AND MONTH(expense_date) = ? AND YEAR(expense_date) = ?";
$expense_params = [$tenant_id, $month, $year];
$filter_labels = [];
if ($category_filter) {
    $expense_where .= " AND category = ?";
    $expense_params[] = $category_filter;
    $filter_labels[] = 'Category: ' . $category_filter;
}
if ($payment_filter) {
    $expense_where .= " AND payment_method = ?";
    $expense_params[] = $payment_filter;
    $filter_labels[] = 'Payment method: ' . $payment_filter;
}
if ($card_filter) {
    $expense_where .= " AND card_id = ?";
    $expense_params[] = $card_filter;
    $stmt = $pdo->prepare("SELECT bank_name, card_name FROM cards WHERE id = ? AND tenant_id = ?");
    $stmt->execute([$card_filter, $tenant_id]);
    $card = $stmt->fetch(PDO::FETCH_ASSOC);
    $filter_labels[] = 'Card: ' . ($card ? $card['bank_name'] . ' - ' . $card['card_name'] : 'Unknown');
}
if ($start_date) {
    $expense_where .= " AND expense_date >= ?";
    $expense_params[] = $start_date;
    $filter_labels[] = 'From: ' . date('d M Y', strtotime($start_date));
}
if ($end_date) {
    $expense_where .= " AND expense_date <= ?";
    $expense_params[] = $end_date;
    $filter_labels[] = 'To: ' . date('d M Y', strtotime($end_date));
}

// Fetch Data (income is stored in its entered currency; total it in AED)
$stmt = $pdo->prepare("SELECT COALESCE(currency, 'AED') AS currency, SUM(amount) AS total FROM income WHERE tenant_id = ? AND MONTH(income_date) = ? AND YEAR(income_date) = ? GROUP BY COALESCE(currency, 'AED')");
$stmt->execute([$tenant_id, $month, $year]);
$total_income = 0;
foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $cur => $sum) {
    $cur = strtoupper((string) $cur);
    $total_income += (float) $sum * ($cur === 'AED' ? 1.0 : ExchangeRateHelper::getRate($cur, 'AED', $pdo));
}

$stmt = $pdo->prepare("SELECT SUM(amount) FROM expenses WHERE $expense_where");
$stmt->execute($expense_params);
$total_expense = $stmt->fetchColumn() ?: 0;

$stmt = $pdo->prepare("SELECT expense_date, description, category, payment_method, amount FROM expenses WHERE $expense_where ORDER BY expense_date ASC");
$stmt->execute($expense_params);
$expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT category, SUM(amount) as total FROM expenses WHERE $expense_where GROUP BY category ORDER BY total DESC");
$stmt->execute($expense_params);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statement -
        <?php echo $month_name . ' ' . $year; ?>
    </title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', sans-serif;
            color: #333;
        }

        .statement-header {
            border-bottom: 3px solid #0d6efd;
            padding-bottom: 20px;
            margin-bottom: 30px;
        }

        .stat-box {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 20px;
        }

        /* Privacy mode hides amounts on screen only; the printed statement always shows them */
        @media screen {
            body.privacy-mode .blur-sensitive {
                color: transparent !important;
                text-shadow: 0 0 10px rgba(107, 114, 128, 0.5);
                user-select: none;
            }

            body.privacy-mode .blur-sensitive:hover {
                color: inherit !important;
                text-shadow: none;
            }
        }

        /* Phones: stack the boxes and hide the less important columns (screen only) */
        @media screen and (max-width: 767.98px) {
            .statement-row > .col-4,
            .statement-row > .col-6 {
                flex: 0 0 auto;
                width: 100%;
            }

            .hide-phone {
                display: none;
            }
        }

        @media screen and (min-width: 768px) {
            .only-phone {
                display: none;
            }
        }

        @media print {
            .only-phone {
                display: none;
            }

            .no-print {
                display: none;
            }

            body {
                padding: 20px;
            }

            .glass-panel {
                border: 1px solid #ddd !important;
            }
        }
    </style>
</head>

<body>
    <script nonce="<?php echo $csp_nonce; ?>">
        if (localStorage.getItem('privacyMode') === 'true') {
            document.body.classList.add('privacy-mode');
        }
    </script>
    <div class="container my-5">
        <div class="no-print mb-4">
            <button type="button" data-print class="btn btn-primary">Print to PDF</button>
            <a href="monthly_expenses.php?<?php echo Html::e(http_build_query(['month' => $month, 'year' => $year] + $filter_query)); ?>"
                class="btn btn-outline-secondary">Back</a>
        </div>

        <div class="statement-header d-flex justify-content-between align-items-end">
            <div>
                <h1 class="h3 fw-bold mb-1 text-primary">Monthly Statement</h1>
                <p class="text-muted mb-0">
                    <?php echo $month_name . ' ' . $year; ?> | User:
                    <?php echo Html::e($_SESSION['user_name'] ?? ''); ?>
                </p>
                <?php if ($filter_labels): ?>
                    <p class="text-muted small mb-0">Filtered by <?php echo Html::e(implode(' | ', $filter_labels)); ?></p>
                <?php endif; ?>
            </div>
            <div class="text-end text-muted small">
                Generated on
                <?php echo date('d M Y, H:i'); ?>
            </div>
        </div>

        <div class="row statement-row g-4 mb-5">
            <?php if (!$filter_labels): // income and savings cannot be compared with filtered expenses ?>
            <div class="col-4">
                <div class="stat-box">
                    <div class="small text-muted text-uppercase fw-bold mb-1">Total Income</div>
                    <div class="h3 fw-bold text-success mb-0 blur-sensitive">AED
                        <?php echo number_format($total_income, 2); ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="col-4">
                <div class="stat-box">
                    <div class="small text-muted text-uppercase fw-bold mb-1">Total Expenses</div>
                    <div class="h3 fw-bold text-danger mb-0 blur-sensitive">AED
                        <?php echo number_format($total_expense, 2); ?>
                    </div>
                </div>
            </div>
            <?php if (!$filter_labels): ?>
            <div class="col-4">
                <div class="stat-box">
                    <div class="small text-muted text-uppercase fw-bold mb-1">Net Savings</div>
                    <div class="h3 fw-bold text-primary mb-0 blur-sensitive">AED
                        <?php echo number_format($total_income - $total_expense, 2); ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="row statement-row mb-5">
            <div class="col-6">
                <h5 class="fw-bold mb-3">Spending by Category</h5>
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th class="text-end">Amount</th>
                            <th class="text-end">%</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        // Refunds can make a category total negative: shares are of the categories with spending, never below 0
                        $spent_total = array_sum(array_map(fn($c) => max(0, (float) $c['total']), $categories));
                        foreach ($categories as $cat):
                            $pct = ($spent_total > 0) ? (max(0, (float) $cat['total']) / $spent_total) * 100 : 0;
                            ?>
                            <tr>
                                <td>
                                    <?php echo htmlspecialchars($cat['category']); ?>
                                </td>
                                <td class="text-end blur-sensitive">AED
                                    <?php echo number_format($cat['total'], 2); ?>
                                </td>
                                <td class="text-end text-muted">
                                    <?php echo number_format($pct, 1); ?>%
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <h5 class="fw-bold mb-3">Transaction Detail</h5>
        <table class="table table-striped table-sm" style="font-size: 0.85rem;">
            <thead>
                <tr>
                    <th class="hide-phone">Date</th>
                    <th>Description</th>
                    <th class="hide-phone">Category</th>
                    <th class="hide-phone">Method</th>
                    <th class="text-end">Amount (AED)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($expenses as $e): ?>
                    <tr>
                        <td class="hide-phone text-nowrap">
                            <?php echo date('d M Y', strtotime($e['expense_date'])); ?>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($e['description']); ?>
                            <div class="only-phone small text-muted"><?php echo Html::e(date('d M Y', strtotime($e['expense_date'])) . ' · ' . $e['category'] . ' · ' . $e['payment_method']); ?></div>
                        </td>
                        <td class="hide-phone">
                            <?php echo htmlspecialchars($e['category']); ?>
                        </td>
                        <td class="hide-phone">
                            <?php echo Html::e($e['payment_method']); ?>
                        </td>
                        <td class="text-end fw-bold text-nowrap blur-sensitive">
                            <?php echo number_format($e['amount'], 2); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="mt-5 pt-5 text-center text-muted small border-top">
            This is a computer-generated report from Expense Manager.
        </div>
    </div>

    <script src="<?php echo Html::e(BASE_URL . 'assets/js/app.js?v=' . ($_ENV['APP_VERSION'] ?? '1.0.0')); ?>" nonce="<?php echo $csp_nonce; ?>"></script>
    <script nonce="<?php echo $csp_nonce; ?>">
        window.addEventListener('load', function () { window.print(); });
    </script>
</body>

</html>
