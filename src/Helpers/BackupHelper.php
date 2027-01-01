<?php

namespace App\Helpers;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Full download of one family's data (backup.php): a ZIP with one CSV per table, data.json with
 * the same rows unchanged, and README.txt. Without the PHP zip extension: data.json only.
 *
 * Only the tables listed in TABLES are exported, always filtered by the family. Column names are
 * read from the database, so new columns are included automatically, except names that match
 * SENSITIVE. Tables that do not exist yet are skipped; any other error stops the backup, so a
 * download is never silently incomplete.
 */
class BackupHelper
{
    /**
     * table => options:
     *   scope   column holding the family id (default tenant_id)
     *   via     [column, parent table]: scoped through parent.id, whose tenant_id is the family
     *   columns explicit list instead of "all except sensitive"
     */
    public const TABLES = [
        'tenants'                => ['scope' => 'id', 'columns' => ['id', 'family_name', 'created_at']],
        'users'                  => ['columns' => ['id', 'name', 'email', 'role', 'permission', 'is_active', 'created_at']],
        'user_preferences'       => ['via' => ['user_id', 'users']],
        'banks'                  => [],
        'bank_balances'          => [],
        'bank_transfers'         => [],
        'cards'                  => [],
        'card_payments'          => [],
        'card_payments_archive'  => [],
        'expenses'               => [],
        'expenses_archive'       => [],
        'expense_presets'        => [],
        'expense_splits'         => [],
        'expense_splits_archive' => [],
        'settlements'            => [],
        'settlements_archive'    => [],
        'income'                 => [],
        'income_archive'         => [],
        'budgets'                => [],
        'budget_alert_settings'  => [],
        'sinking_funds'          => [],
        'installment_plans'      => [],
        'installment_payments'   => [],
        'lending_tracker'        => [],
        'lending_repayments'     => [],
        'reminders'              => [],
        'company_incentives'     => [],
        'interest_tracker'       => [],
        'sadaqa_tracker'         => [],
        'zakath_settings'        => [],
        'zakath_calculations'    => [],
        'net_worth_items'        => [],
        'net_worth_snapshots'    => [],
        'trips'                  => [],
        'trip_expenses'          => [],
        'lean_entities'          => ['columns' => ['id', 'bank_identifier', 'bank_name', 'status', 'last_synced_at', 'created_at', 'updated_at']],
        'lean_accounts'          => ['columns' => ['id', 'account_id', 'display_name', 'account_type', 'currency', 'masked_number', 'bank_id', 'last_balance', 'last_synced_at', 'created_at', 'updated_at']],
        'lean_transactions'      => [],
    ];

    /** Whole words (between underscores) that mark a column as secret, never exported. */
    private const SENSITIVE = '/(^|_)(password|passwd|pwd|pw|secret|token|tokens|hash|salt|otp|pin|cvv|cvc|csrf|session|cookie'
        . '|endpoint|p256dh|auth|authkey|apikey|key|credential|credentials|ip|google_id|customer_id|entity_id|app_user_id|user_agent)(_|$)/i';

    public static function isSensitive(string $column): bool
    {
        return preg_match(self::SENSITIVE, $column) === 1;
    }

