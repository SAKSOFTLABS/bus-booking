<?php
/**
 * Administrator System Settings
 * Gateway Credentials, Notification Providers, Thresholds, and Security
 */

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../includes/notification.php';

NotificationService::ensureWhatsAppSchema();
$db = getDB();
$csrfToken = getCsrfToken();

// Handle Save Settings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'save_general') {
        $threshold = (float)($_POST['occupancy_threshold'] ?? 70.0);
        $adminPhone = cleanInput($_POST['admin_alert_phone'] ?? '');
        $adminEmail = cleanInput($_POST['admin_alert_email'] ?? '');
        $currencySymbol = cleanInput($_POST['currency_symbol'] ?? '₹');
        $currencyCode = cleanInput($_POST['currency_code'] ?? 'INR');

        $stmt = $db->prepare("
            UPDATE `settings` 
            SET `occupancy_threshold` = ?, `admin_alert_phone` = ?, `admin_alert_email` = ?, 
                `currency_symbol` = ?, `currency_code` = ?
            WHERE id = 1
        ");
        $stmt->execute([$threshold, $adminPhone, $adminEmail, $currencySymbol, $currencyCode]);
        setFlash('success', 'General settings and occupancy threshold updated successfully!');
        header('Location: ' . BASE_URL . '/admin/settings.php');
        exit;
    } elseif ($action === 'save_gateway') {
        $mode = cleanInput($_POST['payment_gateway_mode'] ?? 'sandbox');
        $keyId = trim((string)($_POST['razorpay_key_id'] ?? ''));
        $keySecret = trim((string)($_POST['razorpay_key_secret'] ?? ''));

        $stmt = $db->prepare("
            UPDATE `settings` 
            SET `payment_gateway_mode` = ?, `razorpay_key_id` = ?, `razorpay_key_secret` = ? 
            WHERE id = 1
        ");
        $stmt->execute([$mode, $keyId, $keySecret]);
        setFlash('success', 'Payment gateway configuration updated successfully!');
        header('Location: ' . BASE_URL . '/admin/settings.php');
        exit;
    } elseif ($action === 'save_notifications') {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            setFlash('error', 'Security verification failed. Please refresh and try again.');
            header('Location: ' . BASE_URL . '/admin/settings.php');
            exit;
        }
        $mode = cleanInput($_POST['notification_mode'] ?? 'simulation');
        $smsProv = cleanInput($_POST['sms_provider'] ?? 'simulation');
        $smsKey = trim((string)($_POST['sms_api_key'] ?? ''));
        $smsSender = cleanInput($_POST['sms_sender_id'] ?? 'BUSTRV');
        $waProv = cleanInput($_POST['whatsapp_provider'] ?? 'simulation');
        $waToken = trim((string)($_POST['whatsapp_api_token'] ?? ''));
        $waPhoneId = cleanInput($_POST['whatsapp_phone_number_id'] ?? '');

        $bvUrl = trim((string)($_POST['bitvoice_api_url'] ?? ''));
        if ($bvUrl === '' || !preg_match('#^https://#i', $bvUrl)) {
            $bvUrl = NotificationService::BITVOICE_DEFAULT_URL;
        }
        $bvKey = trim((string)($_POST['bitvoice_api_key'] ?? ''), " \t\n\r\0\x0B\"'");
        $bvPrefix = (($_POST['bitvoice_phone_prefix'] ?? '+91') === '91') ? '91' : '+91';

        $tplPost = $_POST['bv_tpl'] ?? [];
        $tplDefs = NotificationService::getDefaultBitvoiceTemplates();
        $tplSave = [];
        foreach ($tplDefs as $evKey => $def) {
            $rowIn = is_array($tplPost[$evKey] ?? null) ? $tplPost[$evKey] : [];
            $hdrType = $rowIn['header_type'] ?? 'none';
            $tplSave[$evKey] = [
                'enabled' => !empty($rowIn['enabled']),
                'template_name' => trim((string)($rowIn['template_name'] ?? '')),
                'language_code' => trim((string)($rowIn['language_code'] ?? 'en')) ?: 'en',
                'header_type' => in_array($hdrType, ['none', 'image', 'document'], true) ? $hdrType : 'none',
                'header_link' => trim((string)($rowIn['header_link'] ?? '')),
                'params' => trim((string)($rowIn['params'] ?? ''))
            ];
        }
        $tplJson = json_encode($tplSave, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $stmt = $db->prepare("
            UPDATE `settings` 
            SET `notification_mode` = ?, `sms_provider` = ?, `sms_api_key` = ?, `sms_sender_id` = ?,
                `whatsapp_provider` = ?, `whatsapp_api_token` = ?, `whatsapp_phone_number_id` = ?,
                `bitvoice_api_url` = ?, `bitvoice_api_key` = ?, `bitvoice_phone_prefix` = ?, `bitvoice_templates_json` = ?
            WHERE id = 1
        ");
        $stmt->execute([$mode, $smsProv, $smsKey, $smsSender, $waProv, $waToken, $waPhoneId, $bvUrl, $bvKey, $bvPrefix, $tplJson]);
        $modeLabel = ($mode === 'api') ? 'LIVE API' : 'SIMULATION';
        setFlash('success', "Messaging settings saved! Active Mode: {$modeLabel} | WhatsApp Provider: {$waProv}");
        header('Location: ' . BASE_URL . '/admin/settings.php');
        exit;
    } elseif ($action === 'test_bitvoice') {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            setFlash('error', 'Security verification failed. Please refresh and try again.');
            header('Location: ' . BASE_URL . '/admin/settings.php');
            exit;
        }
        $curSettings = getSystemSettings();
        $testPhone = trim((string)($_POST['test_phone'] ?? ''));
        $testTpl = trim((string)($_POST['test_template_name'] ?? ''));
        $testLang = trim((string)($_POST['test_language_code'] ?? 'en')) ?: 'en';
        $testParamsCsv = trim((string)($_POST['test_params'] ?? ''));
        $testHdrType = $_POST['test_header_type'] ?? 'none';
        $testHdrLink = trim((string)($_POST['test_header_link'] ?? ''));

        $bvUrl = trim((string)($curSettings['bitvoice_api_url'] ?? '')) ?: NotificationService::BITVOICE_DEFAULT_URL;
        $bvKey = trim((string)($curSettings['bitvoice_api_key'] ?? ''));

        if ($bvKey === '') {
            setFlash('error', 'Please save your Bitvoice X-API-Key first before running a live test.');
        } elseif ($testPhone === '' || $testTpl === '') {
            setFlash('error', 'Test Phone Number and Approved Template Name are required.');
        } else {
            $formattedPhone = NotificationService::formatPhoneForBitvoice($testPhone, $curSettings['bitvoice_phone_prefix'] ?? '+91');
            $components = [];
            if (in_array($testHdrType, ['image', 'document'], true) && $testHdrLink !== '') {
                $components[] = [
                    'type' => 'header',
                    'parameters' => [
                        ['type' => $testHdrType, $testHdrType => ['link' => $testHdrLink]]
                    ]
                ];
            }
            if ($testParamsCsv !== '') {
                $vals = array_map('trim', explode(',', $testParamsCsv));
                $bodyParams = array_map(fn($v) => ['type' => 'text', 'text' => $v], $vals);
                $components[] = ['type' => 'body', 'parameters' => $bodyParams];
            }

            $res = NotificationService::sendBitvoiceTemplate($formattedPhone, $testTpl, $testLang, $components, $bvUrl, $bvKey);
            NotificationService::logNotification('admin', $formattedPhone, 'whatsapp', 'bitvoice_manual_test', "Test template '{$testTpl}' to {$formattedPhone}", $res['status'], $res);

            if ($res['success']) {
                $wamidText = !empty($res['wamid']) ? " (Message ID: {$res['wamid']})" : '';
                setFlash('success', "Bitvoice WhatsApp template '{$testTpl}' sent to {$formattedPhone}! HTTP {$res['http_status']}{$wamidText}");
            } else {
                $keyMask = strlen($bvKey) > 8 ? (substr($bvKey, 0, 4) . '...' . substr($bvKey, -4)) : '***';
                $errDetail = is_string($res['response'] ?? null) ? $res['response'] : json_encode($res['response'] ?? ($res['error'] ?? 'Unknown error'));
                setFlash('error', "Bitvoice test failed (HTTP {$res['http_status']}) on {$bvUrl} [Key {$keyMask}, " . strlen($bvKey) . " chars]: {$errDetail}");
            }
        }
        header('Location: ' . BASE_URL . '/admin/settings.php');
        exit;
    } elseif ($action === 'change_password') {
        $currentPass = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        $adminId = $admin['id'];
        $stmt = $db->prepare("SELECT password_hash FROM `admins` WHERE id = ?");
        $stmt->execute([$adminId]);
        $row = $stmt->fetch();

        if ($row && password_verify($currentPass, $row['password_hash'])) {
            if (strlen($newPass) >= 6 && $newPass === $confirmPass) {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $db->prepare("UPDATE `admins` SET `password_hash` = ? WHERE id = ?")->execute([$hash, $adminId]);
                setFlash('success', 'Administrator password updated successfully!');
            } else {
                setFlash('error', 'New password must be at least 6 characters and match the confirmation.');
            }
        } else {
            setFlash('error', 'Current password was incorrect.');
        }
        header('Location: ' . BASE_URL . '/admin/settings.php');
        exit;
    }
}

