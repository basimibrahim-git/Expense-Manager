<?php
$page_title = "Transfers";
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\Layout;
use App\Helpers\Html;
use App\Helpers\TransferHelper;

Bootstrap::init();

$tenant_id = (int) $_SESSION['tenant_id'];
$can_edit  = ($_SESSION['permission'] ?? 'edit') !== 'read_only';
$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');
$year  = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
$ready = TransferHelper::ready($pdo);

$transfers = [];
$banks = [];
$totals = []; // currency => [sent, fee]
$rates = [];  // "AED>INR" => market rate, null when unknown
if ($ready) {
    $transfers = TransferHelper::forMonth($pdo, $tenant_id, $month, $year);
    foreach ($transfers as $t) {
        $cur = $t['from_currency'];
        $totals[$cur]['sent'] = ($totals[$cur]['sent'] ?? 0) + (float) $t['amount_sent'];
        $totals[$cur]['fee']  = ($totals[$cur]['fee'] ?? 0) + (float) $t['fee'];
    }
    if ($can_edit) {
        $stmt = $pdo->prepare("SELECT id, bank_name, currency FROM banks WHERE tenant_id = ? ORDER BY is_default DESC, bank_name ASC");
        $stmt->execute([$tenant_id]);
        $banks = $stmt->fetchAll();
        $currencies = array_unique(array_map(fn($b) => strtoupper($b['currency'] ?: 'AED'), $banks));
        foreach ($currencies as $a) {
            foreach ($currencies as $b) {
                if ($a !== $b) {
                    $rates["$a>$b"] = TransferHelper::marketRate($pdo, $a, $b);
                }
            }
        }
    }
}
$year_options = range(max((int) date('Y'), $year), min((int) date('Y') - 5, $year));

Layout::header();
Layout::sidebar();
?>

