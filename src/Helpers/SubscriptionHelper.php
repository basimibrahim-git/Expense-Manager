<?php

namespace App\Helpers;

use PDO;

/**
 * Billing cycles of subscriptions (expenses.billing_cycle) and the date maths behind them.
 *
 * Every subscription has an ANCHOR: the earliest is_subscription = 1 row with that description
 * (case-insensitive). Its due dates are the anchor plus n cycles. Month-based cycles always count
 * from the anchor's own day, clamped to the month's last day, so a subscription of the 31st falls on
 * 28 Feb and then on 31 Mar again (no drift).
 *
 * Which due date a payment pays ("paid for this period"):
 *   1. A payment belongs to the latest due date D with D - EARLY_DAYS <= payment date. So paying a few
 *      days early counts for the coming due date, and paying late still counts for the missed one, up to
 *      EARLY_DAYS before the next due date.
 *   2. If D is already paid, the payment counts for the next due date, but only when it is at least as
 *      close to that one as to D (paid well ahead). Otherwise it is a second charge in the same period
 *      and pays nothing further.
 * Each due date is therefore paid at most once and each payment pays at most one due date.
 *
 * All functions except hasExpenseColumn(), load() and forDescription() are pure: no database, no clock.
 * Dates are 'Y-m-d' strings.
 *
 * billing_cycle and refund_of_expense_id are added by migrations/2027_01_02_expenses.sql. Until that has
 * been run every subscription counts as monthly.
 */
class SubscriptionHelper
{
    public const DEFAULT_CYCLE = 'monthly';

    /** Stored value => label. */
    public const CYCLES = [
        'weekly'    => 'Weekly',
        'monthly'   => 'Monthly',
        'quarterly' => 'Quarterly',
        'yearly'    => 'Yearly',
    ];

    /** Months per cycle (weekly is counted in days). */
    private const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    /** A payment this many days before a due date already belongs to it. */
    private const EARLY_DAYS = ['weekly' => 2, 'monthly' => 7, 'quarterly' => 14, 'yearly' => 30];

    /** A paid subscription turns "pending" again (can be logged) this many days before its next due date. */
    private const PENDING_DAYS = ['weekly' => 3, 'monthly' => 15, 'quarterly' => 21, 'yearly' => 45];

    /** @var \WeakMap<PDO, array<string, bool>>|null Column checks per connection, for the current request. */
    private static ?\WeakMap $columns = null;

    // ── Cycle values ─────────────────────────────────────────────────────────

    public static function isCycle(string $cycle): bool
    {
        return isset(self::CYCLES[$cycle]);
    }

    /** A valid cycle value; anything unknown (or NULL) is monthly. */
    public static function normalizeCycle(?string $cycle): string
    {
        $cycle = strtolower(trim((string) $cycle));
        return self::isCycle($cycle) ? $cycle : self::DEFAULT_CYCLE;
    }

    /** <option> tags for a billing cycle <select>. */
    public static function cycleOptions(?string $selected = null): string
    {
        $selected = self::normalizeCycle($selected);
        $html = '';
        foreach (self::CYCLES as $value => $label) {
            $html .= '<option value="' . Html::e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . Html::e($label) . '</option>';
        }
        return $html;
    }

    /** Average cost per month (not rounded): weekly x 52 / 12, quarterly / 3, yearly / 12. */
    public static function monthlyEquivalent(float $amount, string $cycle): float
    {
        $cycle = self::normalizeCycle($cycle);
        return $cycle === 'weekly' ? $amount * 52 / 12 : $amount / self::MONTHS[$cycle];
    }

    // ── Dates ────────────────────────────────────────────────────────────────

    /** Due date number $n (0 = the anchor itself). */
    public static function dueDate(string $anchor, string $cycle, int $n): string
    {
        $cycle = self::normalizeCycle($cycle);
        if ($cycle === 'weekly') {
            return CardCycleHelper::addDays($anchor, 7 * $n);
        }
        [$y, $m, $d] = array_map('intval', explode('-', $anchor));
        return CardCycleHelper::clampedDate($y, $m + $n * self::MONTHS[$cycle], $d);
    }

