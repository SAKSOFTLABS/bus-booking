<?php
/**
 * API: Get Public VAPID Key & Push Configuration Status
 * Security: NEVER exposes vapid_private_key or push_cron_token.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/webpush.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    jsonResponse(false, 'Method not allowed');
}

try {
    $vapid = WebPushService::getVapidConfig();
    $customer = AuthService::getCustomer();

    jsonResponse(true, 'Push configuration loaded.', [
        'vapid_public_key' => $vapid['publicKey'],
        'is_configured' => $vapid['isConfigured'],
        'is_logged_in' => $customer !== null,
        'customer_id' => $customer ? (int)$customer['id'] : null,
        'base_url' => BASE_URL
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    jsonResponse(false, 'Unable to load Web Push configuration.');
}
