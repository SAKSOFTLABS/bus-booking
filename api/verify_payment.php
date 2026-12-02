<?php
/**
 * API: Verify Payment & Confirm Booking
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/payment.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, 'Invalid request method');
}

$bookingId = (int)($_POST['booking_id'] ?? 0);
$razorpayOrderId = trim((string)($_POST['razorpay_order_id'] ?? ''));
$razorpayPaymentId = trim((string)($_POST['razorpay_payment_id'] ?? ''));
$razorpaySignature = trim((string)($_POST['razorpay_signature'] ?? ''));
$transactionRef = cleanInput($_POST['transaction_ref'] ?? ($razorpayPaymentId ?: $razorpayOrderId));
$status = cleanInput($_POST['status'] ?? 'success'); // success or failed
$paymentMethod = cleanInput($_POST['payment_method'] ?? (!empty($razorpayOrderId) ? 'razorpay' : 'card'));
$rawResponse = $_POST['raw_response'] ?? [
    'method' => $paymentMethod,
    'razorpay_order_id' => $razorpayOrderId ?: null,
    'razorpay_payment_id' => $razorpayPaymentId ?: null,
    'error' => $_POST['error_description'] ?? null,
    'timestamp' => time()
];

if (!$bookingId || (empty($transactionRef) && empty($razorpayOrderId))) {
    jsonResponse(false, 'Booking ID and transaction reference are required');
}

$razorpayData = null;
if (!empty($razorpayOrderId) || !empty($razorpayPaymentId) || !empty($razorpaySignature)) {
    $razorpayData = [
        'razorpay_order_id' => $razorpayOrderId,
        'razorpay_payment_id' => $razorpayPaymentId,
        'razorpay_signature' => $razorpaySignature
    ];
}

$confirmResult = PaymentGateway::verifyAndConfirmBooking($bookingId, $transactionRef, $status, $rawResponse, $razorpayData);

if ($confirmResult['success']) {
    $booking = $confirmResult['booking'];
    jsonResponse(true, 'Payment verified and booking confirmed successfully!', [
        'booking_ref' => $booking['booking_ref'],
        'booking_id' => $booking['id'],
        'redirect_url' => BASE_URL . '/booking-success.php?ref=' . urlencode($booking['booking_ref'])
    ]);
} else {
    jsonResponse(false, $confirmResult['message'] ?? 'Payment verification failed');
}
