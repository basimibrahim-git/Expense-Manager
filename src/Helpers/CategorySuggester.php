<?php

namespace App\Helpers;

use PDO;
use PDOException;

/**
 * Suggests an expense category from what this family used before.
 *
 * Order: the same description, then the same merchant word, each with the category used most often
 * (the most recent one on a tie). Callers fall back to the keyword rules of LeanSync::suggestCategory().
 *
 * add_expense.php sends the map to the browser; suggestCategory() in its script follows the same steps
 * as normalize(), merchantWord() and fromHistory(), so change them together.
 */
class CategorySuggester
{
    /** Most entries of each kind (descriptions, merchant words) in a map. */
    public const LIMIT = 300;

    /** Words that say nothing about the merchant. */
    public const STOPWORDS = [
        'the', 'and', 'for', 'from', 'with', 'new', 'pos', 'purchase', 'card', 'payment', 'paid', 'pay', 'bill',
        'refund', 'online', 'transaction', 'debit', 'credit', 'transfer', 'bank', 'monthly', 'dubai', 'abu', 'dhabi',
        'sharjah', 'uae', 'aed', 'llc',
    ];

    /** Lower case, punctuation and separate numbers (receipt or branch numbers) removed. */
    public static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{M}\p{N}&]+/u', ' ', mb_strtolower($text));
        $words = array_filter(explode(' ', $text), fn($w) => $w !== '' && !preg_match('/^\p{N}+$/u', $w));
        return implode(' ', $words);
    }

    /** First meaningful word (3+ letters) of a normalised description, or ''. */
    public static function merchantWord(string $normalized): string
    {
        foreach (explode(' ', $normalized) as $word) {
            if (mb_strlen($word) >= 3 && !in_array($word, self::STOPWORDS, true)) {
                return $word;
            }
        }
        return '';
    }

    /**
     * Build the lookup map from grouped history rows. Pure.
     *
     * @param array<int, array{description:string, category:string, uses:int|string, last_used:string}> $rows
     * @return array{descriptions: array<string, string>, words: array<string, string>}
     */
    public static function build(array $rows, int $limit = self::LIMIT): array
    {
        $stats = ['descriptions' => [], 'words' => []];
        foreach ($rows as $row) {
            $category = (string) $row['category'];
            $norm = self::normalize((string) $row['description']);
            if ($norm === '' || !Categories::isExpense($category)) {
                continue;
            }
            foreach (['descriptions' => $norm, 'words' => self::merchantWord($norm)] as $kind => $key) {
                if ($key === '') {
                    continue;
                }
                $s = $stats[$kind][$key][$category] ?? [0, ''];
                $stats[$kind][$key][$category] = [$s[0] + (int) $row['uses'], max($s[1], (string) $row['last_used'])];
            }
        }

        $map = [];
        foreach ($stats as $kind => $keys) {
            $best = [];
            foreach ($keys as $key => $categories) {
                uasort($categories, fn($a, $b) => $b <=> $a); // most used, then most recent
                $category = array_key_first($categories);
                $best[$key] = ['category' => $category, 'rank' => $categories[$category]];
            }
            uasort($best, fn($a, $b) => $b['rank'] <=> $a['rank']);
            $map[$kind] = array_map(fn($b) => $b['category'], array_slice($best, 0, $limit, true));
        }
        return $map;
    }

    /**
     * The tenant's map, from the last two years. Empty on a database error (a suggestion is never vital).
     *
     * @return array{descriptions: array<string, string>, words: array<string, string>}
     */
    public static function forTenant(PDO $pdo, int $tenantId): array
    {
        try {
            // amount > 0 leaves refunds out
            $stmt = $pdo->prepare("SELECT description, category, COUNT(*) AS uses, MAX(expense_date) AS last_used
                                   FROM expenses
                                   WHERE tenant_id = ? AND amount > 0 AND expense_date >= ?
                                   GROUP BY description, category
                                   ORDER BY last_used DESC
                                   LIMIT 2000");
            $stmt->execute([$tenantId, date('Y-m-d', strtotime('-2 years'))]);
            return self::build($stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            error_log('CategorySuggester: ' . $e->getMessage());
            return ['descriptions' => [], 'words' => []];
        }
    }

    /**
     * Category for the first of $texts the history knows, or null. All texts are compared as full
     * descriptions first, then by merchant word.
     *
     * @param array{descriptions: array<string, string>, words: array<string, string>} $map
     */
    public static function fromHistory(array $map, string ...$texts): ?string
    {
        $normalized = array_filter(array_map([self::class, 'normalize'], $texts), fn($t) => $t !== '');
        foreach ($normalized as $text) {
            if (isset($map['descriptions'][$text])) {
                return $map['descriptions'][$text];
            }
        }
        foreach ($normalized as $text) {
            $word = self::merchantWord($text);
            if ($word !== '' && isset($map['words'][$word])) {
                return $map['words'][$word];
            }
        }
        return null;
    }
}
