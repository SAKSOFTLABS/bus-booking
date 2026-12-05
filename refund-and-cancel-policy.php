<?php
/**
 * Refund and Cancel Policy - NAGARAJA KHETRA TRUST (My Kshethra Yathra)
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/header.php';
?>

<div class="container my-4 my-md-5">
    <div class="row justify-content-center">
        <div class="col-lg-10 col-xl-9">
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-header border-0 text-white p-4 p-md-5" style="background: linear-gradient(135deg, #881337 0%, #6b0f2b 100%);">
                    <span class="badge bg-warning text-dark fw-bold mb-2">Booking &amp; Refund Terms</span>
                    <h1 class="h3 fw-bold mb-1">Refund and Cancel Policy</h1>
                    <p class="text-white-50 small mb-0">
                        NAGARAJA KHETRA TRUST &bull; <a href="<?= BASE_URL ?>/index.php" class="text-warning text-decoration-none">bus.mykshethra.com</a>
                    </p>
                </div>

                <div class="card-body p-4 p-md-5 bg-white d-flex flex-column gap-4" style="line-height: 1.7;">
                    <section>
                        <h5 class="fw-bold mb-2" style="color: #881337;">1. Return Policy</h5>
                        <p class="text-secondary mb-2">
                            Customers may cancel the trip within 7 days.
                        </p>
                        <p class="text-secondary mb-0">
                            <strong>Return Request:</strong> Contact us at Phone: <a href="tel:9074237070" class="text-dark text-decoration-none fw-semibold">9074237070</a>, Email: <a href="mailto:support@mykshethra.com" class="text-dark text-decoration-none fw-semibold">support@mykshethra.com</a> to initiate the cancel process. Provide your order number, and the reason for the cancel.
                        </p>
                    </section>

                    <section>
                        <h5 class="fw-bold mb-2" style="color: #881337;">2. How to Cancel</h5>
                        <p class="text-secondary mb-0">
                            <strong>Cancel Instructions:</strong> After notifying us, we will provide you with cancel instructions.
                        </p>
                    </section>

                    <section>
                        <h5 class="fw-bold mb-2" style="color: #881337;">3. Refund Policy</h5>
                        <p class="text-secondary mb-2">
                            The refunded amount would be credited to the customer&rsquo;s bank account within 3 to 6 days.
                        </p>
                        <ul class="text-secondary mb-0 d-flex flex-column gap-2">
                            <li><strong>Processing Time:</strong> We will process your refund and it will be credited to the original payment method within 7&ndash;15 business days.</li>
                            <li><strong>Refund Method:</strong> Refunds will be issued to the original payment method used for the purchase. Please note that it may take additional time for the refund to reflect in your account, depending on your bank or payment provider.</li>
                        </ul>
                    </section>

                    <section class="p-3 p-md-4 rounded-4 border" style="background: #fdf2f5; border-color: #f2c6d4 !important;">
                        <h5 class="fw-bold mb-2" style="color: #881337;">4. Contact Us</h5>
                        <p class="text-secondary small mb-3">
                            For any questions or concerns regarding returns and refunds, please contact us at:
                        </p>
                        <div class="d-flex flex-column gap-1 small mb-3">
                            <div><i class="bi bi-telephone-fill text-danger me-2"></i><strong>Phone:</strong> <a href="tel:9074237070" class="text-dark text-decoration-none fw-semibold">9074237070</a></div>
                            <div><i class="bi bi-envelope-fill text-danger me-2"></i><strong>Email:</strong> <a href="mailto:support@mykshethra.com" class="text-dark text-decoration-none fw-semibold">support@mykshethra.com</a></div>
                        </div>
                        <p class="text-muted small mb-0 fw-semibold">
                            Thank you for shopping with NAGARAJA KHETRA TRUST. We are committed to providing you with high-quality excellent customer service.
                        </p>
                    </section>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
