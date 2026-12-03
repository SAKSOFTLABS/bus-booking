<?php
/**
 * API: Track Notification Click-Throughs (from Service Worker or safe redirect)
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/webpush.php';

$raw = file_get_contents('php://input');
$json = json_decode($raw ?: '', true);
if (!is_array($json)) {
    $json = [];
}

$nid = (int)($json['notification_id'] ?? ($_POST['notification_id'] ?? ($_GET['nid'] ?? 0)));
$sidRaw = $json['subscription_id'] ?? ($_POST['subscription_id'] ?? ($_GET['sid'] ?? null));
$sid = ($sidRaw !== null && (int)$sidRaw > 0) ? (int)$sidRaw : null;

if ($nid > 0) {
    try {
        WebPushService::recordClick($nid, $sid);
    } catch (Throwable $e) {
        // Non-blocking analytics call; do not break user navigation
    }
}

$redirect = $_GET['redirect'] ?? '';
if ($redirect !== '') {
    $safeUrl = sanitizeTargetUrl($redirect, 'index.php');
    if (!preg_match('#^https?://#i', $safeUrl) && !str_starts_with($safeUrl, '/')) {
        $safeUrl = BASE_URL . '/' . ltrim($safeUrl, '/');
    }
    header('Location: ' . $safeUrl);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
jsonResponse(true, 'Recorded');
