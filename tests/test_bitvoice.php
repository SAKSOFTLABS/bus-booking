<?php
/**
 * Unit & Schema Verification Suite for Bitvoice WhatsApp Template Integration
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/notification.php';

$passed = 0;
$failed = 0;

function bvAssert($cond, $label) {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== 1. Bitvoice Schema Auto-Migration ===\n";
NotificationService::ensureWhatsAppSchema();
$db = getDB();
$cols = $db->query("SHOW COLUMNS FROM `settings` LIKE 'bitvoice_%'")->fetchAll(PDO::FETCH_COLUMN);
bvAssert(in_array('bitvoice_api_url', $cols, true), 'Column bitvoice_api_url exists');
bvAssert(in_array('bitvoice_api_key', $cols, true), 'Column bitvoice_api_key exists');
bvAssert(in_array('bitvoice_phone_prefix', $cols, true), 'Column bitvoice_phone_prefix exists');
bvAssert(in_array('bitvoice_templates_json', $cols, true), 'Column bitvoice_templates_json exists');

echo "\n=== 2. Phone Number Normalization ===\n";
bvAssert(NotificationService::formatPhoneForBitvoice('9207380791', '+91') === '+919207380791', '10-digit formats to +91');
bvAssert(NotificationService::formatPhoneForBitvoice('07907764288', '+91') === '+917907764288', '11-digit 0-prefixed formats to +91');
bvAssert(NotificationService::formatPhoneForBitvoice('9207380791', '91') === '919207380791', '10-digit formats to 91 prefix mode');
bvAssert(NotificationService::formatPhoneForBitvoice('+91 92073-80791', '91') === '919207380791', 'Strips symbols and applies 91 prefix');
bvAssert(NotificationService::formatPhoneForBitvoice('919207380791', '+91') === '+919207380791', '12-digit normalizes to +91');

echo "\n=== 3. Bitvoice Template Component Builder (Postman Examples #1-#4) ===\n";
// #1 Plain text template
$c1 = NotificationService::buildBitvoiceComponents(['header_type' => 'none', 'header_link' => '', 'params' => ''], []);
bvAssert($c1 === [], 'Plain text template produces empty components array');

// #2 Template with body params
$c2 = NotificationService::buildBitvoiceComponents([
    'header_type' => 'none',
    'header_link' => '',
    'params' => 'customer_name,trip_date,departure_time'
], [
    'customer_name' => 'Malavika',
    'trip_date' => '12/09/2025',
    'departure_time' => '10:30 AM'
]);
bvAssert(count($c2) === 1 && $c2[0]['type'] === 'body' && count($c2[0]['parameters']) === 3, 'Body parameters component count matches');
bvAssert($c2[0]['parameters'][0]['text'] === 'Malavika' && $c2[0]['parameters'][2]['text'] === '10:30 AM', 'Substitutes template variables in order');

// #3 Document header + body param
$c3 = NotificationService::buildBitvoiceComponents([
    'header_type' => 'document',
    'header_link' => '{ticket_url}',
    'params' => 'customer_name'
], [
    'ticket_url' => 'https://bus.mykshethra.com/ticket.php?ref=BK-123',
    'customer_name' => 'Devotee'
]);
bvAssert(count($c3) === 2 && $c3[0]['type'] === 'header' && $c3[0]['parameters'][0]['document']['link'] === 'https://bus.mykshethra.com/ticket.php?ref=BK-123', 'Builds document header link from placeholder');

// #4 Image header only
$c4 = NotificationService::buildBitvoiceComponents([
    'header_type' => 'image',
    'header_link' => 'https://bus.mykshethra.com/assets/images/pwa-icon-512.png',
    'params' => ''
], []);
bvAssert(count($c4) === 1 && $c4[0]['type'] === 'header' && $c4[0]['parameters'][0]['image']['link'] === 'https://bus.mykshethra.com/assets/images/pwa-icon-512.png', 'Builds image header component cleanly');

echo "\n=== 4. Default Template Config Integrity ===\n";
$defaults = NotificationService::getBitvoiceTemplatesConfig();
bvAssert(isset($defaults['otp_verification'], $defaults['booking_confirmed'], $defaults['booking_cancelled'], $defaults['admin_new_booking'], $defaults['occupancy_70_alert'], $defaults['admin_cancellation']), 'All 6 notification events present in Bitvoice config');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
