<?php
$page_title = "Dashboard";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\BudgetAlertHelper;
use App\Helpers\BudgetHelper;
use App\Helpers\CardCycleHelper;
use App\Helpers\DashboardData;
use App\Helpers\DashboardStats;
use App\Helpers\ExchangeRateHelper;
use App\Helpers\Html;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;
use App\Helpers\ZakathHelper;

Bootstrap::init();
Layout::header();
Layout::sidebar();

$tenant_id = (int) $_SESSION['tenant_id'];
$today     = date('Y-m-d');
$can_edit  = ($_SESSION['permission'] ?? 'edit') !== 'read_only';

// Everything is calculated in AED and converted only when it is printed
$currency = ($_SESSION['preferences']['base_currency'] ?? 'AED') === 'INR' ? 'INR' : 'AED';
$rate     = $currency === 'INR' ? ExchangeRateHelper::getRate('AED', 'INR', $pdo) : 1.0;

// HTML for an amount, hidden by the privacy button. $cents: show fils/paise when there are any.
$money = fn(float $aed, bool $cents = false): string =>
    '<span class="num blur-sensitive">' . $currency . ' ' . Html::e(DashboardData::format($aed * $rate, $currency, $cents)) . '</span>';
$number = fn(float $aed): string => Html::e(DashboardData::format($aed * $rate, $currency));
$day    = fn(string $date, string $format = 'j F'): string => date($format, strtotime($date));
$chart  = fn(float $aed): float => round($aed * $rate, 2);

// A part that fails (e.g. before its migration has been run) is left out instead of breaking the page
$optional = function (string $part, callable $load, $default) {
    try {
        return $load();
    } catch (Throwable $e) {
        error_log("Dashboard $part: " . $e->getMessage());
        return $default;
    }
};

$setup = DashboardData::setup($pdo, $tenant_id, $today);
// The figures below need spending, or at least a balance and income, to mean anything
$is_new = !$setup['has_expense'] && !($setup['has_balance'] && $setup['has_income']);

