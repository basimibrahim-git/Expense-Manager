<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\AuditHelper;
use App\Helpers\BudgetAlertHelper;
use App\Helpers\Flash;
use App\Helpers\InstallmentHelper;
use App\Helpers\SecurityHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: installments.php");
    exit();
}

SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

if (($_SESSION['permission'] ?? 'edit') === 'read_only') {
    Flash::redirect('installments.php', 'error', 'Unauthorized: Read-only access');
}
if (!InstallmentHelper::ready($pdo)) {
    Flash::redirect('installments.php', 'error', 'Instalment plans are not set up yet (database migration pending).');
}

$tenant_id = (int) $_SESSION['tenant_id'];
$user_id   = (int) $_SESSION['user_id'];
$action    = (string) ($_POST['action'] ?? '');
$plan_id   = filter_input(INPUT_POST, 'plan_id', FILTER_VALIDATE_INT) ?: 0;

$type    = 'error';
$message = 'Invalid request.';

try {
    if ($action === 'add_plan' || $action === 'edit_plan') {
        $data = InstallmentHelper::validate($pdo, $tenant_id, $_POST);
        if (is_string($data)) {
            $message = $data;
        } elseif ($action === 'add_plan') {
            $plan_id = InstallmentHelper::create($pdo, $tenant_id, $user_id, $data);
            AuditHelper::log($pdo, 'add_installment_plan', "Added plan: {$data['name']} (AED {$data['total_amount']}, {$data['installment_count']} instalments) - ID: $plan_id");
            [$type, $message] = ['success', 'Plan added.'];
        } else {
            $error = InstallmentHelper::update($pdo, $tenant_id, $plan_id, $data);
            if ($error === null) {
                AuditHelper::log($pdo, 'update_installment_plan', "Updated plan: {$data['name']} - ID: $plan_id");
            }
            [$type, $message] = $error === null ? ['success', 'Plan updated.'] : ['error', $error];
        }
    } elseif ($action === 'close_plan' || $action === 'reopen_plan') {
        $close = $action === 'close_plan';
        if (InstallmentHelper::setStatus($pdo, $tenant_id, $plan_id, $close ? 'closed' : 'active')) {
            AuditHelper::log($pdo, $action === 'close_plan' ? 'close_installment_plan' : 'reopen_installment_plan', "Plan ID: $plan_id");
            [$type, $message] = ['success', $close ? 'Plan closed.' : 'Plan reopened.'];
        } else {
            $message = 'Plan not found.';
        }
    } elseif ($action === 'delete_plan') {
        if (InstallmentHelper::delete($pdo, $tenant_id, $plan_id)) {
            AuditHelper::log($pdo, 'delete_installment_plan', "Deleted plan ID: $plan_id (expenses kept)");
            [$type, $message] = ['success', 'Plan deleted. Its recorded expenses were kept.'];
        } else {
            $message = 'Plan not found.';
        }
    } elseif ($action === 'pay_installment') {
        $no     = filter_input(INPUT_POST, 'installment_no', FILTER_VALIDATE_INT) ?: 0;
        $source = is_string($_POST['source'] ?? null) ? $_POST['source'] : '';
        $date   = is_string($_POST['payment_date'] ?? null) ? $_POST['payment_date'] : '';
        $error  = InstallmentHelper::pay($pdo, $tenant_id, $user_id, $plan_id, $no, $source, $date, ($_POST['deduct_balance'] ?? '') === '1');
        if ($error === null) {
            AuditHelper::log($pdo, 'pay_installment', "Paid instalment $no of plan ID: $plan_id");
            try {
                BudgetAlertHelper::checkTenant($pdo, $tenant_id);
            } catch (Throwable $e) {
                error_log("Budget alert check: " . $e->getMessage());
            }
            [$type, $message] = ['success', "Instalment $no paid and added to your expenses."];
        } else {
            $message = $error;
        }
    } elseif ($action === 'undo_payment') {
        $payment_id = filter_input(INPUT_POST, 'payment_id', FILTER_VALIDATE_INT) ?: 0;
        $error = InstallmentHelper::undo($pdo, $tenant_id, $user_id, $payment_id);
        if ($error === null) {
            AuditHelper::log($pdo, 'undo_installment_payment', "Undid instalment payment ID: $payment_id");
        }
        [$type, $message] = $error === null ? ['success', 'Payment undone. The expense was removed.'] : ['error', $error];
    }
} catch (Throwable $e) {
    error_log("Instalment action '$action': " . $e->getMessage());
    [$type, $message] = ['error', 'System error occurred. Nothing was saved.'];
}

Flash::redirect('installments.php', $type, $message);
