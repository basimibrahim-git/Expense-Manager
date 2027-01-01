<?php
// backup.php: download everything the family has entered (family admin only)
$page_title = 'Backup';
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\AuditHelper;
use App\Helpers\BackupHelper;
use App\Helpers\Flash;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;

Bootstrap::init();

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}
SecurityHelper::requireRole(['family_admin', 'root_admin']);

// Always the signed-in user's own family, also for a root admin
$tenant_id = (int) ($_SESSION['tenant_id'] ?? 0);

// Read-only accounts may download: this changes nothing in the family's data, like the CSV exports
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');
    if ($tenant_id <= 0) {
        Flash::redirect('backup.php', 'error', 'Your account does not belong to a family, so there is nothing to back up.');
    }

    $temp = [];
    register_shutdown_function(function () use (&$temp) {
        BackupHelper::cleanup($temp); // also runs when the download is cancelled or times out
    });
    set_time_limit(300);

    try {
        $backup = BackupHelper::build($pdo, $tenant_id, $temp);
        $size = filesize($backup['path']);
        $file = fopen($backup['path'], 'rb');
        if ($size === false || $file === false) {
            throw new RuntimeException('Could not read the finished backup');
        }
    } catch (Throwable $e) {
        error_log('[Backup] tenant #' . $tenant_id . ': ' . $e->getMessage());
        Flash::redirect('backup.php', 'error', 'The backup could not be created. Nothing was downloaded. Please try again.');
    }

    AuditHelper::log($pdo, 'full_backup', "Downloaded a full backup ({$backup['tables']} tables, {$backup['rows']} rows)");
    session_write_close(); // other pages stay usable during a slow download

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $backup['type']);
    header('Content-Disposition: attachment; filename="' . $backup['name'] . '"');
    header('Content-Length: ' . $size);
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    fpassthru($file);
    fclose($file);
    exit();
}

$has_zip = class_exists(ZipArchive::class);

Layout::header();
Layout::sidebar();
?>

<div class="container-fluid py-4">
    <div class="mb-4">
        <h1 class="h3 fw-bold mb-1"><i class="fa-solid fa-box-archive me-2 text-primary"></i>Backup</h1>
        <p class="text-muted mb-0">Download a copy of everything your family has entered</p>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="glass-panel-premium shadow-sm rounded-4 p-4 mb-4">
                <h2 class="h5 fw-bold mb-3">What you get</h2>
                <?php if ($has_zip): ?>
                    <p>One ZIP file with a spreadsheet (CSV) for each part of the app, such as expenses, income, banks, cards, budgets,
                        loans and Zakath. It also has <code>data.json</code>, which holds the same data for a developer, and a short README.</p>
                <?php else: ?>
                    <p>One <code>data.json</code> file with all your data. Spreadsheets (CSV) are left out because this server cannot create ZIP files.</p>
                <?php endif; ?>
                <p class="mb-0">Passwords, sign-in history, the activity log and open-banking connection ids are left out. Card pictures are not included.</p>
            </div>

            <div class="alert alert-warning border-0 shadow-sm rounded-4 p-4 mb-4">
                <h2 class="h6 fw-bold"><i class="fa-solid fa-triangle-exclamation me-2"></i>Before you download</h2>
                <ul class="mb-0 ps-3">
                    <li class="mb-1"><strong>There is no automatic restore.</strong> The app cannot load this file back in. It is a copy for your own records.</li>
                    <li><strong>The file holds private financial data</strong> and is not encrypted: amounts, account numbers, names and email addresses.
                        Keep it in a safe place, and do not download it on a shared computer.</li>
                </ul>
            </div>

            <form method="POST" action="backup.php">
                <input type="hidden" name="csrf_token" value="<?php echo SecurityHelper::generateCsrfToken(); ?>">
                <button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold shadow-sm">
                    <i class="fa-solid fa-download me-2"></i>Download backup
                </button>
                <div class="form-text mt-2">This can take up to a minute. The download is recorded in the activity log.</div>
            </form>
        </div>
    </div>
</div>

<?php Layout::footer(); ?>
