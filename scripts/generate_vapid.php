<?php
/**
 * CLI Utility: Generate VAPID Keypair for Web Push
 * Usage: php scripts/generate_vapid.php [--save]
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/webpush.php';

$keys = WebPushService::generateVapidKeys();

echo "=== GENERATED VAPID KEYS (P-256) ===\n";
echo "VAPID_PUBLIC_KEY=" . $keys['publicKey'] . "\n";
echo "VAPID_PRIVATE_KEY=" . $keys['privateKey'] . "\n";
echo "VAPID_SUBJECT=mailto:admin@bus.mykshethra.com\n\n";

if (in_array('--save', $argv ?? [], true)) {
    WebPushService::ensureSchema();
    $db = getDB();
    $db->prepare("UPDATE `settings` SET `vapid_public_key` = ?, `vapid_private_key` = ? WHERE id = 1")
       ->execute([$keys['publicKey'], $keys['privateKey']]);
    echo "Saved directly into `settings` table (id = 1).\n";
} else {
    echo "Tip: Run with --save to store in the database, or set them as server environment variables.\n";
}
