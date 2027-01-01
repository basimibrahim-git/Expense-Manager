<?php

namespace App\Helpers;

use PDO;

/**
 * Password-reset tokens.
 *
 * The raw token only ever exists in the emailed link; the database stores its
 * SHA-256 hash, so a leaked password_resets table cannot be used to reset accounts.
 */
class PasswordResetHelper
{
    public const TTL_MINUTES = 60;

    /**
     * Max reset emails per user / requests per IP within the window below.
     */
    private const MAX_PER_USER = 3;
    private const MAX_PER_IP   = 10;
    private const WINDOW_MIN   = 15;

    /**
     * Record a reset request from this IP. Returns false when the IP has made too many recently.
     *
     * Every request counts, whether or not the account exists. (password_resets only has rows for
     * real accounts, so counting those would reveal which emails are registered.)
     */
    public static function registerRequest(PDO $pdo, string $ip): bool
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `password_reset_attempts` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `attempted_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            INDEX `idx_reset_ip` (`ip`, `attempted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Record first, then count, so parallel requests cannot all slip under the limit.
        $pdo->prepare("INSERT INTO password_reset_attempts (ip, attempted_at) VALUES (?, NOW())")->execute([$ip]);
        $attemptId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM password_reset_attempts
                               WHERE ip = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL " . self::WINDOW_MIN . " MINUTE)");
        $stmt->execute([$ip]);
        $allowed = (int) $stmt->fetchColumn() <= self::MAX_PER_IP;

        if (!$allowed) {
            // Refused requests do not extend the wait.
            $pdo->prepare("DELETE FROM password_reset_attempts WHERE id = ?")->execute([$attemptId]);
        }
        if (mt_rand(1, 50) === 1) {
            $pdo->exec("DELETE FROM password_reset_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
        }
        return $allowed;
    }

    /**
     * True when this user was sent too many reset links recently.
     * Callers must not show this to the visitor: it would reveal that the account exists.
     */
    public static function isUserLimited(PDO $pdo, int $userId): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM password_resets
                               WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL " . self::WINDOW_MIN . " MINUTE)");
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn() >= self::MAX_PER_USER;
    }

    /**
     * Create a new token for the user and return the raw token.
     *
     * Older unused links stay valid until they expire: if a new request cancelled them, anyone who
     * knows the email address could keep the owner from resetting. consume() burns all of them.
     */
    public static function create(PDO $pdo, int $userId, string $ip): string
    {
        $token = bin2hex(random_bytes(32));

        $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at, request_ip)
                       VALUES (?, ?, DATE_ADD(NOW(), INTERVAL " . self::TTL_MINUTES . " MINUTE), ?)")
            ->execute([$userId, hash('sha256', $token), $ip]);

        return $token;
    }

    /**
     * Look up a valid (unused, unexpired) token of an active account. Returns reset id + user fields, or null.
     */
    public static function find(PDO $pdo, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT pr.id AS reset_id, u.id AS user_id, u.tenant_id, u.email, u.name
                               FROM password_resets pr
                               JOIN users u ON u.id = pr.user_id
                               WHERE pr.token_hash = ? AND pr.used_at IS NULL AND pr.expires_at > NOW()
                                 AND " . UserStatus::activeSql($pdo, 'u'));
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Set the new password and burn every outstanding token for the user.
     * Returns false if the token was consumed concurrently.
     */
    public static function consume(PDO $pdo, array $reset, string $newPassword): bool
    {
        $pdo->beginTransaction();
        try {
            $burn = $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
            $burn->execute([$reset['reset_id']]);
            if ($burn->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $reset['user_id']]);
            $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
                ->execute([$reset['user_id']]);
            // A successful reset also clears the login lock-out for this account.
            $pdo->prepare("DELETE FROM login_attempts WHERE email = ? AND success = 0")
                ->execute([$reset['email']]);
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Absolute URL of the reset page for a token.
     * Built from APP_URL only; returns '' when APP_URL is not configured (never the Host header).
     */
    public static function url(string $token): string
    {
        // APP_URL is the app root (including any sub-folder), independent of which
        // address (subdomain or /expenses/) the request came in on.
        return Notifier::appUrl('reset_password.php?token=' . $token);
    }
}
