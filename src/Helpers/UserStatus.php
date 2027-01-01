<?php

namespace App\Helpers;

use PDO;

/**
 * Active / revoked state of user accounts (users.is_active).
 *
 * The column is added by migrations/2027_01_01_bugfix_release.sql. Until that has been run,
 * every account counts as active, so the app keeps working exactly as before.
 */
class UserStatus
{
    /** @var \WeakMap<PDO, bool>|null Result per connection, kept for the current request. */
    private static ?\WeakMap $exists = null;

    /**
     * SQL condition that is true for active accounts, e.g. "u.is_active = 1".
     * For queries without an alias pass the table name: activeSql($pdo, 'users').
     */
    public static function activeSql(PDO $pdo, string $alias = 'u'): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
            error_log('UserStatus: invalid SQL alias ignored');
            $alias = 'u';
        }
        return self::columnExists($pdo) ? "$alias.is_active = 1" : '1 = 1';
    }

    /**
     * True when users.is_active exists (the migration has been run). Never throws.
     */
    public static function columnExists(PDO $pdo): bool
    {
        self::$exists ??= new \WeakMap();
        if (isset(self::$exists[$pdo])) {
            return self::$exists[$pdo];
        }
        try {
            $found = $pdo->query("SELECT is_active FROM users LIMIT 0") !== false;
        } catch (\Throwable $e) {
            if ((string) $e->getCode() !== '42S22' && stripos($e->getMessage(), 'no such column') === false) {
                // Not a missing column but some other failure: keep the check on rather than
                // treating revoked accounts as active, and look again next time.
                error_log('UserStatus check failed: ' . $e->getMessage());
                return true;
            }
            $found = false;
        }
        self::$exists[$pdo] = $found;
        return $found;
    }
}
