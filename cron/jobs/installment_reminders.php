<?php
/**
 * Instalment reminders (feature job, run daily by cron/reminder_emails.php).
 *
 * Emails the family once per plan and due date, 3 days before the instalment is due. A missed run
 * is caught up until the due date itself. Paid instalments, closed plans and plans with reminders
 * off are skipped. Notifier::sendOnce with kind 'installment_due', ref_key "<plan_id>:<due_date>".
 *
 * Runs inside a closure with $pdo in scope; logLine() is provided by the runner.
 */
if (!defined('IS_CLI')) {
    http_response_code(403);
    exit;
}

if (!\App\Helpers\InstallmentHelper::ready($pdo)) {
    logLine('INSTALLMENT skipped: migrations/2027_01_02_loans.sql has not been run');
    return;
}

$installmentSent = 0;
$tenantIds = $pdo->query("SELECT DISTINCT tenant_id FROM installment_plans WHERE status = 'active' AND reminder_enabled = 1 ORDER BY tenant_id")->fetchAll(PDO::FETCH_COLUMN);

foreach ($tenantIds as $tenantId) {
    $tenantId = (int) $tenantId;
    try {
        foreach (\App\Helpers\InstallmentHelper::upcoming($pdo, $tenantId, 3) as $row) {
            if (!$row['reminder'] || $row['overdue']) {
                continue; // overdue: no email (the instalments page shows it as overdue)
            }
            $days = $row['days_to_due'];
            $when = $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : "in {$days} days");

            $e = [\App\Helpers\Html::class, 'e'];
            $body = '<p>Instalment ' . (int) $row['no'] . ' of ' . (int) $row['count'] . ' for <strong>' . $e($row['name']) . '</strong> is due <strong>'
                . $e($when) . '</strong> (' . $e(date('d M Y', strtotime($row['due_date']))) . ').</p>'
                . '<p>Amount: <strong>AED ' . $e(number_format($row['amount'], 2)) . '</strong></p>'
                . '<p style="color:#6b7280;font-size:13px;">Once it is paid, record it in Expense Manager: '
                . 'that adds the expense for you.</p>';

            $sent = \App\Helpers\Notifier::sendOnce(
                $pdo,
                $tenantId,
                'installment_due',
                $row['plan_id'] . ':' . $row['due_date'],
                "Instalment due {$when}: {$row['name']}",
                \App\Helpers\Notifier::wrap('Instalment reminder', $body, \App\Helpers\Notifier::appUrl('installments.php'), 'Open instalments')
            );
            if ($sent) {
                $installmentSent++;
                logLine("INSTALLMENT SENT tenant #{$tenantId} plan #{$row['plan_id']} due={$row['due_date']}");
            }
        }
    } catch (Throwable $ex) {
        logLine("INSTALLMENT ERROR tenant #{$tenantId}: " . $ex->getMessage());
    }
}

logLine("INSTALLMENT Done. Sent={$installmentSent}");