if (!$is_new) {
    // ── This month and the last six months ──
    $history     = DashboardData::history($pdo, $tenant_id, $today);
    $this_month  = $history['months'][count($history['months']) - 1];
    $income_now  = $this_month['income'];
    $expense_now = $this_month['spent'];
    $spent_pct   = $income_now > 0 ? max(0.0, $expense_now / $income_now * 100) : null;

    // ── Bank balances today and at the end of this month last year ──
    $last_year_month = DashboardData::monthStart($today, -12);
    $last_year_end   = DashboardData::monthEnd($last_year_month);
    $balances        = DashboardStats::balanceTotalsAed($pdo, $tenant_id, [$today, $last_year_end]);
    $bank_balance    = $balances[$today];
    $balance_growth  = $bank_balance - $balances[$last_year_end];

    // ── Cards ──
    $stmt = $pdo->prepare("SELECT id, card_name, card_type, limit_amount, cashback_struct FROM cards WHERE tenant_id = ?");
    $stmt->execute([$tenant_id]);
    $cards          = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $credit_cards   = array_filter($cards, fn($c) => strcasecmp((string) $c['card_type'], 'Credit') === 0);
    $credit_ids     = array_map('intval', array_column($credit_cards, 'id'));
    $credit_limit   = DashboardStats::sumMoney(array_column($credit_cards, 'limit_amount'));
    $card_debt      = DashboardData::cardDebt($pdo, $tenant_id, $today);
    $card_owed      = DashboardStats::sumMoney($card_debt);
    $card_cycles    = $optional('card cycles', fn() => CardCycleHelper::cycles($pdo, $tenant_id, $today), []);
    $card_tips      = count($cards) > 1 ? DashboardData::cardTips($cards, DashboardData::recentCardSpending($pdo, $tenant_id, $today)) : [];

    // ── Safe to spend ──
    $average = DashboardData::monthlyAverage($pdo, $tenant_id, $today);
    $safe    = DashboardData::safeToSpend(
        $bank_balance,
        $card_owed,
        max(0.0, $average['fixed'] - $history['fixed_paid']), // usual fixed costs that are not paid yet
        $income_now,
        DashboardData::goalContribution($pdo, $tenant_id, $today),
        $today
    );
    $is_short = $safe['safe'] < 0;

    // ── Bills and the balance forecast ──
    $subscriptions = $optional('subscriptions', fn() => DashboardData::subscriptions($pdo, $tenant_id, $today, $credit_ids), []);
    $instalments   = $optional('instalments', fn() => DashboardData::instalments($pdo, $tenant_id, $today, $credit_ids), []);
    $planned       = DashboardData::plannedExpenses($pdo, $tenant_id, $today, $credit_ids);
    $recurring     = DashboardData::recurringIncome($pdo, $tenant_id, $today);
    $to_pay        = DashboardData::toPay($card_cycles, $subscriptions, $instalments, $planned, $today);
    $to_pay_total  = DashboardStats::sumMoney(array_column($to_pay, 'amount'));
    $forecast      = DashboardData::forecast(
        $bank_balance,
        $recurring,
        DashboardData::plannedIncome($pdo, $tenant_id, $today, $recurring),
        $card_cycles,
        $card_debt,
        $subscriptions,
        $instalments,
        $planned,
        $today
    );
    $lowest = $forecast['points'][$forecast['lowest']];

    // ── Budgets ──
    $categories = DashboardData::categories($pdo, $tenant_id, $today);
    $budgets    = DashboardData::budgets(
        BudgetHelper::effective($pdo, $tenant_id, (int) date('n'), (int) date('Y')),
        $categories['now'],
        $categories['last_year'],
        BudgetAlertHelper::settings($pdo, $tenant_id)
    );

    // ── Zakath (from 60 days before it is due) and family split ──
    $hawl = $optional('zakath', fn() => ZakathHelper::hawl(ZakathHelper::settings($pdo, $tenant_id)['hawl_start_date'] ?? null), null);
    $show_hawl  = $hawl !== null && $hawl['days_left'] <= 60;
    $split      = $optional('family split', fn() => DashboardData::splitBalance($pdo, $tenant_id, (int) $_SESSION['user_id']), null);
    $show_split = $split !== null && abs($split) >= 0.01;

    $interest_due = DashboardStats::interestBalance($pdo, $tenant_id);
}

$hour     = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$last_year_label = date('M Y', strtotime(DashboardData::monthStart($today, -12)));
?>
<link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/dashboard.css?v=<?php echo (int) @filemtime(__DIR__ . '/assets/css/dashboard.css'); ?>">

<div class="dash">
<header class="dash-top">
    <div class="dash-title">
        <h1><?php echo date('F Y'); ?></h1>
        <p class="sub"><?php echo $greeting; ?>, <?php echo Html::e($_SESSION['user_name'] ?? 'there'); ?>. <?php echo date('l j F'); ?></p>
    </div>
    <button type="button" class="dash-icon" id="dashPrivacy" data-onclick="togglePrivacy" aria-label="Hide amounts" aria-pressed="false" title="Hide amounts"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
    <button type="button" class="dash-icon" id="dashTheme" data-onclick="toggleTheme" aria-label="Dark mode" aria-pressed="false" title="Dark mode"><i class="fa-solid fa-moon" aria-hidden="true"></i></button>
    <?php if ($can_edit): ?>
        <a href="add_expense.php" class="dash-btn dash-add"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add expense</a>
    <?php endif; ?>
</header>

