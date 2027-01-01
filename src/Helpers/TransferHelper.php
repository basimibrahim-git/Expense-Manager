<?php

namespace App\Helpers;

use DateTime;
use DomainException;
use PDO;

/**
 * Transfers between a family's own bank accounts (table bank_transfers,
 * migrations/2027_01_02_transfers.sql).
 *
 * A transfer is neither income nor an expense. Each side is stored in that bank's currency,
 * exactly as it moved the balance: the source lost amount_sent + fee, the target gained
 * amount_received. Deleting a transfer reverses those stored amounts.
 *
 * Lock order is always: banks by ascending id, then the transfer row.
 * DomainException = a refusal whose message can be shown to the user.
 */
class TransferHelper
{
    public const MAX_AMOUNT = 99999999.99;

    /** True once the migration has been run. */
    public static function ready(PDO $pdo): bool
    {
        return BalanceHelper::transfersReady($pdo);
    }

    /** Market rate between two currencies, or null when none is known. May call an external API. */
    public static function marketRate(PDO $pdo, string $from, string $to): ?float
    {
        if ($from === $to) {
            return 1.0;
        }
        $rate = ExchangeRateHelper::getRate($from, $to, $pdo);
        // getRate() returns 1.0 when it knows no rate for the pair
        return ($rate <= 0 || $rate === 1.0) ? null : $rate;
    }

    /**
     * Record a transfer and move both balances in one transaction. Returns the new id.
     * $received is only used when the currencies differ; null then means "use the market rate".
     */
    public static function create(
        PDO $pdo,
        int $tenantId,
        int $userId,
        int $fromId,
        int $toId,
        float $sent,
        float $fee,
        ?float $received,
        string $date,
        string $note = ''
    ): int {
        if ($fromId === $toId) {
            throw new DomainException('Choose two different bank accounts.');
        }
        $sent = round($sent, 2);
        $fee  = round($fee, 2);
        if (!is_finite($sent) || $sent <= 0 || $sent > self::MAX_AMOUNT) {
            throw new DomainException('Enter a valid amount greater than 0 (up to 99,999,999.99).');
        }
        if (!is_finite($fee) || $fee < 0 || $fee > self::MAX_AMOUNT) {
            throw new DomainException('Enter a valid fee (0 or more).');
        }
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date || $date < '2000-01-01') {
            throw new DomainException('Enter a valid transfer date.');
        }
        if ($date > date('Y-m-d')) {
            throw new DomainException('The transfer date cannot be in the future.');
        }

        $from = BalanceHelper::bank($pdo, $tenantId, $fromId);
        $to   = BalanceHelper::bank($pdo, $tenantId, $toId);
        if (!$from || !$to) {
            throw new DomainException('Bank account not found.');
        }
        $fromCur = self::currency($from);
        $toCur   = self::currency($to);

        // The rate lookup may call an external API, so it happens before the transaction starts
        if ($fromCur === $toCur) {
            $received = $sent;
        } elseif ($received === null) {
            $rate = self::marketRate($pdo, $fromCur, $toCur);
            if ($rate === null) {
                throw new DomainException("No exchange rate available for $fromCur to $toCur. Enter the amount received.");
            }
            $received = $sent * $rate;
        }
        $received = round($received, 2);
        if (!is_finite($received) || $received <= 0 || $received > self::MAX_AMOUNT) {
            throw new DomainException('Enter a valid amount received, greater than 0 (up to 99,999,999.99).');
        }

        $pdo->beginTransaction();
        try {
            $banks = self::lockBanks($pdo, $tenantId, [$fromId, $toId]);
            if (!isset($banks[$fromId], $banks[$toId])) {
                throw new DomainException('Bank account not found.');
            }
            if (self::currency($banks[$fromId]) !== $fromCur || self::currency($banks[$toId]) !== $toCur) {
                throw new DomainException('The currency of a bank was just changed. Please check the amounts and try again.');
            }

            $stmt = $pdo->prepare("INSERT INTO bank_transfers
                (tenant_id, user_id, from_bank_id, to_bank_id, from_bank_name, to_bank_name, from_currency, to_currency,
                 amount_sent, fee, amount_received, transfer_date, note)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $tenantId, $userId, $fromId, $toId, $banks[$fromId]['bank_name'], $banks[$toId]['bank_name'], $fromCur, $toCur,
                $sent, $fee, $received, $date, $note !== '' ? mb_substr($note, 0, 255) : null,
            ]);
            $id = (int) $pdo->lastInsertId();

