<?php

namespace App\Helpers;

use PDO;

/**
 * Figures shown on the dashboard. All amounts are AED, all dates are 'Y-m-d' strings and "today" is
 * always passed in.
 *
 * The functions in the first half are pure (no database, no clock); the ones in the second half only
 * read, always for one tenant. A refund is an expense with a negative amount, so no sum here assumes
 * that amounts are positive.
 */
class DashboardData
{
    /** How far ahead "To pay" looks. */
    public const PAY_DAYS = 10;
    /** How far ahead the balance forecast looks. */
    public const FORECAST_DAYS = 30;
    /** Share of this month's income that Safe to Spend keeps aside. */
    public const SAVINGS_RATE = 0.20;
    /** Budgets that are always visible; every budget that is over or near its limit is shown as well. */
    public const BUDGETS_SHOWN = 3;
    /** Same month last year: only a rise above this percentage is worth mentioning. */
    public const RISE_PCT = 10;

    // ── Pure calculations ────────────────────────────────────────────────────

    /** "1,234", or "1,234.50" when $cents is set and there are any. INR uses Indian digit grouping. */
    public static function format(float $amount, string $currency = 'AED', bool $cents = false): string
    {
        $fixed = number_format(abs($amount), $cents ? 2 : 0, '.', '');
        [$whole, $fraction] = array_pad(explode('.', $fixed), 2, '00');
        $whole = $currency === 'INR'
            ? preg_replace('/\B(?=(\d{2})*\d{3}$)/', ',', $whole)
            : preg_replace('/\B(?=(\d{3})+$)/', ',', $whole);
        $negative = $amount < 0 && (float) $fixed > 0;
        return ($negative ? "\u{2212}" : '') . $whole . ($fraction !== '00' ? '.' . $fraction : '');
    }

    /**
     * Safe to Spend until the end of the month. The result is negative when there is a shortfall: it
     * is never raised to 0.
     *
     * @return array{balance: float, cards: float, fixed: float, savings: float, goals: float,
     *               safe: float, days: int, per_day: float}
     */
    public static function safeToSpend(float $balance, float $cardDebt, float $fixedLeft, float $income, float $goals, string $today): array
    {
        $savings = max(0.0, $income * self::SAVINGS_RATE);
        $safe    = round($balance - $cardDebt - $fixedLeft - $savings - $goals, 2);
        $days    = CardCycleHelper::daysBetween($today, self::monthEnd($today)) + 1; // today included
        return [
            'balance' => $balance, 'cards' => $cardDebt, 'fixed' => $fixedLeft, 'savings' => $savings, 'goals' => $goals,
            'safe' => $safe, 'days' => $days, 'per_day' => $safe / $days,
        ];
    }

    /**
     * Unpaid due dates of a subscription up to $until: the first unpaid one (which may be in the past)
     * and every later one.
     *
     * @return string[]
     */
    private static function subscriptionDates(array $sub, string $until): array
    {
        if ($sub['next_due'] > $until) {
            return [];
        }
        return array_merge(
            [$sub['next_due']],
            SubscriptionHelper::occurrences($sub['anchor'], $sub['cycle'], CardCycleHelper::addDays($sub['next_due'], 1), $until)
        );
    }