<?php if ($is_new): ?>
    <?php
    $steps = [
        ['Create your family', 'Done', true, null, null],
        ['Add a bank balance', 'Used for safe to spend and the forecast', $setup['has_balance'], 'add_balance.php', 'Add'],
        ["Add this month's income", 'Mark your salary as recurring to see it ahead', $setup['has_income'], 'add_income.php', 'Add'],
        ['Set two or three budgets', 'Groceries and eating out are a good start', $setup['has_budget'], 'manage_budgets.php', 'Set'],
    ];
    $next_step = true; // the first open step gets the filled button
    ?>
    <section class="panel hero">
        <h2>Welcome. Let's set up your family's money</h2>
        <p>Three short steps, then this page shows what is safe to spend, what is due and where you are over budget.</p>
    </section>
    <section class="panel dash-gap">
        <div class="hd"><h2>Get started</h2><span class="sub"><?php echo count(array_filter(array_column($steps, 2))); ?> of <?php echo count($steps); ?> done</span></div>
        <ol class="steps">
            <?php foreach ($steps as $i => [$title, $hint, $done, $url, $action]): ?>
                <li class="<?php echo $done ? 'done' : ''; ?>">
                    <span class="n"><?php echo $done ? '<i class="fa-solid fa-check" aria-hidden="true"></i>' : $i + 1; ?></span>
                    <div><b><?php echo Html::e($title); ?></b><br><span class="sub"><?php echo $done ? 'Done' : Html::e($hint); ?></span></div>
                    <?php if (!$done && $can_edit): ?>
                        <a href="<?php echo $url; ?>" class="dash-btn sm<?php echo $next_step ? '' : ' line'; ?>" aria-label="<?php echo Html::e($title); ?>"><?php echo $action; ?></a>
                        <?php $next_step = false; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <p class="sub dash-note">
            <?php if ($can_edit): ?>
                The full dashboard appears once there is a balance and income, or a first expense.
                Optional: <a href="add_card.php">add a credit card</a> to get payment reminders.
            <?php else: ?>
                You have read-only access. Ask a family admin to add the first entries.
            <?php endif; ?>
        </p>
    </section>
<?php else: ?>

