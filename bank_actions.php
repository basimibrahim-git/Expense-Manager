<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;
use App\Helpers\Flash;
use App\Helpers\ExchangeRateHelper;
use App\Helpers\BalanceHelper;
use App\Helpers\TransferHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$user_id = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    // Permission Check: Read-Only users cannot perform POST actions
    if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
        Flash::redirect(SecurityHelper::getSafeRedirect($_SERVER['HTTP_REFERER'] ?? null, 'my_banks.php'), 'error', 'Unauthorized: Read-only access');
    }
}

$tenant_id = (int) $_SESSION['tenant_id'];
$allowed_account_types = ['Savings', 'Current', 'Salary'];
$allowed_currencies = ['AED', 'INR'];

// ADD BANK
if ($action == 'add_bank' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $bank_name = trim($_POST['bank_name'] ?? '');
    $account_type = trim($_POST['account_type'] ?? 'Current');
    $account_number = trim($_POST['account_number'] ?? '');
    $iban = trim($_POST['iban'] ?? '');
    $currency = strtoupper(trim($_POST['currency'] ?? 'AED'));
    if (!in_array($currency, $allowed_currencies, true)) {
        Flash::redirect('add_bank.php', 'error', 'Currency must be AED or INR');
    }
    $notes = trim($_POST['notes'] ?? '');
    $is_default = isset($_POST['is_default']) && $_POST['is_default'] == '1' ? 1 : 0;
    if (!in_array($account_type, $allowed_account_types, true)) {
        $account_type = 'Current';
    }

    if (empty($bank_name)) {
        Flash::redirect('add_bank.php', 'error', 'Bank name is required');
    }

    try {
        $pdo->beginTransaction();

        // If setting as default, clear other banks' default status
        if ($is_default) {
            $pdo->prepare("UPDATE banks SET is_default = 0 WHERE tenant_id = ?")->execute([$tenant_id]);
        }

        $stmt = $pdo->prepare("INSERT INTO banks (user_id, tenant_id, bank_name, account_type, account_number, iban, currency, notes, is_default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$user_id, $tenant_id, $bank_name, $account_type, $account_number, $iban, $currency, $notes, $is_default]);

        $pdo->commit();
        AuditHelper::log($pdo, 'add_bank', "Added Bank: $bank_name ($currency)");
        Flash::redirect('my_banks.php', 'success', 'Bank added successfully');

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Add Bank Error: " . $e->getMessage());
        Flash::redirect('add_bank.php', 'error', 'Failed to add bank.');
    }
}

// UPDATE BANK
elseif ($action == 'update_bank' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    $bank_id = filter_input(INPUT_POST, 'bank_id', FILTER_VALIDATE_INT);

    if (!$bank_id) {
        Flash::redirect('my_banks.php', 'error', 'Invalid bank');
    }

    $bank_name = trim($_POST['bank_name'] ?? '');
    $account_type = trim($_POST['account_type'] ?? 'Current');
    $account_number = trim($_POST['account_number'] ?? '');
    $iban = trim($_POST['iban'] ?? '');
    $currency = strtoupper(trim($_POST['currency'] ?? 'AED'));
    if (!in_array($currency, $allowed_currencies, true)) {
        Flash::redirect("edit_bank.php?id=$bank_id", 'error', 'Currency must be AED or INR');
    }
    $notes = trim($_POST['notes'] ?? '');
    $is_default = isset($_POST['is_default']) && $_POST['is_default'] == '1' ? 1 : 0;
    if (!in_array($account_type, $allowed_account_types, true)) {
        $account_type = 'Current';
    }

    if ($bank_name === '') {
        Flash::redirect("edit_bank.php?id=$bank_id", 'error', 'Bank name is required');
    }

    // A currency change needs the exchange rate. The lookup may call an external API, so do it
    // before the transaction starts; the old currency is checked again under the lock.
    $own = $pdo->prepare("SELECT currency FROM banks WHERE id = ? AND tenant_id = ?");
    $own->execute([$bank_id, $tenant_id]);
    $ownRow = $own->fetch(PDO::FETCH_ASSOC);
    if (!$ownRow) {
        Flash::redirect('my_banks.php', 'error', 'Bank not found');
    }
    $rate_from = strtoupper($ownRow['currency'] ?: 'AED');
    $rate = 1.0;
    if ($rate_from !== $currency) {
        $rate = ExchangeRateHelper::getRate($rate_from, $currency, $pdo);
        // getRate() returns 1.0 when it knows no rate for the pair
        if ($rate <= 0 || $rate === 1.0) {
            Flash::redirect("edit_bank.php?id=$bank_id", 'error', "No exchange rate available for $rate_from to $currency. The bank was not changed; please try again later.");
        }
    }

    try {
        $pdo->beginTransaction();

        // Any family member with edit permission may manage the tenant's banks
        $own = $pdo->prepare("SELECT bank_name, currency FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $own->execute([$bank_id, $tenant_id]);
        $oldRow = $own->fetch(PDO::FETCH_ASSOC);
        $old_name = $oldRow ? $oldRow['bank_name'] : false;
        $old_currency = $oldRow ? strtoupper($oldRow['currency'] ?: 'AED') : $currency;
        if ($old_name === false) {
            $pdo->rollBack();
            Flash::redirect('my_banks.php', 'error', 'Bank not found');
        }
        if ($old_currency !== $rate_from) {
            $pdo->rollBack();
            Flash::redirect("edit_bank.php?id=$bank_id", 'error', 'The bank currency was just changed by someone else. Please check it and try again.');
        }

        // If setting as default, clear other banks' default status
        if ($is_default) {
            $pdo->prepare("UPDATE banks SET is_default = 0 WHERE tenant_id = ? AND id <> ?")->execute([$tenant_id, $bank_id]);
        }

        $stmt = $pdo->prepare("UPDATE banks SET bank_name = ?, account_type = ?, account_number = ?, iban = ?, currency = ?, notes = ?, is_default = ? WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$bank_name, $account_type, $account_number, $iban, $currency, $notes, $is_default, $bank_id, $tenant_id]);

        // Legacy snapshots without bank_id are matched by name: link them before a rename orphans them
        if ($old_name !== $bank_name) {
            $pdo->prepare("UPDATE bank_balances SET bank_id = ? WHERE tenant_id = ? AND bank_id IS NULL AND bank_name = ?")
                ->execute([$bank_id, $tenant_id, $old_name]);
        }

        // A currency change re-expresses existing snapshots at the current rate (history is not re-valued)
        if ($old_currency !== $currency) {
            $pdo->prepare("UPDATE bank_balances SET amount = ROUND(amount * ?, 2), currency = ? WHERE tenant_id = ? AND (bank_id = ? OR (bank_id IS NULL AND bank_name = ?))")
                ->execute([$rate, $currency, $tenant_id, $bank_id, $bank_name]);
            // balance_amount is what a transaction moved in the bank's currency; editing or deleting the transaction reverses it
            $pdo->prepare("UPDATE expenses SET balance_amount = ROUND(balance_amount * ?, 2) WHERE balance_bank_id = ? AND tenant_id = ? AND balance_amount IS NOT NULL")
                ->execute([$rate, $bank_id, $tenant_id]);
            $pdo->prepare("UPDATE income SET balance_amount = ROUND(balance_amount * ?, 2) WHERE balance_bank_id = ? AND tenant_id = ? AND balance_amount IS NOT NULL")
                ->execute([$rate, $bank_id, $tenant_id]);
            if (BalanceHelper::paymentUndoReady($pdo)) {
                $pdo->prepare("UPDATE card_payments SET balance_amount = ROUND(balance_amount * ?, 2) WHERE bank_id = ? AND tenant_id = ? AND balance_amount IS NOT NULL")
                    ->execute([$rate, $bank_id, $tenant_id]);
            }
            TransferHelper::convertBank($pdo, $tenant_id, $bank_id, $rate, $currency);
        }

        $pdo->commit();
        AuditHelper::log($pdo, 'update_bank', "Updated Bank: $bank_name (ID: $bank_id)");
        Flash::redirect("edit_bank.php?id=$bank_id", 'success', 'Bank updated successfully');

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Update Bank Error: " . $e->getMessage());
        Flash::redirect("edit_bank.php?id=$bank_id", 'error', 'Failed to update bank.');
    }
}

// DELETE BANK
elseif ($action == 'delete' && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['id'])) {
    $bank_id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

    $deleted = false;
    if ($bank_id) {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("SELECT bank_name FROM banks WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $stmt->execute([$bank_id, $tenant_id]);
            $bankName = $stmt->fetchColumn();
            if ($bankName !== false) {
                // Unlink cards first
                $pdo->prepare("UPDATE cards SET bank_id = NULL WHERE bank_id = ? AND tenant_id = ?")->execute([$bank_id, $tenant_id]);
                // Remove the bank's balance snapshots and clear income/expense links to it
                $pdo->prepare("DELETE FROM bank_balances WHERE tenant_id = ? AND (bank_id = ? OR (bank_id IS NULL AND bank_name = ?))")->execute([$tenant_id, $bank_id, $bankName]);
                $pdo->prepare("UPDATE expenses SET balance_bank_id = NULL WHERE balance_bank_id = ? AND tenant_id = ?")->execute([$bank_id, $tenant_id]);
                $pdo->prepare("UPDATE income SET balance_bank_id = NULL WHERE balance_bank_id = ? AND tenant_id = ?")->execute([$bank_id, $tenant_id]);
                $pdo->prepare("UPDATE card_payments SET bank_id = NULL WHERE bank_id = ? AND tenant_id = ?")->execute([$bank_id, $tenant_id]);
                TransferHelper::detachBank($pdo, $tenant_id, $bank_id, (string) $bankName);

                $stmt = $pdo->prepare("DELETE FROM banks WHERE id = ? AND tenant_id = ?");
                $stmt->execute([$bank_id, $tenant_id]);
                $deleted = $stmt->rowCount() > 0;
            }

            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Delete Bank Error: " . $e->getMessage());
            Flash::redirect('my_banks.php', 'error', 'Failed to delete bank.');
        }
    }

    if ($deleted) {
        AuditHelper::log($pdo, 'delete_bank', "Deleted Bank ID: $bank_id");
        Flash::success('Bank deleted');
        header("Location: my_banks.php");
    } else {
        Flash::error('Bank not found');
        header("Location: my_banks.php");
    }
    exit();
}

header("Location: my_banks.php");
exit();