    /**
     * Everything to pay up to $days days from today, overdue first, then by date.
     *
     * A subscription charged to a credit card is listed on its own date. It is not part of that card's
     * line: a card line is the unpaid part of statements that have already closed.
     *
     * @param array $cycles        CardCycleHelper::cycles()
     * @param array $subscriptions subscriptions()
     * @param array $instalments   instalments()
     * @param array $planned       plannedExpenses()
     * @return array<int, array{kind: string, id: int, name: string, date: string, days: int, amount: float,
     *                          overdue: bool, soon: bool, note: string, can_log: bool}>
     */
    public static function toPay(array $cycles, array $subscriptions, array $instalments, array $planned, string $today, int $days = self::PAY_DAYS): array
    {
        $until = CardCycleHelper::addDays($today, $days);
        $items = [];
        $add = function (string $kind, int $id, string $name, string $date, float $amount, string $type, array $more = []) use (&$items, $today): void {
            $left    = CardCycleHelper::daysBetween($today, $date);
            $label   = $more['label'] ?? CardCycleHelper::dueLabel($left);
            $overdue = $more['overdue'] ?? $left < 0;
            $items[] = [
                'kind' => $kind, 'id' => $id, 'name' => $name, 'date' => $date, 'days' => $left, 'amount' => $amount,
                'overdue' => $overdue,
                'soon'    => !$overdue && ($more['soon'] ?? $left <= 2),
                'note'    => $overdue ? $label : $type . ', ' . lcfirst($label),
                'can_log' => $more['can_log'] ?? false,
            ];
        };

        foreach ($cycles as $c) {
            // Same rule as CardCycleHelper::upcoming()
            if ($c['due_remaining'] > 0 && $c['days_to_due'] !== null && ($c['days_to_due'] <= $days || $c['status'] === 'overdue')) {
                $add('card', $c['card_id'], self::cardName($c), $c['last_statement_due_date'], $c['due_remaining'], 'Card', [
                    'label'   => CardCycleHelper::dueLabel($c['days_to_due'], $c['carried_over']),
                    'overdue' => $c['status'] === 'overdue',
                    'soon'    => $c['status'] === 'due_soon',
                ]);
            }
        }
        foreach ($subscriptions as $s) {
            if ($s['amount'] <= 0) {
                continue;
            }
            foreach (self::subscriptionDates($s, $until) as $i => $date) {
                // Only the first unpaid date can be logged now
                $add('subscription', $s['id'], $s['description'], $date, $s['amount'], 'Subscription', ['can_log' => $i === 0 && !$s['is_logged']]);
            }
        }
        foreach ($instalments as $p) {
            if ($p['due_date'] <= $until) {
                $add('instalment', $p['plan_id'], $p['name'], $p['due_date'], $p['amount'], 'Instalment ' . $p['no'] . ' of ' . $p['count']);
            }
        }
        foreach ($planned as $e) {
            if ($e['card_id'] === null && !$e['in_balance'] && $e['amount'] > 0 && $e['date'] <= $until) {
                $add('planned', $e['id'], $e['name'], $e['date'], $e['amount'], 'Already entered');
            }
        }
        usort($items, fn($a, $b) => [!$a['overdue'], $a['date'], $a['name']] <=> [!$b['overdue'], $b['date'], $b['name']]);
        return $items;
    }

