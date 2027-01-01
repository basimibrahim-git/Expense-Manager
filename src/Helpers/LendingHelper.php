<?php

namespace App\Helpers;

use PDO;
use PDOException;
use Throwable;

/**
 * Money lent to others: what was repaid and what is still open.
 *
 * Repayments are rows in lending_repayments, in the loan's own currency, and the loan's status
 * follows them: none = Pending, some = Partially Paid, all = Paid. Loans without any repayment row
 * (recorded before that table existed) keep their old meaning: Paid = fully repaid, anything else =
 * the full amount is open. Bank balances are never touched, as lending does not move them either.
 */
class LendingHelper
{
    /** True once migrations/2027_01_02_loans.sql has been run. Call outside a transaction. */
    public static function ready(PDO $pdo): bool
    {
        static $ready = [];
        $key = spl_object_id($pdo);
        if (!isset($ready[$key])) {
            try {
                $pdo->query("SELECT 1 FROM lending_repayments LIMIT 0");
                $ready[$key] = true;
            } catch (PDOException $e) {
                $ready[$key] = false;
            }
        }
        return $ready[$key];
    }

    /**
     * Repaid and remaining amount of one loan, in its currency.
     *
     * @return array{repaid: float, remaining: float}
     */
    public static function position(float $amount, string $status, float $repaidSum, int $repayments): array
    {
        if ($repayments === 0) {
            $repaid = $status === 'Paid' ? $amount : 0.0;
        } else {
            $repaid = $repaidSum;
        }
        return ['repaid' => round($repaid, 2), 'remaining' => max(0.0, round($amount - $repaid, 2))];
    }

