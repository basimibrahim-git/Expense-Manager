<?php
$page_title = "Instalments & Loans";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Categories;
use App\Helpers\Html;
use App\Helpers\InstallmentHelper;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$tenant_id = (int) $_SESSION['tenant_id'];
$can_edit  = ($_SESSION['permission'] ?? 'edit') !== 'read_only';
$ready     = InstallmentHelper::ready($pdo);

$plans    = InstallmentHelper::plans($pdo, $tenant_id);
$payments = InstallmentHelper::payments($pdo, $tenant_id);

$active   = array_filter($plans, fn($p) => $p['status'] === 'active' && !$p['is_done']);
$finished = array_filter($plans, fn($p) => $p['status'] !== 'active' || $p['is_done']);
uasort($active, fn($a, $b) => $a['next']['due_date'] <=> $b['next']['due_date']);

$total_remaining = array_sum(array_column($active, 'remaining_amount'));
$total_overdue   = array_sum(array_column($active, 'overdue_amount'));
$month_end       = date('Y-m-t');
$due_this_month  = 0.0;
foreach ($active as $p) {
    foreach ($p['unpaid'] as $u) {
        if ($u['due_date'] > $month_end) {
            break;
        }
        $due_this_month += $u['amount'];
    }
}

// Payment sources: cards, then banks
$sources = ['Cards' => [], 'Banks' => []];
if ($ready && $can_edit) {
    $stmt = $pdo->prepare("SELECT id, bank_name, card_name, card_type FROM cards WHERE tenant_id = ? ORDER BY card_name ASC");
    $stmt->execute([$tenant_id]);
    foreach ($stmt->fetchAll() as $c) {
        $sources['Cards']['card:' . (int) $c['id']] = trim($c['bank_name'] . ' ' . $c['card_name']) . ' (' . strtolower((string) $c['card_type']) . ')';
    }
    $stmt = $pdo->prepare("SELECT id, bank_name FROM banks WHERE tenant_id = ? ORDER BY is_default DESC, bank_name ASC");
    $stmt->execute([$tenant_id]);
    foreach ($stmt->fetchAll() as $b) {
        $sources['Banks']['bank:' . (int) $b['id']] = $b['bank_name'];
    }
}
$source_options = '';
foreach ($sources as $group => $options) {
    if ($options) {
        $source_options .= '<optgroup label="' . $group . '">';
        foreach ($options as $value => $label) {
            $source_options .= '<option value="' . Html::e($value) . '">' . Html::e($label) . '</option>';
        }
        $source_options .= '</optgroup>';
    }
}

$default_source = function (array $p) use ($sources): string {
    foreach (['Cards' => 'card:' . (int) $p['default_card_id'], 'Banks' => 'bank:' . (int) $p['default_bank_id']] as $group => $key) {
        if (isset($sources[$group][$key])) {
            return $key;
        }
    }
    return '';
};
$fmt_date = fn(string $d): string => date('d M Y', strtotime($d));

Layout::header();
Layout::sidebar();
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h1 class="h3 fw-bold mb-1"><i class="fa-solid fa-file-invoice-dollar me-2 text-primary"></i>Instalments &amp; Loans</h1>
        <p class="text-muted mb-0">Car loans, card instalment plans and personal loans, paid month by month</p>
    </div>
    <?php if ($ready && $can_edit): ?>
        <button type="button" class="btn btn-primary fw-bold" data-onclick="openPlanModal">
            <i class="fa-solid fa-plus me-2"></i>New Plan
        </button>
    <?php endif; ?>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-warning rounded-4 border-0 shadow-sm">
        <i class="fa-solid fa-database me-2"></i>Instalment plans are not set up yet. The database update (migrations/2027_01_02_loans.sql) has to be run first.
    </div>
<?php else: ?>

<div class="row g-4 mb-4">
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Still to pay</h6>
            <h3 class="fw-bold text-danger mb-0">AED <span class="blur-sensitive"><?php echo number_format($total_remaining, 2); ?></span></h3>
            <div class="small text-muted"><?php echo count($active); ?> active plan<?php echo count($active) === 1 ? '' : 's'; ?></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Due by end of month</h6>
            <h3 class="fw-bold text-primary mb-0">AED <span class="blur-sensitive"><?php echo number_format($due_this_month, 2); ?></span></h3>
            <div class="small text-muted">Unpaid, overdue included</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="glass-panel p-4 h-100">
            <h6 class="text-muted fw-bold text-uppercase small mb-2">Overdue</h6>
            <h3 class="fw-bold <?php echo $total_overdue > 0 ? 'text-danger' : 'text-success'; ?> mb-0">AED <span class="blur-sensitive"><?php echo number_format($total_overdue, 2); ?></span></h3>
        </div>
    </div>