    /**
     * Bank balance for today and each of the next $days days.
     *
     * Counted:
     *  - Recurring income on its day of the month, unless that month's income is already logged. Income
     *    due today that is not logged counts today; income missed on an earlier day is not assumed.
     *  - Subscriptions and instalments on their due date. Overdue ones, and those due today that are
     *    not logged, count today.
     *  - Card payments: the unpaid part of closed statements on the due date (today when overdue), and
     *    the next statement with what is on the card so far.
     *  - Expenses and one-off income entered with a future date, unless entering them already changed
     *    the bank balance (see BalanceHelper::adjust()).
     *
     * No double counting between cards and what is charged to them: money leaves the bank once. A
     * subscription, instalment or future expense on a credit card never lowers the balance on its own
     * date. It is added to the statement that is open on that date, and lowers the balance when that
     * statement is due, if that is within the forecast. Once it is logged it is part of the card's
     * spending and no longer a due subscription, so it still counts once. Only a card without a
     * statement day and due day has no payment to add it to; then it counts on its own date. What is
     * already owed on such a card cannot be placed on a date and is returned as undated_debt.
     *
     * @param array $incomes     recurringIncome()
     * @param array $plannedIncome plannedIncome()
     * @param array<int, float> $cardDebt cardDebt()
     * @return array{points: array<int, array{date: string, balance: float, events: array<int, array{name: string, amount: float}>}>,
     *               lowest: int, next_income: ?array{date: string, name: string}, undated_debt: float}
     */
    public static function forecast(
        float $balance,
        array $incomes,
        array $plannedIncome,
        array $cycles,
        array $cardDebt,
        array $subscriptions,
        array $instalments,
        array $planned,
        string $today,
        int $days = self::FORECAST_DAYS
    ): array {
        $until  = CardCycleHelper::addDays($today, $days);
        $events = []; // date => events
        $add = function (string $date, string $name, float $amount) use (&$events, $today, $until): void {
            $amount = round($amount, 2);
            if ($date <= $until && $amount != 0.0) {
                $events[max($date, $today)][] = ['name' => $name, 'amount' => $amount];
            }
        };

        $cards = [];
        foreach ($cycles as $c) {
            if ($c['bill_day'] !== null) {
                $cards[$c['card_id']] = $c;
            }
        }
        $charges = []; // card id => [[date, amount], ...] still to be charged to it
        $spend = function (?int $cardId, string $date, string $name, float $amount) use (&$charges, $cards, $add, $today): void {
            if ($cardId !== null && isset($cards[$cardId])) {
                $charges[$cardId][] = [max($date, $today), $amount];
            } else {
                $add($date, $name, -$amount);
            }
        };

        foreach ($subscriptions as $s) {
            if ($s['amount'] <= 0) {
                continue;
            }
            foreach (self::subscriptionDates($s, $until) as $date) {
                $spend($s['card_id'], $date, $s['description'], $s['amount']);
            }
        }
        foreach ($instalments as $p) {
            $spend($p['card_id'], $p['due_date'], $p['name'], $p['amount']);
        }
        foreach ($planned as $e) {
            if (!$e['in_balance']) {
                $spend($e['card_id'], $e['date'], $e['name'], $e['amount']);
            }
        }

        foreach ($cards as $id => $c) {
            $name = self::cardName($c);
            $due  = $c['due_remaining'];
            $late = $c['days_to_due'] < 0 ? $due : min($due, $c['carried_over']);
            $add($today, $name . ' (overdue)', -$late);
            $add($c['last_statement_due_date'], $name, -($due - $late));

            // Spending since the last statement up to today. Capped by what is owed, so that money paid
            // in advance is taken off. Expenses dated later are in $charges.
            $inCycle = $c['current_cycle_spend'];
            foreach ($planned as $e) {
                if ($e['card_id'] === $id && $e['date'] <= $c['current_cycle_end']) {
                    $inCycle -= $e['amount'];
                }
            }
            $open  = min($inCycle, ($cardDebt[$id] ?? 0.0) - $due);
            $from  = $c['last_statement_date'];
            $close = $c['current_cycle_end'];
            while (($dueDate = CardCycleHelper::dueDateFor($close, $c['statement_day'], $c['bill_day'])) <= $until) {
                foreach ($charges[$id] ?? [] as [$date, $amount]) {
                    if ($date > $from && $date <= $close) {
                        $open += $amount;
                    }
                }
                $add($dueDate, $name . ' (next statement)', -max(0.0, $open));
                $open  = 0.0;
                $from  = $close;
                $close = CardCycleHelper::nextStatementOnOrAfter(CardCycleHelper::addDays($close, 1), $c['statement_day']);
            }
        }

        foreach ($plannedIncome as $row) {
            $add($row['date'], $row['name'], $row['amount']);
        }

        $points = [];
        $lowest = 0;
        for ($i = 0; $i <= $days; $i++) {
            $date = CardCycleHelper::addDays($today, $i);
            // Day 29-31 falls on the last day of a shorter month
            $day = (int) substr($date, 8, 2);
            $monthEnd = (int) substr(self::monthEnd($date), 8, 2);
            foreach ($incomes as $income) {
                if ($income['day'] > 0 && min($income['day'], $monthEnd) === $day && !isset($income['logged'][substr($date, 0, 7)])) {
                    $add($date, $income['name'], $income['amount']);
                }
            }
            foreach ($events[$date] ?? [] as $event) {
                $balance += $event['amount'];
            }
            $balance  = round($balance, 2);
            $points[] = ['date' => $date, 'balance' => $balance, 'events' => $events[$date] ?? []];
            if ($balance < $points[$lowest]['balance']) {
                $lowest = $i;
            }
        }

        $nextIncome = null;
        foreach (array_slice($points, $lowest + 1) as $point) {
            foreach ($point['events'] as $event) {
                if ($event['amount'] > 0) {
                    $nextIncome = ['date' => $point['date'], 'name' => $event['name']];
                    break 2;
                }
            }
        }
        return [
            'points' => $points, 'lowest' => $lowest, 'next_income' => $nextIncome,
            'undated_debt' => round(array_sum(array_diff_key($cardDebt, $cards)), 2),
        ];
    }

