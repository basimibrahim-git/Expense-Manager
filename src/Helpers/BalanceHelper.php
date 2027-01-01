<?php

namespace App\Helpers;

use DomainException;
use PDO;

/**
 * Single source of truth for bank balance snapshots.
 *
 * A bank's balance is its most recent row in bank_balances (by balance_date, then id).
 * Transactions move a balance by inserting a new snapshot = latest + delta.
 */
class BalanceHelper
{
    /** @var \WeakMap<PDO, array<string, bool>>|null Results of schemaHas() per connection. */
    private static ?\WeakMap $schema = null;

    /** True once bank_transfers exists (migrations/2027_01_02_transfers.sql). */
    public static function transfersReady(PDO $pdo): bool
    {
        return self::schemaHas($pdo, "SELECT 1 FROM bank_transfers LIMIT 0");
    }

    /** True once card_payments.balance_amount exists (same migration). */
    public static function paymentUndoReady(PDO $pdo): bool
    {
        return self::schemaHas($pdo, "SELECT balance_amount FROM card_payments LIMIT 0");
    }

    /** Runs a probe query: false when its table or column is missing, other failures are thrown. */
    private static function schemaHas(PDO $pdo, string $sql): bool
    {
        self::$schema ??= new \WeakMap();
        $known = self::$schema[$pdo] ?? [];
        if (!isset($known[$sql])) {
            try {
                $pdo->query($sql);
                $known[$sql] = true;
            } catch (\PDOException $e) {
                if (!in_array((string) $e->getCode(), ['42S02', '42S22'], true) && stripos($e->getMessage(), 'no such') === false) {
                    throw $e;
                }
                $known[$sql] = false;
            }
            self::$schema[$pdo] = $known;
        }
        return $known[$sql];
    }