<div class="dash-grid">
    <!-- Safe to spend -->
    <section class="panel hero c7<?php echo $is_short ? ' short' : ''; ?>" aria-labelledby="dashSafe">
        <h2 id="dashSafe"><?php echo $is_short ? 'Short until ' : 'Safe to spend until '; ?><?php echo $day(DashboardData::monthEnd($today)); ?></h2>
        <p class="big blur-sensitive"><small><?php echo $currency; ?></small> <?php echo $number($safe['safe']); ?></p>
        <?php if ($is_short): ?>
            <p><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Your banks do not cover what is owed, still to pay and set aside this month.</p>
        <?php else: ?>
            <p>About <b><?php echo $money($safe['per_day']); ?></b> a day for <?php echo $safe['days'] === 1 ? 'today, the last day of the month' : 'the next ' . $safe['days'] . ' days'; ?>.</p>
        <?php endif; ?>
        <details>
            <summary>How this is worked out</summary>
            <dl>
                <dt>In your banks today</dt><dd class="num blur-sensitive"><?php echo $number($safe['balance']); ?></dd>
                <dt>Owed on credit cards</dt><dd class="num blur-sensitive"><?php echo $number(-$safe['cards']); ?></dd>
                <dt>Fixed costs still to come</dt><dd class="num blur-sensitive"><?php echo $number(-$safe['fixed']); ?></dd>
                <dt>Savings goal (<?php echo (int) round(DashboardData::SAVINGS_RATE * 100); ?>% of income)</dt><dd class="num blur-sensitive"><?php echo $number(-$safe['savings']); ?></dd>
                <dt>Set aside for goals</dt><dd class="num blur-sensitive"><?php echo $number(-$safe['goals']); ?></dd>
                <dt class="t"><?php echo $is_short ? 'Shortfall' : 'Safe to spend'; ?></dt><dd class="t num blur-sensitive"><?php echo $number($safe['safe']); ?></dd>
            </dl>
        </details>
    </section>

    <!-- This month -->
    <section class="panel c5 later" aria-labelledby="dashMonth">
        <div class="hd"><h2 id="dashMonth">This month so far</h2><a href="expenses.php">Expenses</a></div>
        <div class="pair">
            <div><span class="sub">Money in</span><b><?php echo $money($income_now); ?></b></div>
            <div><span class="sub">Spent</span><b><?php echo $money($expense_now); ?></b></div>
        </div>
        <?php if ($spent_pct !== null): ?>
            <div class="bar" role="img" aria-label="<?php echo round($spent_pct); ?>% of this month's income is spent"><i class="<?php echo $spent_pct > 100 ? 'bad-f' : ''; ?>" style="width:<?php echo round(min($spent_pct, 100), 1); ?>%"></i></div>
        <?php endif; ?>
        <ul class="facts">
            <li>
                <span><?php echo $spent_pct === null ? 'No income entered this month' : round($spent_pct) . '% of income spent'; ?></span>
                <?php $left = $income_now - $expense_now; ?>
                <?php if ($spent_pct !== null): ?><b class="<?php echo $left < 0 ? 'bad' : ''; ?>"><?php echo $money(abs($left)); ?> <?php echo $left < 0 ? 'over' : 'left'; ?></b><?php endif; ?>
            </li>
            <li><span class="sub">Fixed costs</span><?php echo $money($history['fixed']); ?></li>
            <li><span class="sub">Everything else</span><?php echo $money($history['other']); ?></li>
        </ul>
    </section>

    <!-- To pay -->
    <section class="panel c6" aria-labelledby="dashPay">
        <div class="hd"><h2 id="dashPay">To pay in the next <?php echo DashboardData::PAY_DAYS; ?> days</h2><?php if ($to_pay): ?><b><?php echo $money($to_pay_total, true); ?></b><?php endif; ?></div>
        <?php if (!$to_pay): ?>
            <p class="sub dash-empty"><i class="fa-solid fa-circle-check ok" aria-hidden="true"></i> Nothing to pay in the next <?php echo DashboardData::PAY_DAYS; ?> days.</p>
        <?php else: ?>
            <ul class="due">
                <?php foreach ($to_pay as $item): ?>
                    <?php $btn = 'dash-btn sm' . ($item['overdue'] ? '' : ' line'); ?>
                    <li class="<?php echo $item['overdue'] ? 'late' : ''; ?>">
                        <div class="date"><?php echo $day($item['date'], 'j'); ?><small><?php echo $day($item['date'], 'M'); ?></small></div>
                        <div>
                            <div class="nm"><?php echo Html::e($item['name']); ?></div>
                            <div class="<?php echo $item['overdue'] ? 'bad' : ($item['soon'] ? 'warn' : 'muted'); ?> sm-text"><?php if ($item['overdue']): ?><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?php endif; ?><?php echo Html::e($item['note']); ?></div>
                        </div>
                        <div class="amt">
                            <?php echo $money($item['amount'], true); ?>
                            <?php if ($can_edit && $item['kind'] === 'card'): ?>
                                <a href="pay_card.php?card_id=<?php echo $item['id']; ?>" class="<?php echo $btn; ?>" aria-label="Pay <?php echo Html::e($item['name']); ?>">Pay</a>
                            <?php elseif ($can_edit && $item['kind'] === 'instalment'): ?>
                                <a href="installments.php" class="<?php echo $btn; ?>" aria-label="Pay <?php echo Html::e($item['name']); ?>">Pay</a>
                            <?php elseif ($can_edit && $item['can_log']): ?>
                                <form action="expense_actions.php" method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                    <input type="hidden" name="action" value="log_subscription">
                                    <input type="hidden" name="template_id" value="<?php echo $item['id']; ?>">
                                    <button type="submit" class="<?php echo $btn; ?>" aria-label="Log and pay <?php echo Html::e($item['name']); ?>">Log &amp; Pay</button>
                                </form>
                            <?php elseif ($can_edit): ?>
                                <span class="no-btn"></span>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($show_hawl || $show_split): ?>
            <ul class="also">
                <?php if ($show_hawl): ?>
                    <li><a href="zakath_tracker.php">Zakath due</a><span><?php echo $hawl['days_left'] <= 0 ? 'today' : ($hawl['days_left'] === 1 ? 'tomorrow' : 'in ' . (int) $hawl['days_left'] . ' days'); ?></span></li>
                <?php endif; ?>
                <?php if ($show_split): ?>
                    <li><a href="family_split.php">Family split</a><span><?php echo $split > 0 ? 'You are owed' : 'You owe'; ?> <b><?php echo $money(abs($split), true); ?></b></span></li>
                <?php endif; ?>
            </ul>
        <?php endif; ?>
    </section>

    <!-- Budgets -->
    <?php
    $rise_text = fn(?int $pct): string => $pct === null ? '' : $pct . '% more than ' . $last_year_label;
    $budget_row = function (array $b) use ($money, $number, $rise_text): void {
        ?>
        <li>
            <div class="r">
                <span class="n"><?php echo Html::e($b['category']); ?></span>
                <span class="tag <?php echo $b['status']; ?>"><i class="fa-solid <?php echo $b['status'] === 'ok' ? 'fa-check' : 'fa-triangle-exclamation'; ?>" aria-hidden="true"></i> <?php echo $money(abs($b['left'])); ?> <?php echo $b['left'] < 0 ? 'over' : 'left'; ?></span>
            </div>
            <div class="bar" role="img" aria-label="<?php echo Html::e($b['category']); ?>: <?php echo is_finite($b['pct']) ? round($b['pct']) . '% of budget used' : 'spending without any budget left'; ?>"><i class="<?php echo $b['status']; ?>-f" style="width:<?php echo round(min($b['pct'], 100), 1); ?>%"></i></div>
            <div class="r sub">
                <span><span class="num blur-sensitive"><?php echo $number($b['spent']); ?> of <?php echo $number($b['budget']); ?></span><?php if ($b['carried'] > 0): ?>, incl. <span class="num blur-sensitive"><?php echo $number($b['carried']); ?></span> carried over<?php endif; ?></span>
                <span><?php echo $rise_text($b['rise']); ?></span>
            </div>
        </li>
        <?php
    };
    $more_budgets = array_slice($budgets['rows'], $budgets['shown']);
    ?>
    <section class="panel c6" aria-labelledby="dashBudgets">
        <div class="hd"><h2 id="dashBudgets">Budgets</h2><a href="budget.php">All budgets</a></div>
        <?php if (!$budgets['rows']): ?>
            <p class="sub">No budgets for <?php echo date('F'); ?> yet.<?php if ($can_edit): ?> <a href="manage_budgets.php">Set budgets</a><?php endif; ?></p>
        <?php else: ?>
            <p class="sub"><b><?php echo $money($budgets['spent']); ?></b> of <?php echo $money($budgets['budget']); ?> used (<?php echo round($budgets['pct']); ?>%)</p>
            <ul class="bud"><?php array_map($budget_row, array_slice($budgets['rows'], 0, $budgets['shown'])); ?></ul>
            <?php if ($more_budgets): ?>
                <details><summary><?php echo count($more_budgets); ?> more on track</summary><ul class="bud"><?php array_map($budget_row, $more_budgets); ?></ul></details>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($budgets['unbudgeted']): ?>
            <p class="sub dash-note">Not budgeted:
                <?php foreach ($budgets['unbudgeted'] as $i => $u): ?><?php echo $i ? ', ' : ''; ?><?php echo Html::e($u['category']); ?> <?php echo $money($u['spent']); ?><?php if ($u['rise'] !== null): ?> (<?php echo $rise_text($u['rise']); ?>)<?php endif; ?><?php endforeach; ?>
            </p>
        <?php endif; ?>
    </section>

    <!-- Balance forecast -->
    <section class="panel c6 later" aria-labelledby="dashFlow">
        <div class="hd"><h2 id="dashFlow">Bank balance, next <?php echo DashboardData::FORECAST_DAYS; ?> days</h2><a href="calendar.php">Calendar</a></div>
        <p class="sub">
            Lowest point <b class="<?php echo $lowest['balance'] < 0 ? 'bad' : ''; ?>"><?php echo $money($lowest['balance']); ?></b>
            <?php echo $forecast['lowest'] === 0 ? 'today' : 'on ' . $day($lowest['date']); ?><?php if ($forecast['next_income']): ?>, until <?php echo Html::e($forecast['next_income']['name']); ?> on <?php echo $day($forecast['next_income']['date']); ?><?php endif; ?>.
            <?php if ($lowest['balance'] < 0): ?><span class="bad">Your banks would not cover the bills that day.</span><?php endif; ?>
        </p>
        <div class="chart"><canvas id="flowChart" role="img" aria-label="Step line of the expected bank balance for each of the next <?php echo DashboardData::FORECAST_DAYS; ?> days. The figures are in the table below."></canvas></div>
        <?php if ($forecast['undated_debt'] > 0): ?>
            <p class="sub dash-note">Not included: <?php echo $money($forecast['undated_debt']); ?> owed on cards without a statement day and due day. <a href="my_cards.php">My cards</a></p>
        <?php endif; ?>
        <details>
            <summary>Show as table</summary>
            <table>
                <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col">Balance</th></tr></thead>
                <tbody>
                <?php foreach ($forecast['points'] as $i => $p): ?>
                    <?php if ($i > 0 && !$p['events']) continue; ?>
                    <tr>
                        <td><?php echo $i === 0 ? 'Today' : $day($p['date'], 'j M'); ?></td>
                        <td>
                            <?php if (!$p['events']): ?>No bank payments<?php endif; ?>
                            <?php foreach ($p['events'] as $event): ?><div><?php echo Html::e($event['name']); ?> <span class="num blur-sensitive"><?php echo $number($event['amount']); ?></span></div><?php endforeach; ?>
                        </td>
                        <td class="num blur-sensitive"><?php echo $number($p['balance']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
    </section>

    <!-- Income and spending -->
    <section class="panel c6 later" aria-labelledby="dashSix">
        <div class="hd"><h2 id="dashSix">Income and spending</h2><a href="reports_advanced.php">Reports</a></div>
        <div class="legend"><span><i class="key in"></i>Income</span><span><i class="key out"></i>Spending</span><span class="end"><?php echo $currency; ?></span></div>
        <div class="chart"><canvas id="sixChart" role="img" aria-label="Columns with income and spending for the last six months. The figures are in the table below."></canvas></div>
        <p class="sub">* <?php echo date('F'); ?> so far</p>
        <details>
            <summary>Show as table</summary>
            <table>
                <thead><tr><th scope="col">Month</th><th scope="col">Income</th><th scope="col">Spending</th></tr></thead>
                <tbody>
                <?php foreach ($history['months'] as $i => $m): ?>
                    <tr><td><?php echo $day($m['start'], 'M Y'); ?><?php echo $m === $this_month ? ' so far' : ''; ?></td><td class="num blur-sensitive"><?php echo $number($m['income']); ?></td><td class="num blur-sensitive"><?php echo $number($m['spent']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
    </section>
</div>

<h2 class="sec">Where you stand</h2>
<div class="tiles">
    <a href="bank_balances.php" class="tile wide">
        <span>Bank balance</span><b><?php echo $money($bank_balance); ?></b>
        <span><?php if (abs($balances[$last_year_end]) < 0.01): ?>No balance from <?php echo $last_year_label; ?><?php else: ?><?php echo $balance_growth >= 0 ? 'Up' : 'Down'; ?> <?php echo $money(abs($balance_growth)); ?> since <?php echo $last_year_label; ?><?php endif; ?></span>
    </a>
    <a href="my_cards.php" class="tile">
        <span>Owed on cards</span><b><?php echo $money($card_owed); ?></b>
        <span><?php echo !$credit_cards ? 'No credit cards' : ($credit_limit > 0 ? round($card_owed / $credit_limit * 100) . '% of limit used' : 'No limit entered'); ?></span>
    </a>
    <a href="net_worth.php" class="tile">
        <span>Emergency fund</span>
        <?php if ($average['total'] > 0): ?>
            <b><?php echo number_format(max(0, $bank_balance) / $average['total'], 1); ?> months</b><span>of usual spending</span>
        <?php else: ?>
            <b>Not known yet</b><span>needs some spending first</span>
        <?php endif; ?>
    </a>
    <a href="my_cards.php" class="tile"><span>Cashback in <?php echo date('Y'); ?></span><b><?php echo $money($history['cashback']); ?></b><span>earned so far</span></a>
    <a href="interest_tracker.php" class="tile"><span><?php echo $interest_due < 0 ? 'Interest credit' : 'Interest to clear'; ?></span><b><?php echo $money(abs($interest_due)); ?></b><span>all time</span></a>
</div>

<?php if ($card_tips): ?>
    <?php $pct = fn(float $v): string => rtrim(rtrim(number_format($v, 2), '0'), '.') . '%'; ?>
    <section class="panel tipcard" aria-label="Card tip">
        <i class="fa-regular fa-lightbulb" aria-hidden="true"></i>
        <div>
            <?php $tip = array_shift($card_tips); ?>
            <p><b>Use <?php echo Html::e($tip['best_name']); ?> for <?php echo Html::e($tip['category']); ?>.</b> It earns <?php echo $pct($tip['best_rate']); ?>; <?php echo Html::e($tip['used_name']); ?>, which you used, earns <?php echo $pct($tip['used_rate']); ?>. That is about <b><?php echo $money($tip['missed'], true); ?></b> more cashback on the last 30 days.</p>
            <?php if ($card_tips): ?>
                <details>
                    <summary><?php echo count($card_tips); ?> more card <?php echo count($card_tips) === 1 ? 'tip' : 'tips'; ?></summary>
                    <ul>
                        <?php foreach ($card_tips as $tip): ?>
                            <li><?php echo Html::e($tip['category']); ?>: <?php echo Html::e($tip['best_name']); ?> earns <?php echo $pct($tip['best_rate']); ?>, <?php echo Html::e($tip['used_name']); ?> <?php echo $pct($tip['used_rate']); ?> (about <?php echo $money($tip['missed'], true); ?> more).</li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
(function () {
    if (typeof Chart === 'undefined') return; // the tables below the charts hold the same figures
    const currency = <?php echo Html::json($currency); ?>;
    const flow = <?php echo Html::json(array_map(fn($p) => [
        'date'    => $day($p['date'], 'j M'),
        'balance' => $chart($p['balance']),
        'events'  => array_map(fn($e) => [$e['name'], $chart($e['amount'])], $p['events']),
    ], $forecast['points'])); ?>;
    const lowest = <?php echo (int) $forecast['lowest']; ?>;
    const months = <?php echo Html::json(array_map(fn($m) => [
        'name' => $day($m['start'], 'M') . ($m === $this_month ? '*' : ''), 'income' => $chart($m['income']), 'spent' => $chart($m['spent']),
    ], $history['months'])); ?>;

    // Colours are read when the chart draws, so they follow the light/dark switch
    const root = document.querySelector('.dash');
    const color = name => () => getComputedStyle(root).getPropertyValue(name).trim();
    const hidden = () => document.body.classList.contains('privacy-mode');
    const full = v => new Intl.NumberFormat(currency === 'INR' ? 'en-IN' : 'en-US', { maximumFractionDigits: 0 }).format(v).replace('-', '\u2212');
    const money = v => hidden() ? '•••' : currency + ' ' + full(v);
    const axis = v => {
        if (hidden()) return '•••';
        const a = Math.abs(v), sign = v < 0 ? '\u2212' : '', cut = (n, unit) => sign + +(a / n).toFixed(1) + unit;
        if (currency === 'INR' && a >= 1e7) return cut(1e7, 'Cr');
        if (currency === 'INR' && a >= 1e5) return cut(1e5, 'L');
        if (currency !== 'INR' && a >= 1e6) return cut(1e6, 'M');
        return a >= 1000 ? cut(1000, 'K') : sign + a;
    };
    const scales = (maxTicks) => ({
        y: { beginAtZero: true, border: { display: false }, grid: { color: color('--d-line') }, ticks: { color: color('--d-muted'), callback: axis, maxTicksLimit: 6 } },
        x: { grid: { display: false }, ticks: { color: color('--d-muted'), maxRotation: 0, autoSkip: true, maxTicksLimit: maxTicks } }
    });

    // Writes the lowest balance next to its point
    const lowestLabel = {
        id: 'lowestLabel',
        afterDatasetsDraw(chart) {
            const point = chart.getDatasetMeta(0).data[lowest];
            if (!point || hidden()) return;
            const ctx = chart.ctx, area = chart.chartArea, text = 'Lowest ' + full(flow[lowest].balance);
            ctx.save();
            ctx.font = '600 12px ' + Chart.defaults.font.family;
            ctx.fillStyle = color('--d-ink')();
            const x = Math.min(point.x + 4, area.right - ctx.measureText(text).width);
            ctx.fillText(text, x, point.y + 20 < area.bottom ? point.y + 18 : point.y - 10);
            ctx.restore();
        }
    };

    const charts = [
        new Chart(document.getElementById('flowChart'), {
            type: 'line',
            data: {
                labels: flow.map(p => p.date),
                datasets: [{
                    label: 'Balance',
                    data: flow.map(p => p.balance),
                    stepped: 'before',
                    fill: 'origin',
                    borderColor: color('--d-in'),
                    backgroundColor: color('--d-in-soft'),
                    borderWidth: 2,
                    pointRadius: flow.map((p, i) => i === lowest ? 5 : 0),
                    pointHoverRadius: 5,
                    pointBackgroundColor: color('--d-in'),
                    pointBorderColor: color('--d-panel'),
                    pointBorderWidth: 2,
                    clip: 8
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        displayColors: false,
                        callbacks: {
                            label: c => 'Balance: ' + money(c.parsed.y),
                            afterLabel: c => flow[c.dataIndex].events.map(e => e[0] + ': ' + money(e[1]))
                        }
                    }
                },
                scales: scales(5)
            },
            plugins: [lowestLabel]
        }),
        new Chart(document.getElementById('sixChart'), {
            type: 'bar',
            data: {
                labels: months.map(m => m.name),
                datasets: [
                    { label: 'Income', data: months.map(m => m.income), backgroundColor: color('--d-in'), borderRadius: 4, maxBarThickness: 20 },
                    { label: 'Spending', data: months.map(m => m.spent), backgroundColor: color('--d-out'), borderRadius: 4, maxBarThickness: 20 }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + money(c.parsed.y) } } },
                scales: scales(6)
            }
        })
    ];
    const redraw = new MutationObserver(() => charts.forEach(c => c.update('none')));
    redraw.observe(document.body, { attributes: true, attributeFilter: ['class'] });
    redraw.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
})();
</script>
<?php endif; ?>
</div>

<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
// The two header buttons show the current state, also when it is changed from the side menu
(function () {
    const sync = () => {
        const isPrivate = document.body.classList.contains('privacy-mode');
        const isDark = document.documentElement.getAttribute('data-bs-theme') === 'dark' || document.body.classList.contains('theme-night');
        const set = (id, on, icon) => {
            const button = document.getElementById(id);
            button.setAttribute('aria-pressed', on);
            button.firstElementChild.className = 'fa-solid ' + icon;
        };
        set('dashPrivacy', isPrivate, isPrivate ? 'fa-eye-slash' : 'fa-eye');
        set('dashTheme', isDark, isDark ? 'fa-sun' : 'fa-moon');
    };
    const watch = new MutationObserver(sync);
    watch.observe(document.body, { attributes: true, attributeFilter: ['class'] });
    watch.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
    sync();
})();
</script>

<?php Layout::footer(); ?>