</div>

<?php if (empty($plans)): ?>
    <div class="text-center py-5 glass-panel">
        <i class="fa-solid fa-file-invoice-dollar fa-3x text-muted opacity-25 mb-3"></i>
        <h5 class="fw-bold text-muted">No plans yet</h5>
        <p class="text-muted mb-0">Add a loan or a card instalment plan to follow what is left and when it ends.</p>
    </div>
<?php endif; ?>

<?php foreach (['Active plans' => $active, 'Finished and closed plans' => $finished] as $heading => $list): ?>
    <?php if (empty($list)) continue; ?>
    <h2 class="h5 fw-bold mb-3"><?php echo $heading; ?></h2>
    <div class="row g-4 mb-4">
        <?php foreach ($list as $p): ?>
            <?php
            $id      = (int) $p['id'];
            $count   = (int) $p['installment_count'];
            $next    = $p['next'];
            $is_open = $p['status'] === 'active' && !$p['is_done'];
            $source  = $default_source($p);
            $history = $payments[$id] ?? [];
            ?>
            <div class="col-12 col-md-6 col-xl-4">
                <div class="glass-panel p-4 h-100 d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start mb-3 gap-2">
                        <div>
                            <h3 class="h5 fw-bold mb-1"><?php echo Html::e($p['name']); ?></h3>
                            <span class="badge bg-light text-dark border"><?php echo Html::e(InstallmentHelper::TYPES[$p['plan_type']] ?? 'Other'); ?></span>
                            <span class="badge bg-light text-dark border"><?php echo Html::e(Categories::EXPENSE[$p['category']] ?? $p['category']); ?></span>
                            <?php if ($p['is_done']): ?>
                                <span class="badge bg-success-subtle text-success">Paid off</span>
                            <?php elseif ($p['status'] !== 'active'): ?>
                                <span class="badge bg-secondary-subtle text-secondary">Closed</span>
                            <?php elseif ($p['overdue_count'] > 0): ?>
                                <span class="badge bg-danger-subtle text-danger"><?php echo (int) $p['overdue_count']; ?> overdue</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($can_edit): ?>
                            <div class="dropdown">
                                <button type="button" class="btn btn-link text-muted p-0" data-bs-toggle="dropdown" aria-label="Plan actions">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end border-0 shadow">
                                    <li>
                                        <button type="button" class="dropdown-item" data-onclick="openPlanModal" data-args="<?php echo Html::args([
                                            'id' => $id, 'name' => $p['name'], 'type' => $p['plan_type'], 'total' => $p['total_amount'], 'count' => $count,
                                            'each' => $p['installment_amount'], 'first' => substr($p['first_due_date'], 0, 10), 'before' => (int) $p['paid_before'],
                                            'category' => $p['category'], 'source' => $source, 'reminder' => (int) $p['reminder_enabled'] === 1, 'locked' => $p['payment_count'] > 0,
                                        ]); ?>"><i class="fa-solid fa-pen me-2"></i>Edit</button>
                                    </li>
                                    <?php if (!$p['is_done'] || $p['status'] !== 'active'): ?>
                                        <li>
                                            <form method="POST" action="installment_actions.php"
                                                <?php if ($p['status'] === 'active'): ?>data-confirm="<?php echo Html::e('Close "' . $p['name'] . '"? Its remaining amount no longer counts in Net Worth and Zakath, and reminders stop. You can reopen it.'); ?>" data-confirm-btn="Close plan"<?php endif; ?>>
                                                <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                                <input type="hidden" name="action" value="<?php echo $p['status'] === 'active' ? 'close_plan' : 'reopen_plan'; ?>">
                                                <input type="hidden" name="plan_id" value="<?php echo $id; ?>">
                                                <button type="submit" class="dropdown-item"><i class="fa-solid <?php echo $p['status'] === 'active' ? 'fa-box-archive' : 'fa-box-open'; ?> me-2"></i><?php echo $p['status'] === 'active' ? 'Close' : 'Reopen'; ?></button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                    <li>
                                        <form method="POST" action="installment_actions.php"
                                            data-confirm="<?php echo Html::e('Delete "' . $p['name'] . '" and its payment history? The expenses already recorded are kept. This cannot be undone.'); ?>">
                                            <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                            <input type="hidden" name="action" value="delete_plan">
                                            <input type="hidden" name="plan_id" value="<?php echo $id; ?>">
                                            <button type="submit" class="dropdown-item text-danger"><i class="fa-solid fa-trash me-2"></i>Delete</button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="d-flex justify-content-between small fw-bold mb-1">
                        <span class="text-primary"><?php echo (int) $p['paid_count']; ?> of <?php echo $count; ?> paid</span>
                        <span class="text-muted">AED <span class="blur-sensitive"><?php echo number_format($p['paid_amount'], 2); ?></span> of <span class="blur-sensitive"><?php echo number_format((float) $p['total_amount'], 2); ?></span></span>
                    </div>
                    <progress class="w-100 mb-3" value="<?php echo round($p['percent'], 1); ?>" max="100" aria-label="Paid so far"></progress>

                    <dl class="row small mb-3">
                        <dt class="col-6 text-muted fw-normal">Remaining</dt>
                        <dd class="col-6 text-end fw-bold mb-1">AED <span class="blur-sensitive"><?php echo number_format($p['remaining_amount'], 2); ?></span></dd>
                        <dt class="col-6 text-muted fw-normal">Instalment</dt>
                        <dd class="col-6 text-end mb-1">AED <span class="blur-sensitive"><?php echo number_format((float) $p['installment_amount'], 2); ?></span></dd>
                        <?php if (abs($p['last_amount'] - (float) $p['installment_amount']) >= 0.005): ?>
                            <dt class="col-6 text-muted fw-normal">Last instalment</dt>
                            <dd class="col-6 text-end mb-1">AED <span class="blur-sensitive"><?php echo number_format($p['last_amount'], 2); ?></span></dd>
                        <?php endif; ?>
                        <dt class="col-6 text-muted fw-normal">Months left</dt>
                        <dd class="col-6 text-end mb-1"><?php echo (int) $p['left_count']; ?></dd>
                        <?php if ($is_open): ?>
                            <dt class="col-6 text-muted fw-normal">Next due</dt>
                            <dd class="col-6 text-end mb-1 <?php echo $p['overdue_count'] > 0 ? 'text-danger fw-bold' : ''; ?>"><?php echo $fmt_date($next['due_date']); ?></dd>
                        <?php endif; ?>
                        <dt class="col-6 text-muted fw-normal">End date</dt>
                        <dd class="col-6 text-end mb-1"><?php echo $fmt_date($p['end_date']); ?></dd>
                    </dl>

                    <?php if ($history): ?>
                        <details class="small mb-3">
                            <summary class="text-muted">Payment history (<?php echo count($history); ?>)</summary>
                            <ul class="list-unstyled mt-2 mb-0">
                                <?php foreach ($history as $h): ?>
                                    <?php
                                    if ($h['payment_method'] === 'Card') {
                                        $paid_with = trim($h['card_bank'] . ' ' . $h['card_name']) ?: 'Card';
                                    } else {
                                        $paid_with = $h['bank_name'] ?: 'Cash';
                                    }
                                    ?>
                                    <li class="d-flex justify-content-between align-items-center border-bottom py-2 gap-2">
                                        <span>
                                            <span class="fw-semibold">No. <?php echo (int) $h['installment_no']; ?></span>, <?php echo $fmt_date($h['expense_date']); ?>
                                            <span class="text-muted d-block"><?php echo Html::e($paid_with); ?></span>
                                        </span>
                                        <span class="d-flex align-items-center gap-2">
                                            <span class="text-nowrap">AED <span class="blur-sensitive"><?php echo number_format((float) $h['amount'], 2); ?></span></span>
                                            <?php if ($can_edit): ?>
                                                <form method="POST" action="installment_actions.php"
                                                    data-confirm="<?php echo Html::e('Undo instalment ' . (int) $h['installment_no'] . '? Its expense is deleted and any bank deduction is given back.'); ?>" data-confirm-btn="Undo payment">
                                                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                                    <input type="hidden" name="action" value="undo_payment">
                                                    <input type="hidden" name="payment_id" value="<?php echo (int) $h['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger border-0" aria-label="Undo payment"><i class="fa-solid fa-rotate-left"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>

                    <?php if ($is_open && $can_edit): ?>
                        <button type="button" class="btn btn-success fw-bold w-100 mt-auto" data-onclick="openPayInstallment"
                            data-args="<?php echo Html::args($id, $p['name'], $next['no'], $count, number_format($next['amount'], 2), $fmt_date($next['due_date']), $source); ?>">
                            <i class="fa-solid fa-check me-1"></i>Pay instalment <?php echo (int) $next['no']; ?>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>

