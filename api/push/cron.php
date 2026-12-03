<?php
/**
 * Scheduler Endpoint: Dispatch Due Scheduled Web Push Notifications
 * Usage:
 *   1) cPanel / Linux Cron (every minute): php /path/to/api/push/cron.php
 *   2) Secured HTTP webhook: https://domain.com/api/push/cron.php?token=<push_cron_token>
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/webpush.php';

$isCli = (php_sapi_name() === 'cli');

try {
    $vapid = WebPushService::getVapidConfig();

    if (!$isCli) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        $token = trim((string)($_GET['token'] ?? ($_POST['token'] ?? ($_SERVER['HTTP_X_PUSH_CRON_TOKEN'] ?? ''))));
        if (empty($vapid['cronToken']) || $token === '' || !hash_equals($vapid['cronToken'], $token)) {
            http_response_code(403);
            jsonResponse(false, 'Unauthorized cron token.');
        }
    }

    $processed = WebPushService::runDueScheduledNotifications();
    $payload = [
        'processed_count' => count($processed),
        'timestamp' => date('Y-m-d H:i:s'),
        'results' => $processed
    ];

    if ($isCli) {
        echo json_encode(['success' => true] + $payload, JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }

    jsonResponse(true, 'Scheduled queue processed.', $payload);
} catch (Throwable $e) {
    if ($isCli) {
        fwrite(STDERR, 'Push Cron Error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    jsonResponse(false, 'Cron execution error: ' . $e->getMessage());
}
