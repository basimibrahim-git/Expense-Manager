<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;
use App\Helpers\BalanceHelper;
use App\Helpers\ExchangeRateHelper;
use App\Helpers\Flash;
use App\Helpers\Categories;
use App\Helpers\SplitHelper;
use App\Helpers\SubscriptionHelper;

Bootstrap::init();

const EXPENSE_CURRENCIES = ['AED', 'USD', 'INR', 'EUR', 'GBP'];
const PAYMENT_METHODS    = ['Cash', 'Card']; // expenses.payment_method ENUM

/**
 * Rate from $cur to AED, cached per request.
 * Call fxPrewarm() BEFORE beginTransaction() so a slow rate-API call never runs
 * while the transaction holds row locks. With $loadedOnly an unknown rate is 0.0 instead of a lookup.
 */
function fxToAed(PDO $pdo, string $cur, bool $loadedOnly = false): float
{
    static $cache = ['AED' => 1.0];
    $cur = strtoupper($cur ?: 'AED');
    if (!isset($cache[$cur])) {
        if ($loadedOnly) {
            return 0.0;
        }
        $rate = ExchangeRateHelper::getRate($cur, 'AED', $pdo);
        $cache[$cur] = $rate > 0 ? $rate : 1.0;
    }
    return $cache[$cur];
}

/** Load every rate a balance move for this tenant could need (bank currencies + extras). */
function fxPrewarm(PDO $pdo, int $tenantId, array $currencies = []): void
{
    $stmt = $pdo->prepare("SELECT DISTINCT COALESCE(currency, 'AED') FROM banks WHERE tenant_id = ?");
    $stmt->execute([$tenantId]);
    foreach (array_merge($stmt->fetchAll(PDO::FETCH_COLUMN), $currencies) as $cur) {
        fxToAed($pdo, (string) $cur);
    }
}

/** Bank a debit card draws from (tenant-scoped), or null for credit cards / unknown banks. */
function expenseCardBankId(PDO $pdo, int $tenantId, ?array $card): ?int
{
    if (!$card || strtolower((string) $card['card_type']) !== 'debit') {
        return null;
    }
    if (!empty($card['bank_id'])) {
        return BalanceHelper::bank($pdo, $tenantId, (int) $card['bank_id']) ? (int) $card['bank_id'] : null;
    }
    // Legacy cards without bank_id: match the tenant's bank by name
    $stmt = $pdo->prepare("SELECT id FROM banks WHERE tenant_id = ? AND bank_name = ? ORDER BY is_default DESC, id ASC LIMIT 1");
    $stmt->execute([$tenantId, $card['bank_name']]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : null;
}

/**
 * Move a bank balance by an expense row ($sign -1 = deduct, +1 = reverse).
 * The amount is expressed in the bank's currency: the entered amount when the
 * currencies match, otherwise the AED amount (converted when the bank is not AED).
 * $row needs amount (AED), original_amount, currency, expense_date. When $row carries balance_amount
 * (the bank-currency amount stored at deduction time) a reversal uses exactly that instead of
 * today's rate. $applied receives the bank-currency amount that was moved.
 * The bank is locked before its currency is read, so the amount always fits the balance it is added to.
 * Throws a DomainException (with a message for the user) when the bank was switched, after fxPrewarm(),
 * to a currency whose rate is not loaded. Call inside a transaction.
 */
function expenseMoveBalance(PDO $pdo, int $tenantId, int $userId, int $bankId, array $row, int $sign, ?float &$applied = null): bool
{
    $stmt = $pdo->prepare("SELECT currency FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
    $stmt->execute([$bankId, $tenantId]);
    $bank = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$bank) {
        return false;
    }
    $bankCur  = strtoupper($bank['currency'] ?: 'AED');
    $entryCur = strtoupper($row['currency'] ?: 'AED');
    $aed      = (float) $row['amount'];

    if (($row['balance_amount'] ?? null) !== null) {
        $value = (float) $row['balance_amount'];
    } elseif ($entryCur !== 'AED' && $row['original_amount'] !== null && $bankCur === $entryCur) {
        $value = (float) $row['original_amount'];
    } elseif ($bankCur === 'AED') {
        $value = $aed;
    } else {
        $rate = fxToAed($pdo, $bankCur, true);
        if ($rate <= 0) {
            throw new DomainException('The currency of the bank was just changed. Nothing was saved, please try again.');
        }
        $value = $aed / $rate;
    }
    $applied = round($value, 2);
    return BalanceHelper::adjust($pdo, $tenantId, $userId, $bankId, $sign * $applied, $row['expense_date']);
}

/** Send any instant budget alerts that are now due. An alert failure never breaks the save that triggered it. */
function expenseCheckBudgets(PDO $pdo, int $tenantId): void
{
    try {
        \App\Helpers\BudgetAlertHelper::checkTenant($pdo, $tenantId);
    } catch (Throwable $e) {
        error_log("Budget alert check: " . $e->getMessage());
    }
}

/** True when the expense was created from an open-banking transaction (its bank balance already includes it). */
function expenseIsBankImport(PDO $pdo, int $tenantId, int $expenseId): bool
{
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM lean_transactions WHERE tenant_id = ? AND imported_expense_id = ? LIMIT 1");
        $stmt->execute([$tenantId, $expenseId]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $e) {
        return false; // open-banking migration not installed
    }
}

/** Strict Y-m-d check (rejects 2026-02-31) within 2000-2100; returns the date or null. */
function expenseStrictDate(string $raw): ?string
{
    $d = DateTime::createFromFormat('!Y-m-d', $raw);
    if (!$d || $d->format('Y-m-d') !== $raw) {
        return null;
    }
    $y = (int) $d->format('Y');
    return ($y < 2000 || $y > 2100) ? null : $raw;
}

/** fxPrewarm() only when one of these tenant expenses actually moved a bank balance. */
function expensePrewarmFor(PDO $pdo, int $tenantId, array $ids): void
{
    if (empty($ids)) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT 1 FROM expenses WHERE id IN ($placeholders) AND tenant_id = ? AND balance_bank_id IS NOT NULL LIMIT 1");
    $stmt->execute(array_merge($ids, [$tenantId]));
    if ($stmt->fetchColumn()) {
        fxPrewarm($pdo, $tenantId);
    }
}

/** Reverse the balance effect of tenant expenses (by id) that recorded a balance_bank_id. Call inside a transaction. */
function expenseReverseBalances(PDO $pdo, int $tenantId, int $userId, array $ids): void
{
    if (empty($ids)) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT amount, original_amount, balance_amount, currency, expense_date, balance_bank_id FROM expenses
                           WHERE id IN ($placeholders) AND tenant_id = ? AND balance_bank_id IS NOT NULL FOR UPDATE");
    $stmt->execute(array_merge($ids, [$tenantId]));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        expenseMoveBalance($pdo, $tenantId, $userId, (int) $row['balance_bank_id'], $row, +1);
    }
}

