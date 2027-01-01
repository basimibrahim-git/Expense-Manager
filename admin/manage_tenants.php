<?php
// admin/manage_tenants.php
$current_page = 'admin/manage_tenants.php';
require_once __DIR__ . '/../autoload.php';
use App\Core\Bootstrap;
use App\Helpers\Html;
use App\Helpers\Flash;
use App\Helpers\Layout;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;

Bootstrap::init();

// Root Admin Authorization
SecurityHelper::requireRole(['root_admin']);

$error = "";
$success = "";

// Handle Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    if ($_POST['action'] === 'rename_tenant') {
        $tenantId = intval($_POST['tenant_id'] ?? 0);
        $newName = trim((string) ($_POST['family_name'] ?? ''));

        if ($tenantId > 0 && !empty($newName) && mb_strlen($newName) <= 100) {
            try {
                $stmt = $pdo->prepare("UPDATE tenants SET family_name = ? WHERE id = ?");
                $stmt->execute([$newName, $tenantId]);
                $success = "Family name updated successfully!";
                AuditHelper::log($pdo, 'rename_tenant', "Renamed Tenant ID $tenantId to $newName");
            } catch (PDOException $e) {
                error_log("Tenant rename failed: " . $e->getMessage());
                $error = "Update failed: A system error occurred.";
            }
        }
    } elseif ($_POST['action'] === 'add_member') {
        $tenantId = intval($_POST['tenant_id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL);
        $pass = (string) ($_POST['password'] ?? '');
        // Only tenant-level roles can be granted here (never root_admin)
        $role = in_array($_POST['role'] ?? 'user', ['family_admin', 'user'], true) ? $_POST['role'] : 'user';

        $tenantExists = false;
        if ($tenantId > 0) {
            $chk = $pdo->prepare("SELECT id FROM tenants WHERE id = ?");
            $chk->execute([$tenantId]);
            $tenantExists = (bool) $chk->fetchColumn();
        }
        $emailTaken = false;
        if ($email) {
            $chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $chk->execute([$email]);
            $emailTaken = (bool) $chk->fetchColumn();
        }
        $passwordError = $pass !== '' ? SecurityHelper::validatePassword($pass) : null;

        if (!$tenantExists) {
            $error = "That family account does not exist.";
        } elseif ($emailTaken) {
            $error = "A user with that email address already exists.";
        } elseif ($passwordError !== null) {
            $error = $passwordError;
        } elseif (!empty($name) && mb_strlen($name) <= 100 && $email !== false && $email !== null && $pass !== '') {
            try {
                $hashed = password_hash($pass, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (tenant_id, name, email, password, role, permission) VALUES (?, ?, ?, ?, ?, 'edit')");
                $stmt->execute([$tenantId, $name, $email, $hashed, $role]);
                $success = "User '" . $name . "' added to the family!"; // escaped when displayed
                AuditHelper::log($pdo, 'add_member_admin', "Added User $email to Tenant ID $tenantId");

                // Flash the message and redirect to prevent resubmission
                Flash::redirect('manage_tenants.php', 'success', $success);
            } catch (PDOException $e) {
                error_log("Add user admin failed: " . $e->getMessage());
                $error = "Failed to add user: A system error occurred.";
            }
        } else {
            if (!$email) {
                $error = "A valid email address is required.";
            } else {
                $error = "All fields are required.";
            }
        }
    }
}

// Handle Rename Success Redirect (the layout shows the flashed message)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rename_tenant' && $success) {
    Flash::redirect('manage_tenants.php', 'success', $success);
}

// Fetch users for specific tenant if requested
$memberList = [];
$viewingTenantName = "";
$tenants = [];
try {
    if (isset($_GET['view_members'])) {
        $vId = intval($_GET['view_members']);
        $stmt = $pdo->prepare("SELECT name, email, role, permission FROM users WHERE tenant_id = ?");
        $stmt->execute([$vId]);
        $memberList = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT family_name FROM tenants WHERE id = ?");
        $stmt->execute([$vId]);
        $viewingTenantName = (string) $stmt->fetchColumn();
    }

    $stmt = $pdo->query("
        SELECT t.*,
               (SELECT COUNT(*) FROM users WHERE tenant_id = t.id) as user_count,
               (SELECT name FROM users WHERE tenant_id = t.id AND role = 'family_admin' LIMIT 1) as admin_name
        FROM tenants t
        ORDER BY t.family_name ASC
    ");
    $tenants = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Load tenants failed: " . $e->getMessage());
    $error = "Failed to load tenants: A system error occurred.";
}

$page_title = 'Manage Tenants';
Layout::header();
Layout::sidebar();
?>

    <div class="container-fluid py-4">
        <div class="mb-4">
            <!-- Security Audit: Validated Outputs and Generic Errors -->
            <h1 class="h3 fw-bold mb-1">Tenant Management</h1>

            <p class="text-muted">Overview of all family accounts in the system</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger shadow-sm border-0 rounded-pill px-4 animate__animated animate__shakeX">
                <i class="fa-solid fa-circle-exclamation me-2"></i><?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="glass-panel p-4 shadow-sm border-0 rounded-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-2 ps-md-4">Family Name</th>
                            <th class="d-none d-md-table-cell">Family Admin</th>
                            <th class="d-none d-md-table-cell">Members</th>
                            <th class="d-none d-md-table-cell">Created On</th>
                            <th class="text-end pe-2 pe-md-4">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tenants as $tenant): ?>
                            <tr>
                                <td class="ps-2 ps-md-4">
                                    <span class="fw-bold">
                                        <?php echo htmlspecialchars($tenant['family_name']); ?>
                                    </span>
                                    <small class="text-muted d-block">ID: #
                                        <?php echo htmlspecialchars($tenant['id']); ?>
                                    </small>
                                    <small class="text-muted d-block d-md-none"><?php echo Html::e(($tenant['admin_name'] ?? 'Unassigned') . ' · ' . date('d M Y', strtotime($tenant['created_at']))); ?></small>
                                    <a href="?view_members=<?php echo (int) $tenant['id']; ?>" class="d-md-none small"><?php echo (int) $tenant['user_count']; ?> users</a>
                                </td>
                                <td class="d-none d-md-table-cell">
                                    <?php echo htmlspecialchars($tenant['admin_name'] ?? 'Unassigned'); ?>
                                </td>
                                <td class="d-none d-md-table-cell">
                                    <a href="?view_members=<?php echo htmlspecialchars($tenant['id']); ?>"
                                        class="text-decoration-none" aria-label="<?php echo Html::e('View ' . $tenant['user_count'] . ' users of ' . $tenant['family_name']); ?>">
                                        <span class="badge bg-primary rounded-pill cursor-pointer hover-shadow">
                                            <?php echo htmlspecialchars($tenant['user_count']); ?> Users
                                        </span>
                                    </a>
                                </td>
                                <td class="d-none d-md-table-cell text-nowrap">
                                    <small class="text-secondary">
                                        <?php echo date('d M Y', strtotime($tenant['created_at'])); ?>
                                    </small>
                                </td>
                                <td class="text-end pe-2 pe-md-4">
                                    <div class="d-flex justify-content-end align-items-center gap-2">
                                        <button type="button" class="btn btn-icon btn-outline-success border-0" title="Add Member" aria-label="<?php echo Html::e('Add member to ' . $tenant['family_name']); ?>"
                                            data-onclick="openAddMemberModal" data-args="<?php echo Html::args((int) $tenant['id'], $tenant['family_name']); ?>">
                                            <i class="fa-solid fa-user-plus"></i>
                                        </button>
                                        <button type="button" class="btn btn-icon btn-outline-primary border-0" title="Rename Family" aria-label="<?php echo Html::e('Rename ' . $tenant['family_name']); ?>"
                                            data-onclick="openEditModal" data-args="<?php echo Html::args((int) $tenant['id'], $tenant['family_name']); ?>">
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </button>
                                        <span class="badge bg-success d-none d-md-inline-block">Active</span>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Edit Modal -->
    <div class="modal fade" id="editTenantModal" tabindex="-1" aria-labelledby="editTenantModalLabel">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content glass-panel border-0">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="editTenantModalLabel">Rename Family Account</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="rename_tenant">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(SecurityHelper::generateCsrfToken()); ?>">
                        <input type="hidden" name="tenant_id" id="editTenantId">
                        <div class="mb-3">
                            <label for="editFamilyName"
                                class="form-label small text-muted text-uppercase fw-bold">Family / Tenant
                                Name</label>
                            <input type="text" name="family_name" id="editFamilyName" class="form-control" required>
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-danger fw-bold py-2">Update Name</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Add Member Modal -->
    <div class="modal fade" id="addMemberModal" tabindex="-1" aria-labelledby="addMemberModalLabel">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content glass-panel border-0">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="addMemberModalLabel">Add Member to <span id="addMemberFamilyName"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="add_member">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(SecurityHelper::generateCsrfToken()); ?>">
                        <input type="hidden" name="tenant_id" id="addMemberTenantId">
                        <div class="mb-3">
                            <label for="addMemberName" class="form-label small text-muted text-uppercase fw-bold">Full
                                Name</label>
                            <input type="text" name="name" id="addMemberName" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="addMemberEmail" class="form-label small text-muted text-uppercase fw-bold">Email
                                Address</label>
                            <input type="email" name="email" id="addMemberEmail" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="addMemberPassword"
                                class="form-label small text-muted text-uppercase fw-bold">Password</label>
                            <input type="password" name="password" id="addMemberPassword" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label for="addMemberRole"
                                class="form-label small text-muted text-uppercase fw-bold">Role</label>
                            <select name="role" id="addMemberRole" class="form-select">
                                <option value="user">Standard User</option>
                                <option value="family_admin">Family Admin</option>
                            </select>
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-success fw-bold py-2">Create Account</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- View Members Modal -->
    <div class="modal fade" id="viewMembersModal" tabindex="-1" aria-labelledby="viewMembersModalLabel">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content glass-panel border-0">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="viewMembersModalLabel">Members of <?php echo htmlspecialchars($viewingTenantName); ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if (empty($memberList)): ?>
                        <p class="text-center text-muted">No members found.</p>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($memberList as $m): ?>
                                <div
                                    class="list-group-item bg-transparent border-0 px-0 d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="fw-bold"><?php echo htmlspecialchars($m['name']); ?></div>
                                        <div class="small text-muted"><?php echo htmlspecialchars($m['email']); ?></div>
                                    </div>
                                    <span
                                        class="badge <?php echo $m['role'] === 'family_admin' ? 'text-bg-warning' : 'bg-secondary'; ?> rounded-pill">
                                        <?php echo htmlspecialchars($m['role']); ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
        function openEditModal(id, name) {
            document.getElementById('editTenantId').value = id;
            document.getElementById('editFamilyName').value = name;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editTenantModal')).show();
        }

        function openAddMemberModal(id, name) {
            document.getElementById('addMemberTenantId').value = id;
            document.getElementById('addMemberFamilyName').innerText = name;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('addMemberModal')).show();
        }

        // Auto-open members modal if directed
        <?php if (isset($_GET['view_members'])): ?>
            window.addEventListener('load', function () {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('viewMembersModal')).show();
            });
        <?php endif; ?>
    </script>
    <?php Layout::footer(); ?>