<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <a href="my_banks.php" class="btn btn-sm btn-light rounded-pill px-3 mb-2 hover-lift">
                <i class="fa-solid fa-arrow-left me-1"></i> My Banks
            </a>
            <h1 class="h3 fw-bold mb-1 text-dark">Transfers</h1>
            <p class="text-muted mb-0">Move money between your own accounts. Transfers never count as income or expenses.</p>
        </div>
        <?php if ($ready): ?>
            <form class="d-flex gap-2" method="GET">
                <select name="month" class="form-select form-select-sm rounded-pill px-3" style="width: 130px;" aria-label="Month">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?php echo $m; ?>" <?php echo $month === $m ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $m, 1)); ?></option>
                    <?php endfor; ?>
                </select>
                <select name="year" class="form-select form-select-sm rounded-pill px-3" style="width: 100px;" aria-label="Year">
                    <?php foreach ($year_options as $y): ?>
                        <option value="<?php echo (int) $y; ?>" <?php echo $year === $y ? 'selected' : ''; ?>><?php echo (int) $y; ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-primary rounded-pill px-3">Go</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm">
            <i class="fa-solid fa-database me-2"></i>
            Transfers are not set up yet. Run <code>migrations/2027_01_02_transfers.sql</code> in phpMyAdmin first.
        </div>
    <?php else: ?>
    <div class="row g-4">
        <?php if ($can_edit): ?>
        <div class="col-lg-4">
            <div class="glass-panel-premium p-4 shadow-sm">
                <h5 class="fw-bold text-dark mb-3"><i class="fa-solid fa-right-left me-2 text-primary"></i> New transfer</h5>
                <?php if (count($banks) < 2): ?>
                    <p class="text-muted small">You need at least two bank accounts to record a transfer.</p>
                    <a href="add_bank.php" class="btn btn-primary rounded-pill px-4">Add Account</a>
                <?php else: ?>
                <form action="transfer_actions.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                    <input type="hidden" name="action" value="add_transfer">
                    <input type="hidden" name="month" value="<?php echo (int) $month; ?>">
                    <input type="hidden" name="year" value="<?php echo (int) $year; ?>">

                    <?php foreach (['from_bank_id' => ['trFrom', 'From'], 'to_bank_id' => ['trTo', 'To']] as $field => [$elId, $label]): ?>
                    <div class="mb-3">
                        <label for="<?php echo $elId; ?>" class="form-label fw-bold text-muted small"><?php echo $label; ?> <span class="text-danger">*</span></label>
                        <select name="<?php echo $field; ?>" id="<?php echo $elId; ?>" class="form-select rounded-pill px-3" required data-onchange="trBanksChanged">
                            <option value="">-- Select Bank --</option>
                            <?php foreach ($banks as $b): $cur = strtoupper($b['currency'] ?: 'AED'); ?>
                                <option value="<?php echo (int) $b['id']; ?>" data-currency="<?php echo Html::e($cur); ?>"><?php echo Html::e($b['bank_name'] . ' (' . $cur . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endforeach; ?>

                    <div class="row g-3 mb-3">
                        <div class="col-7">
                            <label for="trSent" class="form-label fw-bold text-muted small">Amount sent <span data-tr-from></span> <span class="text-danger">*</span></label>
                            <input type="number" name="amount_sent" id="trSent" class="form-control rounded-pill px-3" step="0.01" min="0.01" max="99999999.99" placeholder="0.00" required data-oninput="trUpdate">
                        </div>
                        <div class="col-5">
                            <label for="trFee" class="form-label fw-bold text-muted small">Fee <span data-tr-from></span></label>
                            <input type="number" name="fee" id="trFee" class="form-control rounded-pill px-3" step="0.01" min="0" max="99999999.99" placeholder="0.00">
                        </div>
                        <div class="form-text ps-2 mt-1">The fee is taken from the source bank on top of the amount sent.</div>
                    </div>

                    <div class="mb-3" id="trReceivedGroup">
                        <label for="trReceived" class="form-label fw-bold text-muted small">Amount received <span data-tr-to></span></label>
                        <input type="number" name="amount_received" id="trReceived" class="form-control rounded-pill px-3" step="0.01" min="0.01" max="99999999.99" placeholder="0.00" data-oninput="trReceivedEdited">
                        <div class="form-text ps-2" id="trRateHint">Only used when the two banks have different currencies.</div>
                    </div>

                    <div class="mb-3">
                        <label for="trDate" class="form-label fw-bold text-muted small">Date <span class="text-danger">*</span></label>
                        <input type="date" name="transfer_date" id="trDate" class="form-control rounded-pill px-3" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="mb-4">
                        <label for="trNote" class="form-label fw-bold text-muted small">Note</label>
                        <input type="text" name="note" id="trNote" class="form-control rounded-pill px-3" maxlength="255" placeholder="Optional">
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary fw-bold rounded-pill shadow-sm hover-lift">Record Transfer</button>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?php echo $can_edit ? 'col-lg-8' : 'col-12'; ?>">
            <div class="glass-panel-premium p-4 shadow-sm">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                    <h5 class="fw-bold text-dark mb-0">
                        <?php echo date('F Y', mktime(0, 0, 0, $month, 1, $year)); ?>
                        <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis ms-1"><?php echo count($transfers); ?></span>
                    </h5>
                    <?php if ($totals): ?>
                        <div class="text-end small">
                            <?php foreach ($totals as $cur => $sum): ?>
                                <div>
                                    <span class="text-muted">Sent</span>
                                    <span class="fw-bold blur-sensitive"><?php echo Html::e($cur); ?> <?php echo number_format($sum['sent'], 2); ?></span>
                                    <span class="text-muted ms-2">Fees</span>
                                    <span class="fw-bold blur-sensitive"><?php echo Html::e($cur); ?> <?php echo number_format($sum['fee'], 2); ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!$transfers): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="fa-solid fa-right-left fa-3x mb-3 opacity-25"></i>
                        <p class="mb-0">No transfers recorded for this month.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr class="small text-muted">
                                    <th scope="col">Date</th>
                                    <th scope="col">From</th>
                                    <th scope="col">To</th>
                                    <th scope="col" class="text-end">Sent</th>
                                    <th scope="col" class="text-end">Received</th>
                                    <?php if ($can_edit): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($transfers as $t): ?>
                                    <?php
                                    $gone = (int) ($t['from_bank_id'] === null) + (int) ($t['to_bank_id'] === null);
                                    $effect = [0 => 'Both bank balances will be restored.', 1 => 'One of the banks was deleted, so only the other one will be restored.', 2 => 'Both banks were deleted, so no balance will change.'][$gone];
                                    ?>
                                    <tr>
                                        <td class="text-nowrap"><?php echo date('d M', strtotime($t['transfer_date'])); ?></td>
                                        <td>
                                            <?php echo Html::e($t['from_name']); ?>
                                            <?php if ($t['from_bank_id'] === null): ?><span class="badge bg-secondary-subtle text-secondary-emphasis">deleted</span><?php endif; ?>
                                            <?php if (($t['note'] ?? '') !== ''): ?><div class="small text-muted"><?php echo Html::e($t['note']); ?></div><?php endif; ?>
                                        </td>
                                        <td>
                                            <?php echo Html::e($t['to_name']); ?>
                                            <?php if ($t['to_bank_id'] === null): ?><span class="badge bg-secondary-subtle text-secondary-emphasis">deleted</span><?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <span class="fw-bold blur-sensitive"><?php echo Html::e($t['from_currency']); ?> <?php echo number_format((float) $t['amount_sent'], 2); ?></span>
                                            <?php if ((float) $t['fee'] > 0): ?><div class="small text-muted blur-sensitive">+ <?php echo number_format((float) $t['fee'], 2); ?> fee</div><?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <span class="fw-bold blur-sensitive"><?php echo Html::e($t['to_currency']); ?> <?php echo number_format((float) $t['amount_received'], 2); ?></span>
                                        </td>
                                        <?php if ($can_edit): ?>
                                        <td class="text-end">
                                            <form action="transfer_actions.php" method="POST" class="d-inline"
                                                data-confirm="<?php echo Html::e('Delete the transfer of ' . $t['from_currency'] . ' ' . number_format((float) $t['amount_sent'], 2) . ' from ' . $t['from_name'] . ' to ' . $t['to_name'] . '? ' . $effect); ?>">
                                                <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                                                <input type="hidden" name="action" value="delete_transfer">
                                                <input type="hidden" name="id" value="<?php echo (int) $t['id']; ?>">
                                                <input type="hidden" name="month" value="<?php echo (int) $month; ?>">
                                                <input type="hidden" name="year" value="<?php echo (int) $year; ?>">
                                                <button type="submit" class="btn btn-sm btn-light text-danger rounded-pill px-3" title="Delete transfer" aria-label="Delete transfer"><i class="fa-solid fa-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($ready && $can_edit && count($banks) >= 2): ?>
