<?php

namespace App\Helpers;

use DateTime;
use PDO;
use PDOException;
use Throwable;

/**
 * Instalment plans: car loans, card instalment plans, personal loans. All plan amounts are AED.
 *
 * Instalments 1..installment_count are monthly from first_due_date. Every instalment is
 * installment_amount except the last, which is whatever is left of total_amount. Instalments up to
 * paid_before were paid before the plan was entered; a later one is paid when installment_payments
 * has a row for it. That row is tied to a normal expense and disappears with it (ON DELETE CASCADE).
 *
 * For the dashboard: InstallmentHelper::upcoming($pdo, $tenantId, 30).
 */
class InstallmentHelper
{
    public const TYPES = ['loan' => 'Loan', 'card' => 'Card instalment plan', 'other' => 'Other'];
    public const TAG = 'installment';
    public const MAX_COUNT = 600;
    public const MAX_AMOUNT = 99999999.99;

    /** True once migrations/2027_01_02_loans.sql has been run. Call outside a transaction. */
    public static function ready(PDO $pdo): bool
    {
        static $ready = [];
        $key = spl_object_id($pdo);
        if (!isset($ready[$key])) {
            try {
                $pdo->query("SELECT 1 FROM installment_payments LIMIT 0");
                $pdo->query("SELECT 1 FROM installment_plans LIMIT 0");
                $ready[$key] = true;
            } catch (PDOException $e) {
                $ready[$key] = false;
            }
        }
        return $ready[$key];
    }

    // ── Schedule ──────────────────────────────────────────────────────────────

