<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;
use App\Helpers\Flash;
use App\Helpers\TransferHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: transfers.php");
    exit();
}

SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

// Permission Check: Read-Only users cannot perform POST actions
if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
    Flash::redirect('transfers.php', 'error', 'Unauthorized: Read-only access');
}

if (!TransferHelper::ready($pdo)) {
    Flash::redirect('transfers.php', 'error', 'Transfers are not set up yet. Run migrations/2027_01_02_transfers.sql in phpMyAdmin first.');
}

$tenant_id = (int) $_SESSION['tenant_id'];
$user_id   = (int) $_SESSION['user_id'];
$action    = $_POST['action'] ?? '';

/** A posted money field: null when empty, false when it is not a number. */
function transferMoney(string $field)
{
    $raw = $_POST[$field] ?? '';
    $raw = is_string($raw) ? trim($raw) : 'invalid';
    if ($raw === '') {
        return null;
    }
    return is_numeric($raw) ? (float) $raw : false;
}

// Return to the month the user was looking at
$month = filter_input(INPUT_POST, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$year  = filter_input(INPUT_POST, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$back  = 'transfers.php' . ($month && $year ? "?month=$month&year=$year" : '');

try {
    if ($action === 'add_transfer') {
        $from_id  = (int) filter_input(INPUT_POST, 'from_bank_id', FILTER_VALIDATE_INT);
        $to_id    = (int) filter_input(INPUT_POST, 'to_bank_id', FILTER_VALIDATE_INT);
        $sent     = transferMoney('amount_sent');
        $fee      = transferMoney('fee');
        $received = transferMoney('amount_received');
        $date     = is_string($_POST['transfer_date'] ?? null) ? $_POST['transfer_date'] : '';
        $note     = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
        if (!$from_id || !$to_id) {
            throw new DomainException('Choose the bank to send from and the bank to send to.');
        }
        if ($sent === null || $sent === false || $fee === false || $received === false) {
            throw new DomainException('Enter valid amounts.');
        }

        $id = TransferHelper::create($pdo, $tenant_id, $user_id, $from_id, $to_id, $sent, $fee ?? 0.0, $received, $date, $note);

        AuditHelper::log($pdo, 'add_transfer', "Recorded transfer ID $id: " . number_format($sent, 2, '.', '') . " from bank ID $from_id to bank ID $to_id");
        Flash::redirect('transfers.php?month=' . (int) substr($date, 5, 2) . '&year=' . (int) substr($date, 0, 4), 'success', 'Transfer recorded. Both bank balances were updated.');
    } elseif ($action === 'delete_transfer') {
        $id  = (int) filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        $row = $id ? TransferHelper::delete($pdo, $tenant_id, $user_id, $id) : null;
        if ($row === null) {
            Flash::redirect($back, 'error', 'Transfer not found. It may already have been deleted.');
        }

        AuditHelper::log($pdo, 'delete_transfer', "Deleted transfer ID $id: {$row['from_currency']} {$row['amount_sent']} from {$row['from_bank_name']} to {$row['to_bank_name']}");
        if ($row['from_reversed'] && $row['to_reversed']) {
            $msg = 'Transfer deleted. Both bank balances were restored.';
        } elseif ($row['from_reversed'] || $row['to_reversed']) {
            $msg = 'Transfer deleted. Only the bank that still exists was restored.';
        } else {
            $msg = 'Transfer deleted. Both banks no longer exist, so no balance was changed.';
        }
        Flash::redirect($back, 'success', $msg);
    }
} catch (DomainException $e) {
    Flash::redirect($back, 'error', $e->getMessage());
} catch (Exception $e) {
    error_log("Transfer Error: " . $e->getMessage());
    Flash::redirect($back, 'error', 'Failed to save the change. No balance was changed.');
}

header("Location: $back");
exit();
