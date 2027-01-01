<?php
// notifications.php: phone/browser notifications on this device
$page_title = 'Notifications';
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Html;
use App\Helpers\Layout;
use App\Helpers\PushHelper;
use App\Helpers\SecurityHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$tenant_id = (int) ($_SESSION['tenant_id'] ?? 0);
$read_only = ($_SESSION['permission'] ?? 'edit') === 'read_only';
$ready = $tenant_id > 0 && PushHelper::isReady($pdo);

$devices = [];
$alerts_on = true;
if ($ready) {
    $devices = PushHelper::devices($pdo, $user_id, $tenant_id);
    $stmt = $pdo->prepare("SELECT COALESCE(notifications_enabled, 1) FROM user_preferences WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $setting = $stmt->fetchColumn();
    $alerts_on = $setting === false || (int) $setting !== 0; // no row yet = on
}
$csrf = SecurityHelper::generateCsrfToken();

Layout::header();
Layout::sidebar();
?>

<div class="container-fluid py-4">
    <div class="mb-4">
        <h1 class="h3 fw-bold mb-1"><i class="fa-solid fa-bell me-2 text-primary"></i>Notifications</h1>
        <p class="text-muted mb-0">Get budget, card and Zakath alerts on your phone or computer</p>
    </div>

    <?php if (!$ready): ?>
        <div class="alert alert-info border-0 shadow-sm rounded-4 p-4">
            <i class="fa-solid fa-circle-info me-2"></i>Phone notifications are not set up on this server yet. Alerts still arrive by email.
        </div>
    <?php else: ?>
        <div class="row g-4">
            <div class="col-lg-7">
                <?php if (!$alerts_on): ?>
                    <div class="alert alert-warning border-0 shadow-sm rounded-4">
                        Alerts are turned off for your account, so only test notifications will arrive.
                        <a href="profile.php" class="alert-link">Turn them on in My Profile</a>.
                    </div>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'root_admin'): ?>
                    <div class="alert alert-info border-0 shadow-sm rounded-4">Family alerts go to family members only. A root admin account gets test notifications only.</div>
                <?php endif; ?>

                <div class="glass-panel-premium shadow-sm rounded-4 p-4 mb-4">
                    <h2 class="h5 fw-bold mb-3">This device</h2>
                    <p id="pushState" class="mb-3" role="status" aria-live="polite">Checking this device…</p>
                    <?php if ($read_only): ?>
                        <p class="text-muted small mb-3"><i class="fa-solid fa-lock me-1"></i>Your account is read-only, so notifications cannot be turned on. Alerts arrive by email.</p>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if (!$read_only): ?>
                            <button type="button" id="pushEnable" class="btn btn-primary rounded-pill px-4" hidden>
                                <i class="fa-solid fa-bell me-2"></i>Turn on
                            </button>
                            <button type="button" id="pushTest" class="btn btn-outline-primary rounded-pill px-4" hidden>
                                <i class="fa-solid fa-paper-plane me-2"></i>Send a test
                            </button>
                        <?php endif; ?>
                        <button type="button" id="pushDisable" class="btn btn-outline-secondary rounded-pill px-4" hidden>
                            <i class="fa-solid fa-bell-slash me-2"></i>Turn off
                        </button>
                    </div>
                </div>

                <div class="glass-panel-premium shadow-sm rounded-4 p-4">
                    <h2 class="h5 fw-bold mb-3">Your devices</h2>
                    <?php if (!$devices): ?>
                        <p class="text-muted mb-0">No device gets notifications yet.</p>
                    <?php else: ?>
                        <ul class="list-unstyled mb-0">
                            <?php foreach ($devices as $device): ?>
                                <li class="d-flex justify-content-between align-items-center gap-3 py-2 border-bottom">
                                    <div>
                                        <div class="fw-semibold"><?php echo Html::e($device['device_label']); ?>
                                            <span class="badge bg-primary-subtle text-primary ms-1" data-push-device="<?php echo Html::e($device['endpoint_hash']); ?>" hidden>This device</span>
                                        </div>
                                        <div class="small text-muted">Added <?php echo Html::e(date('d M Y', strtotime($device['created_at']))); ?></div>
                                    </div>
                                    <form method="POST" action="push_actions.php" data-confirm="Stop notifications on this device?" data-confirm-btn="Remove">
                                        <input type="hidden" name="action" value="remove_device">
                                        <input type="hidden" name="id" value="<?php echo (int) $device['id']; ?>">
                                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3"
                                            aria-label="Remove <?php echo Html::e($device['device_label']); ?>">Remove</button>
                                    </form>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="glass-panel-premium shadow-sm rounded-4 p-4 mb-4">
                    <h2 class="h6 fw-bold">How it works</h2>
                    <ul class="small text-muted ps-3 mb-0">
                        <li class="mb-2">You get the same alerts as by email: budgets, card payments, Zakath and bank connections.</li>
                        <li class="mb-2">Details show only while you are signed in on that device. If you are signed out, you see “You have a new alert”.
                            The app signs you out after an hour without use, so this is common.</li>
                        <li class="mb-2">Turn notifications on separately on every phone or computer you use.</li>
                        <li>On a shared device, turn them off when you are done. They also stop when someone else signs in and uses the app or gets an alert there.</li>
                    </ul>
                </div>
                <div id="pushIphone" class="glass-panel-premium shadow-sm rounded-4 p-4">
                    <h2 class="h6 fw-bold"><i class="fa-brands fa-apple me-2"></i>iPhone and iPad</h2>
                    <p class="small text-muted mb-2">Apple allows notifications only for apps on the Home Screen (iOS 16.4 or later):</p>
                    <ol class="small text-muted ps-3 mb-0">
                        <li>Open this site in Safari and tap Share.</li>
                        <li>Tap “Add to Home Screen”.</li>
                        <li>Open Expense Manager from the new icon, sign in, and return to this page.</li>
                        <li>Tap “Turn on” and allow notifications.</li>
                    </ol>
                </div>
            </div>
        </div>

        <script src="<?php echo BASE_URL; ?>assets/js/push.js?v=<?php echo Html::e($_ENV['APP_VERSION'] ?? '1.0.0'); ?>"
            nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>"
            data-base="<?php echo BASE_URL; ?>"
            data-user="<?php echo $user_id; ?>"
            data-csrf="<?php echo $csrf; ?>"
            data-key="<?php echo Html::e(PushHelper::publicKey()); ?>"></script>
    <?php endif; ?>
</div>

<?php Layout::footer(); ?>