            if (!BalanceHelper::adjust($pdo, $tenantId, $userId, $fromId, -round($sent + $fee, 2), $date)
                || !BalanceHelper::adjust($pdo, $tenantId, $userId, $toId, $received, $date)) {
                throw new DomainException('Bank account not found.');
            }
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Delete a transfer and give back the stored amounts. A side whose bank was deleted is skipped.
     * Returns the deleted row plus from_reversed / to_reversed, or null when it does not exist
     * (already deleted, or another family's).
     */
    public static function delete(PDO $pdo, int $tenantId, int $userId, int $id): ?array
    {
        $stmt = $pdo->prepare("SELECT from_bank_id, to_bank_id FROM bank_transfers WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$id, $tenantId]);
        $ids = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ids) {
            return null;
        }

        $pdo->beginTransaction();
        try {
            self::lockBanks($pdo, $tenantId, [(int) $ids['from_bank_id'], (int) $ids['to_bank_id']]);

            // Read again under the lock: amounts may have been converted, a bank removed, or the row deleted
            $stmt = $pdo->prepare("SELECT * FROM bank_transfers WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$id, $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->rollBack();
                return null;
            }

            $row['from_reversed'] = $row['from_bank_id'] !== null && BalanceHelper::adjust(
                $pdo, $tenantId, $userId, (int) $row['from_bank_id'],
                round((float) $row['amount_sent'] + (float) $row['fee'], 2), $row['transfer_date']
            );
            $row['to_reversed'] = $row['to_bank_id'] !== null && BalanceHelper::adjust(
                $pdo, $tenantId, $userId, (int) $row['to_bank_id'],
                -(float) $row['amount_received'], $row['transfer_date']
            );

            $pdo->prepare("DELETE FROM bank_transfers WHERE id = ? AND tenant_id = ?")->execute([$id, $tenantId]);
            $pdo->commit();
            return $row;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Transfers of one month, newest first. from_name / to_name are the current bank names,
     * or the stored ones when the bank was deleted.
     */
    public static function forMonth(PDO $pdo, int $tenantId, int $month, int $year): array
    {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $stmt = $pdo->prepare("SELECT t.*, COALESCE(f.bank_name, t.from_bank_name) AS from_name, COALESCE(b.bank_name, t.to_bank_name) AS to_name
            FROM bank_transfers t
            LEFT JOIN banks f ON f.id = t.from_bank_id AND f.tenant_id = t.tenant_id
            LEFT JOIN banks b ON b.id = t.to_bank_id AND b.tenant_id = t.tenant_id
            WHERE t.tenant_id = ? AND t.transfer_date >= ? AND t.transfer_date <= ?
            ORDER BY t.transfer_date DESC, t.id DESC");
        $stmt->execute([$tenantId, $start, date('Y-m-t', strtotime($start))]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The bank's currency changed: re-express its side of every transfer at $rate, like its snapshots.
     * Call inside the transaction that holds the bank lock.
     */
    public static function convertBank(PDO $pdo, int $tenantId, int $bankId, float $rate, string $currency): void
    {
        if (!self::ready($pdo)) {
            return;
        }
        // amount_sent is set first (it still sees the old fee) so that sent + fee stays the rounded total moved
        $pdo->prepare("UPDATE bank_transfers SET amount_sent = ROUND((amount_sent + fee) * ?, 2) - ROUND(fee * ?, 2), fee = ROUND(fee * ?, 2), from_currency = ?
                       WHERE from_bank_id = ? AND tenant_id = ?")
            ->execute([$rate, $rate, $rate, $currency, $bankId, $tenantId]);
        $pdo->prepare("UPDATE bank_transfers SET amount_received = ROUND(amount_received * ?, 2), to_currency = ? WHERE to_bank_id = ? AND tenant_id = ?")
            ->execute([$rate, $currency, $bankId, $tenantId]);
    }

    /**
     * The bank is being deleted: keep its transfers, remember its last name and clear the link.
     * Call inside the transaction that holds the bank lock.
     */
    public static function detachBank(PDO $pdo, int $tenantId, int $bankId, string $bankName): void
    {
        if (!self::ready($pdo)) {
            return;
        }
        $pdo->prepare("UPDATE bank_transfers SET from_bank_name = ?, from_bank_id = NULL WHERE from_bank_id = ? AND tenant_id = ?")
            ->execute([$bankName, $bankId, $tenantId]);
        $pdo->prepare("UPDATE bank_transfers SET to_bank_name = ?, to_bank_id = NULL WHERE to_bank_id = ? AND tenant_id = ?")
            ->execute([$bankName, $bankId, $tenantId]);
    }

    private static function currency(array $bank): string
    {
        return strtoupper($bank['currency'] ?: 'AED');
    }

    /** Lock the tenant's banks one by one in ascending id order (prevents deadlocks). Returns id => row. */
    private static function lockBanks(PDO $pdo, int $tenantId, array $ids): array
    {
        $ids = array_unique(array_filter($ids));
        sort($ids);
        $stmt = $pdo->prepare("SELECT id, bank_name, currency FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $banks = [];
        foreach ($ids as $id) {
            $stmt->execute([$id, $tenantId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($row) {
                $banks[$id] = $row;
            }
        }
        return $banks;
    }
}
