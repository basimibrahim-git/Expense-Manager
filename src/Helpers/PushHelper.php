<?php

namespace App\Helpers;

use PDO;
use Throwable;

/**
 * Phone/browser notifications (Web Push).
 *
 * The push message itself is empty: it only wakes up the service worker (sw.js), which then fetches
 * the text from push_actions.php with the user's own session. So no family data passes through
 * Google, Mozilla, Apple or Microsoft, and a signed-out device shows a generic text only.
 *
 * Needs migrations/2027_01_02_alerts_budgets.sql and three .env keys (tools/generate_vapid.php):
 * VAPID_PUBLIC_KEY, VAPID_PRIVATE_KEY, VAPID_SUBJECT. Without them the feature is hidden and
 * everything here does nothing. Alerts go out through Notifier, which calls alertOnce().
 */
class PushHelper
{
    public const MAX_DEVICES = 10;

    /** Longest time one alert may hold up the request, for all devices together. */
    private const SEND_TIMEOUT_MS = 3000;
    private const CONNECT_TIMEOUT_MS = 2000;

    /** Alerts older than this are not shown any more when a device wakes up. */
    private const FRESH_DAYS = 3;
    private const KEEP_DAYS = 30;

    /** Notification title and page per alert kind (Notifier::sendOnce); others use the default. */
    private const KINDS = [
        'card_due'        => ['Card payment reminder', 'my_cards.php'],
        'installment_due' => ['Instalment reminder', 'installments.php'],
        'zakath_due'      => ['Zakath reminder', 'zakath_tracker.php'],
        'lean_reconnect'  => ['Bank connection', 'lean_accounts.php'],
        'monthly_digest'  => ['Monthly summary', 'dashboard.php'],
    ];