    /**
     * Fetch a bank that belongs to the tenant, or null.
     */
    public static function bank(PDO $pdo, int $tenantId, int $bankId): ?array
    {
        $stmt = $pdo->prepare("SELECT id, bank_name, currency FROM banks WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$bankId, $tenantId]);
        $bank = $stmt->fetch(PDO::FETCH_ASSOC);
        return $bank ?: null;
    }

    /**
     * Latest snapshot for a tenant's bank (optionally as of a date), or null if none.
     * Legacy rows without bank_id are matched by bank name.
     * $lock reads the newest committed row (FOR UPDATE); only useful inside a transaction.
     */
    public static function latest(PDO $pdo, int $tenantId, array $bank, ?string $asOfDate = null, bool $lock = false): ?array
    {
        $sql = "SELECT amount, balance_date FROM bank_balances
                WHERE tenant_id = ?
                  AND (bank_id = ? OR (bank_id IS NULL AND bank_name = ?))";
        $params = [$tenantId, $bank['id'], $bank['bank_name']];
        if ($asOfDate !== null) {
            $sql .= " AND balance_date <= ?";
            $params[] = $asOfDate;
        }
        $sql .= " ORDER BY balance_date DESC, id DESC LIMIT 1" . ($lock ? " FOR UPDATE" : "");
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Move a bank's balance by $delta (negative = money out).
     *
     * The new snapshot is dated min($date, today), then max'd with the latest snapshot
     * date so a back-dated transaction still changes the *current* balance, and a
     * future-dated one never creates a future snapshot (the balance changes now).
     * The bank row is locked while reading + inserting so concurrent adjustments
     * cannot both start from the same balance. A bank without any snapshot first gets a 0.00
     * one, so monthlyReconciliation() does not take this transaction's result as the opening.
     *
     * Returns false when the bank does not belong to the tenant.
     */
    public static function adjust(PDO $pdo, int $tenantId, int $userId, int $bankId, float $delta, string $date): bool
    {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Lock the bank row (serialises adjustments of the same bank)
            $stmt = $pdo->prepare("SELECT id, bank_name, currency FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$bankId, $tenantId]);
            $bank = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bank) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return false;
            }

            $today      = date('Y-m-d');
            // Locking read: a plain one could see an older balance (REPEATABLE READ snapshot)
            $latest     = self::latest($pdo, $tenantId, $bank, $today, true);
            $current    = $latest ? (float) $latest['amount'] : 0.0;
            $snapDate   = min($date, $today);
            if ($latest && $latest['balance_date'] > $snapDate) {
                $snapDate = $latest['balance_date'];
            }

            $stmt = $pdo->prepare("INSERT INTO bank_balances (user_id, tenant_id, bank_id, bank_name, amount, balance_date, currency)
                                   VALUES (?, ?, ?, ?, ?, ?, ?)");
            if (!$latest && self::latest($pdo, $tenantId, $bank, null, true) === null) {
                $stmt->execute([$userId, $tenantId, $bank['id'], $bank['bank_name'], 0, $snapDate, $bank['currency'] ?: 'AED']);
            }
            $stmt->execute([
                $userId,
                $tenantId,
                $bank['id'],
                $bank['bank_name'],
                round($current + $delta, 2),
                $snapDate,
                $bank['currency'] ?: 'AED',
            ]);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return true;
    }

    /**
     * Month reconciliation inputs, all AED: opening balance, income, and money that left
     * the banks (non-credit-card expenses + card bill payments made from a bank).
     * Banks first recorded during the month contribute their first snapshot as opening.
     *
     * Transfers between own banks only matter by what they changed in total: 'transfers' is that net
     * effect in AED (fees and exchange-rate gaps; 0.0 between two AED banks without a fee). It is
     * already included in 'income' (when positive) or 'expense' (when negative), so
     * opening + income - expense stays the expected balance for every caller.
     */
    public static function monthlyReconciliation(PDO $pdo, int $tenantId, int $month, int $year): array
    {
        $monthEnd     = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
        $prevMonthEnd = date('Y-m-t', mktime(0, 0, 0, $month - 1, 1, $year));

        $opening = self::totalAed($pdo, $tenantId, $prevMonthEnd);

        // Banks with no snapshot before this month: their first snapshot is the opening figure,
        // otherwise the whole balance would show up as a surplus
        $inrAed = null;
        $stmt = $pdo->prepare("
            SELECT COALESCE(b.currency, 'AED') AS currency, bb.amount
            FROM banks b
            JOIN bank_balances bb ON bb.id = (
                SELECT x.id FROM bank_balances x
                WHERE x.tenant_id = b.tenant_id
                  AND (x.bank_id = b.id OR (x.bank_id IS NULL AND x.bank_name = b.bank_name))
                ORDER BY x.balance_date ASC, x.id ASC
                LIMIT 1
            )
            WHERE b.tenant_id = ? AND bb.balance_date > ? AND bb.balance_date <= ?");
        $stmt->execute([$tenantId, $prevMonthEnd, $monthEnd]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $nb) {
            if (strtoupper($nb['currency']) === 'INR') {
                $inrAed = $inrAed ?? ExchangeRateHelper::getRate('INR', 'AED', $pdo);
                $opening += (float) $nb['amount'] * $inrAed;
            } else {
                $opening += (float) $nb['amount'];
            }
        }

        $stmt = $pdo->prepare("SELECT SUM(" . ExchangeRateHelper::aedSql($pdo) . ") FROM income WHERE tenant_id = ? AND MONTH(income_date) = ? AND YEAR(income_date) = ?");
        $stmt->execute([$tenantId, $month, $year]);
        $income = (float) ($stmt->fetchColumn() ?: 0);

        // Credit-card spending does not leave a bank account; the card bill payment does
        $stmt = $pdo->prepare("SELECT SUM(e.amount) FROM expenses e
            LEFT JOIN cards c ON c.id = e.card_id AND c.tenant_id = e.tenant_id
            WHERE e.tenant_id = ? AND MONTH(e.expense_date) = ? AND YEAR(e.expense_date) = ?
              AND NOT (e.payment_method = 'Card' AND c.card_type = 'Credit')");
        $stmt->execute([$tenantId, $month, $year]);
        $expense = (float) ($stmt->fetchColumn() ?: 0);

        $stmt = $pdo->prepare("SELECT SUM(amount) FROM card_payments WHERE tenant_id = ? AND bank_id IS NOT NULL AND MONTH(payment_date) = ? AND YEAR(payment_date) = ?");
        $stmt->execute([$tenantId, $month, $year]);
        $expense += (float) ($stmt->fetchColumn() ?: 0);

        $transfers = self::transfersNetAed($pdo, $tenantId, date('Y-m-d', mktime(0, 0, 0, $month, 1, $year)), $monthEnd);
        $income  += max(0.0, $transfers);
        $expense += max(0.0, -$transfers);

        return ['opening' => $opening, 'income' => $income, 'expense' => $expense, 'actual' => self::totalAed($pdo, $tenantId, $monthEnd), 'transfers' => $transfers];
    }

    /**
     * What transfers dated $from..$to changed in the total of all banks, in AED at the same rate as
     * totalAed(). The side of a deleted bank is left out, because its balance is no longer counted.
     */
    private static function transfersNetAed(PDO $pdo, int $tenantId, string $from, string $to): float
    {
        if (!self::transfersReady($pdo)) {
            return 0.0;
        }
        $net = 0.0;
        $sides = [
            "SELECT to_currency AS currency, SUM(amount_received) AS total FROM bank_transfers
             WHERE tenant_id = ? AND to_bank_id IS NOT NULL AND transfer_date >= ? AND transfer_date <= ? GROUP BY to_currency",
            "SELECT from_currency AS currency, -SUM(amount_sent + fee) AS total FROM bank_transfers
             WHERE tenant_id = ? AND from_bank_id IS NOT NULL AND transfer_date >= ? AND transfer_date <= ? GROUP BY from_currency",
        ];
        foreach ($sides as $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$tenantId, $from, $to]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $net += (float) $r['total'] * (strtoupper($r['currency']) === 'INR' ? ExchangeRateHelper::getRate('INR', 'AED', $pdo) : 1.0);
            }
        }
        return round($net, 2);
    }

    /**
     * Delete a card payment and give the money back to the bank it was paid from.
     *
     * Uses the stored balance_amount. Older payments have none: then the AED amount is converted at
     * today's rate and 'estimated' is true. A payment without a (still existing) bank is only removed.
     * Returns card_id, amount (AED), returned (bank currency, null when no balance changed), currency
     * and estimated; or null when the payment does not exist (already deleted, or another family's).
     * Throws DomainException with a message for the user when the payment cannot be undone now.
     */
    public static function undoCardPayment(PDO $pdo, int $tenantId, int $userId, int $paymentId): ?array
    {
        $stmt = $pdo->prepare("SELECT bank_id, balance_amount FROM card_payments WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$paymentId, $tenantId]);
        $first = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$first) {
            return null;
        }
        $bank = $first['bank_id'] !== null ? self::bank($pdo, $tenantId, (int) $first['bank_id']) : null;
        $currency = strtoupper(($bank['currency'] ?? '') ?: 'AED');
        $rate = 1.0;
        if ($bank && $first['balance_amount'] === null && $currency !== 'AED') {
            // May call an external API, so it happens before the transaction starts
            $rate = ExchangeRateHelper::getRate('AED', $currency, $pdo);
            if ($rate <= 0 || $rate === 1.0) { // 1.0 = no rate known for the pair
                throw new DomainException("No exchange rate available for AED to $currency. The payment was not deleted; please try again later.");
            }
        }

        $pdo->beginTransaction();
        try {
            // Bank first, then the payment: the same order as a currency change or deletion of the bank
            if ($bank) {
                $stmt = $pdo->prepare("SELECT currency FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
                $stmt->execute([$bank['id'], $tenantId]);
                $lockedCurrency = $stmt->fetchColumn();
            }
            $stmt = $pdo->prepare("SELECT card_id, bank_id, amount, balance_amount, payment_date FROM card_payments WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$paymentId, $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->rollBack();
                return null;
            }

            $returned  = null;
            $estimated = false;
            if ($bank && $row['bank_id'] !== null && $lockedCurrency !== false) {
                if (strtoupper($lockedCurrency ?: 'AED') !== $currency) {
                    throw new DomainException('The bank currency was just changed by someone else. Please try again.');
                }
                $estimated = $row['balance_amount'] === null;
                $returned  = $estimated ? round((float) $row['amount'] * $rate, 2) : (float) $row['balance_amount'];
                if (!self::adjust($pdo, $tenantId, $userId, (int) $row['bank_id'], $returned, $row['payment_date'])) {
                    throw new \RuntimeException("Bank {$row['bank_id']} not owned by tenant $tenantId");
                }
            }
            $pdo->prepare("DELETE FROM card_payments WHERE id = ? AND tenant_id = ?")->execute([$paymentId, $tenantId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['card_id' => (int) $row['card_id'], 'amount' => (float) $row['amount'], 'returned' => $returned, 'currency' => $currency, 'estimated' => $estimated];
    }

    /**
     * Latest snapshot per bank for the tenant, as of a date (default: today).
     * Returns rows: bank_id, bank_name, currency, amount, balance_date.
     * Banks without any snapshot are omitted.
     */
    public static function latestPerBank(PDO $pdo, int $tenantId, ?string $asOfDate = null): array
    {
        $asOfDate = $asOfDate ?? date('Y-m-d');
        $stmt = $pdo->prepare("
            SELECT b.id AS bank_id, b.bank_name, COALESCE(b.currency, 'AED') AS currency,
                   bb.amount, bb.balance_date
            FROM banks b
            JOIN bank_balances bb ON bb.id = (
                SELECT x.id FROM bank_balances x
                WHERE x.tenant_id = b.tenant_id
                  AND (x.bank_id = b.id OR (x.bank_id IS NULL AND x.bank_name = b.bank_name))
                  AND x.balance_date <= ?
                ORDER BY x.balance_date DESC, x.id DESC
                LIMIT 1
            )
            WHERE b.tenant_id = ?
            ORDER BY b.bank_name
        ");
        $stmt->execute([$asOfDate, $tenantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Sum of latestPerBank() converted to AED.
     */
    public static function totalAed(PDO $pdo, int $tenantId, ?string $asOfDate = null): float
    {
        $rows  = self::latestPerBank($pdo, $tenantId, $asOfDate);
        $rate  = null;
        $total = 0.0;
        foreach ($rows as $r) {
            if (strtoupper($r['currency']) === 'INR') {
                $rate = $rate ?? ExchangeRateHelper::getRate('INR', 'AED', $pdo);
                $total += (float) $r['amount'] * $rate;
            } else {
                $total += (float) $r['amount'];
            }
        }
        return $total;
    }
}