    /**
     * Budgets with the most used (in %) first, and this month's spending without a budget.
     *
     * @param array $effective BudgetHelper::effective()
     * @param array<string, float> $spent    this month, per category
     * @param array<string, float> $lastYear same month last year, per category
     * @param array{warn_pct: int, over_pct: int} $thresholds BudgetAlertHelper::settings()
     * @return array{rows: array, shown: int, unbudgeted: array, budget: float, spent: float, pct: float}
     */
    public static function budgets(array $effective, array $spent, array $lastYear, array $thresholds): array
    {
        $rise = function (string $category) use ($spent, $lastYear): ?int {
            $before = (float) ($lastYear[$category] ?? 0);
            $pct = $before > 0 ? ((float) ($spent[$category] ?? 0) - $before) / $before * 100 : 0;
            return $pct > self::RISE_PCT ? (int) round($pct) : null;
        };

        $rows = [];
        foreach ($effective as $category => $budget) {
            $category = (string) $category;
            $limit = (float) $budget['effective'];
            $used  = (float) ($spent[$category] ?? 0);
            // Spending against a budget of 0 is always over it
            $pct = $limit > 0 ? max(0.0, $used / $limit * 100) : ($used > 0 ? INF : 0.0);
            $rows[] = [
                'category' => $category, 'budget' => $limit, 'carried' => (float) ($budget['carried'] ?? 0), 'spent' => $used,
                'left' => round($limit - $used, 2), 'pct' => $pct, 'rise' => $rise($category),
                'status' => $pct >= $thresholds['over_pct'] ? 'bad' : ($pct >= $thresholds['warn_pct'] ? 'warn' : 'ok'),
            ];
        }
        usort($rows, fn($a, $b) => [$b['pct'], $b['spent'], $a['category']] <=> [$a['pct'], $a['spent'], $b['category']]);
        $attention = count(array_filter($rows, fn($r) => $r['status'] !== 'ok'));

        $unbudgeted = [];
        foreach ($spent as $category => $amount) {
            if (!isset($effective[$category]) && (float) $amount > 0) {
                $unbudgeted[] = ['category' => (string) $category, 'spent' => (float) $amount, 'rise' => $rise((string) $category)];
            }
        }
        usort($unbudgeted, fn($a, $b) => $b['spent'] <=> $a['spent']);

        $budget = DashboardStats::sumMoney(array_column($rows, 'budget'));
        $used   = DashboardStats::sumMoney(array_column($rows, 'spent')); // only categories with a budget
        return [
            'rows' => $rows, 'shown' => max(self::BUDGETS_SHOWN, $attention), 'unbudgeted' => $unbudgeted,
            'budget' => $budget, 'spent' => $used, 'pct' => $budget > 0 ? max(0.0, $used / $budget * 100) : 0.0,
        ];
    }

    /**
     * Card spending where another card of the family earns more cashback for that category, grouped per
     * category and card used, the largest missed cashback first.
     *
     * @param array $cards        rows of the cards table
     * @param array $transactions rows with amount, category, card_name, used_card_id
     */
    public static function cardTips(array $cards, array $transactions, int $limit = 5): array
    {
        $rates = [];
        foreach ($cards as $card) {
            $rates[(int) $card['id']] = CardCycleHelper::cashbackRates($card['cashback_struct'] ?? null);
        }
        $tips = [];
        foreach ($transactions as $txn) {
            $category = (string) $txn['category'];
            if ($category === '') {
                continue;
            }
            $usedId   = (int) $txn['used_card_id'];
            $usedRate = CardCycleHelper::rateFor($rates[$usedId] ?? [], $category);
            $best     = null;
            $bestRate = $usedRate;
            foreach ($cards as $card) {
                $rate = CardCycleHelper::rateFor($rates[(int) $card['id']], $category);
                if ((int) $card['id'] !== $usedId && $rate > $bestRate) {
                    $best     = $card;
                    $bestRate = $rate;
                }
            }
            if ($best === null) {
                continue; // the card used already earns the best rate for this category
            }
            $key = $category . '|' . $usedId;
            $tips[$key] ??= [
                'category' => $category, 'used_name' => (string) $txn['card_name'], 'used_rate' => $usedRate,
                'best_name' => (string) $best['card_name'], 'best_rate' => $bestRate, 'missed' => 0.0,
            ];
            $tips[$key]['missed'] += (float) $txn['amount'] * ($bestRate - $usedRate) / 100;
        }
        // Refunds can bring a group down to nothing
        $tips = array_filter($tips, fn($t) => round($t['missed'], 2) > 0);
        usort($tips, fn($a, $b) => $b['missed'] <=> $a['missed']);
        return array_slice($tips, 0, $limit);
    }