    /** Push services of Chrome/Android, Firefox, Safari and Edge. "." prefix = any subdomain. */
    private const HOSTS = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        '.push.services.mozilla.com',
        '.push.apple.com',
        '.notify.windows.com',
    ];

    /** @var \WeakMap<PDO, bool>|null */
    private static ?\WeakMap $tables = null;

    /** @var callable|null Replaces the network in tests: fn(array $requests): array<int, int> */
    private static $transport = null;

    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    // ── Setup checks ─────────────────────────────────────────────────────────

    public static function publicKey(): string
    {
        return trim((string) ($_ENV['VAPID_PUBLIC_KEY'] ?? ''));
    }

    /** VAPID contact: a mailto: or https: address, '' when missing or invalid. */
    private static function subject(): string
    {
        $subject = trim((string) ($_ENV['VAPID_SUBJECT'] ?? ''));
        if (filter_var($subject, FILTER_VALIDATE_EMAIL)) {
            return 'mailto:' . $subject;
        }
        if (stripos($subject, 'mailto:') === 0 && filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL)) {
            return $subject;
        }
        return stripos($subject, 'https://') === 0 && filter_var($subject, FILTER_VALIDATE_URL) ? $subject : '';
    }

    /** True when the keys are set and look valid, and PHP has the extensions needed. */
    public static function isConfigured(): bool
    {
        $public = self::base64UrlDecode(self::publicKey());
        $private = self::base64UrlDecode(trim((string) ($_ENV['VAPID_PRIVATE_KEY'] ?? '')));
        return strlen($public) === 65 && $public[0] === "\x04"
            && strlen($private) === 32
            && self::subject() !== ''
            && function_exists('openssl_sign') && function_exists('curl_multi_init');
    }

    /** True when notifications can be used: keys present and migration run. Never throws. */
    public static function isReady(PDO $pdo): bool
    {
        if (!self::isConfigured()) {
            return false;
        }
        self::$tables ??= new \WeakMap();
        if (!isset(self::$tables[$pdo])) {
            try {
                $pdo->query("SELECT last_seen_id FROM push_subscriptions LIMIT 0");
                $pdo->query("SELECT shown_at FROM user_notifications LIMIT 0");
                self::$tables[$pdo] = true;
            } catch (Throwable $e) {
                self::$tables[$pdo] = false;
            }
        }
        return self::$tables[$pdo];
    }

    // ── Validation ───────────────────────────────────────────────────────────

    /**
     * The endpoint comes from the browser and the server connects to it, so only the known push
     * services are accepted: https, no user info, no port, no other hosts.
     */
    public static function endpointAllowed(string $endpoint): bool
    {
        if (strlen($endpoint) > 1024
            || !preg_match('#^https://([a-z0-9-]+(?:\.[a-z0-9-]+)+)/[\x21-\x7E]+$#iD', $endpoint, $m)
            || strpbrk($endpoint, '\\#') !== false) {
            return false;
        }
        $host = strtolower($m[1]);
        foreach (self::HOSTS as $allowed) {
            if ($allowed[0] === '.' ? str_ends_with($host, $allowed) : $host === $allowed) {
                return true;
            }
        }
        return false;
    }

    /** App-relative page link, or dashboard.php for anything else. */
    public static function safeUrl(string $url): string
    {
        return strlen($url) <= 255 && preg_match('~^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(#[A-Za-z0-9_-]+)?$~D', $url)
            ? $url : 'dashboard.php';
    }

    /** Plain, single-line, shortened text. */
    private static function text(string $value, int $max): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', strip_tags($value)));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
    }

    // ── Devices ──────────────────────────────────────────────────────────────

    /**
     * Register this browser for the user. A browser has one endpoint, so a row left by another
     * person who used the same device is replaced, never shared.
     */
    public static function subscribe(PDO $pdo, int $userId, int $tenantId, string $endpoint, ?string $p256dh, ?string $auth, string $userAgent): bool
    {
        if (!self::endpointAllowed($endpoint)) {
            return false;
        }
        $clean = fn(?string $key, int $max): ?string =>
            $key !== null && preg_match('/^[A-Za-z0-9_=-]{1,' . $max . '}$/D', $key) ? $key : null;

        $pdo->beginTransaction();
        try {
            self::forget($pdo, $endpoint);

            // Alerts from before this moment are not news for the new device
            $stmt = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM user_notifications WHERE user_id = ? AND tenant_id = ?");
            $stmt->execute([$userId, $tenantId]);
            $lastSeen = (int) $stmt->fetchColumn();

            $pdo->prepare(
                "INSERT INTO push_subscriptions (user_id, tenant_id, endpoint_hash, endpoint, p256dh, auth_key, device_label, last_seen_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $userId, $tenantId, hash('sha256', $endpoint), $endpoint,
                $clean($p256dh, 120), $clean($auth, 60), self::deviceLabel($userAgent), $lastSeen, date('Y-m-d H:i:s'),
            ]);

            // Keep the newest devices only
            $stmt = $pdo->prepare("SELECT id FROM push_subscriptions WHERE user_id = ? AND tenant_id = ? ORDER BY id DESC");
            $stmt->execute([$userId, $tenantId]);
            foreach (array_slice($stmt->fetchAll(PDO::FETCH_COLUMN), self::MAX_DEVICES) as $oldId) {
                self::removeDevice($pdo, $userId, $tenantId, (int) $oldId);
            }
            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Remove a browser's registration, whoever it belongs to. Deliberately not limited to one
     * family: the endpoint is a secret only that browser knows, and the next person who signs in
     * on a shared device must be able to end the previous person's alerts.
     */
    public static function forget(PDO $pdo, string $endpoint): void
    {
        $pdo->prepare("DELETE FROM push_subscriptions WHERE endpoint_hash = ?")->execute([hash('sha256', $endpoint)]);
    }

    /** Remove one of the user's own devices by id. */
    public static function removeDevice(PDO $pdo, int $userId, int $tenantId, int $id): bool
    {
        $stmt = $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ? AND user_id = ? AND tenant_id = ?");
        $stmt->execute([$id, $userId, $tenantId]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array{id: int, device_label: string, endpoint_hash: string, created_at: string}> */
    public static function devices(PDO $pdo, int $userId, int $tenantId): array
    {
        $stmt = $pdo->prepare(
            "SELECT id, device_label, endpoint_hash, created_at FROM push_subscriptions
              WHERE user_id = ? AND tenant_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$userId, $tenantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function deviceLabel(string $userAgent): string
    {
        $browser = 'Browser';
        foreach (['Edg' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox' => 'Firefox', 'FxiOS' => 'Firefox',
                  'Chrome' => 'Chrome', 'CriOS' => 'Chrome', 'Safari' => 'Safari'] as $needle => $name) {
            if (stripos($userAgent, $needle) !== false) {
                $browser = $name;
                break;
            }
        }
        foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS' => 'Mac', 'Linux' => 'Linux'] as $needle => $name) {
            if (stripos($userAgent, $needle) !== false) {
                return $browser . ' on ' . $name;
            }
        }
        return $browser;
    }

    // ── What the service worker asks for ─────────────────────────────────────

    /**
     * Who a device belongs to, and the alerts it still has to show. Alert texts are only ever those
     * of the signed-in user, and only when the device is registered to that same user.
     *
     * @return array{known: bool, mine: bool, items: array<int, array{id: int, title: string, body: string, url: string}>, repeat: bool}
     */
    public static function pending(PDO $pdo, int $userId, int $tenantId, string $endpointHash): array
    {
        $result = ['known' => false, 'mine' => false, 'items' => [], 'repeat' => false];
        // Not limited to one family on purpose: it only answers "is this browser registered to me?"
        $stmt = $pdo->prepare("SELECT user_id, tenant_id, last_seen_id FROM push_subscriptions WHERE endpoint_hash = ?");
        $stmt->execute([$endpointHash]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            return $result;
        }
        $result['known'] = true;
        if ((int) $device['user_id'] !== $userId || (int) $device['tenant_id'] !== $tenantId) {
            return $result;
        }
        $result['mine'] = true;

        $sql = "SELECT id, title, body, url FROM user_notifications
                 WHERE user_id = ? AND tenant_id = ? AND id %s ? AND created_at >= ?
                 ORDER BY id DESC LIMIT ";
        $stmt = $pdo->prepare(sprintf($sql, '>') . '5');
        $stmt->execute([$userId, $tenantId, (int) $device['last_seen_id'], date('Y-m-d H:i:s', time() - self::FRESH_DAYS * 86400)]);
        $items = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));

        if (!$items) {
            // Two pushes in a row: the first one already showed both alerts. Browsers insist on a
            // notification for every push, so show the newest again (it replaces itself).
            $stmt = $pdo->prepare(sprintf($sql, '<=') . '1');
            $stmt->execute([$userId, $tenantId, (int) $device['last_seen_id'], date('Y-m-d H:i:s', time() - 600)]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $result['repeat'] = (bool) $items;
        }
        foreach ($items as $item) {
            $result['items'][] = [
                'id'    => (int) $item['id'],
                'title' => $item['title'],
                'body'  => $item['body'],
                'url'   => self::safeUrl($item['url']),
            ];
        }
        return $result;
    }

    /** The device has shown the user's alerts up to $lastId. */
    public static function markShown(PDO $pdo, int $userId, int $tenantId, string $endpointHash, int $lastId): void
    {
        $pdo->prepare(
            "UPDATE push_subscriptions SET last_seen_id = ?
              WHERE endpoint_hash = ? AND user_id = ? AND tenant_id = ? AND last_seen_id < ?"
        )->execute([$lastId, $endpointHash, $userId, $tenantId, $lastId]);
        $pdo->prepare(
            "UPDATE user_notifications SET shown_at = ? WHERE user_id = ? AND tenant_id = ? AND id <= ? AND shown_at IS NULL"
        )->execute([date('Y-m-d H:i:s'), $userId, $tenantId, $lastId]);
    }

    // ── Sending ──────────────────────────────────────────────────────────────

    /**
     * Push a Notifier alert once. Never throws and never affects the email.
     *
     * "Once" is tracked separately from the email, as kind "push_<kind>" in notification_log, and is
     * never released. So when the email fails and is retried every day, the push is not repeated;
     * and a push that could not be delivered is not retried (the email is the reliable channel).
     *
     * @param string[]|null $emails Only these members (default: everyone with notifications on)
     */
    public static function alertOnce(PDO $pdo, int $tenantId, string $kind, string $refKey, string $text, ?array $emails = null): void
    {
        try {
            $devices = self::audience($pdo, $tenantId, $emails);
            if (!$devices || !self::claim($pdo, $tenantId, $kind, $refKey)) {
                return;
            }
            [$title, $url] = self::KINDS[$kind] ?? ['Expense Manager', 'dashboard.php'];
            self::deliver($pdo, $tenantId, $devices, $title, $text, $url);
        } catch (Throwable $e) {
            error_log("[Push] {$kind} for tenant #{$tenantId}: " . $e->getMessage());
        }
    }

    /** Reserve "push this alert"; false when it was pushed before. */
    public static function claim(PDO $pdo, int $tenantId, string $kind, string $refKey): bool
    {
        $stmt = $pdo->prepare("INSERT IGNORE INTO notification_log (tenant_id, kind, ref_key) VALUES (?, ?, ?)");
        $stmt->execute([$tenantId, 'push_' . $kind, $refKey]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Devices of the family's active members who have notifications on (same rules as
     * Notifier::recipients). Empty when the feature is not set up.
     *
     * @param string[]|null $emails
     */
    public static function audience(PDO $pdo, int $tenantId, ?array $emails = null): array
    {
        if (!self::isReady($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare(
            "SELECT s.id, s.user_id, s.endpoint, u.email
               FROM push_subscriptions s
               JOIN users u ON u.id = s.user_id AND u.tenant_id = s.tenant_id
               LEFT JOIN user_preferences p ON p.user_id = u.id
              WHERE s.tenant_id = ?
                AND u.role IN ('family_admin', 'user')
                AND COALESCE(p.notifications_enabled, 1) = 1
                AND " . UserStatus::activeSql($pdo, 'u') . "
              ORDER BY s.id"
        );
        $stmt->execute([$tenantId]);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($emails === null) {
            return $devices;
        }
        $emails = array_map('strtolower', array_map('trim', $emails));
        return array_values(array_filter($devices, fn($d) => in_array(strtolower($d['email']), $emails, true)));
    }

    /** Send a test alert to the user's own devices. Returns how many push services accepted it. */
    public static function sendTest(PDO $pdo, int $userId, int $tenantId): int
    {
        $stmt = $pdo->prepare("SELECT id, user_id, endpoint FROM push_subscriptions WHERE user_id = ? AND tenant_id = ?");
        $stmt->execute([$userId, $tenantId]);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $devices ? self::deliver($pdo, $tenantId, $devices, 'Test notification', 'Notifications work on this device.', 'notifications.php') : 0;
    }

    /**
     * Store the alert for each user and wake up their devices. Gone devices are removed.
     *
     * @param array<int, array{id: int, user_id: int, endpoint: string}> $devices
     * @return int Number of devices whose push service accepted the message
     */
    public static function deliver(PDO $pdo, int $tenantId, array $devices, string $title, string $text, string $url): int
    {
        $pdo->prepare("DELETE FROM user_notifications WHERE tenant_id = ? AND created_at < ?")
            ->execute([$tenantId, date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);

        $insert = $pdo->prepare("INSERT INTO user_notifications (user_id, tenant_id, title, body, url, created_at) VALUES (?, ?, ?, ?, ?, ?)");
        foreach (array_unique(array_map('intval', array_column($devices, 'user_id'))) as $userId) {
            $insert->execute([$userId, $tenantId, self::text($title, 80), self::text($text, 200), self::safeUrl($url), date('Y-m-d H:i:s')]);
        }

        $requests = [];
        foreach ($devices as $device) {
            if (self::endpointAllowed($device['endpoint'])) { // checked again: never trust stored hosts
                $requests[(int) $device['id']] = ['endpoint' => $device['endpoint'], 'headers' => self::headers($device['endpoint'])];
            }
        }
        $statuses = self::$transport ? (self::$transport)($requests) : self::post($requests);

        $accepted = 0;
        $delete = $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ? AND tenant_id = ?");
        foreach ($statuses as $id => $status) {
            if ($status >= 200 && $status < 300) {
                $accepted++;
            } elseif ($status === 404 || $status === 410) {
                $delete->execute([$id, $tenantId]); // notifications were turned off in the browser
            } else {
                error_log("[Push] device #{$id}: " . ($status ? "HTTP {$status}" : 'no answer') . ' from ' . parse_url($requests[$id]['endpoint'], PHP_URL_HOST));
            }
        }
        return $accepted;
    }

    /** @return string[] */
    private static function headers(string $endpoint): array
    {
        $origin = 'https://' . strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        return [
            'Authorization: vapid t=' . self::jwt($origin, time()) . ', k=' . rtrim(self::publicKey(), '='),
            'TTL: 86400',
            'Urgency: normal',
            'Content-Type:',
            'Expect:',
        ];
    }

    /**
     * Empty POST to every endpoint in parallel, within SEND_TIMEOUT_MS overall.
     *
     * @return array<int, int> HTTP status per key, 0 = no answer
     */
    private static function post(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $id => $request) {
            $ch = curl_init($request['endpoint']);
            curl_setopt_array($ch, [
                CURLOPT_POST              => true,
                CURLOPT_POSTFIELDS        => '',
                CURLOPT_HTTPHEADER        => $request['headers'],
                CURLOPT_PROTOCOLS         => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION    => false,
                CURLOPT_SSL_VERIFYPEER    => true,
                CURLOPT_SSL_VERIFYHOST    => 2,
                CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
                CURLOPT_TIMEOUT_MS        => self::SEND_TIMEOUT_MS,
                CURLOPT_NOSIGNAL          => true,
                CURLOPT_WRITEFUNCTION     => fn($ch, string $data): int => strlen($data), // body is not needed
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$id] = $ch;
        }

        $deadline = microtime(true) + self::SEND_TIMEOUT_MS / 1000;
        do {
            $state = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running && $state === CURLM_OK && microtime(true) < $deadline);

        $statuses = [];
        foreach ($handles as $id => $ch) {
            $statuses[$id] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $statuses;
    }

    // ── VAPID (RFC 8292) ─────────────────────────────────────────────────────

    /** Signed ES256 token that identifies this app to the push service. */
    public static function jwt(string $audience, int $now): string
    {
        $unsigned = self::base64UrlEncode('{"typ":"JWT","alg":"ES256"}') . '.' . self::base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => $now + 12 * 3600, // push services accept at most 24 hours
            'sub' => self::subject(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $key = openssl_pkey_get_private(self::privateKeyPem());
        if ($key === false || !openssl_sign($unsigned, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('VAPID signing failed; check VAPID_PRIVATE_KEY');
        }
        return $unsigned . '.' . self::base64UrlEncode(self::derToRaw($der));
    }

    /** OpenSSL returns SEQUENCE { INTEGER r, INTEGER s }; JWT needs r and s as 32 bytes each. */
    public static function derToRaw(string $der): string
    {
        $read = function (int &$pos) use ($der): string {
            if (($der[$pos] ?? '') !== "\x02") {
                throw new \RuntimeException('Unexpected signature format');
            }
            $length = ord($der[$pos + 1]);
            $value = ltrim(substr($der, $pos + 2, $length), "\x00");
            $pos += 2 + $length;
            return str_pad($value, 32, "\x00", STR_PAD_LEFT);
        };
        $pos = 2; // P-256 signatures are always shorter than 128 bytes: one length byte
        $raw = $read($pos) . $read($pos);
        if (strlen($raw) !== 64) {
            throw new \RuntimeException('Unexpected signature length');
        }
        return $raw;
    }

    /** The raw 32-byte key from .env as a PEM (SEC 1 ECPrivateKey on prime256v1). */
    private static function privateKeyPem(): string
    {
        $private = self::base64UrlDecode(trim((string) ($_ENV['VAPID_PRIVATE_KEY'] ?? '')));
        $public = self::base64UrlDecode(self::publicKey());
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $private
            . "\xA0\x0A\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07"
            . "\xA1\x44\x03\x42\x00" . $public;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }
}
