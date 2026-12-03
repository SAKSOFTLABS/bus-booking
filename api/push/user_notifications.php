<?php
/**
 * API: Fetch & Mark Read Header Bell Notifications for Respective Customer / Guest Visitor
 * Strictly scopes notifications to the logged-in customer or guest context.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/webpush.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$customer = AuthService::getCustomer();

// Resolve stable reader key (user ID for logged-in customer, cookie token for guests)
if ($customer && !empty($customer['id'])) {
    $readerKey = 'u_' . (int)$customer['id'];
} else {
    $cookieVid = preg_replace('/[^a-f0-9]/', '', (string)($_COOKIE['mk_notif_vid'] ?? ''));
    if (strlen($cookieVid) !== 32) {
        $cookieVid = bin2hex(random_bytes(16));
        setcookie('mk_notif_vid', $cookieVid, [
            'expires' => time() + 86400 * 180,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    $readerKey = 'g_' . $cookieVid;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    $input = json_decode($raw ?: '', true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $action = $input['action'] ?? '';
    $endpoint = trim((string)($input['endpoint'] ?? ''));

    try {
        if ($action === 'mark_read') {
            $keys = $input['notification_keys'] ?? [];
            if (empty($keys)) {
                $current = WebPushService::getUserHeaderNotifications($customer, $endpoint, $readerKey, 20);
                $keys = array_column($current['notifications'], 'notification_key');
            }
            WebPushService::markHeaderNotificationsRead($readerKey, $keys);
            $updated = WebPushService::getUserHeaderNotifications($customer, $endpoint, $readerKey, 20);
            jsonResponse(true, 'Notifications marked as read.', [
                'notifications' => $updated['notifications'],
                'unread_count' => $updated['unread_count'],
                'is_logged_in' => $customer !== null
            ]);
        }

        http_response_code(400);
        jsonResponse(false, 'Invalid action.');
    } catch (Throwable $e) {
        http_response_code(500);
        jsonResponse(false, 'Unable to update notification status.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    jsonResponse(false, 'Method not allowed');
}

$endpoint = trim((string)($_GET['endpoint'] ?? ''));
$limit = min(30, max(1, (int)($_GET['limit'] ?? 15)));

try {
    $feed = WebPushService::getUserHeaderNotifications($customer, $endpoint, $readerKey, $limit);
    jsonResponse(true, 'Notifications loaded.', [
        'notifications' => $feed['notifications'],
        'unread_count' => $feed['unread_count'],
        'is_logged_in' => $customer !== null,
        'customer_name' => $customer['name'] ?? null
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    jsonResponse(false, 'Unable to load notifications.');
}