/** True once migrations/2026_10_05_feature_release.sql has been run. Call outside a transaction. */
function expenseSplitReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query("SELECT 1 FROM expense_splits LIMIT 0");
            $ready = true;
        } catch (PDOException $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Read the "Split with family" fields of the add/edit forms.
 * Returns null when splitting is off, an error string when invalid, or
 * ['mode' => 'equal'|'custom', 'users' => int[], 'amounts' => array<int, float>].
 * Custom amounts are typed in the expense's entry currency.
 *
 * @return array|string|null
 */
function expenseParseSplit(PDO $pdo, int $tenantId)
{
    if (($_POST['split_enabled'] ?? '') !== '1') {
        return null;
    }
    if (!expenseSplitReady($pdo)) {
        return 'Family split is not set up yet (database migration pending)';
    }
    $mode = ($_POST['split_mode'] ?? 'equal') === 'custom' ? 'custom' : 'equal';
    $ids  = array_values(array_unique(array_filter(
        array_map('intval', (array) ($_POST['split_users'] ?? [])),
        fn($v) => $v > 0
    )));
    if (empty($ids)) {
        return 'Pick the family members to split with';
    }
    if (count($ids) > 50) {
        return 'Too many split members';
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id FROM users WHERE tenant_id = ? AND id IN ($placeholders)");
    $stmt->execute(array_merge([$tenantId], $ids));
    if (count($stmt->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
        return 'Split members must belong to your family';
    }

    $amounts = [];
    if ($mode === 'custom') {
        $raw = (array) ($_POST['split_amounts'] ?? []);
        foreach ($ids as $uid) {
            $v = trim((string) ($raw[$uid] ?? ''));
            if ($v === '') {
                $v = '0';
            }
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > 1e12) {
                return 'Split amounts must be zero or more';
            }
            $amounts[$uid] = round((float) $v, 2);
        }
    }
    return ['mode' => $mode, 'users' => $ids, 'amounts' => $amounts];
}

/**
 * AED shares for one expense, or an error string.
 * $entered is the amount in the entry currency (what custom amounts must add up to),
 * $aed the stored AED amount the shares are expressed in.
 *
 * @return array<int, float>|string
 */
function expenseSplitShares(array $split, float $entered, float $aed, int $payerId, string $desc)
{
    if ($split['mode'] === 'custom') {
        if (!SplitHelper::customSumMatches($split['amounts'], $entered)) {
            return 'Custom split amounts for "' . $desc . '" must add up to ' . number_format($entered, 2)
                . ' (they add up to ' . number_format(array_sum($split['amounts']), 2) . ')';
        }
        $shares = SplitHelper::scaleShares($split['amounts'], $aed, $payerId);
    } else {
        $shares = SplitHelper::equalShares($aed, $split['users'], $payerId);
    }
    foreach ($shares as $uid => $amt) {
        if ($uid !== $payerId && $amt > 0) {
            return $shares;
        }
    }
    return 'A split needs at least one family member other than the person who paid';
}

/** Store the shares of one expense (replacing any previous ones). Call inside the expense's transaction. */
function expenseWriteSplits(PDO $pdo, int $tenantId, int $expenseId, ?array $shares, bool $replace): void
{
    if ($replace) {
        $pdo->prepare("DELETE FROM expense_splits WHERE expense_id = ? AND tenant_id = ?")->execute([$expenseId, $tenantId]);
    }
    if (!$shares) {
        return;
    }
    $ins = $pdo->prepare("INSERT INTO expense_splits (tenant_id, expense_id, user_id, share_amount) VALUES (?, ?, ?, ?)");
    foreach ($shares as $uid => $amt) {
        if ($amt > 0) {
            $ins->execute([$tenantId, $expenseId, (int) $uid, $amt]);
        }
    }
}

/** Give every row of a subscription (same description, any case) the same billing cycle. */
function expenseSetCycle(PDO $pdo, int $tenantId, string $desc, string $cycle): void
{
    $pdo->prepare("UPDATE expenses SET billing_cycle = ? WHERE tenant_id = ? AND is_subscription = 1 AND LOWER(description) = LOWER(?)")
        ->execute([$cycle, $tenantId, $desc]);
}

// ── Refunds ──────────────────────────────────────────────────────────────────
// A refund is an expense row with negative amounts (amount, original_amount, cashback_earned,
// balance_amount and its split shares) in the same category and on the same card, linked by
// refund_of_expense_id. Every SUM() over expenses is therefore net of refunds without further changes.

/** True once migrations/2027_01_02_expenses.sql has been run. Call outside a transaction. */
function expenseRefundsReady(PDO $pdo): bool
{
    return SubscriptionHelper::hasExpenseColumn($pdo, 'refund_of_expense_id');
}

/** Refund rows of one expense, oldest first, locked. Lock the expense itself first. */
function expenseRefundRows(PDO $pdo, int $tenantId, int $expenseId): array
{
    $stmt = $pdo->prepare("SELECT id, amount, original_amount, cashback_earned, balance_amount, expense_date FROM expenses
                           WHERE tenant_id = ? AND refund_of_expense_id = ? ORDER BY id FOR UPDATE");
    $stmt->execute([$tenantId, $expenseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Lock the expenses and return the description of the first one that still has refunds, or null. */
function expenseLockFindRefunded(PDO $pdo, int $tenantId, array $ids): ?string
{
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, description FROM expenses WHERE id IN ($placeholders) AND tenant_id = ? ORDER BY id FOR UPDATE");
    $stmt->execute(array_merge($ids, [$tenantId]));
    $names = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $stmt = $pdo->prepare("SELECT refund_of_expense_id FROM expenses WHERE tenant_id = ? AND refund_of_expense_id IN ($placeholders) LIMIT 1 FOR UPDATE");
    $stmt->execute(array_merge([$tenantId], $ids));
    $id = $stmt->fetchColumn();
    return $id ? (string) ($names[(int) $id] ?? 'This expense') : null;
}

/** True when the expense was entered in a foreign currency and its original amount is known. */
function expenseIsForeign(array $row): bool
{
    return strtoupper((string) ($row['currency'] ?: 'AED')) !== 'AED' && (float) ($row['original_amount'] ?? 0) > 0;
}

/**
 * True when an edit leaves the money alone: same amount (entered and in AED), currency, payment method
 * and card. The bank then keeps exactly what was deducted, whatever happened to the rate or the card's
 * linked bank or type in the meantime. The date does not matter: a deduction always changes the current
 * balance, never a past one. A foreign row without an original amount is edited, and compared, in AED.
 * $new: amount (entry currency), aed, currency, payment_method, card_id.
 */
function expenseMoneyUnchanged(array $old, array $new): bool
{
    $foreign = expenseIsForeign($old);
    return $new['currency'] === ($foreign ? strtoupper($old['currency']) : 'AED')
        && abs(round($new['amount'], 2) - (float) ($foreign ? $old['original_amount'] : $old['amount'])) < 0.005
        && abs($new['aed'] - (float) $old['amount']) < 0.005
        && $new['payment_method'] === $old['payment_method']
        && (int) $new['card_id'] === (int) $old['card_id'];
}

/** What has been refunded so far, in the entry currency of $orig. */
function expenseRefundedEntry(array $orig, array $refunds): float
{
    return round(-array_sum(array_map('floatval', array_column($refunds, expenseIsForeign($orig) ? 'original_amount' : 'amount'))), 2);
}

/**
 * Amounts of a new refund of $entered (entry currency of $orig), all positive, or an error string.
 * Each figure is the share of the original that should be refunded in total after this refund, minus what
 * earlier refunds already took. So a foreign refund uses the original's own rate, rounding never adds up,
 * and refunding everything returns exactly the original's AED amount, cashback and bank amount.
 *
 * @return array{entered: float, amount: float, cashback: float, balance: float|null}|string
 */
function expenseRefundParts(array $orig, array $refunds, float $entered)
{
    $cents    = fn($v) => (int) round((float) $v * 100);
    $foreign  = expenseIsForeign($orig);
    $whole    = $cents($foreign ? $orig['original_amount'] : $orig['amount']);
    $refunded = $cents(expenseRefundedEntry($orig, $refunds));
    $part     = $cents($entered);
    if ($part <= 0) {
        return 'Refund amount must be greater than zero';
    }
    if ($part > $whole - $refunded) {
        return 'The refund cannot be more than what is left of this expense: '
            . ($foreign ? strtoupper($orig['currency']) : 'AED') . ' ' . number_format(max(0, $whole - $refunded) / 100, 2);
    }
    $share = function (string $column) use ($cents, $orig, $refunds, $whole, $refunded, $part): float {
        $total = $cents($orig[$column] ?? 0);
        $taken = -array_sum(array_map(fn($r) => $cents($r[$column] ?? 0), $refunds));
        $due   = (int) round($total * (($refunded + $part) / $whole)) - $taken;
        return max(0, min($due, $total - $taken)) / 100;
    };
    $amount = $share('amount');
    if ($amount <= 0) {
        return 'This refund is too small to record';
    }
    return [
        'entered'  => $part / 100,
        'amount'   => $amount,
        'cashback' => $share('cashback_earned'),
        'balance'  => ($orig['balance_amount'] ?? null) !== null ? $share('balance_amount') : null,
    ];
}

/**
 * Why an expense that has refunds cannot be changed to $new, or null when it can.
 * $new: amount (entry currency), aed, rate, currency, cashback (AED), date, payment_method, card_id.
 */
function expenseRefundEditProblem(array $orig, array $refunds, array $new): ?string
{
    $foreign = expenseIsForeign($orig);
    $currency = $foreign ? strtoupper($orig['currency']) : 'AED';
    $sameRate = !$foreign || abs(round((float) $orig['original_amount'] * $new['rate'], 2) - (float) $orig['amount']) < 0.005;
    if ($new['currency'] !== $currency || !$sameRate || $new['payment_method'] !== $orig['payment_method']
        || (int) $new['card_id'] !== (int) $orig['card_id']) {
        return 'This expense has refunds. Delete them first to change its currency, exchange rate, payment method or card.';
    }
    $refunded = expenseRefundedEntry($orig, $refunds);
    if (round($new['amount'], 2) < $refunded || $new['aed'] < round(-array_sum(array_map('floatval', array_column($refunds, 'amount'))), 2)) {
        return "The amount cannot be lower than the $currency " . number_format($refunded, 2) . ' already refunded.';
    }
    $cashbackTaken = round(-array_sum(array_map('floatval', array_column($refunds, 'cashback_earned'))), 2);
    if ($new['cashback'] < $cashbackTaken) {
        return 'Rewards cannot be lower than the AED ' . number_format($cashbackTaken, 2) . ' already taken back by refunds.';
    }
    $first = min(array_column($refunds, 'expense_date'));
    if ($new['date'] > $first) {
        return 'The date cannot be after the first refund (' . date('d M Y', strtotime($first)) . ').';
    }
    return null;
}

/**
 * Split shares of each refund (positive, AED), in proportion to the original's shares. Rounding goes to
 * the payer, otherwise to the largest share; refunding everything returns exactly the original shares.
 *
 * @param array<int, float> $shares user id => share of the original
 * @param float[] $refundAmounts AED, positive, oldest first
 * @return array<int, array<int, float>> one share list per refund
 */
function expenseRefundShares(array $shares, float $originalAmount, int $payerId, array $refundAmounts): array
{
    $shares = array_map(fn($v) => (int) round((float) $v * 100), $shares);
    $total  = (int) round($originalAmount * 100);
    if (!$shares || $total <= 0) {
        return array_fill(0, count($refundAmounts), []);
    }
    $rest  = isset($shares[$payerId]) ? $payerId : array_keys($shares, max($shares), true)[0];
    $taken = array_fill_keys(array_keys($shares), 0);
    $sum   = 0;
    $sets  = [];
    foreach ($refundAmounts as $amount) {
        $sum += (int) round($amount * 100);
        $target = array_map(fn($v) => intdiv($v * $sum, $total), $shares);
        $target[$rest] += (int) round(array_sum($shares) * ($sum / $total)) - array_sum($target);
        $set = [];
        foreach ($target as $uid => $v) {
            $set[$uid] = ($v - $taken[$uid]) / 100;
        }
        $taken  = $target;
        $sets[] = $set;
    }
    return $sets;
}

/** Rewrite the (negative) split shares of every refund of an expense. Call inside the transaction. */
function expenseWriteRefundSplits(PDO $pdo, int $tenantId, int $expenseId): void
{
    $stmt = $pdo->prepare("SELECT amount, COALESCE(spent_by_user_id, user_id) AS payer_id FROM expenses WHERE id = ? AND tenant_id = ?");
    $stmt->execute([$expenseId, $tenantId]);
    $orig = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare("SELECT user_id, share_amount FROM expense_splits WHERE expense_id = ? AND tenant_id = ?");
    $stmt->execute([$expenseId, $tenantId]);
    $shares  = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $refunds = expenseRefundRows($pdo, $tenantId, $expenseId);
    $sets    = expenseRefundShares($shares, (float) $orig['amount'], (int) $orig['payer_id'], array_map(fn($r) => -(float) $r['amount'], $refunds));

    $del = $pdo->prepare("DELETE FROM expense_splits WHERE expense_id = ? AND tenant_id = ?");
    $ins = $pdo->prepare("INSERT INTO expense_splits (tenant_id, expense_id, user_id, share_amount) VALUES (?, ?, ?, ?)");
    foreach ($refunds as $i => $refund) {
        $del->execute([(int) $refund['id'], $tenantId]);
        foreach ($sets[$i] as $uid => $share) {
            if (abs($share) >= 0.005) {
                $ins->execute([$tenantId, (int) $refund['id'], (int) $uid, -$share]);
            }
        }
    }
}

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    // Permission Check: Read-Only users cannot perform POST actions
    if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
        $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'dashboard.php');
        Flash::redirect($redirect, 'error', 'Unauthorized: Read-only access');
    }
}

$tenant_id = $_SESSION['tenant_id'];

if ($action == 'add_expense' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $user_id = $_SESSION['user_id'];
    $addMonth = filter_input(INPUT_POST, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');
    $addYear  = filter_input(INPUT_POST, 'year',  FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
    $addUrl   = "add_expense.php?month=$addMonth&year=$addYear";

    // --- Shared fields ---
    // Fallback date used only when a row does not carry its own date
    $defaultDateRaw = $_POST['expense_date'] ?? ($_POST['default_date'] ?? '');

    $method = trim($_POST['payment_method'] ?? '');
    if (!in_array($method, PAYMENT_METHODS, true)) {
        Flash::redirect($addUrl, 'error', 'Invalid payment method');
    }
    $currency = strtoupper(trim($_POST['currency'] ?? 'AED'));
    if (!in_array($currency, EXPENSE_CURRENCIES, true)) {
        Flash::redirect($addUrl, 'error', 'Invalid currency');
    }
    $exchange_rate = 1.0;
    if ($currency !== 'AED') {
        $rateRaw = trim((string) ($_POST['exchange_rate'] ?? ''));
        $exchange_rate = $rateRaw === '' ? ExchangeRateHelper::getRate($currency, 'AED', $pdo) : floatval($rateRaw);
        // getRate() answers exactly 1.0 when it knows no rate at all; never book foreign money 1:1
        if ($exchange_rate <= 0 || ($rateRaw === '' && $exchange_rate === 1.0)) {
            Flash::redirect($addUrl, 'error', "Please enter a valid exchange rate for $currency");
        }
    }
    $deduct = isset($_POST['deduct_balance']) && $_POST['deduct_balance'] == '1';

    $spent_by_raw = filter_input(INPUT_POST, 'spent_by_user_id', FILTER_VALIDATE_INT) ?: $user_id;
    if ($spent_by_raw !== $user_id) {
        $chkStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND tenant_id = ?");
        $chkStmt->execute([$spent_by_raw, $tenant_id]);
        $spent_by = $chkStmt->fetchColumn() ? $spent_by_raw : $user_id;
    } else {
        $spent_by = $user_id;
    }

    // --- Optional family split (applies to every row) ---
    $split = expenseParseSplit($pdo, (int) $tenant_id);
    if (is_string($split)) {
        Flash::redirect($addUrl, 'error', $split);
    }

    // --- Per-row expense data ---
    $rows = $_POST['expenses'] ?? [];
    if (empty($rows) || !is_array($rows)) {
        Flash::redirect($addUrl, 'error', 'No expenses to save');
    }

    // Preload this tenant's cards so each row's card can be validated without a query per row
    $cardMap = [];
    $cardsStmt = $pdo->prepare("SELECT id, bank_name, card_type, bank_id FROM cards WHERE tenant_id = ?");
    $cardsStmt->execute([$tenant_id]);
    foreach ($cardsStmt->fetchAll() as $c) {
        $cardMap[(int)$c['id']] = $c;
    }

    $validateDate = fn($raw) => expenseStrictDate((string) $raw);
    $cycleReady = SubscriptionHelper::hasExpenseColumn($pdo, 'billing_cycle');

    // --- Pass 1: normalise + validate every complete row (all-or-nothing) ---
    $prepared = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $amount   = floatval($row['amount'] ?? 0);
        $desc     = trim((string) ($row['description'] ?? ''));
        $category = trim((string) ($row['category'] ?? ''));

        // Skip rows that were never filled in; a half-filled row is an error, not a silent drop
        if ($amount == 0 && $desc === '') continue;
        if ($amount <= 0 || $desc === '' || $category === '') {
            Flash::redirect($addUrl, 'error', 'Every expense needs a description, an amount above zero and a category. Nothing was saved.');
        }

        if (!Categories::isExpense($category)) {
            Flash::redirect($addUrl, 'error', "Invalid category on \"$desc\"");
        }

        // Per-row date (fall back to the shared default)
        $rowDate = $validateDate($row['date'] ?? $defaultDateRaw);
        if ($rowDate === null) {
            Flash::redirect($addUrl, 'error', "Invalid or missing date on \"$desc\"");
        }

        // Per-row card (only when paying by card)
        $row_card_id = null;
        if ($method === 'Card') {
            $row_card_id = filter_var($row['card_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$row_card_id || !isset($cardMap[$row_card_id])) {
                Flash::redirect($addUrl, 'error', "Please select a valid card for \"$desc\"");
            }
        }

        $final_amount    = $amount;
        $original_amount = null;
        if ($currency !== 'AED') {
            $original_amount = $amount;
            $final_amount    = round($amount * $exchange_rate, 2);
        }

        // Cashback is typed in the entry currency; store it in AED like the amount
        $cashbackRaw = floatval($row['cashback_earned'] ?? 0);
        if ($cashbackRaw < 0) {
            Flash::redirect($addUrl, 'error', "Cashback cannot be negative on \"$desc\"");
        }
        $cashbackAed = round($cashbackRaw * $exchange_rate, 2);

        // Split shares (AED) for this row; equal splits are computed per row
        $shares = null;
        if ($split !== null) {
            $shares = expenseSplitShares($split, $amount, $final_amount, (int) $spent_by, $desc);
            if (is_string($shares)) {
                Flash::redirect($addUrl, 'error', $shares);
            }
        }

        // Billing cycle of a subscription; without a (valid) choice it keeps the one it already has
        $isSub = isset($row['is_subscription']);
        $cycle = (string) ($row['billing_cycle'] ?? '');
        if (!$isSub || !$cycleReady) {
            $cycle = SubscriptionHelper::DEFAULT_CYCLE;
        } elseif (!SubscriptionHelper::isCycle($cycle)) {
            $existingSub = SubscriptionHelper::forDescription($pdo, (int) $tenant_id, $desc, date('Y-m-d'));
            $cycle = $existingSub['cycle'] ?? SubscriptionHelper::DEFAULT_CYCLE;
        }

        $prepared[] = [
            'amount'          => $final_amount,
            'original_amount' => $original_amount,
            'desc'            => $desc,
            'category'        => $category,
            'tags'            => trim((string) ($row['tags'] ?? '')),
            'is_sub'          => $isSub ? 1 : 0,
            'cycle'           => $cycle,
            'is_fixed'        => isset($row['is_fixed']) ? 1 : 0,
            'cashback'        => $cashbackAed,
            'date'            => $rowDate,
            'card_id'         => $row_card_id,
            'shares'          => $shares,
        ];
    }

    if (empty($prepared)) {
        Flash::redirect($addUrl, 'error', 'No valid expenses to save');
    }

    try {
        // Resolve the bank each debit-card row draws from, and any FX rates, before the transaction starts
        $rowBank = [];
        if ($deduct) {
            foreach ($prepared as $i => $p) {
                $card_info = $p['card_id'] ? ($cardMap[$p['card_id']] ?? null) : null;
                $rowBank[$i] = expenseCardBankId($pdo, (int) $tenant_id, $card_info);
            }
            if (array_filter($rowBank)) {
                fxPrewarm($pdo, (int) $tenant_id, [$currency]);
            }
        }

        $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO expenses (user_id, tenant_id, spent_by_user_id, amount, description, category, payment_method, card_id, balance_bank_id, expense_date, is_subscription, currency, original_amount, tags, cashback_earned, is_fixed, balance_amount" . ($cycleReady ? ', billing_cycle' : '') . ") VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($cycleReady ? ', ?' : '') . ")");

        $saved = 0;
        foreach ($prepared as $i => $p) {
            // Deduct from the debit card's bank (current balance, even for back-dated rows) and remember the bank for reversal
            $balance_bank_id = null;
            $balance_amount = null;
            $bank_id = $rowBank[$i] ?? null;
            if ($bank_id) {
                $moveRow = ['amount' => $p['amount'], 'original_amount' => $p['original_amount'], 'currency' => $currency, 'expense_date' => $p['date']];
                if (expenseMoveBalance($pdo, (int) $tenant_id, (int) $user_id, $bank_id, $moveRow, -1, $balance_amount)) {
                    $balance_bank_id = $bank_id;
                }
            }

            $values = [$user_id, $tenant_id, $spent_by, $p['amount'], $p['desc'], $p['category'], $method, $p['card_id'], $balance_bank_id, $p['date'], $p['is_sub'], $currency, $p['original_amount'], $p['tags'], $p['cashback'], $p['is_fixed'], $balance_amount];
            $stmt->execute($cycleReady ? array_merge($values, [$p['cycle']]) : $values);
            if ($p['shares']) {
                expenseWriteSplits($pdo, (int) $tenant_id, (int) $pdo->lastInsertId(), $p['shares'], false);
            }
            if ($cycleReady && $p['is_sub']) {
                expenseSetCycle($pdo, (int) $tenant_id, $p['desc'], $p['cycle']);
            }
            $saved++;
        }

        if ($saved === 0) {
            $pdo->rollBack();
            Flash::redirect($addUrl, 'error', 'No valid expenses to save');
        }

        $pdo->commit();
        AuditHelper::log($pdo, 'add_expense', "Added $saved expense(s)" . ($split !== null ? ' (split with family)' : ''));
        try {
            if (class_exists(\App\Helpers\BudgetAlertHelper::class)) { \App\Helpers\BudgetAlertHelper::checkTenant($pdo, (int) $tenant_id); }
        } catch (Throwable $e) {
            error_log("Budget alert check: " . $e->getMessage());
        }
        // ?added= drives the "add more?" modal on add_expense.php (a count, not a message)
        header("Location: add_expense.php?added=$saved&month=$addMonth&year=$addYear");
        exit();

    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        Flash::redirect($addUrl, 'error', $e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Bulk expense insert: " . $e->getMessage());
        Flash::redirect($addUrl, 'error', 'System error occurred during expense processing.');
    }
} elseif ($action == 'delete_expense' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id'])) {
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    $refundOf = null;
    if ($id) {
        try {
            expensePrewarmFor($pdo, (int) $tenant_id, [$id]);
            $refundsReady = expenseRefundsReady($pdo);
            if ($refundsReady) {
                $rStmt = $pdo->prepare("SELECT refund_of_expense_id FROM expenses WHERE id = ? AND tenant_id = ?");
                $rStmt->execute([$id, $tenant_id]);
                $refundOf = $rStmt->fetchColumn() ?: null;
            }
            $pdo->beginTransaction();
            if ($refundsReady && ($refunded = expenseLockFindRefunded($pdo, (int) $tenant_id, [$id])) !== null) {
                $pdo->rollBack();
                Flash::redirect("edit_expense.php?id=$id", 'error', "\"$refunded\" has refunds. Delete its refunds first.");
            }
            // Give back what this expense took from its bank (rows recorded before balance_bank_id existed are left alone)
            expenseReverseBalances($pdo, (int) $tenant_id, (int) $_SESSION['user_id'], [$id]);
            $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ? AND tenant_id = ?");
            $stmt->execute([$id, $tenant_id]);
            $pdo->commit();
            AuditHelper::log($pdo, 'delete_expense', $refundOf ? "Deleted Refund ID: $id (of Expense ID: $refundOf)" : "Deleted Expense ID: $id");
        } catch (DomainException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Flash::redirect('expenses.php', 'error', $e->getMessage());
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Delete expense: " . $e->getMessage());
            Flash::redirect('expenses.php', 'error', 'System error occurred while deleting.');
        }
    }
    if ($refundOf) {
        expenseCheckBudgets($pdo, (int) $tenant_id); // the refunded money counts as spent again
        $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'expenses.php');
        if (strpos($redirect, 'edit_expense.php') !== false) {
            $redirect = 'edit_expense.php?id=' . (int) $refundOf; // not the page of the refund that is gone
        }
        Flash::redirect($redirect, 'success', 'Refund deleted');
    }
    Flash::redirect('expenses.php', 'success', 'Deleted');
} elseif ($action == 'refund_expense' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $expense_id = filter_input(INPUT_POST, 'expense_id', FILTER_VALIDATE_INT);
    if (!$expense_id) {
        Flash::redirect('expenses.php', 'error', 'Invalid expense');
    }
    $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, "edit_expense.php?id=$expense_id");
    if (!expenseRefundsReady($pdo)) {
        Flash::redirect($redirect, 'error', 'Refunds are not set up yet (database migration pending)');
    }
    $amountRaw = trim((string) ($_POST['refund_amount'] ?? '')); // empty = everything that is left
    if ($amountRaw !== '' && (!is_numeric($amountRaw) || (float) $amountRaw <= 0 || (float) $amountRaw > 1e12)) {
        Flash::redirect($redirect, 'error', 'Refund amount must be greater than zero');
    }
    $refundDate = expenseStrictDate((string) ($_POST['refund_date'] ?? ''));
    if ($refundDate === null || $refundDate > date('Y-m-d')) {
        Flash::redirect($redirect, 'error', 'Please enter a valid refund date that is not in the future');
    }
    $note = trim((string) ($_POST['refund_note'] ?? ''));
    if (mb_strlen($note) > 100) {
        Flash::redirect($redirect, 'error', 'The refund note can be 100 characters at most');
    }

    try {
        // Only needed for older expenses without a stored bank amount; must happen before the locks
        expensePrewarmFor($pdo, (int) $tenant_id, [$expense_id]);
        $splitReady = expenseSplitReady($pdo);

        $pdo->beginTransaction();
        $refundFail = function (string $msg) use ($pdo, $redirect) {
            $pdo->rollBack();
            Flash::redirect($redirect, 'error', $msg);
        };
        // The lock makes two refunds of the same expense wait for each other
        $oStmt = $pdo->prepare("SELECT user_id, spent_by_user_id, amount, original_amount, currency, description, category, payment_method, card_id,
                                       expense_date, cashback_earned, is_fixed, balance_bank_id, balance_amount, refund_of_expense_id
                                FROM expenses WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $oStmt->execute([$expense_id, $tenant_id]);
        $orig = $oStmt->fetch(PDO::FETCH_ASSOC);
        if (!$orig) {
            $refundFail('Expense not found');
        }
        if ($orig['refund_of_expense_id'] !== null || (float) $orig['amount'] <= 0) {
            $refundFail('This entry cannot be refunded');
        }
        if ($refundDate < $orig['expense_date']) {
            $refundFail('The refund cannot be dated before the expense (' . date('d M Y', strtotime($orig['expense_date'])) . ')');
        }
        $foreign = expenseIsForeign($orig);
        $refunds = expenseRefundRows($pdo, (int) $tenant_id, $expense_id);
        $left = round((float) ($foreign ? $orig['original_amount'] : $orig['amount']) - expenseRefundedEntry($orig, $refunds), 2);
        if ($left <= 0) {
            $refundFail('This expense is already fully refunded');
        }
        $parts = expenseRefundParts($orig, $refunds, $amountRaw === '' ? $left : (float) $amountRaw);
        if (is_string($parts)) {
            $refundFail($parts);
        }

        // Money goes back to the bank it came from; a credit card expense has none, and the negative
        // row lowers that card's outstanding. Same for imported expenses: the bank sync sees the credit.
        $row = [
            'amount'          => -$parts['amount'],
            'original_amount' => $foreign ? -$parts['entered'] : null,
            'currency'        => $foreign ? strtoupper($orig['currency']) : 'AED',
            'balance_amount'  => $parts['balance'] !== null ? -$parts['balance'] : null,
            'expense_date'    => $refundDate,
        ];
        $balance_bank_id = null;
        $balance_amount = null;
        if ($orig['balance_bank_id'] !== null
            && expenseMoveBalance($pdo, (int) $tenant_id, (int) $_SESSION['user_id'], (int) $orig['balance_bank_id'], $row, -1, $balance_amount)) {
            $balance_bank_id = (int) $orig['balance_bank_id'];
        } else {
            $balance_amount = null;
        }

        $suffix = $note !== '' ? " ($note)" : '';
        $refundDesc = mb_substr('Refund: ' . $orig['description'], 0, 255 - mb_strlen($suffix)) . $suffix;
        $pdo->prepare("INSERT INTO expenses (user_id, tenant_id, spent_by_user_id, amount, description, category, payment_method, card_id,
                                             balance_bank_id, expense_date, is_subscription, currency, original_amount, tags, cashback_earned,
                                             is_fixed, balance_amount, refund_of_expense_id)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, '', ?, ?, ?, ?)")
            ->execute([
                $_SESSION['user_id'], $tenant_id, $orig['spent_by_user_id'] ?? $orig['user_id'], $row['amount'], $refundDesc,
                $orig['category'], $orig['payment_method'], $orig['card_id'], $balance_bank_id, $refundDate, $row['currency'],
                $row['original_amount'], $parts['cashback'] > 0 ? -$parts['cashback'] : 0, (int) $orig['is_fixed'], $balance_amount, $expense_id,
            ]);
        if ($splitReady) {
            expenseWriteRefundSplits($pdo, (int) $tenant_id, $expense_id);
        }
        $pdo->commit();
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        Flash::redirect($redirect, 'error', $e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Refund expense: " . $e->getMessage());
        Flash::redirect($redirect, 'error', 'System error occurred while saving the refund.');
    }
    AuditHelper::log($pdo, 'refund_expense', "Refunded {$parts['amount']} AED of {$orig['description']} - ID: $expense_id");
    Flash::redirect($redirect, 'success', 'Refund of ' . $row['currency'] . ' ' . number_format($parts['entered'], 2) . ' recorded');
} elseif ($action == 'update_subscription_cycle' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    $cycle = (string) ($_POST['billing_cycle'] ?? '');
    if (!SubscriptionHelper::hasExpenseColumn($pdo, 'billing_cycle')) {
        Flash::redirect('subscriptions.php', 'error', 'Billing cycles are not set up yet (database migration pending)');
    }
    if (!$id || !SubscriptionHelper::isCycle($cycle)) {
        Flash::redirect('subscriptions.php', 'error', 'Invalid billing cycle');
    }
    $dStmt = $pdo->prepare("SELECT description FROM expenses WHERE id = ? AND tenant_id = ? AND is_subscription = 1");
    $dStmt->execute([$id, $tenant_id]);
    $subDesc = $dStmt->fetchColumn();
    if ($subDesc === false) {
        Flash::redirect('subscriptions.php', 'error', 'Subscription not found');
    }
    expenseSetCycle($pdo, (int) $tenant_id, $subDesc, $cycle);
    AuditHelper::log($pdo, 'update_subscription_cycle', "Billing cycle of $subDesc set to $cycle");
    Flash::redirect('subscriptions.php', 'success', "\"$subDesc\" is now billed " . strtolower(SubscriptionHelper::CYCLES[$cycle]));
} elseif ($action == 'delete_auto_expense' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id'])) {
    // "Stop Tracking" just removes the subscription flag, keeping the expense records.
    // Subscriptions are grouped by description (see subscriptions.php), so clear the flag on
    // every row of that subscription — otherwise an older row would resurface as the template.
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if ($id) {
        $dStmt = $pdo->prepare("SELECT description FROM expenses WHERE id = ? AND tenant_id = ?");
        $dStmt->execute([$id, $tenant_id]);
        $subDesc = $dStmt->fetchColumn();
        if ($subDesc !== false) {
            $stmt = $pdo->prepare("UPDATE expenses SET is_subscription = 0 WHERE tenant_id = ? AND description = ? AND is_subscription = 1");
            $stmt->execute([$tenant_id, $subDesc]);
        }
    }
    Flash::redirect('subscriptions.php', 'success', 'Subscription removed');
} elseif ($action == 'log_subscription' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['template_id'])) {
    $template_id = filter_input(INPUT_POST, 'template_id', FILTER_VALIDATE_INT);
    $user_id = $_SESSION['user_id'];
    $tenant_id = $_SESSION['tenant_id'];

    if ($template_id) {
        try {
            // 1. Fetch Template
            $stmt = $pdo->prepare("SELECT description, amount, category, payment_method, card_id, currency, original_amount, tags, cashback_earned, is_fixed FROM expenses WHERE id = ? AND tenant_id = ? AND amount > 0");
            $stmt->execute([$template_id, $tenant_id]);
            $tpl = $stmt->fetch();

            if ($tpl) {
                $today = date('Y-m-d');
                $desc = $tpl['description'];

                // Already paid for the current billing period? (same name, any case) -> refuse a second charge
                $sub = SubscriptionHelper::forDescription($pdo, (int) $tenant_id, $desc, $today);
                if ($sub !== null && $sub['is_logged']) {
                    Flash::redirect('subscriptions.php', 'error', "\"$desc\" is already logged for this period (next due " . date('d M Y', strtotime($sub['next_due'])) . ')');
                }
                // A late payment leaves the next one due soon, so a second click today could still look valid
                $dupStmt = $pdo->prepare("SELECT 1 FROM expenses WHERE tenant_id = ? AND is_subscription = 1 AND amount > 0 AND LOWER(description) = LOWER(?) AND expense_date = ? LIMIT 1");
                $dupStmt->execute([$tenant_id, $desc, $today]);
                if ($dupStmt->fetchColumn()) {
                    Flash::redirect('subscriptions.php', 'error', "\"$desc\" was already logged today");
                }
                $cycleReady = SubscriptionHelper::hasExpenseColumn($pdo, 'billing_cycle');

                // Foreign-currency subscriptions are re-converted at today's rate
                $tplCur = strtoupper($tpl['currency'] ?: 'AED');
                if ($tplCur !== 'AED' && $tpl['original_amount'] !== null) {
                    fxPrewarm($pdo, (int) $tenant_id, [$tplCur]);
                    if (fxToAed($pdo, $tplCur) === 1.0) {
                        Flash::redirect('subscriptions.php', 'error', "No exchange rate is available for $tplCur right now. Please try again later.");
                    }
                    $tpl['amount'] = round((float) $tpl['original_amount'] * fxToAed($pdo, $tplCur), 2);
                }
                $amount = $tpl['amount'];

                // Debit card subscriptions are deducted from the card's bank (logic mirrored from add_expense)
                $bank_id = null;
                $card_id = null;
                if ($tpl['payment_method'] === 'Card') {
                    $cStmt = $pdo->prepare("SELECT id, bank_name, card_type, bank_id FROM cards WHERE id = ? AND tenant_id = ?");
                    $cStmt->execute([$tpl['card_id'] ?: 0, $tenant_id]);
                    $card_info = $cStmt->fetch() ?: null;
                    if (!$card_info) {
                        // Never log a Card expense without a card: the card was deleted
                        Flash::redirect('subscriptions.php', 'error', "The card for \"$desc\" no longer exists. Edit the subscription to pick another card.");
                    }
                    $card_id = (int) $card_info['id'];
                    $bank_id = expenseCardBankId($pdo, (int) $tenant_id, $card_info);
                    if ($bank_id) {
                        fxPrewarm($pdo, (int) $tenant_id);
                    }
                }

                $pdo->beginTransaction();

                $balance_bank_id = null;
                $balance_amount = null;
                if ($bank_id) {
                    $moveRow = ['amount' => $tpl['amount'], 'original_amount' => $tpl['original_amount'], 'currency' => $tpl['currency'], 'expense_date' => $today];
                    if (expenseMoveBalance($pdo, (int) $tenant_id, (int) $user_id, $bank_id, $moveRow, -1, $balance_amount)) {
                        $balance_bank_id = $bank_id;
                    }
                }

                // Insert New Expense
                $insStmt = $pdo->prepare("
                    INSERT INTO expenses (
                        user_id, tenant_id, spent_by_user_id, amount, description,
                        category, payment_method, card_id, balance_bank_id, expense_date,
                        is_subscription, currency, original_amount, tags,
                        cashback_earned, is_fixed, balance_amount" . ($cycleReady ? ', billing_cycle' : '') . "
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . ($cycleReady ? ', ?' : '') . ")
                ");
                $insStmt->execute(array_merge([
                    $user_id,
                    $tenant_id,
                    $user_id,
                    $tpl['amount'],
                    $tpl['description'],
                    $tpl['category'],
                    $tpl['payment_method'],
                    $card_id,
                    $balance_bank_id,
                    $today,
                    1, // Still a subscription
                    $tpl['currency'],
                    $tpl['original_amount'],
                    $tpl['tags'],
                    $tpl['cashback_earned'],
                    $tpl['is_fixed'],
                    $balance_amount
                ], $cycleReady ? [$sub['cycle'] ?? SubscriptionHelper::DEFAULT_CYCLE] : []));

                $pdo->commit();

                AuditHelper::log($pdo, 'log_subscription', "Auto-Drafted Subscription: $desc ($amount AED)");
                expenseCheckBudgets($pdo, (int) $tenant_id);
                $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'subscriptions.php');

                Flash::redirect($redirect, 'success', 'Logged successfully');
            }
        } catch (DomainException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Flash::redirect('subscriptions.php', 'error', $e->getMessage());
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Auto-Draft Error: " . $e->getMessage());
            Flash::redirect('subscriptions.php', 'error', 'System error during auto-draft.');
        }
    }
    header("Location: subscriptions.php");
    exit();
} elseif ($action == 'bulk_delete' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['ids']) && is_array($_POST['ids'])) {
    $ids = array_slice(array_map('intval', (array)($_POST['ids'] ?? [])), 0, 500);
    if (empty($ids)) {
        $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'expenses.php');
        Flash::redirect($redirect, 'error', 'No valid IDs provided');
    }
    $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'expenses.php');
    $placeholders = str_repeat('?,', count($ids) - 1) . '?';
    $refundCount = 0;
    try {
        expensePrewarmFor($pdo, (int) $tenant_id, $ids);
        $refundsReady = expenseRefundsReady($pdo);
        $pdo->beginTransaction();
        if ($refundsReady) {
            if (($refunded = expenseLockFindRefunded($pdo, (int) $tenant_id, $ids)) !== null) {
                $pdo->rollBack();
                Flash::redirect($redirect, 'error', "\"$refunded\" has refunds. Delete its refunds first. Nothing was deleted.");
            }
            $rStmt = $pdo->prepare("SELECT COUNT(*) FROM expenses WHERE id IN ($placeholders) AND tenant_id = ? AND refund_of_expense_id IS NOT NULL");
            $rStmt->execute(array_merge($ids, [$tenant_id]));
            $refundCount = (int) $rStmt->fetchColumn();
        }
        expenseReverseBalances($pdo, (int) $tenant_id, (int) $_SESSION['user_id'], $ids);
        $stmt = $pdo->prepare("DELETE FROM expenses WHERE id IN ($placeholders) AND tenant_id = ?");
        $stmt->execute(array_merge($ids, [$tenant_id]));
        $pdo->commit();
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        Flash::redirect($redirect, 'error', $e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Bulk delete expenses: " . $e->getMessage());
        Flash::redirect($redirect, 'error', 'System error occurred while deleting.');
    }
    AuditHelper::log($pdo, 'bulk_delete_expenses', "Bulk Deleted " . count($ids) . " Expenses. IDs: " . implode(',', $ids));
    if ($refundCount > 0) {
        expenseCheckBudgets($pdo, (int) $tenant_id); // the refunded money counts as spent again
    }

    Flash::redirect($redirect, 'success', 'Bulk deleted');
} elseif ($action == 'bulk_change_category' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['ids']) && is_array($_POST['ids'])) {
    $ids = array_slice(array_filter(array_map('intval', $_POST['ids'])), 0, 500);
    $category = trim((string) ($_POST['category'] ?? ''));
    if (!Categories::isExpense($category)) {
        $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'expenses.php');
        Flash::redirect($redirect, 'error', 'Invalid category');
    }
    if (!empty($ids)) {
        $placeholders = str_repeat('?,', count($ids) - 1) . '?';
        if (expenseRefundsReady($pdo)) {
            // A refund always stays in the category of its expense: it follows it and is never moved alone
            $stmt = $pdo->prepare("UPDATE expenses SET category = ? WHERE tenant_id = ?
                                   AND ((id IN ($placeholders) AND refund_of_expense_id IS NULL) OR refund_of_expense_id IN ($placeholders))");
            $stmt->execute(array_merge([$category, $tenant_id], $ids, $ids));
        } else {
            $stmt = $pdo->prepare("UPDATE expenses SET category = ? WHERE id IN ($placeholders) AND tenant_id = ?");
            $stmt->execute(array_merge([$category], $ids, [$tenant_id]));
        }
        AuditHelper::log($pdo, 'bulk_change_category', "Bulk Changed Category to $category for " . count($ids) . " Expenses. IDs: " . implode(',', $ids));
        expenseCheckBudgets($pdo, (int) $tenant_id);
    }
    $redirect = SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'expenses.php');

    Flash::redirect($redirect, 'success', 'Bulk category updated');
} elseif ($action == 'update_expense' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $user_id = $_SESSION['user_id'];
    $expense_id = filter_input(INPUT_POST, 'expense_id', FILTER_VALIDATE_INT);

    if (!$expense_id) {
        Flash::redirect('expenses.php', 'error', 'Invalid expense');
    }

    $editUrl = "edit_expense.php?id=$expense_id";
    $fail = function (string $msg) use ($editUrl) {
        Flash::redirect($editUrl, 'error', $msg);
    };

    $refundsReady = expenseRefundsReady($pdo);
    $cycleReady = SubscriptionHelper::hasExpenseColumn($pdo, 'billing_cycle');
    $oldStmt = $pdo->prepare("SELECT category, balance_bank_id, user_id, spent_by_user_id, payment_method, card_id, amount, original_amount, currency" . ($refundsReady ? ', refund_of_expense_id' : '') . " FROM expenses WHERE id = ? AND tenant_id = ?");
    $oldStmt->execute([$expense_id, $tenant_id]);
    $old = $oldStmt->fetch();
    if (!$old) {
        Flash::redirect('expenses.php', 'error', 'Expense not found');
    }
    if (!empty($old['refund_of_expense_id'])) {
        $fail('A refund cannot be edited. Delete it and record it again.');
    }

    $amount = floatval($_POST['amount'] ?? 0);
    $dateRaw = (string) ($_POST['expense_date'] ?? '');
    $date = expenseStrictDate($dateRaw);
    if ($date === null) {
        $fail("Invalid date");
    }
    $desc = trim((string) ($_POST['description'] ?? ''));
    $category = trim((string) ($_POST['category'] ?? ''));
    $method = trim((string) ($_POST['payment_method'] ?? ''));
    $tags = trim((string) ($_POST['tags'] ?? ''));
    $is_sub = isset($_POST['is_subscription']) && $_POST['is_subscription'] == '1' ? 1 : 0;
    $cashbackRaw = floatval($_POST['cashback_earned'] ?? 0);
    $is_fixed = isset($_POST['is_fixed']) && $_POST['is_fixed'] == '1' ? 1 : 0;

    if ($amount <= 0) {
        $fail("Amount must be greater than zero");
    }
    if ($cashbackRaw < 0) {
        $fail("Cashback cannot be negative");
    }
    if ($desc === '') {
        $fail("Description is required");
    }
    // Allow the standard categories, or keeping the expense's existing (legacy) category
    if (!Categories::isExpense($category) && $category !== $old['category']) {
        $fail("Invalid category");
    }
    if (!in_array($method, PAYMENT_METHODS, true)) {
        $fail("Invalid payment method");
    }

    // Currency handling: the form posts the amount in the entry currency plus its rate to AED
    $currency = strtoupper(trim((string) ($_POST['currency'] ?? 'AED')));
    if (!in_array($currency, EXPENSE_CURRENCIES, true)) {
        $fail("Invalid currency");
    }
    $final_amount = round($amount, 2);
    $original_amount = null;
    $exchange_rate = 1.0;

    if ($currency !== 'AED') {
        $rateRaw = trim((string) ($_POST['exchange_rate'] ?? ''));
        $exchange_rate = $rateRaw === '' ? ExchangeRateHelper::getRate($currency, 'AED', $pdo) : floatval($rateRaw);
        if ($exchange_rate <= 0 || ($rateRaw === '' && $exchange_rate === 1.0)) {
            $fail("Please enter a valid exchange rate for $currency");
        }
        $original_amount = $amount;
        $final_amount = round($amount * $exchange_rate, 2);
        // The form shows the stored conversion as a rounded rate: unless amount or rate was changed, keep it exactly
        if (expenseIsForeign($old) && strtoupper($old['currency']) === $currency && abs(round($amount, 2) - (float) $old['original_amount']) < 0.005
            && abs($exchange_rate - round((float) $old['amount'] / (float) $old['original_amount'], 10)) < 1e-9) {
            $final_amount = (float) $old['amount'];
        }
    }
    // Cashback is typed in the entry currency; store it in AED like the amount
    $cashback = round($cashbackRaw * $exchange_rate, 2);

    // The card must belong to this tenant
    $card_id = null;
    $card_info = null;
    if ($method === 'Card') {
        $card_id = filter_input(INPUT_POST, 'card_id', FILTER_VALIDATE_INT);
        if ($card_id) {
            $cStmt = $pdo->prepare("SELECT id, bank_name, card_type, bank_id FROM cards WHERE id = ? AND tenant_id = ?");
            $cStmt->execute([$card_id, $tenant_id]);
            $card_info = $cStmt->fetch() ?: null;
        }
        if (!$card_info) {
            $fail("Please select a valid card");
        }
    }

    // Family split: the form carries split_present when it showed the split controls, so an
    // unticked "Split with family" clears the splits while older forms leave them untouched.
    $splitReady = expenseSplitReady($pdo);
    $writeSplits = ($_POST['split_present'] ?? '') === '1' && $splitReady;
    $shares = null;
    $split = expenseParseSplit($pdo, (int) $tenant_id);
    if (is_string($split)) {
        $fail($split);
    }
    if ($split !== null) {
        $payerId = (int) ($old['spent_by_user_id'] ?? $old['user_id']);
        $shares = expenseSplitShares($split, $amount, $final_amount, $payerId, $desc);
        if (is_string($shares)) {
            $fail($shares);
        }
        $writeSplits = true;
    }

    try {
        // The new version may draw from a debit card's bank even if the old one never did
        // (Cash / credit card -> debit card). An old debit-card row that was never linked
        // (deduction was skipped or predates balance_bank_id) stays unlinked.
        $newBankId = expenseCardBankId($pdo, (int) $tenant_id, $card_info);
        if ($newBankId !== null && $old['balance_bank_id'] === null && $old['payment_method'] === 'Card' && $old['card_id']) {
            $oCard = $pdo->prepare("SELECT id, bank_name, card_type, bank_id FROM cards WHERE id = ? AND tenant_id = ?");
            $oCard->execute([$old['card_id'], $tenant_id]);
            if (expenseCardBankId($pdo, (int) $tenant_id, $oCard->fetch() ?: null) !== null) {
                $newBankId = null;
            }
        }
        // Imported bank transactions are already part of the synced balance: never deduct them again
        if ($newBankId !== null && $old['balance_bank_id'] === null && expenseIsBankImport($pdo, (int) $tenant_id, $expense_id)) {
            $newBankId = null;
        }
        // Deleting a debit card turns its expenses into Cash but keeps the bank link; editing such a
        // row must keep the deduction instead of refunding the bank
        if ($newBankId === null && $method === 'Cash' && $old['payment_method'] === 'Cash' && $old['balance_bank_id'] !== null) {
            $newBankId = (int) $old['balance_bank_id'];
        }
        if ($old['balance_bank_id'] !== null || $newBankId !== null) {
            fxPrewarm($pdo, (int) $tenant_id, [$currency]);
        }

        $pdo->beginTransaction();

        $rowStmt = $pdo->prepare("SELECT amount, original_amount, balance_amount, currency, expense_date, balance_bank_id, payment_method, card_id FROM expenses WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $rowStmt->execute([$expense_id, $tenant_id]);
        $current = $rowStmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            $pdo->rollBack();
            Flash::redirect('expenses.php', 'error', 'Expense not found');
        }

        $refunds = $refundsReady ? expenseRefundRows($pdo, (int) $tenant_id, $expense_id) : [];
        if ($refunds) {
            $problem = expenseRefundEditProblem($current, $refunds, [
                'amount' => $amount, 'aed' => $final_amount, 'rate' => $exchange_rate, 'currency' => $currency, 'cashback' => $cashback,
                'date' => $date, 'payment_method' => $method, 'card_id' => $card_id,
            ]);
            if ($problem !== null) {
                $pdo->rollBack();
                $fail($problem);
            }
            // The refunds went to (or past) the bank recorded on this expense, even if the card has since
            // been linked to another bank: keep both on the same one
            $newBankId = $current['balance_bank_id'] !== null ? (int) $current['balance_bank_id'] : null;
        }

        $moneyUnchanged = expenseMoneyUnchanged($current, [
            'amount' => $amount, 'aed' => $final_amount, 'currency' => $currency, 'payment_method' => $method, 'card_id' => $card_id,
        ]);
        if ($moneyUnchanged) {
            $balance_bank_id = $current['balance_bank_id'];
            $balance_amount = $current['balance_amount'];
        } else {
            // Reverse the original deduction (if any), then deduct the new amount from the (debit) card's bank.
            if ($current['balance_bank_id'] !== null) {
                expenseMoveBalance($pdo, (int) $tenant_id, (int) $user_id, (int) $current['balance_bank_id'], $current, +1);
            }
            $balance_bank_id = null;
            $balance_amount = null;
            if ($newBankId !== null) {
                $newRow = ['amount' => $final_amount, 'original_amount' => $original_amount, 'currency' => $currency, 'expense_date' => $date];
                if (expenseMoveBalance($pdo, (int) $tenant_id, (int) $user_id, $newBankId, $newRow, -1, $balance_amount)) {
                    $balance_bank_id = $newBankId;
                }
            }
        }

        $stmt = $pdo->prepare("UPDATE expenses SET
            amount = ?, description = ?, category = ?, payment_method = ?,
            card_id = ?, balance_bank_id = ?, expense_date = ?, is_subscription = ?,
            currency = ?, original_amount = ?, tags = ?,
            cashback_earned = ?, is_fixed = ?, balance_amount = ?
            WHERE id = ? AND tenant_id = ?");
        $stmt->execute([
            $final_amount,
            $desc,
            $category,
            $method,
            $card_id,
            $balance_bank_id,
            $date,
            $is_sub,
            $currency,
            $original_amount,
            $tags,
            $cashback,
            $is_fixed,
            $balance_amount,
            $expense_id,
            $tenant_id
        ]);

        if ($cycleReady && $is_sub && SubscriptionHelper::isCycle((string) ($_POST['billing_cycle'] ?? ''))) {
            expenseSetCycle($pdo, (int) $tenant_id, $desc, $_POST['billing_cycle']);
        }

        if ($writeSplits) {
            expenseWriteSplits($pdo, (int) $tenant_id, (int) $expense_id, $shares, true);
        }
        if ($refunds) {
            // Refunds stay in the category (and fixed / variable group) of their expense, so totals stay net
            $pdo->prepare("UPDATE expenses SET category = ?, is_fixed = ? WHERE refund_of_expense_id = ? AND tenant_id = ?")
                ->execute([$category, $is_fixed, $expense_id, $tenant_id]);
            if ($splitReady) {
                expenseWriteRefundSplits($pdo, (int) $tenant_id, (int) $expense_id);
            }
        }

        $pdo->commit();

        AuditHelper::log($pdo, 'update_expense', "Updated Expense: $desc ($final_amount AED) - ID: $expense_id");
        try {
            if (class_exists(\App\Helpers\BudgetAlertHelper::class)) { \App\Helpers\BudgetAlertHelper::checkTenant($pdo, (int) $tenant_id); }
        } catch (Throwable $e) {
            error_log("Budget alert check: " . $e->getMessage());
        }
        Flash::redirect($editUrl, 'success', 'Expense updated successfully');

    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $fail($e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Update expense: " . $e->getMessage());
        Flash::redirect($editUrl, 'error', 'System error occurred during update.');
    }
}

header("Location: expenses.php"); // Fallback
exit();