    /**
     * Add 'repaid', 'remaining' and 'repayment_count' to lending_tracker rows of one tenant.
     * Rows need id, amount and status.
     */
    public static function attach(PDO $pdo, int $tenantId, array $loans): array
    {
        $sums = [];
        if ($loans && self::ready($pdo)) {
            $stmt = $pdo->prepare("SELECT lending_id, SUM(amount) AS repaid, COUNT(*) AS cnt FROM lending_repayments WHERE tenant_id = ? GROUP BY lending_id");
            $stmt->execute([$tenantId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $sums[(int) $r['lending_id']] = $r;
            }
        }
        foreach ($loans as $i => $loan) {
            $s = $sums[(int) $loan['id']] ?? ['repaid' => 0, 'cnt' => 0];
            $loans[$i] += self::position((float) $loan['amount'], (string) $loan['status'], (float) $s['repaid'], (int) $s['cnt']);
            $loans[$i]['repayment_count'] = (int) $s['cnt'];
        }
        return $loans;
    }

    /**
     * Family totals in AED (INR loans at today's rate).
     *
     * @return array{pending: float, recovered: float, open_count: int, unknown_partial: int}
     *         unknown_partial = open loans marked Partially Paid without any recorded repayment
     */
    public static function totals(PDO $pdo, int $tenantId): array
    {
        $stmt = $pdo->prepare("SELECT id, amount, currency, status FROM lending_tracker WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);
        $out = ['pending' => 0.0, 'recovered' => 0.0, 'open_count' => 0, 'unknown_partial' => 0];
        foreach (self::attach($pdo, $tenantId, $stmt->fetchAll(PDO::FETCH_ASSOC)) as $loan) {
            $rate = strtoupper((string) $loan['currency']) === 'INR' ? ExchangeRateHelper::getRate('INR', 'AED', $pdo) : 1.0;
            $out['pending']   += $loan['remaining'] * $rate;
            $out['recovered'] += $loan['repaid'] * $rate;
            if ($loan['remaining'] > 0) {
                $out['open_count']++;
                if ($loan['status'] === 'Partially Paid' && $loan['repayment_count'] === 0) {
                    $out['unknown_partial']++;
                }
            }
        }
        $out['pending']   = round($out['pending'], 2);
        $out['recovered'] = round($out['recovered'], 2);
        return $out;
    }

    /**
     * Repayments of the tenant's loans, newest first, grouped by loan id.
     *
     * @return array<int, array<int, array>>
     */
    public static function history(PDO $pdo, int $tenantId): array
    {
        if (!self::ready($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT r.id, r.lending_id, r.amount, r.repaid_on, r.note, u.name AS user_name
                                 FROM lending_repayments r
                                 LEFT JOIN users u ON u.id = r.created_by AND u.tenant_id = r.tenant_id
                                WHERE r.tenant_id = ?
                                ORDER BY r.repaid_on DESC, r.id DESC");
        $stmt->execute([$tenantId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['lending_id']][] = $r;
        }
        return $out;
    }

    /** Record one repayment. Returns null on success, otherwise a message for the user. */
    public static function record(PDO $pdo, int $tenantId, int $userId, int $loanId, float $amount, string $date, string $note = ''): ?string
    {
        $d = \DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date || $date > date('Y-m-d') || $date < '2000-01-01') {
            return 'Enter a valid repayment date that is not in the future.';
        }
        $amount = round($amount, 2);
        if (!is_finite($amount) || $amount <= 0) {
            return 'Enter a repayment amount greater than 0.';
        }
        if (mb_strlen($note) > 255) {
            return 'The note can have up to 255 characters.';
        }
        return self::transaction($pdo, function () use ($pdo, $tenantId, $userId, $loanId, $amount, $date, $note) {
            $loan = self::lock($pdo, $tenantId, $loanId);
            if (!$loan) {
                return 'Loan not found.';
            }
            if ($loan['remaining'] <= 0) {
                return 'This loan is already fully repaid.';
            }
            if ($amount > $loan['remaining']) {
                return 'The repayment is more than the remaining ' . $loan['currency'] . ' ' . number_format($loan['remaining'], 2) . '.';
            }
            if ($date < substr((string) $loan['lent_date'], 0, 10)) {
                return 'The repayment date is before the money was lent.';
            }
            self::insert($pdo, $tenantId, $userId, $loanId, $amount, $date, $note);
            self::syncStatus($pdo, $tenantId, $loanId);
            return null;
        });
    }

    /**
     * Mark loans as paid: the remaining amount of each becomes a repayment dated today.
     * Loans of other families and fully repaid ones are skipped. Returns the number of loans settled.
     *
     * @param int[] $loanIds
     */
    public static function settle(PDO $pdo, int $tenantId, int $userId, array $loanIds): int
    {
        $loanIds = array_unique(array_map('intval', $loanIds));
        sort($loanIds); // always lock in the same order
        $count = 0;
        self::transaction($pdo, function () use ($pdo, $tenantId, $userId, $loanIds, &$count) {
            foreach ($loanIds as $id) {
                $loan = self::lock($pdo, $tenantId, $id);
                if ($loan && $loan['remaining'] > 0) {
                    self::insert($pdo, $tenantId, $userId, $id, $loan['remaining'], date('Y-m-d'), 'Marked as paid');
                    self::syncStatus($pdo, $tenantId, $id);
                    $count++;
                }
            }
            return null;
        });
        return $count;
    }

    /** Delete one repayment and reopen its loan. Returns false when it is not the tenant's. */
    public static function deleteRepayment(PDO $pdo, int $tenantId, int $repaymentId): bool
    {
        $stmt = $pdo->prepare("SELECT lending_id FROM lending_repayments WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$repaymentId, $tenantId]);
        $loanId = (int) $stmt->fetchColumn();
        if ($loanId <= 0) {
            return false;
        }
        $deleted = false;
        self::transaction($pdo, function () use ($pdo, $tenantId, $repaymentId, $loanId, &$deleted) {
            if (!self::lock($pdo, $tenantId, $loanId)) {
                return 'Loan not found.';
            }
            $stmt = $pdo->prepare("DELETE FROM lending_repayments WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$repaymentId, $tenantId]);
            $deleted = $stmt->rowCount() > 0;
            if ($deleted) { // a second click found nothing to delete: leave the status alone
                self::syncStatus($pdo, $tenantId, $loanId);
            }
            return null;
        });
        return $deleted;
    }

    /**
     * Update a loan's details. The amount cannot go below what was repaid and the currency is fixed
     * once repayments exist. Returns null on success, otherwise a message for the user.
     */
    public static function updateLoan(PDO $pdo, int $tenantId, int $loanId, string $name, float $amount, string $currency, string $lentDate, ?string $dueDate, string $notes): ?string
    {
        $ready = self::ready($pdo);
        return self::transaction($pdo, function () use ($pdo, $ready, $tenantId, $loanId, $name, $amount, $currency, $lentDate, $dueDate, $notes) {
            $loan = self::lock($pdo, $tenantId, $loanId, $ready);
            if (!$loan) {
                return 'Loan not found.';
            }
            if ($loan['repayment_count'] > 0) {
                if (round($amount, 2) < $loan['repaid']) {
                    return 'The amount cannot be less than the ' . $loan['currency'] . ' ' . number_format($loan['repaid'], 2) . ' already repaid.';
                }
                if ($currency !== $loan['currency']) {
                    return 'The currency cannot change once repayments are recorded.';
                }
            }
            $stmt = $pdo->prepare("UPDATE lending_tracker SET borrower_name = ?, amount = ?, currency = ?, lent_date = ?, due_date = ?, notes = ? WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$name, $amount, $currency, $lentDate, $dueDate, $notes, $loanId, $tenantId]);
            if ($loan['repayment_count'] > 0) {
                self::syncStatus($pdo, $tenantId, $loanId);
            }
            return null;
        });
    }

    // ── Internals (all inside a transaction) ──────────────────────────────────

    /** Lock a tenant's loan and return it with repaid / remaining / repayment_count, or null. */
    private static function lock(PDO $pdo, int $tenantId, int $loanId, bool $withRepayments = true): ?array
    {
        $stmt = $pdo->prepare("SELECT id, amount, COALESCE(currency, 'AED') AS currency, status, lent_date FROM lending_tracker WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $stmt->execute([$loanId, $tenantId]);
        $loan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$loan) {
            return null;
        }
        $amounts = $withRepayments ? self::lockedRepayments($pdo, $tenantId, $loanId) : [];
        $loan += self::position((float) $loan['amount'], (string) $loan['status'], array_sum($amounts), count($amounts));
        $loan['repayment_count'] = count($amounts);
        return $loan;
    }

    /** Locking read: a plain one could miss a repayment committed after this transaction started. */
    private static function lockedRepayments(PDO $pdo, int $tenantId, int $loanId): array
    {
        $stmt = $pdo->prepare("SELECT amount FROM lending_repayments WHERE tenant_id = ? AND lending_id = ? FOR UPDATE");
        $stmt->execute([$tenantId, $loanId]);
        return array_map('floatval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function insert(PDO $pdo, int $tenantId, int $userId, int $loanId, float $amount, string $date, string $note): void
    {
        $pdo->prepare("INSERT INTO lending_repayments (tenant_id, lending_id, amount, repaid_on, note, created_by) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$tenantId, $loanId, $amount, $date, $note === '' ? null : $note, $userId]);
    }

    /** Set the status from the recorded repayments. */
    private static function syncStatus(PDO $pdo, int $tenantId, int $loanId): void
    {
        $stmt = $pdo->prepare("SELECT amount FROM lending_tracker WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$loanId, $tenantId]);
        $amount = round((float) $stmt->fetchColumn(), 2);
        $repaid = round(array_sum(self::lockedRepayments($pdo, $tenantId, $loanId)), 2);
        $status = $repaid <= 0 ? 'Pending' : ($repaid >= $amount ? 'Paid' : 'Partially Paid');
        $pdo->prepare("UPDATE lending_tracker SET status = ? WHERE id = ? AND tenant_id = ?")->execute([$status, $loanId, $tenantId]);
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