    /**
     * Write the backup to a temporary file. The caller sends it and then deletes it with cleanup();
     * call cleanup() in a shutdown function as well, so an aborted download leaves nothing behind.
     *
     * @param string[] $temp Receives every temporary file created, also when this throws
     * @return array{path: string, name: string, type: string, rows: int, tables: int}
     */
    public static function build(PDO $pdo, int $tenantId, array &$temp, ?bool $zip = null): array
    {
        if ($tenantId <= 0) {
            throw new RuntimeException('A backup needs a family');
        }
        $zip = ($zip ?? true) && class_exists(\ZipArchive::class);
        $counts = [];
        $skipped = [];
        $csvFiles = [];

        $jsonPath = self::tempFile($temp);
        $json = self::open($jsonPath);
        self::write($json, '{"about":' . self::json([
            'app'        => 'Expense Manager',
            'created_at' => date('c'),
            'family_id'  => $tenantId,
            'note'       => 'Private financial data. There is no automatic restore.',
        ]) . ",\n\"tables\":{");

        // One transaction = every table is read as it was at the same moment
        $pdo->beginTransaction();
        try {
            foreach (self::TABLES as $table => $options) {
                $columns = self::columns($pdo, $table, $options);
                if (!$columns) {
                    $skipped[] = $table;
                    continue;
                }
                $csv = null;
                if ($zip) {
                    $csvFiles[$table] = self::tempFile($temp);
                    $csv = self::open($csvFiles[$table]);
                    self::write($csv, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows accents and Arabic correctly
                    self::csvRow($csv, $columns);
                }

                self::write($json, ($counts ? ',' : '') . "\n" . self::json($table) . ':[');
                $rows = 0;
                foreach (self::rows($pdo, $tenantId, $table, $options, $columns) as $row) {
                    self::write($json, ($rows ? ",\n" : "\n") . self::json($row));
                    if ($csv) {
                        self::csvRow($csv, array_values($row));
                    }
                    $rows++;
                }
                self::write($json, ']');
                if ($csv) {
                    self::close($csv);
                }
                $counts[$table] = $rows;
            }
        } finally {
            $pdo->rollBack(); // nothing was changed
        }
        self::write($json, "\n}}\n");
        self::close($json);

        $base = 'expense_backup_' . date('Y-m-d');
        $result = ['rows' => array_sum($counts), 'tables' => count($counts)];
        if (!$zip) {
            return ['path' => $jsonPath, 'name' => $base . '.json', 'type' => 'application/json'] + $result;
        }

        $zipPath = self::tempFile($temp);
        $archive = new \ZipArchive();
        if ($archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the ZIP file');
        }
        $ok = $archive->addFromString('README.txt', self::readme($counts, $skipped))
            && $archive->addFile($jsonPath, 'data.json');
        foreach ($csvFiles as $table => $path) {
            $ok = $ok && $archive->addFile($path, 'csv/' . $table . '.csv');
        }
        if (!$archive->close() || !$ok) {
            throw new RuntimeException('Could not write the ZIP file');
        }
        return ['path' => $zipPath, 'name' => $base . '.zip', 'type' => 'application/zip'] + $result;
    }

    /** @param string[] $temp */
    public static function cleanup(array &$temp): void
    {
        foreach ($temp as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $temp = [];
    }

    /**
     * Cells that a spreadsheet would run as a formula get a leading apostrophe. Plain numbers,
     * also negative ones, stay numbers.
     */
    public static function csvCell($value): string
    {
        $value = (string) $value;
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r\n") !== false && !preg_match('/^-?\d+(\.\d+)?$/D', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** Exported columns of a table, [] when the table does not exist. */
    private static function columns(PDO $pdo, string $table, array $options): array
    {
        try {
            $stmt = $pdo->query("SELECT * FROM `$table` LIMIT 0");
            $all = [];
            for ($i = 0; $i < $stmt->columnCount(); $i++) {
                $all[] = $stmt->getColumnMeta($i)['name'];
            }
            $stmt->closeCursor();
        } catch (Throwable $e) {
            if ((string) $e->getCode() === '42S02' || stripos($e->getMessage(), 'no such table') !== false) {
                return [];
            }
            throw $e;
        }
        $scope = isset($options['via']) ? $options['via'][0] : ($options['scope'] ?? 'tenant_id');
        if (!in_array($scope, $all, true)) {
            throw new RuntimeException("Table $table has no $scope column, so it cannot be limited to one family");
        }
        $wanted = isset($options['columns']) ? array_intersect($options['columns'], $all) : $all;
        return array_values(array_filter($wanted, fn($c) => !self::isSensitive($c) && preg_match('/^\w+$/D', $c)));
    }

    /** The family's rows, one at a time. */
    private static function rows(PDO $pdo, int $tenantId, string $table, array $options, array $columns): \Generator
    {
        $sql = 'SELECT ' . implode(', ', array_map(fn($c) => "`$c`", $columns)) . " FROM `$table` WHERE ";
        $sql .= isset($options['via'])
            ? "`{$options['via'][0]}` IN (SELECT id FROM `{$options['via'][1]}` WHERE tenant_id = ?)"
            : '`' . ($options['scope'] ?? 'tenant_id') . '` = ?';
        $sql .= in_array('id', $columns, true) ? ' ORDER BY id' : '';

        // Unbuffered: a large table must not be loaded into memory at once
        $unbuffered = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        if ($unbuffered) {
            $pdo->setAttribute(constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY'), false);
        }
        $stmt = null;
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$tenantId]);
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                yield $row;
            }
        } finally {
            $stmt?->closeCursor();
            if ($unbuffered) {
                $pdo->setAttribute(constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY'), true);
            }
        }
    }

    /** New private file in the system temp folder, which must not be reachable from the web. */
    private static function tempFile(array &$temp): string
    {
        $dir = realpath(sys_get_temp_dir());
        $roots = array_filter([realpath(__DIR__ . '/../..'), realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: null]);
        foreach ($roots as $root) {
            if ($dir === false || str_starts_with($dir . DIRECTORY_SEPARATOR, rtrim($root, '/\\') . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('The temporary folder is inside the website; refusing to write a backup there');
            }
        }
        $path = tempnam($dir, 'exb'); // created readable for this account only
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file');
        }
        $temp[] = $path;
        return $path;
    }

    /** @return resource */
    private static function open(string $path)
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not open a temporary file');
        }
        return $handle;
    }

    private static function write($handle, string $data): void
    {
        if (fwrite($handle, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write the backup (disk full?)');
        }
    }

    private static function close($handle): void
    {
        if (!fclose($handle)) {
            throw new RuntimeException('Could not write the backup (disk full?)');
        }
    }

    private static function csvRow($handle, array $values): void
    {
        // Empty escape character: standard CSV, quotes are only doubled
        if (fputcsv($handle, array_map([self::class, 'csvCell'], $values), ',', '"', '') === false) {
            throw new RuntimeException('Could not write the backup (disk full?)');
        }
    }

    private static function json($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private static function readme(array $counts, array $skipped): string
    {
        $lines = [
            'Expense Manager - full backup',
            'Created: ' . date('Y-m-d H:i T'),
            '',
            'PRIVATE: this file holds your family\'s financial data (amounts, bank and card details,',
            'names, email addresses). It is not encrypted. Keep it somewhere safe and do not email it.',
            '',
            'THERE IS NO AUTOMATIC RESTORE. The app cannot load this file back in. It is a copy for',
            'your own records, and a developer can use data.json to rebuild the data by hand.',
            '',
            'csv/       one file per table, for Excel or Google Sheets. Text that looks like a formula',
            '           starts with an apostrophe so it cannot run.',
            'data.json  the same rows, unchanged.',
            '',
            'Not included: passwords, password reset links, sign-in attempts, sessions, activity log,',
            'notification devices, open-banking customer and connection ids, card pictures and other files.',
            '',
            'Rows per table:',
        ];
        foreach ($counts as $table => $rows) {
            $lines[] = '  ' . str_pad($table, 26) . $rows;
        }
        if ($skipped) {
            $lines[] = '';
            $lines[] = 'Not in this installation: ' . implode(', ', $skipped);
        }
        return implode("\r\n", $lines) . "\r\n";
    }
}
