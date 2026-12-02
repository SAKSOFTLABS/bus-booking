<?php
/**
 * Payment Gateway Handler: Razorpay & Built-in Sandbox Simulator
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/notification.php';

class PaymentGateway {

    /**
     * Create an Order on Razorpay API (required for live Razorpay Checkout & signature verification)
     */
    private static function createRazorpayOrder($amountPaise, $currency, $receipt, $keyId, $keySecret, $notes = []) {
        if (!function_exists('curl_init')) {
            throw new Exception('PHP cURL extension is required for live Razorpay payments.');
        }

        $payload = [
            'amount' => (int)$amountPaise,
            'currency' => strtoupper($currency),
            'receipt' => $receipt,
            'notes' => $notes
        ];

        $ch = curl_init('https://api.razorpay.com/v1/orders');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_USERPWD, $keyId . ':' . $keySecret);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        $response = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErr) {
            throw new Exception('Unable to connect to Razorpay: ' . $curlErr);
        }

        $decoded = json_decode((string)$response, true);
        if ($httpCode < 200 || $httpCode >= 300 || empty($decoded['id'])) {
            $errMsg = $decoded['error']['description'] ?? 'Invalid response from Razorpay Orders API (HTTP ' . $httpCode . ')';
            throw new Exception('Razorpay Error: ' . $errMsg);
        }

        return $decoded;
    }

    /**
     * Create a payment order/session for a booking
     */
    public static function initiatePayment($bookingId, $amount, $currency = 'INR') {
        $db = getDB();
        $settings = getSystemSettings();
        $mode = $settings['payment_gateway_mode'] ?? 'sandbox';

        $txRef = 'TXN-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $amountPaise = (int)round(((float)$amount) * 100);

        if ($mode === 'live') {
            $keyId = trim(html_entity_decode((string)($settings['razorpay_key_id'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $keySecret = trim(html_entity_decode((string)($settings['razorpay_key_secret'] ?? ''), ENT_QUOTES, 'UTF-8'));

            if (empty($keyId) || empty($keySecret) || $keyId === 'rzp_test_sampleKey123') {
                throw new Exception('Razorpay Live Key ID and Key Secret must be configured in Admin Settings.');
            }

            $rzpOrder = self::createRazorpayOrder(
                $amountPaise,
                $currency,
                $txRef,
                $keyId,
                $keySecret,
                ['booking_id' => (string)$bookingId]
            );

            $razorpayOrderId = $rzpOrder['id'];

            $stmt = $db->prepare("
                INSERT INTO `payments` (`booking_id`, `transaction_ref`, `amount`, `gateway`, `status`, `gateway_response`, `created_at`)
                VALUES (?, ?, ?, 'razorpay', 'initiated', ?, NOW())
            ");
            $stmt->execute([$bookingId, $razorpayOrderId, $amount, json_encode($rzpOrder)]);
            $paymentId = $db->lastInsertId();

            return [
                'payment_id' => $paymentId,
                'transaction_ref' => $razorpayOrderId,
                'razorpay_order_id' => $razorpayOrderId,
                'amount' => $amount,
                'amount_paise' => $amountPaise,
                'currency' => $currency,
                'mode' => 'live',
                'razorpay_key_id' => $keyId
            ];
        }

        // Sandbox simulator mode
        $stmt = $db->prepare("
            INSERT INTO `payments` (`booking_id`, `transaction_ref`, `amount`, `gateway`, `status`, `created_at`)
            VALUES (?, ?, ?, 'razorpay_simulator', 'initiated', NOW())
        ");
        $stmt->execute([$bookingId, $txRef, $amount]);
        $paymentId = $db->lastInsertId();

        return [
            'payment_id' => $paymentId,
            'transaction_ref' => $txRef,
            'razorpay_order_id' => null,
            'amount' => $amount,
            'amount_paise' => $amountPaise,
            'currency' => $currency,
            'mode' => 'sandbox',
            'razorpay_key_id' => $settings['razorpay_key_id'] ?? 'rzp_test_sampleKey123'
        ];
    }

    /**
     * Verify payment status and complete booking confirmation
     */
    public static function verifyAndConfirmBooking($bookingId, $transactionRef, $gatewayStatus = 'success', $rawResponse = [], $razorpayData = null) {
        $db = getDB();
        $settings = getSystemSettings();
        $mode = $settings['payment_gateway_mode'] ?? 'sandbox';

        try {
            $db->beginTransaction();

            // Lock booking row
            $stmt = $db->prepare("SELECT * FROM `bookings` WHERE id = ? FOR UPDATE");
            $stmt->execute([$bookingId]);
            $booking = $stmt->fetch();

            if (!$booking) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Booking not found'];
            }

            if ($booking['payment_status'] === 'paid') {
                $db->rollBack();
                return ['success' => true, 'message' => 'Booking already confirmed', 'booking' => $booking];
            }

            $rzpOrderId = trim((string)($razorpayData['razorpay_order_id'] ?? ''));
            $rzpPaymentId = trim((string)($razorpayData['razorpay_payment_id'] ?? ''));
            $rzpSignature = trim((string)($razorpayData['razorpay_signature'] ?? ''));

            // Lookup matching payment record
            $lookupRef = !empty($rzpOrderId) ? $rzpOrderId : $transactionRef;
            $stmtPayLookup = $db->prepare("SELECT * FROM `payments` WHERE `booking_id` = ? AND `transaction_ref` = ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $stmtPayLookup->execute([$bookingId, $lookupRef]);
            $paymentRow = $stmtPayLookup->fetch();

            $finalTxRef = !empty($rzpPaymentId) ? $rzpPaymentId : $transactionRef;
            $paymentMethod = ($mode === 'live' || !empty($rzpOrderId)) ? 'razorpay' : 'online';

            if ($gatewayStatus !== 'success') {
                // Payment failed
                $stmt = $db->prepare("
                    UPDATE `bookings` 
                    SET `payment_status` = 'failed', `booking_status` = 'cancelled', `transaction_ref` = ?, `payment_method` = ? 
                    WHERE id = ?
                ");
                $stmt->execute([$finalTxRef, $paymentMethod, $bookingId]);

                if ($paymentRow) {
                    $stmtPay = $db->prepare("
                        UPDATE `payments` 
                        SET `status` = 'failed', `gateway_response` = ? 
                        WHERE `id` = ?
                    ");
                    $stmtPay->execute([json_encode($rawResponse), $paymentRow['id']]);
                }

                $db->commit();
                return ['success' => false, 'message' => 'Payment failed or declined'];
            }

            // Enforce cryptographic Razorpay signature check when in live mode
            if ($mode === 'live') {
                if (empty($rzpOrderId) || empty($rzpPaymentId) || empty($rzpSignature)) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Missing Razorpay payment verification parameters'];
                }

                if (!$paymentRow) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Razorpay order record does not match this booking'];
                }

                if (!self::verifyRazorpaySignature($rzpOrderId, $rzpPaymentId, $rzpSignature)) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Razorpay payment signature verification failed'];
                }
            }

            // Check trip capacity before confirming
            $stmtTrip = $db->prepare("SELECT * FROM `trips` WHERE id = ? FOR UPDATE");
            $stmtTrip->execute([$booking['trip_id']]);
            $trip = $stmtTrip->fetch();

            if (!$trip) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Trip not found'];
            }

            $availableSeats = $trip['total_capacity'] - $trip['booked_seats'];
            if ($availableSeats < $booking['seats_count']) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Sorry, insufficient seats available for this trip!'];
            }

            // 1. Update Booking status to PAID & CONFIRMED
            $stmtBook = $db->prepare("
                UPDATE `bookings` 
                SET `payment_status` = 'paid', `booking_status` = 'confirmed', `transaction_ref` = ?, `payment_method` = ?, `updated_at` = NOW() 
                WHERE id = ?
            ");
            $stmtBook->execute([$finalTxRef, $paymentMethod, $bookingId]);

            // 2. Update Payment record
            if ($paymentRow) {
                $stmtPay = $db->prepare("
                    UPDATE `payments` 
                    SET `status` = 'success', `transaction_ref` = ?, `gateway_response` = ? 
                    WHERE `id` = ?
                ");
                $stmtPay->execute([$finalTxRef, json_encode($rawResponse), $paymentRow['id']]);
            }

            // 3. Atomically update Trip booked_seats
            $newBookedSeats = $trip['booked_seats'] + $booking['seats_count'];
            $stmtUpdateTrip = $db->prepare("UPDATE `trips` SET `booked_seats` = ? WHERE id = ?");
            $stmtUpdateTrip->execute([$newBookedSeats, $trip['id']]);

            $db->commit();

            // Fetch detailed booking for notifications
            $stmtDetails = $db->prepare("
                SELECT b.*, t.trip_date, t.departure_time, t.total_capacity, bs.name as bus_name, bs.registration_number, p.name as pickup_name
                FROM `bookings` b
                JOIN `trips` t ON b.trip_id = t.id
                JOIN `buses` bs ON t.bus_id = bs.id
                JOIN `pickup_points` p ON b.pickup_point_id = p.id
                WHERE b.id = ?
            ");
            $stmtDetails->execute([$bookingId]);
            $fullBooking = $stmtDetails->fetch();

            // Trigger Notifications
            NotificationService::notifyCustomerBookingConfirmed($fullBooking);
            NotificationService::notifyAdminNewBooking($fullBooking);

            // Trigger 70% Occupancy Check & Alert
            NotificationService::checkAndTriggerOccupancyAlert($trip['id']);

            return [
                'success' => true,
                'message' => 'Booking successfully confirmed!',
                'booking' => $fullBooking
            ];

        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'message' => 'Payment confirmation error: ' . $e->getMessage()];
        }
    }

    /**
     * Verify Razorpay Webhook or Signature
     */
    public static function verifyRazorpaySignature($orderId, $paymentId, $signature) {
        $settings = getSystemSettings();
        $secret = trim(html_entity_decode((string)($settings['razorpay_key_secret'] ?? ''), ENT_QUOTES, 'UTF-8'));
        if (empty($secret)) {
            return false;
        }
        $expectedSignature = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
        return hash_equals($expectedSignature, $signature);
    }
}
