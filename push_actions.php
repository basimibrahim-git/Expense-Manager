<?php
/**
 * JSON endpoint for phone/browser notifications (sw.js, assets/js/push.js) and the device list on
 * notifications.php. Everything here concerns the signed-in user only.
 *
 *   GET  ?action=unread&device=<sha256 of the endpoint>   owner check + alerts to show
 *   POST action=subscribe | unsubscribe | shown | test    JSON answer
 *   POST action=remove_device                             form on notifications.php, redirects
 */

// A push arriving in the background is not user activity: it must not extend the session
define('BACKGROUND_REQUEST', true);

require_once __DIR__ . '/autoload.php';
use App\Core\Bootstrap;
use App\Helpers\AuditHelper;
use App\Helpers\Flash;
use App\Helpers\PushHelper;
use App\Helpers\SecurityHelper;

Bootstrap::init();

function push_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

/** A request value as a string ('' when missing or an array). */
function push_input(array $source, string $key): string
{
    return is_string($source[$key] ?? null) ? $source[$key] : '';
}

if (!isset($_SESSION['user_id'])) {
    push_json(['error' => 'Not logged in'], 401);
}
$user_id = (int) $_SESSION['user_id'];
$tenant_id = (int) ($_SESSION['tenant_id'] ?? 0);
if ($tenant_id <= 0 || !PushHelper::isReady($pdo)) {
    push_json(['error' => 'Notifications are not available'], 404);
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $device = push_input($_GET, 'device');
        if (push_input($_GET, 'action') !== 'unread' || !preg_match('/^[a-f0-9]{64}$/D', $device)) {
            push_json(['error' => 'Bad request'], 400);
        }
        // The service worker has no page to take the CSRF token from, so it gets it here
        // (other sites cannot read this answer).
        push_json(PushHelper::pending($pdo, $user_id, $tenant_id, $device) + ['csrf' => SecurityHelper::generateCsrfToken()]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        push_json(['error' => 'Method not allowed'], 405);
    }
    SecurityHelper::verifyCsrfToken(push_input($_POST, 'csrf_token'));
    $action = push_input($_POST, 'action');

    // Read-only members cannot add a device. Removing one and "shown" stay allowed: they only stop
    // alerts on a device, which must always be possible on a shared phone.
    if (($_SESSION['permission'] ?? 'edit') === 'read_only' && in_array($action, ['subscribe', 'test'], true)) {
        push_json(['error' => 'Unauthorized: Read-only access'], 403);
    }

    switch ($action) {
        case 'subscribe':
            $ok = PushHelper::subscribe(
                $pdo,
                $user_id,
                $tenant_id,
                push_input($_POST, 'endpoint'),
                push_input($_POST, 'p256dh'),
                push_input($_POST, 'auth'),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            );
            if (!$ok) {
                push_json(['error' => 'This browser uses a notification service that is not supported.'], 422);
            }
            AuditHelper::log($pdo, 'push_enabled', 'Turned on notifications on a device');
            push_json(['ok' => true]);

        case 'unsubscribe':
            PushHelper::forget($pdo, push_input($_POST, 'endpoint'));
            AuditHelper::log($pdo, 'push_disabled', 'Turned off notifications on a device');
            push_json(['ok' => true]);

        case 'shown':
            $device = push_input($_POST, 'device');
            $last_id = filter_input(INPUT_POST, 'last_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$last_id || !preg_match('/^[a-f0-9]{64}$/D', $device)) {
                push_json(['error' => 'Bad request'], 400);
            }
            PushHelper::markShown($pdo, $user_id, $tenant_id, $device, $last_id);
            push_json(['ok' => true]);

        case 'test':
            if (time() - (int) ($_SESSION['push_test_at'] ?? 0) < 10) {
                push_json(['error' => 'Please wait a few seconds before sending another test.'], 429);
            }
            $_SESSION['push_test_at'] = time();
            session_write_close(); // the service worker needs this session to fetch the alert
            push_json(['ok' => true, 'sent' => PushHelper::sendTest($pdo, $user_id, $tenant_id)]);

        case 'remove_device':
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if (!$id || !PushHelper::removeDevice($pdo, $user_id, $tenant_id, $id)) {
                Flash::redirect('notifications.php', 'error', 'Device not found.');
            }
            AuditHelper::log($pdo, 'push_disabled', 'Removed a device from notifications');
            Flash::redirect('notifications.php', 'success', 'Device removed. It no longer gets notifications.');
    }
    push_json(['error' => 'Bad request'], 400);
} catch (Throwable $e) {
    error_log('[Push] ' . $e->getMessage());
    push_json(['error' => 'Something went wrong. Please try again.'], 500);
}
