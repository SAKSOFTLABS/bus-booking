<?php
/**
 * Notification Service: SMS & WhatsApp Handler (Meta Cloud API + Bitvoice Template API)
 * Handles customer OTP, booking confirmations, cancellations, and 70% occupancy alerts.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';

class NotificationService {
    private static $waSchemaChecked = false;

    public const BITVOICE_DEFAULT_URL = 'https://nagarajakshetram.w4.bitvoice.in/api/send-template';

    /**
     * Auto-add Bitvoice WhatsApp columns on existing live databases safely
     */
    public static function ensureWhatsAppSchema() {
        if (self::$waSchemaChecked) {
            return;
        }
        self::$waSchemaChecked = true;

        try {
            $db = getDB();
            $cols = [
                'bitvoice_api_url' => "ALTER TABLE `settings` ADD COLUMN `bitvoice_api_url` VARCHAR(255) NULL DEFAULT 'https://nagarajakshetram.w4.bitvoice.in/api/send-template'",
                'bitvoice_api_key' => "ALTER TABLE `settings` ADD COLUMN `bitvoice_api_key` TEXT NULL",
                'bitvoice_phone_prefix' => "ALTER TABLE `settings` ADD COLUMN `bitvoice_phone_prefix` VARCHAR(10) NOT NULL DEFAULT '+91'",
                'bitvoice_templates_json' => "ALTER TABLE `settings` ADD COLUMN `bitvoice_templates_json` TEXT NULL"
            ];
            foreach ($cols as $col => $ddl) {
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = ?
                ");
                $stmt->execute([$col]);
                if ((int)$stmt->fetchColumn() === 0) {
                    $db->exec($ddl);
                }
            }
            // Replace leftover Postman doc sample URL with the actual Bitvoice instance URL
            $db->prepare("UPDATE `settings` SET `bitvoice_api_url` = ? WHERE id = 1 AND `bitvoice_api_url` = 'https://webhook7.n2080.cloud.bitvoice.in/api/send-template'")
               ->execute([self::BITVOICE_DEFAULT_URL]);
        } catch (Throwable $e) {
            error_log('WhatsApp schema auto-check skipped: ' . $e->getMessage());
        }
    }

    /**
     * Default Bitvoice template definitions keyed by event_type
     */
    public static function getDefaultBitvoiceTemplates() {
        return [
            'otp_verification' => [
                'label' => 'Customer OTP Verification',
                'enabled' => true,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'otp_code',
                'available_vars' => ['otp_code', 'phone']
            ],
            'booking_confirmed' => [
                'label' => 'Customer Booking Confirmation',
                'enabled' => true,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'customer_name,booking_ref,trip_date,pickup_name,departure_time,seats_count,total_amount',
                'available_vars' => ['customer_name', 'booking_ref', 'trip_date', 'departure_time', 'pickup_name', 'destination', 'seats_count', 'total_amount', 'bus_name', 'ticket_url']
            ],
            'booking_cancelled' => [
                'label' => 'Customer Booking Cancelled',
                'enabled' => true,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'customer_name,booking_ref,trip_date,reason',
                'available_vars' => ['customer_name', 'booking_ref', 'trip_date', 'reason', 'refund_text']
            ],
            'admin_new_booking' => [
                'label' => 'Admin New Booking Alert',
                'enabled' => false,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'booking_ref,customer_name,customer_phone,seats_count,total_amount,trip_date',
                'available_vars' => ['booking_ref', 'bus_name', 'trip_date', 'customer_name', 'customer_phone', 'seats_count', 'total_amount', 'trip_id']
            ],
            'occupancy_70_alert' => [
                'label' => 'Admin 70% Seat Occupancy Alert',
                'enabled' => false,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'trip_id,bus_name,occupancy_percent,booked_seats,total_capacity',
                'available_vars' => ['trip_id', 'bus_name', 'occupancy_percent', 'trip_date', 'departure_time', 'total_capacity', 'booked_seats', 'remaining_seats']
            ],
            'admin_cancellation' => [
                'label' => 'Admin Cancellation Alert',
                'enabled' => false,
                'template_name' => '',
                'language_code' => 'en',
                'header_type' => 'none',
                'header_link' => '',
                'params' => 'booking_ref,customer_name,seats_count,trip_date',
                'available_vars' => ['booking_ref', 'customer_name', 'customer_phone', 'seats_count', 'trip_id', 'trip_date']
            ]
        ];
    }

    /**
     * Parse saved Bitvoice template configuration merged cleanly with defaults
     */
    public static function getBitvoiceTemplatesConfig($settings = null) {
        if ($settings === null) {
            self::ensureWhatsAppSchema();
            $settings = getSystemSettings();
        }
        $defaults = self::getDefaultBitvoiceTemplates();
        $savedRaw = $settings['bitvoice_templates_json'] ?? '';
        $saved = is_string($savedRaw) && $savedRaw !== '' ? json_decode($savedRaw, true) : [];
        if (!is_array($saved)) {
            $saved = [];
        }

        foreach ($defaults as $eventKey => $def) {
            if (isset($saved[$eventKey]) && is_array($saved[$eventKey])) {
                $defaults[$eventKey]['enabled'] = !empty($saved[$eventKey]['enabled']);
                $defaults[$eventKey]['template_name'] = trim((string)($saved[$eventKey]['template_name'] ?? ''));
                $defaults[$eventKey]['language_code'] = trim((string)($saved[$eventKey]['language_code'] ?? 'en')) ?: 'en';
                $hdrType = $saved[$eventKey]['header_type'] ?? 'none';
                $defaults[$eventKey]['header_type'] = in_array($hdrType, ['none', 'image', 'document'], true) ? $hdrType : 'none';
                $defaults[$eventKey]['header_link'] = trim((string)($saved[$eventKey]['header_link'] ?? ''));
                if (array_key_exists('params', $saved[$eventKey])) {
                    $defaults[$eventKey]['params'] = trim((string)$saved[$eventKey]['params']);
                }
            }
        }
        return $defaults;
    }

    /**
     * Normalize Indian / international phone format for Bitvoice ('+91' or '91')
     */
    public static function formatPhoneForBitvoice($phone, $prefix = '+91') {
        $digits = preg_replace('/[^0-9]/', '', (string)$phone);
        if ($digits === '') {
            return '';
        }
        // Strip leading 0 on local Indian numbers like 07907764288
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        // If 10-digit Indian mobile number, attach configured prefix
        if (strlen($digits) === 10) {
            $cleanPrefix = ($prefix === '91') ? '91' : '+91';
            return $cleanPrefix . $digits;
        }
        // If already 91XXXXXXXXXX (12 digits), format to match +91 vs 91 preference
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return ($prefix === '91') ? $digits : ('+' . $digits);
        }
        return str_starts_with(trim((string)$phone), '+') ? ('+' . $digits) : $digits;
    }

    /**
     * Build Bitvoice template `components` payload from template config and event variables
     */
    public static function buildBitvoiceComponents($tplConfig, $vars = []) {
        $components = [];

        // Optional header media (image or document) matching Postman examples #3 and #4
        $headerType = $tplConfig['header_type'] ?? 'none';
        $headerLink = trim((string)($tplConfig['header_link'] ?? ''));
        if ($headerLink !== '' && !empty($vars)) {
            foreach ($vars as $k => $v) {
                $headerLink = str_replace('{' . $k . '}', (string)$v, $headerLink);
            }
        }
        if (in_array($headerType, ['image', 'document'], true) && $headerLink !== '') {
            $components[] = [
                'type' => 'header',
                'parameters' => [
                    [
                        'type' => $headerType,
                        $headerType => ['link' => $headerLink]
                    ]
                ]
            ];
        }

        // Ordered body parameters matching Postman example #2
        $paramsCsv = trim((string)($tplConfig['params'] ?? ''));
        if ($paramsCsv !== '') {
            $tokens = array_values(array_filter(array_map('trim', explode(',', $paramsCsv)), fn($t) => $t !== ''));
            if (!empty($tokens)) {
                $bodyParams = [];
                foreach ($tokens as $tok) {
                    $val = array_key_exists($tok, $vars) ? (string)$vars[$tok] : $tok;
                    // Meta/Bitvoice rejects newlines, tabs, or >4 consecutive spaces in body text params
                    $cleanVal = html_entity_decode($val, ENT_QUOTES, 'UTF-8');
                    $cleanVal = preg_replace('/[\r\n\t]+/', ' ', $cleanVal);
                    $cleanVal = trim((string)preg_replace('/\s{2,}/', ' ', $cleanVal));
                    if ($cleanVal === '') {
                        $cleanVal = '-';
                    }
                    $bodyParams[] = [
                        'type' => 'text',
                        'text' => $cleanVal
                    ];
                }
                $components[] = [
                    'type' => 'body',
                    'parameters' => $bodyParams
                ];
            }
        }

        return $components;
    }

    /**
     * Send or simulate an SMS message
     */
    public static function sendSMS($phone, $message, $eventType, $recipientType = 'customer') {
        $settings = getSystemSettings();
        $mode = $settings['notification_mode'] ?? 'simulation';
        $status = 'simulated';
        $responseData = null;

        if ($mode === 'api') {
            $provider = $settings['sms_provider'] ?? 'simulation';
            if ($provider === 'fast2sms' && !empty($settings['sms_api_key'])) {
                $status = self::sendFast2SMS($phone, $message, $settings['sms_api_key']);
            } elseif ($provider === 'twilio' && !empty($settings['sms_api_key'])) {
                $status = 'sent';
            } else {
                $status = 'simulated';
            }
        }

        self::logNotification($recipientType, $phone, 'sms', $eventType, $message, $status, $responseData);
        return [
            'success' => true,
            'channel' => 'sms',
            'phone' => $phone,
            'status' => $status,
            'message' => $message
        ];
    }

    /**
     * Send or simulate a WhatsApp message (Bitvoice Template API or Meta Cloud API)
     */
    public static function sendWhatsApp($phone, $message, $eventType, $recipientType = 'customer', $templateVars = []) {
        self::ensureWhatsAppSchema();
        $settings = getSystemSettings();
        $mode = $settings['notification_mode'] ?? 'simulation';
        $provider = $settings['whatsapp_provider'] ?? 'simulation';
        $status = 'simulated';
        $responseData = null;

        $isBitvoiceConfigured = ($provider === 'bitvoice');

        if ($mode === 'api' || $isBitvoiceConfigured) {
            if ($provider === 'bitvoice') {
                if (empty($settings['bitvoice_api_key'])) {
                    $status = 'simulated';
                    $responseData = ['note' => 'Skipped Bitvoice API: X-API-Key is empty in System Settings.'];
                } else {
                    $templates = self::getBitvoiceTemplatesConfig($settings);
                    $tplCfg = $templates[$eventType] ?? null;

                    if ($tplCfg && !empty($tplCfg['enabled']) && !empty($tplCfg['template_name'])) {
                        $formattedPhone = self::formatPhoneForBitvoice($phone, $settings['bitvoice_phone_prefix'] ?? '+91');
                        $components = self::buildBitvoiceComponents($tplCfg, $templateVars);
                        $apiUrl = trim((string)($settings['bitvoice_api_url'] ?? '')) ?: self::BITVOICE_DEFAULT_URL;

                        $res = self::sendBitvoiceTemplate(
                            $formattedPhone,
                            $tplCfg['template_name'],
                            $tplCfg['language_code'] ?? 'en',
                            $components,
                            $apiUrl,
                            $settings['bitvoice_api_key']
                        );
                        $status = $res['status'];
                        $responseData = $res;
                    } else {
                        $status = 'simulated';
                        $responseData = ['note' => "Bitvoice template for event '{$eventType}' is disabled or missing template_name."];
                    }
                }
            } elseif ($provider === 'meta_api' && !empty($settings['whatsapp_api_token']) && !empty($settings['whatsapp_phone_number_id'])) {
                $res = self::sendMetaWhatsApp($phone, $message, $settings['whatsapp_api_token'], $settings['whatsapp_phone_number_id']);
                $status = $res['status'];
                $responseData = $res['response'] ?? null;
            } else {
                $responseData = ['note' => "WhatsApp provider is set to '{$provider}' in System Settings."];
            }
        } elseif ($provider !== 'simulation') {
            $responseData = ['note' => 'Skipped live API: Notification Engine Mode is set to Simulation in System Settings.'];
        }

        self::logNotification($recipientType, $phone, 'whatsapp', $eventType, $message, $status, $responseData);
        return [
            'success' => ($status !== 'failed'),
            'channel' => 'whatsapp',
            'phone' => $phone,
            'status' => $status,
            'message' => $message,
            'response' => $responseData
        ];
    }

    /**
     * Dispatch both SMS and WhatsApp notification
     */
    public static function sendBoth($phone, $message, $eventType, $recipientType = 'customer', $templateVars = []) {
        $smsResult = self::sendSMS($phone, $message, $eventType, $recipientType);
        $waResult = self::sendWhatsApp($phone, $message, $eventType, $recipientType, $templateVars);
        return [
            'sms' => $smsResult,
            'whatsapp' => $waResult
        ];
    }

    /**
     * Notify Customer of OTP Code
     */
    public static function notifyCustomerOTP($phone, $otpCode, $type = 'login') {
        $appName = APP_NAME;
        $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'bus.mykshethra.com'));
        $msg = "Your {$appName} verification code is: {$otpCode}. Valid for 10 minutes. Please do not share this code with anyone.\n\n@{$host} #{$otpCode}";
        return self::sendBoth($phone, $msg, 'otp_verification', 'customer', [
            'otp_code' => (string)$otpCode,
            'phone' => (string)$phone
        ]);
    }

    /**
     * Notify Customer upon successful booking confirmation
     */
    public static function notifyCustomerBookingConfirmed($booking) {
        $settings = getSystemSettings();
        $appName = APP_NAME;
        $dest = $settings['destination_name'] ?? 'Fixed Destination';
        $dateFormatted = formatDate($booking['trip_date']);
        $depTime = formatTime($booking['departure_time']);
        $pickup = $booking['pickup_name'] ?? 'Selected Pickup Point';
        $seats = $booking['seats_count'];
        $amount = formatCurrency($booking['total_amount']);
        $ref = $booking['booking_ref'];
        $busName = $booking['bus_name'] ?? $appName;
        $ticketUrl = BASE_URL . '/ticket.php?ref=' . urlencode($ref);

        $msg = "🎉 {$appName} Booking Confirmed!\n"
             . "Ref: {$ref}\n"
             . "Trip Date: {$dateFormatted}\n"
             . "Pickup: {$pickup} (Bus Departs: {$depTime})\n"
             . "Destination: {$dest}\n"
             . "Seats: {$seats} | Amount Paid: {$amount}\n"
             . "Have a safe journey! Show this SMS/WhatsApp to the bus crew.";

        return self::sendBoth($booking['customer_phone'], $msg, 'booking_confirmed', 'customer', [
            'customer_name' => (string)($booking['customer_name'] ?? 'Devotee'),
            'booking_ref' => (string)$ref,
            'trip_date' => (string)$dateFormatted,
            'departure_time' => (string)$depTime,
            'pickup_name' => (string)$pickup,
            'destination' => (string)$dest,
            'seats_count' => (string)$seats,
            'total_amount' => (string)$amount,
            'bus_name' => (string)$busName,
            'ticket_url' => (string)$ticketUrl
        ]);
    }

    /**
     * Notify Administrator upon new booking and payment
     */
    public static function notifyAdminNewBooking($booking) {
        $settings = getSystemSettings();
        $adminPhone = $settings['admin_alert_phone'] ?? '+919876543210';
        $appName = APP_NAME;
        $ref = $booking['booking_ref'];
        $busName = $booking['bus_name'] ?? 'Bus';
        $dateFormatted = formatDate($booking['trip_date']);
        $customer = $booking['customer_name'] . ' (' . $booking['customer_phone'] . ')';
        $seats = $booking['seats_count'];
        $amount = formatCurrency($booking['total_amount']);

        $msg = "🔔 [{$appName} - New Booking Alert]\n"
             . "Booking Ref: {$ref}\n"
             . "Bus: {$busName} on {$dateFormatted}\n"
             . "Passenger: {$customer}\n"
             . "Seats Booked: {$seats}\n"
             . "Amount: {$amount} (Payment: PAID)\n"
             . "Trip ID: #{$booking['trip_id']}";

        return self::sendBoth($adminPhone, $msg, 'admin_new_booking', 'admin', [
            'booking_ref' => (string)$ref,
            'bus_name' => (string)$busName,
            'trip_date' => (string)$dateFormatted,
            'customer_name' => (string)($booking['customer_name'] ?? ''),
            'customer_phone' => (string)($booking['customer_phone'] ?? ''),
            'seats_count' => (string)$seats,
            'total_amount' => (string)$amount,
            'trip_id' => (string)$booking['trip_id']
        ]);
    }

    /**
     * 70% Occupancy Alert Logic
     * Formula: Occupancy Percentage = (Total Booked Seats ÷ Total Bus Capacity) × 100
     * Triggered when occupancy reaches or exceeds 70%.
     * Prevents repeated alerts using trip.occupancy_alert_sent flag.
     */
    public static function checkAndTriggerOccupancyAlert($tripId) {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT t.*, b.name as bus_name, b.registration_number
            FROM `trips` t
            JOIN `buses` b ON t.bus_id = b.id
            WHERE t.id = ?
        ");
        $stmt->execute([$tripId]);
        $trip = $stmt->fetch();

        if (!$trip) return false;

        $capacity = (int)$trip['total_capacity'];
        $booked = (int)$trip['booked_seats'];
        if ($capacity <= 0) return false;

        $occupancyPercent = calculateOccupancy($booked, $capacity);
        $settings = getSystemSettings();
        $threshold = (float)($settings['occupancy_threshold'] ?? 70.0);

        // Check if threshold reached and alert hasn't been sent yet
        if ($occupancyPercent >= $threshold && (int)$trip['occupancy_alert_sent'] === 0) {
            $adminPhone = $settings['admin_alert_phone'] ?? '+919876543210';
            $remaining = $capacity - $booked;
            $dateFormatted = formatDate($trip['trip_date']);
            $depTime = formatTime($trip['departure_time']);

            $msg = "🚨 [70% SEAT OCCUPANCY ALERT - " . APP_NAME . "]\n"
                 . "Trip #{$trip['id']} has reached {$occupancyPercent}% occupancy!\n"
                 . "Bus: {$trip['bus_name']} ({$trip['registration_number']})\n"
                 . "Date: {$dateFormatted} at {$depTime}\n"
                 . "Total Capacity: {$capacity} seats\n"
                 . "Booked Seats: {$booked} seats\n"
                 . "Remaining Seats: {$remaining} seats\n"
                 . "Please arrange a backup bus or plan capacity if required.";

            // Send to Admin via SMS and WhatsApp
            self::sendBoth($adminPhone, $msg, 'occupancy_70_alert', 'admin', [
                'trip_id' => (string)$trip['id'],
                'bus_name' => (string)$trip['bus_name'],
                'occupancy_percent' => $occupancyPercent . '%',
                'trip_date' => (string)$dateFormatted,
                'departure_time' => (string)$depTime,
                'total_capacity' => (string)$capacity,
                'booked_seats' => (string)$booked,
                'remaining_seats' => (string)$remaining
            ]);

            // Mark alert as sent to prevent repeated alerts
            $updateStmt = $db->prepare("UPDATE `trips` SET `occupancy_alert_sent` = 1 WHERE `id` = ?");
            $updateStmt->execute([$tripId]);

            return true;
        }

        return false;
    }

    /**
     * Notify Customer & Admin on cancellation
     */
    public static function notifyBookingCancelled($booking, $reason = '') {
        $settings = getSystemSettings();
        $appName = APP_NAME;
        $ref = $booking['booking_ref'];
        $dateFormatted = formatDate($booking['trip_date']);
        $refundText = ($booking['payment_status'] === 'refunded') ? 'Your refund has been initiated.' : 'Refund is subject to terms.';
        $cleanReason = $reason ?: 'Cancelled by user/admin';

        $customerMsg = "⚠️ [{$appName}] Your booking {$ref} has been CANCELLED.\n"
                     . "Trip Date: " . $dateFormatted . "\n"
                     . "Reason: " . $cleanReason . "\n"
                     . $refundText;
        self::sendBoth($booking['customer_phone'], $customerMsg, 'booking_cancelled', 'customer', [
            'customer_name' => (string)($booking['customer_name'] ?? 'Devotee'),
            'booking_ref' => (string)$ref,
            'trip_date' => (string)$dateFormatted,
            'reason' => (string)$cleanReason,
            'refund_text' => (string)$refundText
        ]);

        $adminPhone = $settings['admin_alert_phone'] ?? '+919876543210';
        $adminMsg = "⚠️ [{$appName} - Cancellation Alert]\n"
                  . "Booking {$ref} was cancelled.\n"
                  . "Passenger: {$booking['customer_name']} ({$booking['customer_phone']})\n"
                  . "Seats Released: {$booking['seats_count']}\n"
                  . "Trip: #{$booking['trip_id']} (" . $dateFormatted . ")";
        self::sendBoth($adminPhone, $adminMsg, 'admin_cancellation', 'admin', [
            'booking_ref' => (string)$ref,
            'customer_name' => (string)($booking['customer_name'] ?? ''),
            'customer_phone' => (string)($booking['customer_phone'] ?? ''),
            'seats_count' => (string)$booking['seats_count'],
            'trip_id' => (string)$booking['trip_id'],
            'trip_date' => (string)$dateFormatted
        ]);
    }

    /**
     * Log notification to database for audit and dashboard monitoring
     */
    public static function logNotification($recipientType, $phone, $channel, $eventType, $message, $status, $responseData = null) {
        try {
            $db = getDB();
            $stmt = $db->prepare("
                INSERT INTO `notification_logs` 
                (`recipient_type`, `recipient_phone`, `channel`, `event_type`, `message`, `status`, `response_data`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $respJson = $responseData ? json_encode($responseData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
            $stmt->execute([$recipientType, $phone, $channel, $eventType, $message, $status, $respJson]);
        } catch (Exception $e) {
            error_log("Failed to log notification: " . $e->getMessage());
        }
    }

    /**
     * Bitvoice WhatsApp Template API Integration
     * Endpoint: POST /api/send-template | Header: X-API-Key: <key>
     */
    public static function sendBitvoiceTemplate($phone, $templateName, $languageCode, $components, $apiUrl, $apiKey) {
        $payload = [
            'phone' => (string)$phone,
            'template_name' => trim((string)$templateName),
            'language_code' => trim((string)$languageCode) ?: 'en',
            'components' => is_array($components) ? array_values($components) : []
        ];

        $ch = curl_init($apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-API-Key: ' . trim((string)$apiKey),
            'Content-Type: application/json',
            'Accept: application/json'
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);

        $rawResponse = curl_exec($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            return [
                'success' => false,
                'status' => 'failed',
                'http_status' => 0,
                'error' => $curlErr,
                'payload' => $payload
            ];
        }

        $decoded = json_decode((string)$rawResponse, true);
        $wamid = $decoded['data']['messages'][0]['id'] ?? null;
        $isAccepted = ($httpStatus >= 200 && $httpStatus < 300)
            && is_array($decoded)
            && (($decoded['status'] ?? '') === 'success' || !empty($wamid));

        return [
            'success' => $isAccepted,
            'status' => $isAccepted ? 'sent' : 'failed',
            'http_status' => $httpStatus,
            'wamid' => $wamid,
            'response' => $decoded ?: $rawResponse,
            'payload' => $payload
        ];
    }

    /**
     * Fast2SMS Integration (when API key provided)
     */
    private static function sendFast2SMS($phone, $message, $apiKey) {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($cleanPhone) > 10) {
            $cleanPhone = substr($cleanPhone, -10);
        }
        $fields = [
            "message" => $message,
            "language" => "english",
            "route" => "q",
            "numbers" => $cleanPhone
        ];
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://www.fast2sms.com/dev/bulkV2");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "authorization: " . $apiKey,
            "content-type: application/json"
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $response = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        return ($err || empty($response)) ? 'failed' : 'sent';
    }

    /**
     * Meta Cloud API for WhatsApp
     */
    private static function sendMetaWhatsApp($phone, $message, $token, $phoneNumberId) {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $cleanPhone,
            "type" => "text",
            "text" => ["body" => $message]
        ];
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://graph.facebook.com/v18.0/{$phoneNumberId}/messages");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer " . $token,
            "Content-Type: application/json"
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $response = curl_exec($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ok = (!$err && !empty($response) && $httpStatus >= 200 && $httpStatus < 300);
        return [
            'status' => $ok ? 'sent' : 'failed',
            'response' => json_decode((string)$response, true) ?: $response
        ];
    }
}