    /** Number of the latest due date on or before $date (0 when $date is before the anchor). */
    private static function indexOnOrBefore(string $anchor, string $cycle, string $date): int
    {
        if ($date <= $anchor) {
            return 0;
        }
        if ($cycle === 'weekly') {
            return intdiv(CardCycleHelper::daysBetween($anchor, $date), 7);
        }
        $months = ((int) substr($date, 0, 4) - (int) substr($anchor, 0, 4)) * 12
            + (int) substr($date, 5, 2) - (int) substr($anchor, 5, 2);
        $n = intdiv($months, self::MONTHS[$cycle]);
        return self::dueDate($anchor, $cycle, $n) > $date ? max(0, $n - 1) : $n;
    }

    /** Number of the due date whose period $date falls in (rule 1 of the class comment). */
    private static function periodIndex(string $anchor, string $cycle, string $date): int
    {
        return self::indexOnOrBefore($anchor, $cycle, CardCycleHelper::addDays($date, self::EARLY_DAYS[$cycle]));
    }

    /** True when $date is at least as close to due date $n + 1 as to due date $n. */
    private static function nearerToNext(string $anchor, string $cycle, int $n, string $date): bool
    {
        $since = CardCycleHelper::daysBetween(self::dueDate($anchor, $cycle, $n), $date);
        $until = CardCycleHelper::daysBetween($date, self::dueDate($anchor, $cycle, $n + 1));
        return $until <= $since;
    }

    /**
     * Numbers of the due dates that have been paid, as array keys.
     *
     * @param string[] $paidDates dates of all subscription rows, in any order
     * @return array<int, true>
     */
    private static function paidPeriods(string $anchor, string $cycle, array $paidDates): array
    {
        sort($paidDates);
        $paid = [];
        foreach ($paidDates as $date) {
            $n = self::periodIndex($anchor, $cycle, $date);
            if (!isset($paid[$n])) {
                $paid[$n] = true;
            } elseif (!isset($paid[$n + 1]) && self::nearerToNext($anchor, $cycle, $n, $date)) {
                $paid[$n + 1] = true;
            }
        }
        return $paid;
    }

    /**
     * Where a subscription stands on $today.
     *
     * next_due  the first unpaid due date of the current period or later. In the past when the current
     *           period was missed; older missed periods are not carried along.
     * is_logged true when the current period is paid and the next due date is not near yet
     *           (see PENDING_DAYS): logging another payment today would be a double charge.
     *
     * @param string[] $paidDates dates of all its subscription rows (the anchor included)
     * @return array{next_due: string, days_left: int, is_overdue: bool, is_logged: bool}
     */
    public static function status(string $anchor, string $cycle, array $paidDates, string $today): array
    {
        $cycle   = self::normalizeCycle($cycle);
        $paid    = self::paidPeriods($anchor, $cycle, $paidDates);
        $current = self::periodIndex($anchor, $cycle, $today);
        $next    = $current;
        while (isset($paid[$next])) {
            $next++;
        }
        $nextDue  = self::dueDate($anchor, $cycle, $next);
        $daysLeft = CardCycleHelper::daysBetween($today, $nextDue);
        $open     = $next === $current
            || ($next === $current + 1 && $daysLeft <= self::PENDING_DAYS[$cycle] && self::nearerToNext($anchor, $cycle, $current, $today));
        return [
            'next_due'   => $nextDue,
            'days_left'  => $daysLeft,
            'is_overdue' => $daysLeft < 0,
            'is_logged'  => !$open,
        ];
    }

    /** True when a payment made on $today would be a second charge for an already paid period. */
    public static function isLogged(string $anchor, string $cycle, array $paidDates, string $today): bool
    {
        return self::status($anchor, $cycle, $paidDates, $today)['is_logged'];
    }

    /**
     * Every due date from $from to $to, both inclusive, oldest first. Never before the anchor.
     * These are plain calendar due dates: whether one has been paid is not considered. To list only
     * what is still to be paid, start at next_due or later, e.g.
     * occurrences($s['anchor'], $s['cycle'], max($tomorrow, $s['next_due']), $until).
     *
     * @return string[]
     */
    public static function occurrences(string $anchor, string $cycle, string $from, string $to): array
    {
        $cycle = self::normalizeCycle($cycle);
        $dates = [];
        for ($n = self::indexOnOrBefore($anchor, $cycle, $from); ($due = self::dueDate($anchor, $cycle, $n)) <= $to; $n++) {
            if ($due >= $from) {
                $dates[] = $due;
            }
        }
        return $dates;
    }

