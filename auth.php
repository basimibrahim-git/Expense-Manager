<?php
require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\SecurityHelper;
use App\Helpers\AuditHelper;
use App\Helpers\MailHelper;
use App\Helpers\Flash;
use App\Helpers\UserStatus;

Bootstrap::init();

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // CSRF Check — verifyCsrfToken() exits with 403 on failure; no return value
    SecurityHelper::verifyCsrfToken($_POST['csrf_token'] ?? '');

    $email = filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL);
    $password = (string) ($_POST['password'] ?? '');

    if (!$email || empty($password)) {
        Flash::redirect('index.php', 'error', "Please fill in all fields correctly");
        exit();
    }

    try {
        if (!isset($pdo)) {
            Flash::redirect('index.php', 'error', "Database connection failed");
            exit();
        }

        // Ensure login_attempts table exists
        $pdo->exec("CREATE TABLE IF NOT EXISTS `login_attempts` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `email` VARCHAR(255) NOT NULL DEFAULT '',
            `attempted_at` DATETIME NOT NULL,
            `success` TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            INDEX `idx_ip_attempted` (`ip`, `attempted_at`),
            INDEX `idx_email_attempted` (`email`, `attempted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        // Rate limiting. Atomic: the attempt is recorded FIRST (one INSERT), then counted, so
        // parallel requests cannot all slip under the limit. It is removed again on success.
        // Lock-out is keyed on email + IP, so an attacker elsewhere cannot lock the victim out;
        // a looser per-IP limit and a very loose per-email limit (distributed guessing) also apply.
        $pdo->prepare("INSERT INTO login_attempts (ip, email, attempted_at, success) VALUES (?, ?, NOW(), 0)")
            ->execute([$ip, $email]);
        $attemptId = (int) $pdo->lastInsertId();

        $pairStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE ip = ? AND email = ? AND success = 0
             AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $pairStmt->execute([$ip, $email]);
        $failedPairCount = (int) $pairStmt->fetchColumn();

        $ipStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE ip = ? AND success = 0
             AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $ipStmt->execute([$ip]);
        $failedIpCount = (int) $ipStmt->fetchColumn();

        $emailStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
             WHERE email = ? AND success = 0
             AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $emailStmt->execute([$email]);
        $failedEmailCount = (int) $emailStmt->fetchColumn();

        // The per-email limit does not apply on an address this account signed in from before, so
        // wrong guesses made elsewhere cannot lock the owner out. The other two limits still do.
        $emailLimited = false;
        if ($failedEmailCount > 50) {
            $knownStmt = $pdo->prepare("SELECT 1 FROM login_attempts WHERE ip = ? AND email = ? AND success = 1 LIMIT 1");
            $knownStmt->execute([$ip, $email]);
            $emailLimited = !$knownStmt->fetchColumn();
        }

        // This attempt is already counted, hence ">" (5 real tries allowed per email+IP, 20 per IP).
        if ($failedPairCount > 5 || $failedIpCount > 20 || $emailLimited) {
            // A refused attempt never tested a password, so it must not extend the lock-out
            // (otherwise anyone could keep an account locked just by repeating requests).
            $pdo->prepare("DELETE FROM login_attempts WHERE id = ?")->execute([$attemptId]);

            $blockedUser = $pdo->prepare("SELECT id, tenant_id FROM users WHERE email = ?");
            $blockedUser->execute([$email]);
            if ($blocked = $blockedUser->fetch()) {
                AuditHelper::logFor($pdo, (int) $blocked['id'], $blocked['tenant_id'], 'login_blocked', "Rate-limited login attempt for $email from $ip (Pair fails: $failedPairCount, IP fails: $failedIpCount, Email fails: $failedEmailCount)");
            }
            Flash::redirect('index.php', 'error', "Too many failed attempts. Try again in 15 minutes.");
            exit();
        }

        // Real Database Logic
        $stmt = $pdo->prepare("SELECT id, name, email, password, tenant_id, role, permission, "
            . "(" . UserStatus::activeSql($pdo, 'users') . ") AS account_active FROM users WHERE email = :email");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        // Always run one password_verify (against a dummy hash for unknown emails) so response
        // time does not reveal whether the account exists.
        $dummyHash = '$2y$10$Hn5N6EMakIxjOOIAfOfgnOTrrAEuenzCoVtBx3rhUlYd6iz6oHTAK';
        $passwordOk = password_verify($password, $user ? $user['password'] : $dummyHash);

        // A revoked account is answered exactly like a wrong password.
        if ($user && $passwordOk && $user['account_active']) {
            // Replace the pre-recorded failed attempt with a successful one
            $pdo->prepare("DELETE FROM login_attempts WHERE id = ?")->execute([$attemptId]);
            $pdo->prepare("INSERT INTO login_attempts (ip, email, attempted_at, success) VALUES (?, ?, NOW(), 1)")
                ->execute([$ip, $email]);

            // Fix 6 — Email alert on new login from unknown IP
            $priorSuccessStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE ip = ? AND email = ? AND success = 1
                 AND id < (SELECT MAX(id) FROM login_attempts WHERE ip = ? AND email = ? AND success = 1)"
            );
            $priorSuccessStmt->execute([$ip, $email, $ip, $email]);
            $priorCount = (int) $priorSuccessStmt->fetchColumn();

            if ($priorCount === 0) {
                // Alert the account owner (not a global list) about a sign-in from a new IP.
                $loginTime = date('Y-m-d H:i:s');
                $alertHtml = "<p>Hello " . htmlspecialchars($user['name']) . ",</p>"
                    . "<p>A new login to your Expense Manager account was detected from IP: <strong>" . htmlspecialchars($ip) . "</strong> at <strong>" . htmlspecialchars($loginTime) . "</strong>.</p>"
                    . "<p>If this was not you, reset your password right away using \"Forgot Password?\" on the sign-in page.</p>";
                MailHelper::send([$user['email']], 'New Login Detected - Expense Manager', $alertHtml);
            }

            session_regenerate_id(true); // Prevent Session Fixation
            // Left over from whoever used this browser session before; config.php reloads preferences.
            unset($_SESSION['preferences'], $_SESSION['pw_change_fails'], $_SESSION['csrf_token']);
            $_SESSION['user_id']   = $user['id'];
            $_SESSION['user_name'] = $user['name'];
            $_SESSION['tenant_id'] = $user['tenant_id'];
            $_SESSION['role']      = $user['role'];
            $_SESSION['permission'] = $user['permission'];
            $_SESSION['pw_fp']     = hash('sha256', $user['password']);
            $_SESSION['last_activity'] = time();
            AuditHelper::log($pdo, 'login_success', "Login: $email from $ip");
            header("Location: dashboard.php");
            exit();
        } else {
            // Failed attempt was already recorded above.
            // No session yet, so attribute the failure to the targeted account when it exists.
            if ($user) {
                AuditHelper::logFor($pdo, (int) $user['id'], $user['tenant_id'], 'login_failed', "Failed login: $email from $ip");
            }
            Flash::redirect('index.php', 'error', "Invalid credentials");
            exit();
        }
    } catch (Exception $e) {
        // Log the actual error internally
        error_log("Auth Error: " . $e->getMessage());
        Flash::redirect('index.php', 'error', "An error occurred");
        exit();
    }
} else {
    header("Location: index.php");
    exit();
}
