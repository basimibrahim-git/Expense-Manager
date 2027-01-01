<?php

namespace App\Helpers;

use PDO;

/**
 * Monthly category budgets including the amount carried over from earlier months.
 *
 * When a month's budget has "carry unused amount to next month" on (budgets.rollover), what is left
 * of its effective budget is added to the next month's budget for the same category:
 *     effective(month) = own amount + max(0, effective(previous) - spent(previous))
 * Overspending is never carried. A month without a budget for the category breaks the chain.
 * Nothing is stored: editing an old expense or budget changes the result immediately.
 */
class BudgetHelper
{
    /** How many earlier months can contribute to a month's budget. */
    public const MAX_MONTHS_BACK = 12;

    /** @var \WeakMap<PDO, bool>|null */
    private static ?\WeakMap $available = null;

    /** True when budgets.rollover exists (migrations/2027_01_02_alerts_budgets.sql was run). */
    public static function rolloverAvailable(PDO $pdo): bool
    {
        self::$available ??= new \WeakMap();
        if (!isset(self::$available[$pdo])) {
            try {
                self::$available[$pdo] = $pdo->query("SELECT rollover FROM budgets LIMIT 0") !== false;
            } catch (\Throwable $e) {
                self::$available[$pdo] = false;
            }
        }
        return self::$available[$pdo];
    }

    /**
     * Every budget of the month, keyed by category.
     *
     * @return array<string, array{base: float, carried: float, effective: float, rollover: bool}>
     */
    public static function effective(PDO $pdo, int $tenantId, int $month, int $year): array
    {
        return self::compute($pdo, $tenantId, $month, $year)['budgets'];
    }

    /**
     * Amounts carried into the month per category, also for categories that have no saved budget in
     * that month yet (used by the budget form). Only amounts above zero are returned.
     *
     * @return array<string, float>
     */
    public static function carriedInto(PDO $pdo, int $tenantId, int $month, int $year): array
    {
        return self::compute($pdo, $tenantId, $month, $year)['carried'];
    }

    /**
     * At most two queries: the budgets of the last 13 months, and (only when something can be
     * carried) the spending per category and month.
     *
     * @return array{budgets: array, carried: array<string, float>}
     */
    private static function compute(PDO $pdo, int $tenantId, int $month, int $year): array
    {
        $target = $year * 12 + $month - 1; // months since year 0
        $hasRollover = self::rolloverAvailable($pdo);
        $first = $hasRollover ? $target - self::MAX_MONTHS_BACK : $target;

        // ORDER BY id: legacy data can hold several rows per category and month; the latest one wins
        $stmt = $pdo->prepare(
            "SELECT category, amount, month, year" . ($hasRollover ? ", rollover" : ", 0 AS rollover") . "
               FROM budgets
              WHERE tenant_id = ? AND (year * 12 + month - 1) BETWEEN ? AND ?
              ORDER BY id"
        );
        $stmt->execute([$tenantId, $first, $target]);

        $byMonth = [];
        $needSpending = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $index = (int) $row['year'] * 12 + (int) $row['month'] - 1;
            $rollover = (int) $row['rollover'] === 1;
            $byMonth[$index][(string) $row['category']] = ['amount' => (float) $row['amount'], 'rollover' => $rollover];
            $needSpending = $needSpending || ($rollover && $index < $target);
        }

        $spent = [];
        if ($needSpending) {
            $stmt = $pdo->prepare(
                "SELECT category, YEAR(expense_date) AS y, MONTH(expense_date) AS m, SUM(amount) AS total
                   FROM expenses
                  WHERE tenant_id = ? AND expense_date >= ? AND expense_date < ?
                  GROUP BY category, YEAR(expense_date), MONTH(expense_date)"
            );
            $stmt->execute([$tenantId, self::firstDay($first), self::firstDay($target)]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $spent[(int) $row['y'] * 12 + (int) $row['m'] - 1][(string) $row['category']] = (float) $row['total'];
            }
        }

        $carried = [];
        for ($i = $first; $i < $target; $i++) {
            $next = [];
            foreach ($byMonth[$i] ?? [] as $category => $budget) {
                if (!$budget['rollover']) {
                    continue;
                }
                $left = round($budget['amount'] + ($carried[$category] ?? 0.0) - ($spent[$i][$category] ?? 0.0), 2);
                if ($left > 0) {
                    $next[$category] = $left;
                }
            }
            $carried = $next;
        }

        $budgets = [];
        foreach ($byMonth[$target] ?? [] as $category => $budget) {
            $extra = $carried[$category] ?? 0.0;
            $budgets[$category] = [
                'base'      => $budget['amount'],
                'carried'   => $extra,
                'effective' => round($budget['amount'] + $extra, 2),
                'rollover'  => $budget['rollover'],
            ];
        }
        return ['budgets' => $budgets, 'carried' => $carried];
    }

    private static function firstDay(int $monthIndex): string
    {
        return sprintf('%04d-%02d-01', intdiv($monthIndex, 12), $monthIndex % 12 + 1);
    }
}