<script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
    const TR_RATES = <?php echo Html::json((object) $rates); ?>;
    let trReceivedTouched = false;

    function trCurrency(id) {
        const option = document.getElementById(id).selectedOptions[0];
        return (option && option.dataset.currency) || '';
    }

    function trReceivedEdited() {
        trReceivedTouched = this.value !== '';
    }

    function trBanksChanged() {
        // The chosen source bank cannot also be the target
        const from = document.getElementById('trFrom');
        const to = document.getElementById('trTo');
        Array.from(to.options).forEach(o => { o.disabled = o.value !== '' && o.value === from.value; });
        if (to.value !== '' && to.value === from.value) {
            to.value = '';
        }
        trReceivedTouched = false; // an amount typed for another pair of banks no longer applies
        document.getElementById('trReceived').value = '';
        trUpdate();
    }

    function trUpdate() {
        const from = trCurrency('trFrom');
        const to = trCurrency('trTo');
        document.querySelectorAll('[data-tr-from]').forEach(el => { el.textContent = from ? '(' + from + ')' : ''; });
        document.querySelectorAll('[data-tr-to]').forEach(el => { el.textContent = to ? '(' + to + ')' : ''; });

        const differs = from !== '' && to !== '' && from !== to;
        const input = document.getElementById('trReceived');
        document.getElementById('trReceivedGroup').classList.toggle('d-none', !differs);
        input.disabled = !differs;
        input.required = differs;
        if (!differs) {
            return;
        }
        const rate = TR_RATES[from + '>' + to];
        document.getElementById('trRateHint').textContent = rate
            ? 'Market rate: 1 ' + from + ' = ' + Number(rate).toFixed(4) + ' ' + to + '. Change it to what actually arrived.'
            : 'No market rate is available. Enter what actually arrived.';
        if (!trReceivedTouched) {
            const sent = parseFloat(document.getElementById('trSent').value);
            input.value = rate && sent > 0 ? (sent * rate).toFixed(2) : '';
        }
    }

    document.addEventListener('DOMContentLoaded', trBanksChanged);
</script>
<?php endif; ?>

<?php Layout::footer(); ?>