    /** "Bank Card name", without repeating the bank when the card is already named after it. */
    private static function cardName(array $cycle): string
    {
        $bank = trim($cycle['bank_name']);
        $card = trim($cycle['card_name']);
        return $bank === '' || stripos($card, $bank) === 0 ? $card : $bank . ' ' . $card;
    }

    /** Last day of the month of $date. */
    public static function monthEnd(string $date): string
    {
        return CardCycleHelper::clampedDate((int) substr($date, 0, 4), (int) substr($date, 5, 2), 31);
    }

    /** First day of the month $offset months from the month of $date (negative = earlier). */
    public static function monthStart(string $date, int $offset = 0): string
    {
        return CardCycleHelper::clampedDate((int) substr($date, 0, 4), (int) substr($date, 5, 2) + $offset, 1);
    }

    // ── Database (read-only) ─────────────────────────────────────────────────

    /**
     * What the family has entered so far, for the "Get started" list.
     *
     * @return array{has_balance: bool, has_income: bool, has_expense: bool, has_budget: bool}
     */
    public static function setup(PDO $pdo, int $tenantId, string $today): array
    {
        $stmt = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM bank_balances WHERE tenant_id = ?) AS has_balance,
                                      EXISTS(SELECT 1 FROM income WHERE tenant_id = ?) AS has_income,
                                      EXISTS(SELECT 1 FROM expenses WHERE tenant_id = ?) AS has_expense,
                                      EXISTS(SELECT 1 FROM budgets WHERE tenant_id = ? AND month = ? AND year = ?) AS has_budget");
        $stmt->execute([$tenantId, $tenantId, $tenantId, $tenantId, (int) substr($today, 5, 2), (int) substr($today, 0, 4)]);
        return array_map('boolval', $stmt->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * Income and spending of the last six months (oldest first, this month last), the fixed and other
     * spending of this month, and the cashback of this calendar year.
     *
     * fixed_paid is the fixed spending that no longer has to come out of the money available today:
     * dated up to today, or dated later but already taken from a bank balance.
     *
     * @return array{months: array<int, array{start: string, income: float, spent: float}>,
     *               fixed: float, other: float, fixed_paid: float, cashback: float}
     */
    public static function history(PDO $pdo, int $tenantId, string $today): array
    {
        $chartFrom = self::monthStart($today, -5);
        $nextMonth = self::monthStart($today, 1);
        $year      = substr($today, 0, 4);

        $stmt = $pdo->prepare("SELECT YEAR(income_date) AS y, MONTH(income_date) AS m, SUM(" . ExchangeRateHelper::aedSql($pdo) . ") AS total
                                 FROM income
                                WHERE tenant_id = ? AND income_date >= ? AND income_date < ?
                                GROUP BY YEAR(income_date), MONTH(income_date)");
        $stmt->execute([$tenantId, $chartFrom, $nextMonth]);
        $income = DashboardStats::byMonth($stmt->fetchAll(PDO::FETCH_ASSOC));

        // Up to the end of the year: the cashback figure counts the whole calendar year
        $stmt = $pdo->prepare("SELECT YEAR(expense_date) AS y, MONTH(expense_date) AS m,
                                      SUM(amount) AS total,
                                      SUM(CASE WHEN is_fixed = 1 THEN amount END) AS fixed_total,
                                      SUM(CASE WHEN is_fixed = 1 AND (expense_date <= ? OR balance_bank_id IS NOT NULL) THEN amount END) AS fixed_paid,
                                      SUM(cashback_earned) AS cashback
                                 FROM expenses
                                WHERE tenant_id = ? AND expense_date >= ? AND expense_date < ?
                                GROUP BY YEAR(expense_date), MONTH(expense_date)");
        $stmt->execute([$today, $tenantId, min($chartFrom, $year . '-01-01'), ((int) $year + 1) . '-01-01']);
        $spent = DashboardStats::byMonth($stmt->fetchAll(PDO::FETCH_ASSOC));

        $months = [];
        for ($i = -5; $i <= 0; $i++) {
            $start = self::monthStart($today, $i);
            $key   = substr($start, 0, 7);
            $months[] = ['start' => $start, 'income' => (float) ($income[$key]['total'] ?? 0), 'spent' => (float) ($spent[$key]['total'] ?? 0)];
        }
        $now   = $spent[substr($today, 0, 7)] ?? [];
        $fixed = (float) ($now['fixed_total'] ?? 0);
        return [
            'months'     => $months,
            'fixed'      => $fixed,
            'other'      => round((float) ($now['total'] ?? 0) - $fixed, 2),
            'fixed_paid' => (float) ($now['fixed_paid'] ?? 0),
            'cashback'   => DashboardStats::sumMoney(array_map(fn($r) => (string) $r['y'] === $year ? $r['cashback'] : null, $spent)),
        ];
    }

    /**
     * Owed per credit card: everything spent on it up to today minus payments dated up to today, never
     * below zero (an overpaid card does not reduce another card's debt). Also covers cards without a
     * statement day. Expenses dated in the future are not owed yet; the forecast counts them.
     *
     * @return array<int, float> card id => amount
     */
    public static function cardDebt(PDO $pdo, int $tenantId, string $today): array
    {
        $stmt = $pdo->prepare("SELECT c.id,
                                      (SELECT COALESCE(SUM(e.amount), 0) FROM expenses e WHERE e.tenant_id = c.tenant_id AND e.card_id = c.id AND e.expense_date <= ?) AS spent,
                                      (SELECT COALESCE(SUM(p.amount), 0) FROM card_payments p WHERE p.tenant_id = c.tenant_id AND p.card_id = c.id AND p.payment_date <= ?) AS paid
                                 FROM cards c
                                WHERE c.tenant_id = ? AND c.card_type = 'Credit'");
        $stmt->execute([$today, $today, $tenantId]);
        $debt = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $debt[(int) $row['id']] = max(0.0, round((float) $row['spent'] - (float) $row['paid'], 2));
        }
        return $debt;
    }

    /**
     * SubscriptionHelper::load() plus card_id: the credit card it is charged to, null for anything else.
     *
     * @param int[] $creditCardIds
     */
    public static function subscriptions(PDO $pdo, int $tenantId, string $today, array $creditCardIds): array
    {
        $subs = SubscriptionHelper::load($pdo, $tenantId, $today);
        if (!$subs) {
            return [];
        }
        $ids  = array_column($subs, 'id');
        $stmt = $pdo->prepare("SELECT id, card_id FROM expenses
                                WHERE tenant_id = ? AND card_id IS NOT NULL AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $stmt->execute(array_merge([$tenantId], $ids));
        $cards = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map(fn($s) => $s + ['card_id' => self::creditCard($cards[$s['id']] ?? null, $creditCardIds)], $subs);
    }

    /**
     * InstallmentHelper::upcoming() plus card_id: the credit card the plan is normally paid with.
     *
     * @param int[] $creditCardIds
     */
    public static function instalments(PDO $pdo, int $tenantId, string $today, array $creditCardIds): array
    {
        $rows = InstallmentHelper::upcoming($pdo, $tenantId, self::FORECAST_DAYS, $today);
        if (!$rows) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT id, default_card_id FROM installment_plans WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);
        $cards = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map(fn($p) => $p + ['card_id' => self::creditCard($cards[$p['plan_id']] ?? null, $creditCardIds)], $rows);
    }

    private static function creditCard($cardId, array $creditCardIds): ?int
    {
        return $cardId !== null && in_array((int) $cardId, $creditCardIds, true) ? (int) $cardId : null;
    }

    /**
     * Expenses dated after today, within the forecast. in_balance: entering it already took the money
     * from a bank (BalanceHelper::adjust() changes the balance at once, also for a future date).
     *
     * @param int[] $creditCardIds
     * @return array<int, array{id: int, name: string, amount: float, date: string, card_id: ?int, in_balance: bool}>
     */
    public static function plannedExpenses(PDO $pdo, int $tenantId, string $today, array $creditCardIds): array
    {
        $stmt = $pdo->prepare("SELECT id, description, category, amount, expense_date, card_id, balance_bank_id
                                 FROM expenses WHERE tenant_id = ? AND expense_date > ? AND expense_date <= ?
                                ORDER BY expense_date, id");
        $stmt->execute([$tenantId, $today, CardCycleHelper::addDays($today, self::FORECAST_DAYS)]);
        $rows = array_map(fn($r) => [
            'id'         => (int) $r['id'],
            'name'       => (string) ($r['description'] ?: $r['category']),
            'amount'     => (float) $r['amount'],
            'date'       => substr((string) $r['expense_date'], 0, 10),
            'card_id'    => self::creditCard($r['card_id'], $creditCardIds),
            'in_balance' => $r['balance_bank_id'] !== null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        // A credit card expense never moves a bank balance itself
        return array_map(fn($e) => ['in_balance' => $e['in_balance'] && $e['card_id'] === null] + $e, $rows);
    }

    /**
     * Recurring income, one row per source (the latest entry per description), and the months in which
     * it is already logged. An entry counts as logged when it is dated up to today or when it has
     * already changed a bank balance.
     *
     * @return array<int, array{name: string, amount: float, day: int, logged: array<string, true>}>
     */
    public static function recurringIncome(PDO $pdo, int $tenantId, string $today): array
    {
        $stmt = $pdo->prepare("SELECT description, category, " . ExchangeRateHelper::aedSql($pdo) . " AS amount, recurrence_day
                                 FROM income
                                WHERE tenant_id = ? AND is_recurring = 1
                                  AND id IN (SELECT MAX(id) FROM income WHERE tenant_id = ? AND is_recurring = 1 GROUP BY description)");
        $stmt->execute([$tenantId, $tenantId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return [];
        }

        // Any entry with the same name counts, also one that was typed in without "recurring"
        $stmt = $pdo->prepare("SELECT description, income_date FROM income
                                WHERE tenant_id = ? AND income_date >= ? AND (income_date <= ? OR balance_bank_id IS NOT NULL)");
        $stmt->execute([$tenantId, self::monthStart($today), $today]);
        $logged = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $logged[SubscriptionHelper::key((string) $r['description'])][substr((string) $r['income_date'], 0, 7)] = true;
        }
        return array_map(fn($r) => [
            'name'   => (string) ($r['description'] ?: $r['category']),
            'amount' => (float) $r['amount'],
            'day'    => (int) $r['recurrence_day'],
            'logged' => $logged[SubscriptionHelper::key((string) $r['description'])] ?? [],
        ], $rows);
    }

    /**
     * One-off income dated after today that has not changed a bank balance yet. Names that also exist as
     * recurring income are left out: the recurring entry already counts them.
     *
     * @return array<int, array{name: string, amount: float, date: string}>
     */
    public static function plannedIncome(PDO $pdo, int $tenantId, string $today, array $recurring): array
    {
        $stmt = $pdo->prepare("SELECT description, category, income_date, " . ExchangeRateHelper::aedSql($pdo) . " AS amount
                                 FROM income
                                WHERE tenant_id = ? AND is_recurring = 0 AND balance_bank_id IS NULL AND income_date > ? AND income_date <= ?
                                ORDER BY income_date, id");
        $stmt->execute([$tenantId, $today, CardCycleHelper::addDays($today, self::FORECAST_DAYS)]);
        $names = array_map([SubscriptionHelper::class, 'key'], array_column($recurring, 'name'));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!in_array(SubscriptionHelper::key((string) $r['description']), $names, true)) {
                $out[] = ['name' => (string) ($r['description'] ?: $r['category']), 'amount' => (float) $r['amount'], 'date' => substr((string) $r['income_date'], 0, 10)];
            }
        }
        return $out;
    }

    /**
     * Average monthly spending over the last three months, divided by the months that have entries
     * (at least 1, at most 3).
     *
     * @return array{total: float, fixed: float}
     */
    public static function monthlyAverage(PDO $pdo, int $tenantId, string $today): array
    {
        $from = CardCycleHelper::clampedDate((int) substr($today, 0, 4), (int) substr($today, 5, 2) - 3, (int) substr($today, 8, 2));
        $stmt = $pdo->prepare("SELECT SUM(amount) AS total, SUM(CASE WHEN is_fixed = 1 THEN amount END) AS fixed_total,
                                      COUNT(DISTINCT YEAR(expense_date) * 12 + MONTH(expense_date)) AS months_with_data
                                 FROM expenses
                                WHERE tenant_id = ? AND expense_date > ? AND expense_date <= ?");
        $stmt->execute([$tenantId, $from, $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $months = max(1, min(3, (int) ($row['months_with_data'] ?? 0)));
        return ['total' => (float) ($row['total'] ?? 0) / $months, 'fixed' => (float) ($row['fixed_total'] ?? 0) / $months];
    }

    /** What has to be put aside this month to reach every open goal by its target date. */
    public static function goalContribution(PDO $pdo, int $tenantId, string $today): float
    {
        $stmt = $pdo->prepare("SELECT target_amount, current_saved, target_date FROM sinking_funds
                                WHERE tenant_id = ? AND current_saved < target_amount AND target_date > ?");
        $stmt->execute([$tenantId, $today]);
        $total = 0.0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $goal) {
            $days = CardCycleHelper::daysBetween($today, substr((string) $goal['target_date'], 0, 10));
            $total += ((float) $goal['target_amount'] - (float) $goal['current_saved']) / max(1, ceil($days / 30));
        }
        return $total;
    }

    /**
     * Spending per category this month and in the same month last year.
     *
     * @return array{now: array<string, float>, last_year: array<string, float>}
     */
    public static function categories(PDO $pdo, int $tenantId, string $today): array
    {
        $now  = [self::monthStart($today), self::monthStart($today, 1)];
        $last = [self::monthStart($today, -12), self::monthStart($today, -11)];
        $stmt = $pdo->prepare("SELECT category,
                                      SUM(CASE WHEN expense_date >= ? THEN amount END) AS now_total,
                                      SUM(CASE WHEN expense_date < ? THEN amount END) AS ly_total
                                 FROM expenses
                                WHERE tenant_id = ?
                                  AND ((expense_date >= ? AND expense_date < ?) OR (expense_date >= ? AND expense_date < ?))
                                GROUP BY category");
        $stmt->execute(array_merge([$now[0], $last[1], $tenantId], $now, $last));
        $out = ['now' => [], 'last_year' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // A NULL sum means the category has no rows in that month
            if ($row['now_total'] !== null) {
                $out['now'][(string) $row['category']] = (float) $row['now_total'];
            }
            if ($row['ly_total'] !== null) {
                $out['last_year'][(string) $row['category']] = (float) $row['ly_total'];
            }
        }
        return $out;
    }

    /** Card spending of the last 30 days for cardTips(), newest first (at most 50 rows). */
    public static function recentCardSpending(PDO $pdo, int $tenantId, string $today): array
    {
        $stmt = $pdo->prepare("SELECT e.amount, e.category, c.card_name, c.id AS used_card_id
                                 FROM expenses e
                                 JOIN cards c ON e.card_id = c.id AND c.tenant_id = e.tenant_id
                                WHERE e.tenant_id = ? AND e.payment_method = 'Card' AND e.expense_date >= ? AND e.expense_date <= ?
                                ORDER BY e.expense_date DESC LIMIT 50");
        $stmt->execute([$tenantId, CardCycleHelper::addDays($today, -30), $today]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** What $userId owes (negative) or is owed (positive) in the family split; null when it is not used. */
    public static function splitBalance(PDO $pdo, int $tenantId, int $userId): ?float
    {
        $stmt = $pdo->prepare("SELECT s.user_id, s.share_amount AS share, COALESCE(e.spent_by_user_id, e.user_id) AS payer_id
                                 FROM expense_splits s
                                 JOIN expenses e ON e.id = s.expense_id AND e.tenant_id = s.tenant_id
                                WHERE s.tenant_id = ?");
        $stmt->execute([$tenantId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT from_user_id, to_user_id, amount FROM settlements WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);
        return (float) (SplitHelper::netBalances($rows, $stmt->fetchAll(PDO::FETCH_ASSOC))[$userId] ?? 0.0);
    }
}
