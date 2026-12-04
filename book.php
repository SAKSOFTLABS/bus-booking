<?php
/**
 * Customer Seat Selection & Devotee Names Booking Page
 * BookMyShow Workflow: Number of Seats -> Names of Travellers -> Mobile Number -> OTP -> Payment
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

$tripId = (int)($_GET['trip_id'] ?? 0);
if (!$tripId) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$db = getDB();
$settings = getSystemSettings();
$customer = AuthService::getCustomer();

// Fetch Trip & Bus Details
$stmt = $db->prepare("
    SELECT t.*, b.name as bus_name, b.registration_number, b.bus_type, b.image_url, b.rating, b.amenities
    FROM `trips` t
    JOIN `buses` b ON t.bus_id = b.id
    WHERE t.id = ? AND t.status = 'scheduled' AND b.is_active = 1
");
$stmt->execute([$tripId]);
$trip = $stmt->fetch();

if (!$trip) {
    die("Selected trip is not available or has been cancelled.");
}

$remainingSeats = max(0, $trip['total_capacity'] - $trip['booked_seats']);
if ($remainingSeats <= 0) {
    die("Sorry, this trip is completely full.");
}

// Fetch pickup points scheduled specifically for this trip
$pickupStmt = $db->prepare("
    SELECT p.*, tpp.pickup_time
    FROM `trip_pickup_points` tpp
    JOIN `pickup_points` p ON tpp.pickup_point_id = p.id
    WHERE tpp.trip_id = ? AND p.is_active = 1
    ORDER BY p.display_order ASC, p.id ASC
");
$pickupStmt->execute([$tripId]);
$pickupPoints = $pickupStmt->fetchAll();

// Fallback only if the trip has zero mapped pickup points at all
if (empty($pickupPoints)) {
    $pickupPoints = $db->query("
        SELECT p.*, NULL as pickup_time
        FROM `pickup_points` p
        WHERE p.is_active = 1
        ORDER BY p.display_order ASC, p.id ASC
    ")->fetchAll();
}

$busImg = !empty($trip['image_url']) ? $trip['image_url'] : 'https://images.unsplash.com/photo-1544620347-c4fd4a3d5957?auto=format&fit=crop&w=800&q=80';
$maxPickableSeats = min(10, $remainingSeats);
$initialSeats = max(1, min($maxPickableSeats, (int)($_GET['seats'] ?? 1)));

// Auto-select pickup point if only 1 stop is scheduled for this trip, or if passed in query param
$requestedPickupId = (int)($_GET['pickup_id'] ?? 0);
$selectedPickupId = 0;
$selectedPickupName = 'Select boarding stop';

if (count($pickupPoints) === 1) {
    $selectedPickupId = (int)$pickupPoints[0]['id'];
    $selectedPickupName = $pickupPoints[0]['name'];
} elseif ($requestedPickupId > 0) {
    foreach ($pickupPoints as $pt) {
        if ((int)$pt['id'] === $requestedPickupId) {
            $selectedPickupId = (int)$pt['id'];
            $selectedPickupName = $pt['name'];
            break;
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Booking Process Header -->
<div class="py-3 bg-maroon text-white border-bottom border-warning">
    <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <span class="badge bg-warning text-dark fw-bold mb-1">BookMyShow Style Yatra Booking</span>
            <h4 class="fw-bold mb-0 text-white">
                <?= htmlspecialchars($trip['bus_name']) ?>
                <span class="fs-6 fw-normal text-warning ms-1">(<?= htmlspecialchars($trip['registration_number']) ?>)</span>
            </h4>
            <div class="small text-white-50 mt-1">
                <i class="bi bi-calendar-event me-1 text-warning"></i> <?= formatDate($trip['trip_date']) ?> at <?= formatTime($trip['departure_time']) ?> • 
                <i class="bi bi-geo-alt-fill me-1 text-warning"></i> <?= htmlspecialchars($settings['destination_name']) ?>
            </div>
        </div>

        <div class="text-md-end text-start">
            <span class="badge bg-success-subtle text-success border border-success px-3 py-2 fs-6">
                <?= $remainingSeats ?> Seats Available
            </span>
            <div class="small text-white-50 mt-1">Fare: <strong><?= formatCurrency($trip['rate_per_seat']) ?></strong> / seat</div>
        </div>
    </div>
</div>

<div class="container my-5">
    <form id="bookMyShowForm" novalidate>
        <input type="hidden" id="bmsTripId" value="<?= $trip['id'] ?>">
        <input type="hidden" id="bmsRatePerSeat" value="<?= $trip['rate_per_seat'] ?>">
        <input type="hidden" id="bmsAvailableSeats" value="<?= $remainingSeats ?>">

        <div class="row g-4">
            <!-- Main Form Column -->
            <div class="col-lg-8">

                <!-- STEP 1: SELECT NUMBER OF SEATS (BookMyShow Style Buttons) -->
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                        <span class="badge bg-danger text-white mb-1">Step 1</span>
                        <h5 class="fw-bold mb-0 text-navy">How Many Devotees / Seats?</h5>
                        <p class="text-muted small mb-0">Select the number of seats required for your pilgrimage journey.</p>
                    </div>

                    <div class="card-body p-4">
                        <div class="bms-seat-picker" id="seatPickerContainer">
                            <?php for ($s = 1; $s <= $maxPickableSeats; $s++): ?>
                                <button type="button" class="bms-seat-num-btn <?= ($s === $initialSeats) ? 'active' : '' ?>" data-seats="<?= $s ?>">
                                    <?= $s ?>
                                </button>
                            <?php endfor; ?>
                        </div>
                        <input type="hidden" id="selectedSeatsCount" name="seats_count" value="<?= $initialSeats ?>">
                        <div class="form-text small">
                            <i class="bi bi-info-circle me-1"></i> You can book up to <?= $maxPickableSeats ?> seats at a time.
                        </div>
                    </div>
                </div>

                <!-- STEP 2: SELECT PICKUP POINT -->
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                        <span class="badge bg-danger text-white mb-1">Step 2</span>
                        <h5 class="fw-bold mb-0 text-navy">Boarding / Pickup Point</h5>
                        <p class="text-muted small mb-0">Choose where all travelling devotees will board the bus.</p>
                    </div>

                    <div class="card-body p-4">
                        <label class="form-label small fw-bold">Select Boarding Stop <span class="text-danger">*</span></label>
                        <select class="form-select form-select-lg" id="pickupPointSelect" name="pickup_point_id" required>
                            <?php if (count($pickupPoints) !== 1): ?>
                                <option value="">-- Choose nearest pickup stop --</option>
                            <?php endif; ?>
                            <?php foreach ($pickupPoints as $p): ?>
                                <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name']) ?>" <?= ($selectedPickupId === (int)$p['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['name']) ?> 
                                    <?= !empty($p['landmark']) ? '('.htmlspecialchars($p['landmark']).')' : '' ?>
                                    <?= !empty($p['pickup_time']) ? '— Departs: '.formatTime($p['pickup_time']) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (count($pickupPoints) === 1): ?>
                            <div class="small text-success fw-semibold mt-2">
                                <i class="bi bi-check-circle-fill me-1"></i> Single scheduled boarding stop auto-selected for this trip.
                            </div>
                        <?php endif; ?>
                        <div class="form-text small mt-2">
                            <i class="bi bi-bus-front me-1 text-danger"></i> Bus departs to <?= htmlspecialchars($settings['destination_name']) ?> after collecting passengers at each stop.
                        </div>
                    </div>
                </div>

                <!-- STEP 3: NAMES OF TRAVELLING PERSONS (Dynamically Generated) -->
                <div class="card border-0 shadow-sm rounded-4 mb-4">
                    <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                        <span class="badge bg-danger text-white mb-1">Step 3</span>
                        <h5 class="fw-bold mb-0 text-navy">Names of Travelling Devotees</h5>
                        <p class="text-muted small mb-0">Please enter the full name of each travelling person for the official temple boarding pass.</p>
                    </div>

                    <div class="card-body p-4">
                        <div id="travellersContainer" class="d-flex flex-column gap-3">
                            <!-- Populated dynamically by JavaScript -->
                            <div class="traveller-row">
                                <label class="form-label small fw-bold">Devotee 1 Name (Primary Passenger) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light"><i class="bi bi-person-fill"></i></span>
                                    <input type="text" class="form-control traveller-name-input" name="passenger_names[]" placeholder="Full name of devotee 1" value="<?= htmlspecialchars($customer['name'] ?? '') ?>" required>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Hidden verified customer state (Step 4 opens as popup on Proceed to payment if not verified) -->
                <input type="hidden" id="verifiedCustomerPhone" value="<?= htmlspecialchars($customer['phone'] ?? '') ?>">
                <input type="hidden" id="otpVerifiedFlag" value="<?= $customer ? '1' : '0' ?>">

                <!-- DESKTOP SUBMIT BUTTON (Hidden on mobile; shown after Yatra Summary on mobile) -->
                <div class="d-none d-lg-block text-end">
                    <button type="submit" class="btn btn-devotional btn-lg rounded-pill px-5 py-3 fw-bold shadow btn-proceed-payment" id="btnSubmitYatraBooking">
                        <i class="bi bi-shield-lock-fill me-2"></i> Proceed to payment
                    </button>
                </div>
            </div>

        <!-- Right Column: Booking Breakdown Summary Card -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-4 sticky-lg-top bg-white" style="top: 85px;">
                <div class="card-header bg-maroon text-white p-4 rounded-top-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <h5 class="fw-bold mb-0"><i class="bi bi-receipt me-1 text-warning"></i> Yatra Summary</h5>
                        <span class="badge bg-warning text-dark fw-bold">Live Breakdown</span>
                    </div>
                </div>

                <div class="card-body p-4">
                    <!-- Route Visual -->
                    <div class="p-3 bg-light rounded-3 mb-3 border">
                        <div class="small text-muted d-block">Boarding Stop:</div>
                        <strong class="text-navy d-block" id="summaryPickupText"><?= htmlspecialchars($selectedPickupName) ?></strong>
                        <div class="border-start border-2 border-danger ms-2 ps-3 my-2 py-1 small text-muted">
                            <i class="bi bi-arrow-down text-danger"></i> Direct Pilgrimage Express
                        </div>
                        <div class="small text-muted d-block">Temple Destination:</div>
                        <strong class="text-danger d-block"><?= htmlspecialchars($settings['destination_name']) ?></strong>
                    </div>

                    <!-- Bus details -->
                    <div class="d-flex flex-column gap-2 mb-3 pb-3 border-bottom">
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Bus Service:</span>
                            <strong class="text-end text-dark"><?= htmlspecialchars($trip['bus_name']) ?></strong>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Yatra Date:</span>
                            <strong><?= formatDate($trip['trip_date']) ?></strong>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Departure:</span>
                            <strong><?= formatTime($trip['departure_time']) ?></strong>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Devotees / Seats:</span>
                            <span class="badge bg-dark fs-6" id="summarySeatsCountBadge"><?= $initialSeats ?> Devotee(s)</span>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Rate Per Seat:</span>
                            <span><?= formatCurrency($trip['rate_per_seat']) ?></span>
                        </div>
                    </div>

                    <!-- Total Amount Box -->
                    <div class="price-summary-box text-center p-3 mb-3" style="background: #fff7ed; border-color: #fed7aa;">
                        <span class="text-muted small text-uppercase fw-bold d-block">Total Booking Fare</span>
                        <div class="display-6 fw-extrabold text-danger my-1" id="summaryTotalFareText">
                            <?= formatCurrency($trip['rate_per_seat'] * $initialSeats) ?>
                        </div>
                        <span class="badge bg-success-subtle text-success small">Tolls &amp; Temple Transit Taxes Included</span>
                    </div>

                    <div class="small text-muted text-center">
                        <i class="bi bi-shield-check text-success me-1"></i> Instant digital boarding pass with barcode issued upon payment.
                    </div>
                </div>
            </div>

            <!-- MOBILE SUBMIT BUTTON (Relocated right after Yatra Summary on mobile view) -->
            <div class="d-lg-none mt-3 mb-4 pb-3 position-relative" style="z-index: 5;">
                <button type="submit" class="btn btn-devotional btn-lg rounded-pill px-4 py-3 fw-bold shadow w-100 btn-proceed-payment" id="btnSubmitYatraBookingMobile">
                    <i class="bi bi-shield-lock-fill me-2"></i> Proceed to payment
                </button>
            </div>
        </div>
        </div>
    </form>
</div>

<!-- ================= STEP 4: MOBILE OTP LOGIN POPUP MODAL ================= -->
<div class="modal fade" id="otpVerifyPopupModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-maroon text-white border-0 py-3 px-4">
                <div class="d-flex align-items-center gap-2">
                    <div class="brand-icon" style="width: 34px; height: 34px; font-size: 1.05rem;">
                        <i class="bi bi-phone-vibrate-fill"></i>
                    </div>
                    <div>
                        <h6 class="modal-title fw-bold mb-0">Login with Mobile OTP</h6>
                        <small class="text-white-50">E-ticket &amp; WhatsApp pass will be sent to this number</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Sub-step 1: Enter 10-Digit Mobile Number & Send OTP -->
                <div id="popupMobileStep">
                    <label class="form-label small fw-bold">10-Digit Mobile Number <span class="text-danger">*</span></label>
                    <div class="input-group input-group-lg mb-3">
                        <span class="input-group-text bg-light fw-bold">+91</span>
                        <input type="tel"
                               class="form-control"
                               id="popupPhoneInput"
                               placeholder="Enter 10-digit mobile number"
                               inputmode="tel"
                               autocomplete="tel-national"
                               maxlength="15"
                               value="<?= htmlspecialchars($customer['phone'] ?? '') ?>">
                    </div>
                    <div id="popupMobileError" class="small text-danger mb-2 d-none"></div>
                    <button type="button" class="btn btn-devotional rounded-pill px-4 py-2 fw-bold w-100" id="btnPopupSendOtp">
                        <i class="bi bi-chat-dots-fill me-1"></i> Send OTP
                    </button>
                </div>

                <!-- Sub-step 2: Enter / Auto-Submit 6-Digit OTP -->
                <div id="popupOtpStep" class="d-none text-center">
                    <p class="text-muted small mb-2">
                        Enter the 6-digit OTP sent to <strong class="text-dark" id="popupOtpPhoneLabel">+91</strong>
                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-danger fw-semibold text-decoration-none" id="btnPopupChangePhone">Change</button>
                    </p>
                    <p class="text-success small mb-3">
                        <i class="bi bi-magic me-1"></i> Auto-submits automatically once 6 digits are received.
                    </p>

                    <div class="mb-3">
                        <input type="text"
                               class="form-control form-control-lg font-monospace text-center fs-3 fw-bold"
                               id="popupOtpCode"
                               inputmode="numeric"
                               autocomplete="one-time-code"
                               pattern="[0-9]*"
                               maxlength="6"
                               placeholder="••••••"
                               style="letter-spacing: 8px;">
                    </div>

                    <div id="popupOtpStatusMsg" class="small mb-3 text-muted"></div>

                    <button type="button" class="btn btn-devotional rounded-pill px-4 py-2 fw-bold w-100 mb-2" id="btnPopupConfirmOtp">
                        <i class="bi bi-check-circle-fill me-1"></i> Verify &amp; Proceed to Payment
                    </button>

                    <div class="d-flex justify-content-between align-items-center mt-2 small text-muted">
                        <span><i class="bi bi-clock-history me-1"></i> Valid for 10 minutes</span>
                        <button type="button" class="btn btn-link btn-sm p-0 text-danger fw-bold text-decoration-none" id="btnPopupResendOtp">
                            Resend OTP
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ================= ONLINE PAYMENT GATEWAY MODAL SIMULATOR ================= -->
<div class="modal fade" id="onlinePaymentModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-maroon text-white border-0 py-3 px-4">
                <div class="d-flex align-items-center gap-2">
                    <div class="brand-icon" style="width: 32px; height: 32px; font-size: 1rem;">
                        <i class="bi bi-credit-card-2-front-fill"></i>
                    </div>
                    <div>
                        <h6 class="modal-title fw-bold mb-0">Secure Online Payment</h6>
                        <small class="text-white-50">Gateway Checkout Sandbox</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body p-4">
                <div class="p-3 bg-light rounded-3 mb-3 border d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small d-block">Amount Payable:</span>
                        <h3 class="fw-extrabold text-danger mb-0" id="modalPayAmount">₹ 0.00</h3>
                    </div>
                    <div class="text-end small">
                        <span class="text-muted d-block">Yatra Ref:</span>
                        <strong id="modalPayRef" class="badge bg-dark">--</strong>
                    </div>
                </div>

                <div class="small text-muted mb-3">
                    <span id="modalPayTrip">Trip details</span> • <span id="modalPayPassenger">Passenger</span>
                </div>

                <!-- Payment Methods Navigation Tabs -->
                <ul class="nav nav-pills nav-fill mb-3 gap-2" role="tablist">
                    <li class="nav-item">
                        <button class="nav-link active small py-2 rounded-3 border" data-bs-toggle="pill" data-bs-target="#card-pane" type="button">
                            <i class="bi bi-credit-card me-1"></i> Cards
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link small py-2 rounded-3 border" data-bs-toggle="pill" data-bs-target="#upi-pane" type="button">
                            <i class="bi bi-qr-code me-1"></i> UPI / QR
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link small py-2 rounded-3 border" data-bs-toggle="pill" data-bs-target="#netbanking-pane" type="button">
                            <i class="bi bi-bank me-1"></i> Net Banking
                        </button>
                    </li>
                </ul>

                <!-- Tab Contents -->
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="card-pane">
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Card Number</label>
                            <input type="text" class="form-control font-monospace" value="4111 2222 3333 4444" placeholder="•••• •••• •••• ••••">
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-7">
                                <label class="form-label small fw-bold">Expiry</label>
                                <input type="text" class="form-control" value="12/28" placeholder="MM/YY">
                            </div>
                            <div class="col-5">
                                <label class="form-label small fw-bold">CVV</label>
                                <input type="password" class="form-control" value="888" placeholder="•••" maxlength="4">
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade text-center" id="upi-pane">
                        <div class="p-3 bg-light rounded-3 mb-2 border">
                            <i class="bi bi-qr-code-scan display-4 text-danger d-block mb-2"></i>
                            <span class="small fw-bold d-block">Scan with PhonePe, GPay, Paytm, BHIM</span>
                        </div>
                    </div>

                    <div class="tab-pane fade" id="netbanking-pane">
                        <label class="form-label small fw-bold">Select Bank</label>
                        <select class="form-select mb-2">
                            <option>State Bank of India (SBI)</option>
                            <option>HDFC Bank</option>
                            <option>ICICI Bank</option>
                            <option>Axis Bank</option>
                        </select>
                    </div>
                </div>

                <div class="alert alert-info py-2 px-3 small mt-3 mb-0">
                    <i class="bi bi-info-circle-fill me-1"></i> <strong>Simulation / Sandbox Mode:</strong> Clicking "Pay & Confirm" will verify the payment, confirm all devotee seats, and issue your official Yatra pass.
                </div>
            </div>

            <div class="modal-footer bg-light border-0 p-3">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success rounded-pill px-4 fw-bold" id="btnConfirmMockPayment">
                    <i class="bi bi-check2-circle me-1"></i> Pay & Confirm Booking
                </button>
            </div>
        </div>
    </div>
</div>

<?php if (($settings['payment_gateway_mode'] ?? 'sandbox') === 'live'): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const tripId = parseInt(document.getElementById('bmsTripId').value);
    const ratePerSeat = parseFloat(document.getElementById('bmsRatePerSeat').value);
    const availableSeats = parseInt(document.getElementById('bmsAvailableSeats').value);
    const selectedSeatsInput = document.getElementById('selectedSeatsCount');
    let selectedSeats = parseInt(selectedSeatsInput?.value || '1', 10) || 1;

    const seatButtons = document.querySelectorAll('.bms-seat-num-btn');
    const travellersContainer = document.getElementById('travellersContainer');
    const pickupSelect = document.getElementById('pickupPointSelect');
    const summaryPickupText = document.getElementById('summaryPickupText');
    const summarySeatsCountBadge = document.getElementById('summarySeatsCountBadge');
    const summaryTotalFareText = document.getElementById('summaryTotalFareText');

    // Initialize devotee rows & pickup summary on load
    if (selectedSeats > 1) {
        updateDevoteeInputs(selectedSeats);
    }
    if (pickupSelect && pickupSelect.value) {
        const selectedOpt = pickupSelect.options[pickupSelect.selectedIndex];
        if (selectedOpt?.dataset.name && summaryPickupText) {
            summaryPickupText.textContent = selectedOpt.dataset.name;
        }
    }
    updateSummary();

    // Seat Picker Click
    seatButtons.forEach(btn => {
        btn.addEventListener('click', function () {
            seatButtons.forEach(b => b.classList.remove('active'));
            this.classList.add('active');

            selectedSeats = parseInt(this.dataset.seats);
            selectedSeatsInput.value = selectedSeats;

            updateDevoteeInputs(selectedSeats);
            updateSummary();
        });
    });

    // Pickup Point Change
    pickupSelect?.addEventListener('change', function () {
        const text = this.options[this.selectedIndex]?.dataset.name || 'Select boarding stop';
        summaryPickupText.textContent = text;
    });

    // Update Devotee Name Inputs Dynamically
    function updateDevoteeInputs(count) {
        // Collect currently typed names so we don't lose them
        const existingInputs = document.querySelectorAll('.traveller-name-input');
        const existingNames = [];
        existingInputs.forEach(inp => existingNames.push(inp.value));

        let html = '';
        for (let i = 1; i <= count; i++) {
            const currentVal = existingNames[i - 1] || '';
            const label = (i === 1) ? 'Devotee 1 Name (Primary Passenger)' : `Devotee ${i} Name`;
            html += `
                <div class="traveller-row">
                    <label class="form-label small fw-bold">${label} <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <span class="input-group-text bg-light"><i class="bi bi-person-fill"></i></span>
                        <input type="text" class="form-control traveller-name-input" name="passenger_names[]" placeholder="Full name of devotee ${i}" value="${currentVal}" required>
                    </div>
                </div>
            `;
        }
        travellersContainer.innerHTML = html;
    }

    // Update Summary Box
    function updateSummary() {
        summarySeatsCountBadge.textContent = `${selectedSeats} Devotee(s)`;
        const total = (selectedSeats * ratePerSeat);
        summaryTotalFareText.textContent = `${CURRENCY_SYMBOL} ${total.toFixed(2)}`;
    }

    // --- Helper: Toggle Proceed to Payment buttons loading state ---
    function setProceedButtonsState(disabled, html) {
        document.querySelectorAll('.btn-proceed-payment').forEach(btn => {
            btn.disabled = disabled;
            btn.innerHTML = html;
        });
    }

    const DEFAULT_PROCEED_HTML = '<i class="bi bi-shield-lock-fill me-2"></i> Proceed to payment';

    // --- Step 4 Popup: Mobile Number + Auto-Submit OTP Logic ---
    const verifiedCustomerPhoneInput = document.getElementById('verifiedCustomerPhone');
    const otpVerifiedFlag = document.getElementById('otpVerifiedFlag');
    const otpPopupModalEl = document.getElementById('otpVerifyPopupModal');
    const otpPopupModal = otpPopupModalEl ? new bootstrap.Modal(otpPopupModalEl) : null;

    const popupMobileStep = document.getElementById('popupMobileStep');
    const popupOtpStep = document.getElementById('popupOtpStep');
    const popupPhoneInput = document.getElementById('popupPhoneInput');
    const popupMobileError = document.getElementById('popupMobileError');
    const btnPopupSendOtp = document.getElementById('btnPopupSendOtp');
    const btnPopupChangePhone = document.getElementById('btnPopupChangePhone');

    const popupOtpPhoneLabel = document.getElementById('popupOtpPhoneLabel');
    const popupOtpCode = document.getElementById('popupOtpCode');
    const popupOtpStatusMsg = document.getElementById('popupOtpStatusMsg');
    const btnPopupConfirmOtp = document.getElementById('btnPopupConfirmOtp');
    const btnPopupResendOtp = document.getElementById('btnPopupResendOtp');

    let pendingBookingPayload = null;
    let isVerifyingOtp = false;
    let webOtpAbortController = null;

    if (otpPopupModalEl) {
        otpPopupModalEl.addEventListener('hidden.bs.modal', function () {
            if (webOtpAbortController) {
                webOtpAbortController.abort();
                webOtpAbortController = null;
            }
        });
    }

    // Listen for WebOTP (Android Chrome SMS auto-retrieval) while popup is open
    function startWebOtpListener() {
        if (!('OTPCredential' in window) || !navigator.credentials) return;
        if (webOtpAbortController) webOtpAbortController.abort();
        webOtpAbortController = new AbortController();

        navigator.credentials.get({
            otp: { transport: ['sms'] },
            signal: webOtpAbortController.signal
        }).then(otp => {
            if (otp && otp.code && popupOtpCode) {
                const digits = String(otp.code).replace(/\D/g, '').slice(0, 6);
                popupOtpCode.value = digits;
                if (digits.length === 6) {
                    verifyPopupOtp();
                }
            }
        }).catch(() => {});
    }

    // Open Step 4 Login Popup (starting at Mobile Number entry)
    function openMobileLoginPopup() {
        popupMobileError?.classList.add('d-none');
        popupMobileStep?.classList.remove('d-none');
        popupOtpStep?.classList.add('d-none');
        if (popupOtpCode) popupOtpCode.value = '';
        if (popupOtpStatusMsg) popupOtpStatusMsg.innerHTML = '';

        otpPopupModal?.show();
        setTimeout(() => {
            popupPhoneInput?.focus();
        }, 250);
    }

    // Switch back to Mobile Number inside popup
    btnPopupChangePhone?.addEventListener('click', function () {
        if (webOtpAbortController) {
            webOtpAbortController.abort();
            webOtpAbortController = null;
        }
        popupOtpStep?.classList.add('d-none');
        popupMobileStep?.classList.remove('d-none');
        setTimeout(() => popupPhoneInput?.focus(), 100);
    });

    // Send OTP from inside popup
    function requestOtpFromPopup(triggerBtn) {
        const rawPhone = (popupPhoneInput?.value || '').trim();
        const digits = rawPhone.replace(/\D/g, '');
        if (digits.length < 10) {
            if (popupMobileError) {
                popupMobileError.textContent = 'Please enter a valid 10-digit mobile number.';
                popupMobileError.classList.remove('d-none');
            }
            popupPhoneInput?.focus();
            return;
        }
        popupMobileError?.classList.add('d-none');

        const originalHtml = triggerBtn ? triggerBtn.innerHTML : '';
        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Sending OTP...';
        }

        const fd = new FormData();
        fd.append('phone', rawPhone);
        fd.append('type', 'booking');

        fetch(`${BASE_URL}/api/send_otp.php`, {
            method: 'POST',
            body: fd
        })
        .then(res => res.json())
        .then(data => {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.innerHTML = originalHtml;
            }

            if (data.success) {
                if (popupOtpPhoneLabel) popupOtpPhoneLabel.textContent = rawPhone;
                if (popupOtpCode) popupOtpCode.value = '';
                if (popupOtpStatusMsg) {
                    popupOtpStatusMsg.innerHTML = '<span class="text-primary fw-semibold">OTP sent! Waiting for 6-digit code...</span>';
                }

                popupMobileStep?.classList.add('d-none');
                popupOtpStep?.classList.remove('d-none');
                setTimeout(() => popupOtpCode?.focus(), 150);
                startWebOtpListener();

                // Simulation mode: auto-fill and auto-submit OTP
                if (data.data?.debug_otp) {
                    showNotificationToast('sms', `[SIMULATED SMS - ${rawPhone}] Your Temple Yatra verification OTP is: ${data.data.debug_otp}. Valid for 10 minutes.`);
                    if (popupOtpCode) {
                        popupOtpCode.value = data.data.debug_otp;
                        setTimeout(() => {
                            verifyPopupOtp();
                        }, 550);
                    }
                }
            } else {
                if (popupMobileError && !popupMobileStep?.classList.contains('d-none')) {
                    popupMobileError.textContent = data.message || 'Unable to send OTP.';
                    popupMobileError.classList.remove('d-none');
                } else {
                    showToast('OTP Error', data.message || 'Unable to send OTP.', 'danger');
                }
            }
        })
        .catch(() => {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.innerHTML = originalHtml;
            }
            showToast('Network Error', 'Failed to send OTP. Please check your connection.', 'danger');
        });
    }

    btnPopupSendOtp?.addEventListener('click', function () {
        requestOtpFromPopup(this);
    });

    popupPhoneInput?.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            requestOtpFromPopup(btnPopupSendOtp);
        }
    });

    // Verify OTP inside popup, then auto-redirect to payment gateway
    function verifyPopupOtp() {
        if (isVerifyingOtp) return;
        const phone = (popupPhoneInput?.value || '').trim();
        const code = (popupOtpCode?.value || '').replace(/\D/g, '').trim();
        const firstDevoteeName = document.querySelector('.traveller-name-input')?.value.trim() || 'Devotee';

        if (code.length < 6) {
            if (popupOtpStatusMsg) {
                popupOtpStatusMsg.innerHTML = '<span class="text-danger fw-semibold">Please enter the 6-digit OTP code.</span>';
            }
            return;
        }

        isVerifyingOtp = true;
        if (btnPopupConfirmOtp) {
            btnPopupConfirmOtp.disabled = true;
            btnPopupConfirmOtp.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Verifying &amp; Opening Payment...';
        }
        if (popupOtpStatusMsg) {
            popupOtpStatusMsg.innerHTML = '<span class="text-primary fw-semibold">Verifying OTP...</span>';
        }

        const fd = new FormData();
        fd.append('phone', phone);
        fd.append('otp_code', code);
        fd.append('name', firstDevoteeName);

        fetch(`${BASE_URL}/api/verify_otp.php`, {
            method: 'POST',
            body: fd
        })
        .then(res => res.json())
        .then(data => {
            isVerifyingOtp = false;
            if (btnPopupConfirmOtp) {
                btnPopupConfirmOtp.disabled = false;
                btnPopupConfirmOtp.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Verify &amp; Proceed to Payment';
            }

            if (data.success) {
                const verifiedPhone = data.data?.customer?.phone || phone;
                otpVerifiedFlag.value = '1';
                if (verifiedCustomerPhoneInput) verifiedCustomerPhoneInput.value = verifiedPhone;
                if (pendingBookingPayload) pendingBookingPayload.phone = verifiedPhone;

                if (webOtpAbortController) {
                    webOtpAbortController.abort();
                    webOtpAbortController = null;
                }

                // Wait until OTP modal finishes hiding before opening Razorpay / Payment modal
                const launchPaymentAfterClose = () => {
                    document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                    document.body.classList.remove('modal-open');
                    document.body.style.removeProperty('overflow');
                    document.body.style.removeProperty('padding-right');

                    if (pendingBookingPayload) {
                        proceedToCreateBookingAndPay(pendingBookingPayload);
                    }
                };

                if (otpPopupModalEl && otpPopupModalEl.classList.contains('show')) {
                    let launched = false;
                    const onHidden = () => {
                        if (launched) return;
                        launched = true;
                        launchPaymentAfterClose();
                    };
                    otpPopupModalEl.addEventListener('hidden.bs.modal', onHidden, { once: true });
                    otpPopupModal?.hide();
                    setTimeout(onHidden, 450);
                } else {
                    launchPaymentAfterClose();
                }
            } else {
                if (popupOtpStatusMsg) {
                    popupOtpStatusMsg.innerHTML = `<span class="text-danger fw-semibold">${data.message || 'Invalid OTP. Please try again.'}</span>`;
                }
                if (popupOtpCode) {
                    popupOtpCode.value = '';
                    popupOtpCode.focus();
                }
            }
        })
        .catch(() => {
            isVerifyingOtp = false;
            if (btnPopupConfirmOtp) {
                btnPopupConfirmOtp.disabled = false;
                btnPopupConfirmOtp.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Verify &amp; Proceed to Payment';
            }
            if (popupOtpStatusMsg) {
                popupOtpStatusMsg.innerHTML = '<span class="text-danger fw-semibold">Verification failed. Please try again.</span>';
            }
        });
    }

    // Auto-submit OTP as soon as all 6 digits are entered / SMS-autofilled / pasted
    function handlePopupOtpInput() {
        if (!popupOtpCode) return;
        const digits = popupOtpCode.value.replace(/\D/g, '').slice(0, 6);
        if (popupOtpCode.value !== digits) {
            popupOtpCode.value = digits;
        }
        if (digits.length === 6) {
            verifyPopupOtp();
        }
    }

    popupOtpCode?.addEventListener('input', handlePopupOtpInput);
    popupOtpCode?.addEventListener('change', handlePopupOtpInput);
    popupOtpCode?.addEventListener('keyup', handlePopupOtpInput);
    popupOtpCode?.addEventListener('paste', function () {
        setTimeout(handlePopupOtpInput, 30);
    });

    btnPopupConfirmOtp?.addEventListener('click', verifyPopupOtp);

    btnPopupResendOtp?.addEventListener('click', function () {
        requestOtpFromPopup(this);
    });

    // Create Pending Booking & Launch Payment Gateway
    function proceedToCreateBookingAndPay(payload) {
        setProceedButtonsState(true, '<span class="spinner-border spinner-border-sm me-2"></span>Redirecting to Payment...');

        const fd = new FormData();
        fd.append('trip_id', tripId);
        fd.append('pickup_point_id', payload.pickupId);
        fd.append('seats_count', selectedSeats);
        fd.append('customer_name', payload.devoteeNames[0]);
        fd.append('customer_phone', payload.phone);
        payload.devoteeNames.forEach(n => fd.append('passenger_names[]', n));

        fetch(`${BASE_URL}/api/create_booking.php`, {
            method: 'POST',
            body: fd
        })
        .then(res => res.json())
        .then(orderData => {
            setProceedButtonsState(false, DEFAULT_PROCEED_HTML);

            if (orderData.success) {
                openPaymentModal(orderData.data, payload.devoteeNames);
            } else {
                showToast('Booking Error', orderData.message, 'danger');
            }
        })
        .catch(() => {
            setProceedButtonsState(false, DEFAULT_PROCEED_HTML);
            showToast('Server Error', 'Failed to communicate with payment processor.', 'danger');
        });
    }

    // --- Form Submit -> Validate Steps 1-3 -> Open Mobile OTP Popup (if not logged in) -> Payment Gateway ---
    const bookingForm = document.getElementById('bookMyShowForm');
    if (bookingForm) {
        bookingForm.addEventListener('submit', function (e) {
            e.preventDefault();

            // Validate pickup point
            const pickupId = pickupSelect.value;
            if (!pickupId) {
                showToast('Select Boarding Stop', 'Please select where you will board the bus.', 'warning');
                pickupSelect.scrollIntoView({ behavior: 'smooth', block: 'center' });
                pickupSelect.focus();
                return;
            }

            // Validate passenger names
            const nameInputs = document.querySelectorAll('.traveller-name-input');
            const devoteeNames = [];
            let firstEmptyInput = null;
            nameInputs.forEach(inp => {
                const val = inp.value.trim();
                if (!val) {
                    if (!firstEmptyInput) firstEmptyInput = inp;
                } else {
                    devoteeNames.push(val);
                }
            });

            if (firstEmptyInput) {
                showToast('Passenger Names Required', 'Please fill the full name for all devotees.', 'warning');
                firstEmptyInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstEmptyInput.focus();
                return;
            }

            const verifiedPhone = (verifiedCustomerPhoneInput?.value || '').trim();
            pendingBookingPayload = { pickupId, devoteeNames, phone: verifiedPhone };

            // If not yet verified via Mobile OTP, open the Login with Mobile OTP popup
            if (otpVerifiedFlag.value !== '1' || verifiedPhone.replace(/\D/g, '').length < 10) {
                openMobileLoginPopup();
                return;
            }

            proceedToCreateBookingAndPay(pendingBookingPayload);
        });
    }

    // Open Payment Gateway (Live Razorpay Checkout or Sandbox Simulator)
    function openPaymentModal(data, names) {
        if (data.payment_order && data.payment_order.mode === 'live') {
            if (typeof Razorpay === 'undefined') {
                showToast('Gateway Load Error', 'Razorpay Checkout failed to load. Please disable ad blockers and try again.', 'danger');
                return;
            }

            const options = {
                key: data.payment_order.razorpay_key_id,
                amount: data.payment_order.amount_paise,
                currency: data.payment_order.currency || 'INR',
                name: '<?= addslashes(APP_NAME) ?>',
                description: `${data.bus_name} • ${data.seats} Devotee(s) (${data.booking_ref})`,
                order_id: data.payment_order.razorpay_order_id,
                prefill: {
                    name: data.customer_name || names[0] || '',
                    contact: data.customer_phone || ''
                },
                notes: {
                    booking_ref: data.booking_ref,
                    booking_id: String(data.booking_id),
                    passengers: names.join(', ')
                },
                theme: {
                    color: '#881337'
                },
                    handler: function (response) {
                        setProceedButtonsState(true, '<span class="spinner-border spinner-border-sm me-2"></span>Verifying Razorpay Payment...');

                        const payFd = new FormData();
                        payFd.append('booking_id', data.booking_id);
                        payFd.append('transaction_ref', response.razorpay_payment_id);
                        payFd.append('razorpay_order_id', response.razorpay_order_id);
                        payFd.append('razorpay_payment_id', response.razorpay_payment_id);
                        payFd.append('razorpay_signature', response.razorpay_signature);
                        payFd.append('status', 'success');
                        payFd.append('payment_method', 'razorpay');

                        fetch(`${BASE_URL}/api/verify_payment.php`, {
                            method: 'POST',
                            body: payFd
                        })
                        .then(r => r.json())
                        .then(confirmData => {
                            if (confirmData.success) {
                                showToast('Payment Confirmed', `Booking ${data.booking_ref} confirmed! Redirecting to your ticket...`, 'success');
                                setTimeout(() => {
                                    window.location.href = confirmData.data.redirect_url;
                                }, 800);
                            } else {
                                setProceedButtonsState(false, DEFAULT_PROCEED_HTML);
                                showToast('Payment Verification Failed', confirmData.message || 'Verification failed.', 'danger');
                            }
                        })
                        .catch(() => {
                            setProceedButtonsState(false, DEFAULT_PROCEED_HTML);
                            showToast('Error', 'Unable to verify payment. Please contact support with your payment ID: ' + response.razorpay_payment_id, 'danger');
                        });
                    },
                modal: {
                    ondismiss: function () {
                        showToast('Payment Cancelled', 'You closed the Razorpay checkout window before completing payment.', 'warning');
                    }
                }
            };

            const rzp = new Razorpay(options);
            rzp.on('payment.failed', function (response) {
                const errDesc = response?.error?.description || 'Payment failed at Razorpay.';
                const payFd = new FormData();
                payFd.append('booking_id', data.booking_id);
                payFd.append('transaction_ref', response?.error?.metadata?.payment_id || data.payment_order.razorpay_order_id);
                payFd.append('razorpay_order_id', data.payment_order.razorpay_order_id);
                payFd.append('status', 'failed');
                payFd.append('payment_method', 'razorpay');
                payFd.append('error_description', errDesc);
                fetch(`${BASE_URL}/api/verify_payment.php`, { method: 'POST', body: payFd }).catch(() => {});
                showToast('Payment Failed', errDesc, 'danger');
            });
            rzp.open();
            return;
        }

        // Sandbox Simulator Modal
        document.getElementById('modalPayAmount').textContent = data.amount_formatted;
        document.getElementById('modalPayRef').textContent = data.booking_ref;
        document.getElementById('modalPayPassenger').textContent = names.join(', ');
        document.getElementById('modalPayTrip').textContent = `${data.bus_name} • ${data.seats} Devotee(s)`;

        const modalEl = document.getElementById('onlinePaymentModal');
        const modal = new bootstrap.Modal(modalEl);
        modal.show();

        const btnConfirm = document.getElementById('btnConfirmMockPayment');
        btnConfirm.onclick = function () {
            this.disabled = true;
            this.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Confirming Gateway Transaction...';

            setTimeout(() => {
                const payFd = new FormData();
                payFd.append('booking_id', data.booking_id);
                payFd.append('transaction_ref', data.payment_order.transaction_ref);
                payFd.append('status', 'success');
                payFd.append('payment_method', 'online_gateway');

                fetch(`${BASE_URL}/api/verify_payment.php`, {
                    method: 'POST',
                    body: payFd
                })
                .then(r => r.json())
                .then(confirmData => {
                    if (confirmData.success) {
                        <?php if (($settings['notification_mode'] ?? 'simulation') === 'api'): ?>
                            showToast('Booking Confirmed', `Booking ${data.booking_ref} confirmed! Redirecting to your ticket...`, 'success');
                        <?php else: ?>
                            showNotificationToast('sms', `Booking Confirmed: ${data.booking_ref}. Sacred Temple Yatra passes confirmed for ${data.seats} devotee(s). Show ticket pass upon boarding.`);
                        <?php endif; ?>
                        setTimeout(() => {
                            window.location.href = confirmData.data.redirect_url;
                        }, 1000);
                    } else {
                        btnConfirm.disabled = false;
                        btnConfirm.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Pay & Confirm Booking';
                        showToast('Payment Verification Failed', confirmData.message, 'danger');
                    }
                })
                .catch(() => {
                    btnConfirm.disabled = false;
                    btnConfirm.innerHTML = '<i class="bi bi-check2-circle me-1"></i> Pay & Confirm Booking';
                    showToast('Error', 'Payment failed.', 'danger');
                });
            }, 1200);
        };
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