$settings = getSystemSettings();
$bvTemplates = NotificationService::getBitvoiceTemplatesConfig($settings);
$currentWaProvider = $settings['whatsapp_provider'] ?? 'simulation';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h3 class="fw-extrabold text-navy mb-1">System & Gateway Settings</h3>
        <p class="text-muted small mb-0">Configure online payment gateways, SMS/WhatsApp APIs, occupancy alert thresholds, and security.</p>
    </div>
</div>

<div class="row g-4">
    <!-- General Settings & Occupancy Threshold -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                <h5 class="fw-bold mb-0"><i class="bi bi-bell-fill text-danger me-2"></i> Occupancy Alert & Admin Contacts</h5>
                <p class="text-muted small mb-0">Configure alert threshold and admin recipient phone for 70% alerts.</p>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="save_general">

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Seat Occupancy Alert Threshold (%)</label>
                        <div class="input-group">
                            <input type="number" step="1" name="occupancy_threshold" class="form-control" value="<?= htmlspecialchars($settings['occupancy_threshold']) ?>" min="10" max="100" required>
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-text small">Standard project rule is 70%. When total booked seats reach or cross this percentage, automated SMS/WhatsApp alerts will fire to the admin.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Admin Alert Mobile Number <span class="text-danger">*</span></label>
                        <input type="tel" name="admin_alert_phone" class="form-control" value="<?= htmlspecialchars($settings['admin_alert_phone']) ?>" required placeholder="+919876543210">
                        <div class="form-text small">Recipient phone for occupancy alerts and new booking notices.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Admin Alert Email</label>
                        <input type="email" name="admin_alert_email" class="form-control" value="<?= htmlspecialchars($settings['admin_alert_email']) ?>" placeholder="admin@busbooking.local">
                    </div>

                    <div class="row g-2 mb-4">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Currency Symbol</label>
                            <input type="text" name="currency_symbol" class="form-control" value="<?= htmlspecialchars($settings['currency_symbol']) ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Currency Code</label>
                            <input type="text" name="currency_code" class="form-control" value="<?= htmlspecialchars($settings['currency_code']) ?>" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold">Save General Settings</button>
                </form>
            </div>
        </div>

        <!-- Security / Password Change -->
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                <h5 class="fw-bold mb-0"><i class="bi bi-shield-lock-fill text-primary me-2"></i> Admin Security</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="change_password">

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Current Password</label>
                        <input type="password" name="current_password" class="form-control" required>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">New Password</label>
                            <input type="password" name="new_password" class="form-control" required minlength="6">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Confirm Password</label>
                            <input type="password" name="confirm_password" class="form-control" required minlength="6">
                        </div>
                    </div>

                    <button type="submit" class="btn btn-outline-dark rounded-pill px-4 fw-bold">Update Password</button>
                </form>
            </div>
        </div>
    </div>

    <!-- Payment Gateway & Notification Providers -->
    <div class="col-lg-6">
        <!-- Payment Gateway -->
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                <h5 class="fw-bold mb-0"><i class="bi bi-credit-card-2-front-fill text-success me-2"></i> Online Payment Gateway</h5>
                <p class="text-muted small mb-0">Switch between Sandbox Simulator and Live Razorpay integration.</p>
            </div>
            <div class="card-body p-4">
                <form method="POST">
                    <input type="hidden" name="action" value="save_gateway">

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Gateway Mode</label>
                        <select name="payment_gateway_mode" class="form-select">
                            <option value="sandbox" <?= ($settings['payment_gateway_mode'] === 'sandbox') ? 'selected' : '' ?>>Interactive Sandbox Simulator (Built-in Mock Modal)</option>
                            <option value="live" <?= ($settings['payment_gateway_mode'] === 'live') ? 'selected' : '' ?>>Razorpay Checkout (Uses Key ID & Secret below)</option>
                        </select>
                        <?php if (($settings['payment_gateway_mode'] ?? 'sandbox') !== 'live' && str_starts_with((string)($settings['razorpay_key_id'] ?? ''), 'rzp_live_')): ?>
                            <div class="alert alert-warning py-2 px-3 small mt-2 mb-0">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i> You have a <strong>Live Razorpay Key</strong> entered, but Gateway Mode is still set to <strong>Sandbox Simulator</strong>. Switch Gateway Mode to <strong>Razorpay Checkout</strong> and save to go live.
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Razorpay Key ID</label>
                        <input type="text" name="razorpay_key_id" class="form-control font-monospace" value="<?= htmlspecialchars($settings['razorpay_key_id'] ?? '') ?>" placeholder="rzp_test_...">
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-bold">Razorpay Key Secret</label>
                        <input type="password" name="razorpay_key_secret" class="form-control font-monospace" value="<?= htmlspecialchars($settings['razorpay_key_secret'] ?? '') ?>" placeholder="••••••••••••••">
                    </div>

                    <button type="submit" class="btn btn-success rounded-pill px-4 fw-bold">Save Gateway Credentials</button>
                </form>
            </div>
        </div>

        <!-- SMS & WhatsApp Configuration -->
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                <h5 class="fw-bold mb-0"><i class="bi bi-chat-dots-fill text-info me-2"></i> SMS & WhatsApp Messaging Engine</h5>
                <p class="text-muted small mb-0">Simulation mode logs all messages safely to the database for testing without paid SMS charges.</p>
            </div>
            <div class="card-body p-4">
                <?php
                    $isLiveMode = (($settings['notification_mode'] ?? 'simulation') === 'api');
                    $hasBvKey = !empty($settings['bitvoice_api_key']);
                    $bcTpl = $bvTemplates['booking_confirmed'] ?? [];
                    $bcReady = !empty($bcTpl['enabled']) && !empty($bcTpl['template_name']);
                ?>
                <div class="p-2 px-3 rounded-3 mb-3 border d-flex flex-wrap gap-2 align-items-center small <?= $isLiveMode ? 'bg-success-subtle border-success-subtle' : 'bg-light' ?>">
                    <span class="fw-bold text-dark">Saved Status:</span>
                    <span class="badge <?= $isLiveMode ? 'bg-success' : 'bg-secondary' ?>">Mode: <?= $isLiveMode ? 'LIVE API' : 'SIMULATION' ?></span>
                    <span class="badge bg-light text-dark border">WhatsApp: <?= htmlspecialchars($currentWaProvider) ?></span>
                    <span class="badge <?= $hasBvKey ? 'bg-info text-dark' : 'bg-danger' ?>">Key: <?= $hasBvKey ? 'Set' : 'Missing' ?></span>
                    <span class="badge <?= $bcReady ? 'bg-primary' : 'bg-warning text-dark' ?>">booking_confirmed: <?= $bcReady ? htmlspecialchars($bcTpl['template_name']) : 'Not Set' ?></span>
                </div>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_notifications">

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Notification Engine Mode</label>
                        <div class="input-group">
                            <select name="notification_mode" class="form-select">
                                <option value="simulation" <?= ($settings['notification_mode'] === 'simulation') ? 'selected' : '' ?>>Simulation & Audit Logging (Free & Zero Setup)</option>
                                <option value="api" <?= ($settings['notification_mode'] === 'api') ? 'selected' : '' ?>>Live Cloud Provider APIs (Fast2SMS / Bitvoice / Meta WhatsApp)</option>
                            </select>
                            <button type="submit" class="btn btn-info text-white fw-bold px-3">Save</button>
                        </div>
                        <?php if (($settings['notification_mode'] ?? 'simulation') !== 'api' && $currentWaProvider === 'bitvoice'): ?>
                            <div class="alert alert-warning py-2 px-3 small mt-2 mb-0">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                <strong>Database currently shows Simulation Mode:</strong> Select <strong>Live Cloud Provider APIs</strong> above and click <strong>Save</strong> right next to it (confirm the top green badge flips to <code>Mode: LIVE API</code>).
                            </div>
                        <?php endif; ?>
                    </div>

                    <h6 class="fw-bold text-navy mt-4 mb-2">SMS Configuration</h6>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">SMS Provider</label>
                            <select name="sms_provider" class="form-select form-select-sm">
                                <option value="simulation" <?= ($settings['sms_provider'] === 'simulation') ? 'selected' : '' ?>>Simulation Mode</option>
                                <option value="fast2sms" <?= ($settings['sms_provider'] === 'fast2sms') ? 'selected' : '' ?>>Fast2SMS</option>
                                <option value="twilio" <?= ($settings['sms_provider'] === 'twilio') ? 'selected' : '' ?>>Twilio SMS</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">SMS Sender ID</label>
                            <input type="text" name="sms_sender_id" class="form-control form-control-sm" value="<?= htmlspecialchars($settings['sms_sender_id'] ?? 'BUSTRV') ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">SMS API Key</label>
                        <input type="password" name="sms_api_key" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($settings['sms_api_key'] ?? '') ?>">
                    </div>

                    <h6 class="fw-bold text-navy mt-4 mb-2">WhatsApp Configuration</h6>
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">WhatsApp Provider</label>
                            <select name="whatsapp_provider" id="waProviderSelect" class="form-select form-select-sm">
                                <option value="simulation" <?= ($currentWaProvider === 'simulation') ? 'selected' : '' ?>>Simulation Mode</option>
                                <option value="bitvoice" <?= ($currentWaProvider === 'bitvoice') ? 'selected' : '' ?>>Bitvoice WhatsApp Template API</option>
                                <option value="meta_api" <?= ($currentWaProvider === 'meta_api') ? 'selected' : '' ?>>Meta Cloud API</option>
                                <option value="twilio_whatsapp" <?= ($currentWaProvider === 'twilio_whatsapp') ? 'selected' : '' ?>>Twilio WhatsApp</option>
                            </select>
                        </div>
                        <div class="col-md-6 meta-wa-fields <?= ($currentWaProvider === 'meta_api') ? '' : 'd-none' ?>">
                            <label class="form-label small fw-bold">Meta Phone Number ID</label>
                            <input type="text" name="whatsapp_phone_number_id" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($settings['whatsapp_phone_number_id'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="mb-3 meta-wa-fields <?= ($currentWaProvider === 'meta_api') ? '' : 'd-none' ?>">
                        <label class="form-label small fw-bold">Meta Bearer Token</label>
                        <input type="password" name="whatsapp_api_token" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($settings['whatsapp_api_token'] ?? '') ?>">
                    </div>

                    <!-- Bitvoice WhatsApp Template API Settings -->
                    <div id="bitvoiceConfigBox" class="p-3 rounded-4 border bg-light mb-4 <?= ($currentWaProvider === 'bitvoice') ? '' : 'd-none' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-1">
                            <span class="fw-bold small text-dark"><i class="bi bi-whatsapp text-success me-1"></i>Bitvoice API Credentials &amp; Templates</span>
                            <span class="badge bg-info-subtle text-dark border">Rate limit: 30 req / 60s</span>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Bitvoice API Endpoint URL</label>
                            <input type="url" name="bitvoice_api_url" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($settings['bitvoice_api_url'] ?? NotificationService::BITVOICE_DEFAULT_URL) ?>" placeholder="https://nagarajakshetram.w4.bitvoice.in/api/send-template">
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-md-8">
                                <label class="form-label small fw-bold mb-1">X-API-Key Header Value</label>
                                <div class="input-group input-group-sm">
                                    <input type="password" id="bvApiKeyInput" name="bitvoice_api_key" class="form-control font-monospace" autocomplete="new-password" data-lpignore="true" value="<?= htmlspecialchars($settings['bitvoice_api_key'] ?? '') ?>" placeholder="Enter your Bitvoice X-API-Key">
                                    <button type="button" class="btn btn-outline-secondary" id="toggleBvKeyBtn" title="Show/Hide Key"><i class="bi bi-eye"></i></button>
                                </div>
                                <div class="form-text" style="font-size: 0.7rem;">Ensure your key is active in your Bitvoice dashboard and your Endpoint URL matches your Bitvoice instance.</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">10-Digit Prefix</label>
                                <select name="bitvoice_phone_prefix" class="form-select form-select-sm">
                                    <option value="+91" <?= (($settings['bitvoice_phone_prefix'] ?? '+91') === '+91') ? 'selected' : '' ?>>+91 (e.g. +919207380791)</option>
                                    <option value="91" <?= (($settings['bitvoice_phone_prefix'] ?? '+91') === '91') ? 'selected' : '' ?>>91 (e.g. 919207380791)</option>
                                </select>
                            </div>
                        </div>

                        <div class="small fw-bold text-dark mb-2 border-top pt-2">Event-to-Template Mappings</div>
                        <div class="d-flex flex-column gap-2">
                            <?php foreach ($bvTemplates as $evKey => $tpl): ?>
                            <div class="p-2 rounded-3 bg-white border">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold small text-dark"><?= htmlspecialchars($tpl['label']) ?></span>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" name="bv_tpl[<?= $evKey ?>][enabled]" value="1" id="bvEn_<?= $evKey ?>" <?= !empty($tpl['enabled']) ? 'checked' : '' ?>>
                                        <label class="form-check-label small" for="bvEn_<?= $evKey ?>">Active</label>
                                    </div>
                                </div>
                                <div class="row g-2 mb-1">
                                    <div class="col-sm-6">
                                        <label class="text-muted mb-0" style="font-size: 0.68rem;">Template Name</label>
                                        <input type="text" name="bv_tpl[<?= $evKey ?>][template_name]" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($tpl['template_name']) ?>" placeholder="e.g. bus_booking">
                                    </div>
                                    <div class="col-sm-3">
                                        <label class="text-muted mb-0" style="font-size: 0.68rem;">Language</label>
                                        <input type="text" name="bv_tpl[<?= $evKey ?>][language_code]" class="form-control form-control-sm" value="<?= htmlspecialchars($tpl['language_code']) ?>" placeholder="en / en_US">
                                    </div>
                                    <div class="col-sm-3">
                                        <label class="text-muted mb-0" style="font-size: 0.68rem;">Header Type</label>
                                        <select name="bv_tpl[<?= $evKey ?>][header_type]" class="form-select form-select-sm">
                                            <option value="none" <?= ($tpl['header_type'] === 'none') ? 'selected' : '' ?>>No Header</option>
                                            <option value="image" <?= ($tpl['header_type'] === 'image') ? 'selected' : '' ?>>Image Header</option>
                                            <option value="document" <?= ($tpl['header_type'] === 'document') ? 'selected' : '' ?>>PDF Header</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="row g-2">
                                    <div class="col-sm-7">
                                        <label class="text-muted mb-0" style="font-size: 0.68rem;">Body Params ({{1}}, {{2}}...)</label>
                                        <input type="text" name="bv_tpl[<?= $evKey ?>][params]" class="form-control form-control-sm font-monospace" value="<?= htmlspecialchars($tpl['params']) ?>" placeholder="Leave blank if no {{1}} variables">
                                    </div>
                                    <div class="col-sm-5">
                                        <label class="text-muted mb-0" style="font-size: 0.68rem;">Header URL (if Image/PDF)</label>
                                        <input type="text" name="bv_tpl[<?= $evKey ?>][header_link]" class="form-control form-control-sm" value="<?= htmlspecialchars($tpl['header_link']) ?>" placeholder="Optional media URL">
                                    </div>
                                </div>
                                <div class="text-muted mt-1" style="font-size: 0.68rem;">
                                    Tokens: <?= implode(', ', array_map(fn($v) => '<code>' . htmlspecialchars($v) . '</code>', $tpl['available_vars'])) ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-info text-white rounded-pill px-4 fw-bold">Save Messaging Settings</button>
                </form>

                <!-- Live Bitvoice Template Tester -->
                <div class="mt-4 pt-3 border-top">
                    <h6 class="fw-bold text-dark mb-2"><i class="bi bi-send-check-fill text-success me-1"></i>Send Test Bitvoice Template</h6>
                    <form method="POST" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="test_bitvoice">
                        <div class="col-sm-4">
                            <input type="text" name="test_phone" class="form-control form-control-sm" placeholder="Test Mobile (10-digit or +91...)" required>
                        </div>
                        <div class="col-sm-5">
                            <input type="text" name="test_template_name" class="form-control form-control-sm font-monospace" placeholder="Approved template_name" required>
                        </div>
                        <div class="col-sm-3">
                            <input type="text" name="test_language_code" class="form-control form-control-sm" value="en" placeholder="en / en_US">
                        </div>
                        <div class="col-sm-6">
                            <input type="text" name="test_params" class="form-control form-control-sm" placeholder="Body params comma-separated (optional)">
                        </div>
                        <div class="col-sm-3">
                            <select name="test_header_type" class="form-select form-select-sm">
                                <option value="none">No Media Header</option>
                                <option value="image">Image Header</option>
                                <option value="document">Document Header</option>
                            </select>
                        </div>
                        <div class="col-sm-3 d-grid">
                            <button type="submit" class="btn btn-sm btn-success rounded-pill fw-bold">Test API</button>
                        </div>
                        <div class="col-12">
                            <input type="text" name="test_header_link" class="form-control form-control-sm" placeholder="Optional header image/document HTTPS link">
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const waSelect = document.getElementById('waProviderSelect');
    const bvBox = document.getElementById('bitvoiceConfigBox');
    const metaFields = document.querySelectorAll('.meta-wa-fields');
    if (waSelect) {
        waSelect.addEventListener('change', function () {
            const val = this.value;
            if (bvBox) bvBox.classList.toggle('d-none', val !== 'bitvoice');
            metaFields.forEach(el => el.classList.toggle('d-none', val !== 'meta_api'));
        });
    }
    const toggleBvKeyBtn = document.getElementById('toggleBvKeyBtn');
    const bvKeyInput = document.getElementById('bvApiKeyInput');
    if (toggleBvKeyBtn && bvKeyInput) {
        toggleBvKeyBtn.addEventListener('click', function () {
            const isPwd = bvKeyInput.type === 'password';
            bvKeyInput.type = isPwd ? 'text' : 'password';
            this.innerHTML = isPwd ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
