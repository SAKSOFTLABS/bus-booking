<?php
/**
 * API: Unsubscribe / Deactivate Browser Push Subscription
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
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

$endpoint = trim((string)($input['endpoint'] ?? ''));
if ($endpoint === '') {
    http_response_code(400);
    jsonResponse(false, 'Subscription endpoint is required.');
}

try {
    $deactivated = WebPushService::deactivateSubscriptionByEndpoint($endpoint);
    jsonResponse(true, 'Subscription updated.', ['deactivated' => $deactivated]);
} catch (Throwable $e) {
    http_response_code(500);
    jsonResponse(false, 'Unable to update subscription.');
}