    /** Due date of instalment $no (1-based), on the original day or the month's last day when shorter. */
    public static function dueDate(string $firstDue, int $no): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', substr($firstDue, 0, 10)));
        $months = $y * 12 + ($m - 1) + ($no - 1);
        $y = intdiv($months, 12);
        $m = $months % 12 + 1;
        $last = (int) date('t', mktime(12, 0, 0, $m, 1, $y));
        return sprintf('%04d-%02d-%02d', $y, $m, min($d, $last));
    }

    /** Amount of instalment $no; the last one absorbs the rounding. */
    public static function amountFor(array $plan, int $no): float
    {
        $count = (int) $plan['installment_count'];
        $each  = (float) $plan['installment_amount'];
        return $no < $count ? round($each, 2) : round((float) $plan['total_amount'] - $each * ($count - 1), 2);
    }

    /**
     * Progress of a plan. $paidNos are the instalment numbers with a payment row.
     *
     * Adds: unpaid (list of no, due_date, amount), paid_count, left_count, remaining_amount,
     * paid_amount, percent, next (first unpaid or null), overdue_count, overdue_amount, end_date,
     * last_amount, is_done.
     */
    public static function summarize(array $plan, array $paidNos, ?string $today = null): array
    {
        $today = $today ?? date('Y-m-d');
        $count = (int) $plan['installment_count'];
        $paid  = array_flip(array_map('intval', $paidNos));
        $unpaid = [];
        $remaining = $overdueAmount = 0.0;
        $overdue = 0;
        for ($no = (int) $plan['paid_before'] + 1; $no <= $count; $no++) {
            if (isset($paid[$no])) {
                continue;
            }
            $row = ['no' => $no, 'due_date' => self::dueDate($plan['first_due_date'], $no), 'amount' => self::amountFor($plan, $no)];
            $unpaid[] = $row;
            $remaining += $row['amount'];
            if ($row['due_date'] < $today) {
                $overdue++;
                $overdueAmount += $row['amount'];
            }
        }
        $total = (float) $plan['total_amount'];
        $plan['unpaid']           = $unpaid;
        $plan['left_count']       = count($unpaid);
        $plan['paid_count']       = $count - count($unpaid);
        $plan['remaining_amount'] = round($remaining, 2);
        $plan['paid_amount']      = round($total - $remaining, 2);
        $plan['percent']          = $total > 0 ? max(0.0, min(100.0, ($total - $remaining) / $total * 100)) : 0.0;
        $plan['next']             = $unpaid[0] ?? null;
        $plan['overdue_count']    = $overdue;
        $plan['overdue_amount']   = round($overdueAmount, 2);
        $plan['end_date']         = self::dueDate($plan['first_due_date'], $count);
        $plan['last_amount']      = self::amountFor($plan, $count);
        $plan['is_done']          = $unpaid === [];
        return $plan;
    }

    /** All plans of the tenant with summarize() applied; [] when the migration has not been run. */
    public static function plans(PDO $pdo, int $tenantId, bool $activeOnly = false, ?string $today = null): array
    {
        if (!self::ready($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT * FROM installment_plans WHERE tenant_id = ?" . ($activeOnly ? " AND status = 'active'" : '') . " ORDER BY name, id");
        $stmt->execute([$tenantId]);
        $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$plans) {
            return [];
        }
        $paid = [];
        $stmt = $pdo->prepare("SELECT plan_id, installment_no FROM installment_payments WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $paid[(int) $r['plan_id']][] = (int) $r['installment_no'];
        }
        return array_map(function ($p) use ($paid, $today) {
            $p = self::summarize($p, $paid[(int) $p['id']] ?? [], $today);
            $p['payment_count'] = count($paid[(int) $p['id']] ?? []);
            return $p;
        }, $plans);
    }

    /**
     * Unpaid instalments of active plans that are overdue or due within $days days, soonest first.
     *
     * @return array<int, array{plan_id:int, name:string, plan_type:string, no:int, count:int, amount:float,
     *               due_date:string, days_to_due:int, overdue:bool, reminder:bool}> amounts in AED
     */
    public static function upcoming(PDO $pdo, int $tenantId, int $days = 30, ?string $today = null): array
    {
        $today = $today ?? date('Y-m-d');
        $until = date('Y-m-d', strtotime($today . ' 12:00:00 +' . max(0, $days) . ' days'));
        $out = [];
        foreach (self::plans($pdo, $tenantId, true, $today) as $p) {
            foreach ($p['unpaid'] as $u) {
                if ($u['due_date'] > $until) {
                    break;
                }
                $daysToDue = (int) (new DateTime($today))->diff(new DateTime($u['due_date']))->format('%r%a');
                $out[] = [
                    'plan_id'     => (int) $p['id'],
                    'name'        => $p['name'],
                    'plan_type'   => $p['plan_type'],
                    'no'          => $u['no'],
                    'count'       => (int) $p['installment_count'],
                    'amount'      => $u['amount'],
                    'due_date'    => $u['due_date'],
                    'days_to_due' => $daysToDue,
                    'overdue'     => $daysToDue < 0,
                    'reminder'    => (int) $p['reminder_enabled'] === 1,
                ];
            }
        }
        usort($out, fn($a, $b) => [$a['due_date'], $a['plan_id'], $a['no']] <=> [$b['due_date'], $b['plan_id'], $b['no']]);
        return $out;
    }

    /** Everything still to pay on active plans, in AED (a liability in Net Worth). */
    public static function remainingTotal(PDO $pdo, int $tenantId): float
    {
        return round(array_sum(array_column(self::plans($pdo, $tenantId, true), 'remaining_amount')), 2);
    }

    /** Unpaid instalments of active plans due before the same day next year, overdue ones included (AED). */
    public static function dueWithinYear(PDO $pdo, int $tenantId, ?string $today = null): float
    {
        $today = $today ?? date('Y-m-d');
        $limit = self::dueDate($today, 13);
        $sum = 0.0;
        foreach (self::plans($pdo, $tenantId, true, $today) as $p) {
            foreach ($p['unpaid'] as $u) {
                if ($u['due_date'] >= $limit) {
                    break;
                }
                $sum += $u['amount'];
            }
        }
        return round($sum, 2);
    }

    /**
     * Recorded payments with their expense, newest instalment first, grouped by plan id.
     *
     * @return array<int, array<int, array>>
     */
    public static function payments(PDO $pdo, int $tenantId): array
    {
        if (!self::ready($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT p.id, p.plan_id, p.installment_no, p.expense_id, e.amount, e.expense_date, e.payment_method, e.balance_bank_id,
                                      c.bank_name AS card_bank, c.card_name, b.bank_name
                                 FROM installment_payments p
                                 JOIN expenses e ON e.id = p.expense_id AND e.tenant_id = p.tenant_id
                                 LEFT JOIN cards c ON c.id = e.card_id AND c.tenant_id = p.tenant_id
                                 LEFT JOIN banks b ON b.id = e.balance_bank_id AND b.tenant_id = p.tenant_id
                                WHERE p.tenant_id = ?
                                ORDER BY p.installment_no DESC");
        $stmt->execute([$tenantId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['plan_id']][] = $r;
        }
        return $out;
    }

    // ── Plans: add / edit / close / delete ────────────────────────────────────

    /**
     * Validate the plan form. Returns the clean column values, or a message for the user.
     * 'source' is "", "card:<id>" or "bank:<id>".
     *
     * @return array<string, mixed>|string
     */
    public static function validate(PDO $pdo, int $tenantId, array $in)
    {
        $str = fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';

        $name = $str('name');
        if ($name === '' || mb_strlen($name) > 100) {
            return 'Enter a plan name (up to 100 characters).';
        }
        $type = $str('plan_type');
        if (!isset(self::TYPES[$type])) {
            return 'Choose a valid plan type.';
        }
        if (!Categories::isExpense($str('category'))) {
            return 'Choose a valid category.';
        }
        $total = filter_var($str('total_amount'), FILTER_VALIDATE_FLOAT);
        if ($total === false || round($total, 2) <= 0 || $total > self::MAX_AMOUNT) {
            return 'Enter a total greater than 0 (up to 99,999,999.99).';
        }
        $total = round($total, 2);
        $count = filter_var($str('installment_count'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_COUNT]]);
        if ($count === false) {
            return 'Enter the number of instalments (1 to ' . self::MAX_COUNT . ').';
        }
        $eachRaw = $str('installment_amount');
        $each = $eachRaw === '' ? $total / $count : filter_var($eachRaw, FILTER_VALIDATE_FLOAT);
        if ($each === false || !is_finite($each) || round($each, 2) <= 0) {
            return 'Enter a valid instalment amount, or leave it empty to split the total equally.';
        }
        $each = $count === 1 ? $total : round($each, 2);
        if (round($total - $each * ($count - 1), 2) <= 0) {
            return 'The instalments add up to more than the total payable. Check the total, the number and the amount.';
        }
        $first = $str('first_due_date');
        $d = DateTime::createFromFormat('!Y-m-d', $first);
        if (!$d || $d->format('Y-m-d') !== $first || $first < '2000-01-01' || $first > '2100-12-31') {
            return 'Enter a valid first due date.';
        }
        $before = filter_var($str('paid_before') === '' ? '0' : $str('paid_before'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $count - 1]]);
        if ($before === false) {
            return 'Instalments already paid must be between 0 and ' . ($count - 1) . '.';
        }

        $cardId = $bankId = null;
        $source = $str('source');
        if ($source !== '') {
            $resolved = self::resolveSource($pdo, $tenantId, $source);
            if (is_string($resolved)) {
                return $resolved;
            }
            $cardId = $resolved['card_id'];
            $bankId = $cardId === null ? $resolved['bank_id'] : null;
        }

        return [
            'name' => $name, 'plan_type' => $type, 'total_amount' => $total, 'installment_count' => $count,
            'installment_amount' => $each, 'first_due_date' => $first, 'paid_before' => $before,
            'category' => $str('category'), 'default_card_id' => $cardId, 'default_bank_id' => $bankId,
            'reminder_enabled' => $str('reminder_enabled') === '1' ? 1 : 0,
        ];
    }

    /** Save a new plan from validate() data and return its id. */
    public static function create(PDO $pdo, int $tenantId, int $userId, array $data): int
    {
        $cols = array_keys($data); // fixed keys from validate(), never user input
        $pdo->prepare("INSERT INTO installment_plans (tenant_id, created_by, " . implode(', ', $cols) . ") VALUES (?, ?" . str_repeat(', ?', count($cols)) . ")")
            ->execute(array_merge([$tenantId, $userId], array_values($data)));
        return (int) $pdo->lastInsertId();
    }

    /**
     * Update a plan. Once a payment is recorded the schedule (total, number, amount, first date,
     * already paid) is fixed, so paid instalments keep their number and amount.
     * Returns null on success, otherwise a message for the user.
     */
    public static function update(PDO $pdo, int $tenantId, int $planId, array $data): ?string
    {
        return self::transaction($pdo, function () use ($pdo, $tenantId, $planId, $data) {
            $plan = self::lock($pdo, $tenantId, $planId);
            if (!$plan) {
                return 'Plan not found.';
            }
            if (self::lockedPaidNos($pdo, $tenantId, $planId)) {
                $changed = abs((float) $plan['total_amount'] - $data['total_amount']) >= 0.005
                    || abs((float) $plan['installment_amount'] - $data['installment_amount']) >= 0.005
                    || (int) $plan['installment_count'] !== $data['installment_count']
                    || (int) $plan['paid_before'] !== $data['paid_before']
                    || substr($plan['first_due_date'], 0, 10) !== $data['first_due_date'];
                if ($changed) {
                    return 'The amounts and dates are fixed once an instalment is paid here. Undo the payments first to change them.';
                }
            }
            $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($data)));
            $pdo->prepare("UPDATE installment_plans SET $set WHERE id = ? AND tenant_id = ?")
                ->execute(array_merge(array_values($data), [$planId, $tenantId]));
            return null;
        });
    }

    /** Close or reopen a plan. Returns false when it is not the tenant's. */
    public static function setStatus(PDO $pdo, int $tenantId, int $planId, string $status): bool
    {
        $status = $status === 'closed' ? 'closed' : 'active';
        $stmt = $pdo->prepare("SELECT 1 FROM installment_plans WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$planId, $tenantId]);
        if (!$stmt->fetchColumn()) {
            return false;
        }
        $pdo->prepare("UPDATE installment_plans SET status = ? WHERE id = ? AND tenant_id = ?")->execute([$status, $planId, $tenantId]);
        return true;
    }

    /** Delete a plan and its payment links; the expenses stay. Returns false when it is not the tenant's. */
    public static function delete(PDO $pdo, int $tenantId, int $planId): bool
    {
        $stmt = $pdo->prepare("DELETE FROM installment_plans WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$planId, $tenantId]);
        return $stmt->rowCount() > 0;
    }

    // ── Pay / undo ────────────────────────────────────────────────────────────

    /**
     * Resolve "cash", "card:<id>" or "bank:<id>" for the tenant. bank_id is the bank the money leaves:
     * the chosen bank, a debit card's bank, or null (cash, credit card, debit card without a bank).
     *
     * @return array{method: string, card_id: ?int, bank_id: ?int}|string
     */
    public static function resolveSource(PDO $pdo, int $tenantId, string $source)
    {
        if ($source === 'cash') {
            return ['method' => 'Cash', 'card_id' => null, 'bank_id' => null];
        }
        if (!preg_match('/^(card|bank):([1-9]\d{0,9})$/', $source, $m)) {
            return 'Choose how the instalment is paid.';
        }
        $id = (int) $m[2];
        if ($m[1] === 'bank') {
            return BalanceHelper::bank($pdo, $tenantId, $id)
                ? ['method' => 'Cash', 'card_id' => null, 'bank_id' => $id]
                : 'Choose a valid bank.';
        }
        $stmt = $pdo->prepare("SELECT id, bank_name, card_type, bank_id FROM cards WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$id, $tenantId]);
        $card = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$card) {
            return 'Choose a valid card.';
        }
        // Same rule as expenses: only debit cards move a bank balance (legacy cards match by bank name)
        $bankId = null;
        if (strtolower((string) $card['card_type']) === 'debit') {
            if (!empty($card['bank_id'])) {
                $bankId = BalanceHelper::bank($pdo, $tenantId, (int) $card['bank_id']) ? (int) $card['bank_id'] : null;
            } else {
                $stmt = $pdo->prepare("SELECT id FROM banks WHERE tenant_id = ? AND bank_name = ? ORDER BY is_default DESC, id ASC LIMIT 1");
                $stmt->execute([$tenantId, $card['bank_name']]);
                $bankId = (int) $stmt->fetchColumn() ?: null;
            }
        }
        return ['method' => 'Card', 'card_id' => $id, 'bank_id' => $bankId];
    }

    /**
     * Pay instalment $no: creates the expense, moves the bank balance and links both, all or nothing.
     * $no must be the plan's first unpaid instalment, so a repeated submission cannot pay the next one.
     * Returns null on success, otherwise a message for the user.
     */
    public static function pay(PDO $pdo, int $tenantId, int $userId, int $planId, int $no, string $source, string $date, bool $deduct = true): ?string
    {
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date || $date < '2000-01-01' || $date > date('Y-m-d')) {
            return 'Enter a valid payment date that is not in the future.';
        }
        $src = self::resolveSource($pdo, $tenantId, $source);
        if (is_string($src)) {
            return $src;
        }
        $bankId = $deduct ? $src['bank_id'] : null;

        // Any rate is looked up before the transaction, so a slow request never holds row locks
        $rate = 1.0;
        if ($bankId !== null) {
            $bankCur = strtoupper((string) (BalanceHelper::bank($pdo, $tenantId, $bankId)['currency'] ?? '') ?: 'AED');
            if ($bankCur !== 'AED') {
                $rate = ExchangeRateHelper::getRate($bankCur, 'AED', $pdo);
                if ($rate <= 0 || $rate === 1.0) { // exactly 1.0 = no rate known
                    return "No exchange rate is available for $bankCur right now. Please try again later.";
                }
            }
        }

        try {
            return self::transaction($pdo, function () use ($pdo, $tenantId, $userId, $planId, $no, $src, $bankId, $rate, $date) {
                $plan = self::lock($pdo, $tenantId, $planId);
                if (!$plan) {
                    return 'Plan not found.';
                }
                if ($plan['status'] !== 'active') {
                    return 'This plan is closed. Reopen it to record a payment.';
                }
                $paidNos = self::lockedPaidNos($pdo, $tenantId, $planId);
                $next = self::summarize($plan, $paidNos)['next'];
                if ($next === null || $next['no'] !== $no) {
                    return in_array($no, $paidNos, true) ? "Instalment $no is already paid." : 'This is not the next unpaid instalment. Please reload the page.';
                }

                $amount = $next['amount'];
                $balanceAmount = null;
                if ($bankId !== null) {
                    $balanceAmount = round($amount / $rate, 2); // in the bank's currency
                    if (!BalanceHelper::adjust($pdo, $tenantId, $userId, $bankId, -$balanceAmount, $date)) {
                        return 'The bank no longer exists. Choose another payment source.';
                    }
                }

                $desc = $plan['name'] . ' - instalment ' . $no . ' of ' . (int) $plan['installment_count'];
                $pdo->prepare("INSERT INTO expenses (user_id, tenant_id, spent_by_user_id, amount, description, category, payment_method, card_id, balance_bank_id, expense_date, is_subscription, currency, original_amount, tags, cashback_earned, is_fixed, balance_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$userId, $tenantId, $userId, $amount, $desc, $plan['category'], $src['method'], $src['card_id'], $bankId, $date, 0, 'AED', null, self::TAG, 0, 1, $balanceAmount]);
                $expenseId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO installment_payments (tenant_id, plan_id, installment_no, amount, expense_id, created_by) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$tenantId, $planId, $no, $amount, $expenseId, $userId]);
                return null;
            });
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && preg_match('/uniq_installment_no|installment_payments\.plan_id/', $e->getMessage())) {
                return "Instalment $no is already paid.";
            }
            throw $e;
        }
    }

    /**
     * Undo a payment: gives the bank its money back and deletes the expense, so the instalment is
     * unpaid again. Returns null on success, otherwise a message for the user.
     */
    public static function undo(PDO $pdo, int $tenantId, int $userId, int $paymentId): ?string
    {
        $stmt = $pdo->prepare("SELECT plan_id FROM installment_payments WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$paymentId, $tenantId]);
        $planId = (int) $stmt->fetchColumn();
        if ($planId <= 0) {
            return 'Payment not found. It may already be undone.';
        }
        $hasRefunds = SubscriptionHelper::hasExpenseColumn($pdo, 'refund_of_expense_id');
        return self::transaction($pdo, function () use ($pdo, $tenantId, $userId, $planId, $paymentId, $hasRefunds) {
            self::lock($pdo, $tenantId, $planId);
            $stmt = $pdo->prepare("SELECT expense_id FROM installment_payments WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$paymentId, $tenantId]);
            $expenseId = (int) $stmt->fetchColumn();
            if ($expenseId <= 0) {
                return 'Payment not found. It may already be undone.';
            }
            $stmt = $pdo->prepare("SELECT amount, balance_amount, balance_bank_id, expense_date FROM expenses WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$expenseId, $tenantId]);
            $expense = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($hasRefunds) {
                // The refunds returned part of this money already; deleting the expense would leave them behind
                $stmt = $pdo->prepare("SELECT id FROM expenses WHERE refund_of_expense_id = ? AND tenant_id = ? LIMIT 1 FOR UPDATE");
                $stmt->execute([$expenseId, $tenantId]);
                if ($stmt->fetchColumn()) {
                    return 'The expense of this payment has refunds. Delete those refunds on the Expenses page first, then undo the payment.';
                }
            }
            if ($expense && $expense['balance_bank_id'] !== null) {
                if ($expense['balance_amount'] === null) {
                    return 'The bank amount of this payment is unknown. Delete the expense on the Expenses page instead.';
                }
                BalanceHelper::adjust($pdo, $tenantId, $userId, (int) $expense['balance_bank_id'], (float) $expense['balance_amount'], $expense['expense_date']);
            }
            $pdo->prepare("DELETE FROM installment_payments WHERE id = ? AND tenant_id = ?")->execute([$paymentId, $tenantId]);
            $pdo->prepare("DELETE FROM expenses WHERE id = ? AND tenant_id = ?")->execute([$expenseId, $tenantId]);
            return null;
        });
    }

    // ── Internals (inside a transaction) ──────────────────────────────────────

    private static function lock(PDO $pdo, int $tenantId, int $planId): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM installment_plans WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $stmt->execute([$planId, $tenantId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return int[] */
    private static function lockedPaidNos(PDO $pdo, int $tenantId, int $planId): array
    {
        $stmt = $pdo->prepare("SELECT installment_no FROM installment_payments WHERE plan_id = ? AND tenant_id = ? FOR UPDATE");
        $stmt->execute([$planId, $tenantId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Run $work in a transaction; a returned message rolls it back and is passed on. */
    private static function transaction(PDO $pdo, callable $work): ?string
    {
        $pdo->beginTransaction();
        try {
            $error = $work();
            $error === null ? $pdo->commit() : $pdo->rollBack();
            return $error;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