    // ── Database ─────────────────────────────────────────────────────────────

    /**
     * True when the optional expenses column exists (migrations/2027_01_02_expenses.sql has been run).
     * Cached per connection. Never throws; call it outside a transaction.
     *
     * @param string $column 'billing_cycle' or 'refund_of_expense_id'
     */
    public static function hasExpenseColumn(PDO $pdo, string $column): bool
    {
        if (!in_array($column, ['billing_cycle', 'refund_of_expense_id'], true)) {
            return false;
        }
        self::$columns ??= new \WeakMap();
        $known = self::$columns[$pdo] ?? [];
        if (isset($known[$column])) {
            return $known[$column];
        }
        try {
            $found = $pdo->query("SELECT $column FROM expenses LIMIT 0") !== false;
        } catch (\Throwable $e) {
            if ((string) $e->getCode() !== '42S22' && stripos($e->getMessage(), 'no such column') === false) {
                // Some other failure: keep the refund checks on rather than silently skipping them
                error_log('SubscriptionHelper column check failed: ' . $e->getMessage());
                return true;
            }
            $found = false;
        }
        $known[$column] = $found;
        self::$columns[$pdo] = $known;
        return $found;
    }

    /** Descriptions are the identity of a subscription; they compare case-insensitively. */
    public static function key(string $description): string
    {
        return mb_strtolower(trim($description));
    }

    /**
     * All active subscriptions of a tenant, highest amount first.
     *
     * Each row:
     *   id                 int    newest row of the subscription (template_id for "log_subscription")
     *   description        string as on that newest row
     *   category           string
     *   amount             float  AED per billing cycle (NOT per month)
     *   cycle              string weekly | monthly | quarterly | yearly
     *   anchor             string Y-m-d, first row of the subscription
     *   next_due           string Y-m-d, first unpaid due date (past = overdue), see status()
     *   days_left          int    days from $today to next_due, negative when overdue
     *   is_overdue         bool   days_left < 0
     *   is_logged          bool   current period paid and the next one not near yet
     *   monthly_equivalent float  amount per month, NOT rounded
     *
     * @return array<int, array{id:int, description:string, category:string, amount:float, cycle:string,
     *                          anchor:string, next_due:string, days_left:int, is_overdue:bool,
     *                          is_logged:bool, monthly_equivalent:float}>
     */
    public static function load(PDO $pdo, int $tenantId, string $today): array
    {
        $cycleCol = self::hasExpenseColumn($pdo, 'billing_cycle') ? 'billing_cycle' : "'" . self::DEFAULT_CYCLE . "'";
        $stmt = $pdo->prepare("SELECT id, description, category, amount, expense_date, $cycleCol AS cycle
                               FROM expenses WHERE tenant_id = ? AND is_subscription = 1 ORDER BY id");
        $stmt->execute([$tenantId]);

        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = self::key((string) $row['description']);
            $groups[$key]['dates'][] = substr((string) $row['expense_date'], 0, 10);
            $groups[$key]['latest'] = $row; // ordered by id: the last one is the newest
        }

        $subs = [];
        foreach ($groups as $group) {
            $row    = $group['latest'];
            $anchor = min($group['dates']);
            $cycle  = self::normalizeCycle($row['cycle']);
            $amount = (float) $row['amount'];
            $subs[] = [
                'id'          => (int) $row['id'],
                'description' => (string) $row['description'],
                'category'    => (string) $row['category'],
                'amount'      => $amount,
                'cycle'       => $cycle,
                'anchor'      => $anchor,
            ] + self::status($anchor, $cycle, $group['dates'], $today) + [
                'monthly_equivalent' => self::monthlyEquivalent($amount, $cycle),
            ];
        }
        usort($subs, fn($a, $b) => [$b['amount'], $a['description']] <=> [$a['amount'], $b['description']]);
        return $subs;
    }

    /** The load() row of one subscription by its description, or null. */
    public static function forDescription(PDO $pdo, int $tenantId, string $description, string $today): ?array
    {
        foreach (self::load($pdo, $tenantId, $today) as $sub) {
            if (self::key($sub['description']) === self::key($description)) {
                return $sub;
            }
        }
        return null;
    }
}
