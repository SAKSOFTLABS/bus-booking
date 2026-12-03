<?php
/**
 * API: Save or Refresh Browser Push Subscription
 * Supports both guest visitors and authenticated My Kshethra Yathra devotees.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/webpush.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    jsonResponse(false, 'Method not allowed');
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

$sub = isset($input['subscription']) && is_array($input['subscription']) ? $input['subscription'] : $input;
$endpoint = trim((string)($sub['endpoint'] ?? ''));
$p256dh = trim((string)($sub['keys']['p256dh'] ?? ($sub['p256dh'] ?? ($input['p256dh_key'] ?? ''))));
$auth = trim((string)($sub['keys']['auth'] ?? ($sub['auth'] ?? ($input['auth_key'] ?? ''))));

$customer = AuthService::getCustomer();
$userId = $customer ? (int)$customer['id'] : null;
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

try {
    $res = WebPushService::saveSubscription($endpoint, $p256dh, $auth, $userId, $userAgent);
    if (!$res['success']) {
        http_response_code(400);
        jsonResponse(false, $res['message'] ?? 'Invalid push subscription.');
    }

    jsonResponse(true, 'Notifications enabled successfully.', [
        'subscription_id' => $res['subscription_id'],
        'updated' => $res['updated'],
        'is_registered' => $userId !== null
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    jsonResponse(false, 'Failed to save push subscription.');
}