<?php if ($can_edit): ?>
<!-- Add / edit plan -->
<div class="modal fade" id="planModal" tabindex="-1" aria-labelledby="planModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content glass-panel border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="planModalTitle">New Plan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST" action="installment_actions.php" id="planForm">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" id="planAction" value="add_plan">
                    <input type="hidden" name="plan_id" id="planId" value="">

                    <div class="alert alert-info border-0 small">
                        Every payment you record here becomes an expense. If you bought something in instalments, do
                        <strong>not</strong> also add the full purchase as an expense, or it counts twice.
                    </div>
                    <div class="alert alert-warning border-0 small d-none" id="planLockedNote">
                        Instalments are already paid here, so the amounts and dates are fixed. Undo the payments to change them.
                    </div>

                    <div class="mb-3">
                        <label for="planName" class="form-label">Name</label>
                        <input type="text" name="name" id="planName" class="form-control" maxlength="100" placeholder="e.g. Car loan, Phone on card" required>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label for="planType" class="form-label">Type</label>
                            <select name="plan_type" id="planType" class="form-select">
                                <?php foreach (InstallmentHelper::TYPES as $value => $label): ?>
                                    <option value="<?php echo $value; ?>"><?php echo Html::e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label for="planCategory" class="form-label">Expense category</label>
                            <select name="category" id="planCategory" class="form-select"><?php echo Categories::expenseOptions('Other'); ?></select>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label for="planTotal" class="form-label">Total payable (AED)</label>
                            <input type="number" step="0.01" min="0.01" max="99999999.99" name="total_amount" id="planTotal" class="form-control plan-schedule" required>
                            <div class="form-text">All instalments together, with interest or fees.</div>
                        </div>
                        <div class="col-6">
                            <label for="planCount" class="form-label">Number of instalments</label>
                            <input type="number" step="1" min="1" max="<?php echo InstallmentHelper::MAX_COUNT; ?>" name="installment_count" id="planCount" class="form-control plan-schedule" required>
                        </div>
                        <div class="col-6">
                            <label for="planEach" class="form-label">Instalment amount (AED)</label>
                            <input type="number" step="0.01" min="0.01" max="99999999.99" name="installment_amount" id="planEach" class="form-control plan-schedule" placeholder="Equal split">
                            <div class="form-text" id="planEachHint">The last instalment takes any rounding.</div>
                        </div>
                        <div class="col-6">
                            <label for="planFirst" class="form-label">First due date</label>
                            <input type="date" name="first_due_date" id="planFirst" class="form-control plan-schedule" required>
                            <div class="form-text">Of instalment 1, even if it is long past.</div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="planBefore" class="form-label">Instalments already paid before today</label>
                        <input type="number" step="1" min="0" name="paid_before" id="planBefore" class="form-control plan-schedule" value="0">
                        <div class="form-text">These only count as progress: no expenses are created for them.</div>
                    </div>
                    <div class="mb-3">
                        <label for="planSource" class="form-label">Usually paid from (optional)</label>
                        <select name="source" id="planSource" class="form-select">
                            <option value="">No default</option>
                            <?php echo $source_options; ?>
                        </select>
                    </div>
                    <div class="form-check mb-4">
                        <input type="checkbox" class="form-check-input" name="reminder_enabled" id="planReminder" value="1" checked>
                        <label class="form-check-label" for="planReminder">Email a reminder 3 days before each due date</label>
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary fw-bold py-2">Save Plan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Pay instalment -->
<div class="modal fade" id="payInstallmentModal" tabindex="-1" aria-labelledby="payInstallmentTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-panel border-0">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="payInstallmentTitle">Pay instalment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST" action="installment_actions.php">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" value="pay_installment">
                    <input type="hidden" name="plan_id" id="payPlanId">
                    <input type="hidden" name="installment_no" id="payNo">
                    <p class="mb-3"><strong id="payName"></strong><br>
                        <span class="text-muted" id="payInfo"></span><br>
                        AED <span class="fw-bold blur-sensitive" id="payAmount"></span></p>
                    <div class="mb-3">
                        <label for="paySource" class="form-label">Paid from</label>
                        <select name="source" id="paySource" class="form-select" required>
                            <option value="">Choose…</option>
                            <option value="cash">Cash</option>
                            <?php echo $source_options; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="payDate" class="form-label">Payment date</label>
                        <input type="date" name="payment_date" id="payDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="form-check mb-4">
                        <input type="checkbox" class="form-check-input" name="deduct_balance" id="payDeduct" value="1" checked>
                        <label class="form-check-label" for="payDeduct">Deduct from the bank balance</label>
                        <div class="form-text">For a bank or a debit card. A credit card never changes a bank balance here; its bill payment does.</div>
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-success fw-bold py-2">Record payment</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    const planEl = id => document.getElementById(id);

    function selectOrDefault(select, value, fallback) {
        select.value = value;
        if (select.selectedIndex === -1) select.value = fallback;
    }

    function openPlanModal(plan) {
        const edit = !!(plan && plan.id);
        planEl('planForm').reset();
        planEl('planModalTitle').textContent = edit ? 'Edit Plan' : 'New Plan';
        planEl('planAction').value = edit ? 'edit_plan' : 'add_plan';
        planEl('planId').value = edit ? plan.id : '';
        if (edit) {
            planEl('planName').value = plan.name;
            planEl('planType').value = plan.type;
            selectOrDefault(planEl('planCategory'), plan.category, 'Other');
            planEl('planTotal').value = plan.total;
            planEl('planCount').value = plan.count;
            planEl('planEach').value = plan.each;
            planEl('planFirst').value = plan.first;
            planEl('planBefore').value = plan.before;
            selectOrDefault(planEl('planSource'), plan.source, '');
            planEl('planReminder').checked = plan.reminder;
        }
        const locked = edit && plan.locked;
        document.querySelectorAll('.plan-schedule').forEach(el => { el.readOnly = locked; });
        planEl('planLockedNote').classList.toggle('d-none', !locked);
        updateLastInstallment();
        bootstrap.Modal.getOrCreateInstance(planEl('planModal')).show();
    }

    function updateLastInstallment() {
        const total = Math.round(parseFloat(planEl('planTotal').value) * 100);
        const count = parseInt(planEl('planCount').value, 10);
        const typed = Math.round(parseFloat(planEl('planEach').value) * 100);
        const hint = planEl('planEachHint');
        if (!(total > 0) || !(count > 0)) {
            hint.textContent = 'The last instalment takes any rounding.';
            return;
        }
        const each = count === 1 ? total : (typed > 0 ? typed : Math.round(total / count));
        const last = total - each * (count - 1);
        hint.textContent = last > 0
            ? (count > 1 ? (count - 1) + ' × ' + (each / 100).toFixed(2) + ', then a last one of ' + (last / 100).toFixed(2) : 'One payment of ' + (each / 100).toFixed(2))
            : 'These instalments add up to more than the total payable.';
    }
    ['planTotal', 'planCount', 'planEach'].forEach(id => planEl(id).addEventListener('input', updateLastInstallment));

    function openPayInstallment(id, name, no, count, amount, due, source) {
        planEl('payPlanId').value = id;
        planEl('payNo').value = no;
        planEl('payName').textContent = name;
        planEl('payInfo').textContent = 'Instalment ' + no + ' of ' + count + ', due ' + due;
        planEl('payAmount').textContent = amount;
        selectOrDefault(planEl('paySource'), source, '');
        bootstrap.Modal.getOrCreateInstance(planEl('payInstallmentModal')).show();
    }
</script>
<?php endif; ?>
<?php endif; ?>

<?php Layout::footer(); ?>
