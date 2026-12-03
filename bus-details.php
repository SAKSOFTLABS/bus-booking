<?php
/**
 * Bus & Trip Details Page (Step 1: Select Trip)
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

$busId = (int)($_GET['id'] ?? 0);
if (!$busId) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$db = getDB();
$settings = getSystemSettings();
$customer = AuthService::getCustomer();

// Fetch Bus Details
$stmt = $db->prepare("SELECT * FROM `buses` WHERE id = ? AND is_active = 1");
$stmt->execute([$busId]);
$bus = $stmt->fetch();

if (!$bus) {
    die("Bus not found or inactive.");
}

// Selected Date & carried search params
$selectedDate = cleanInput($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}
$selectedSeats = max(1, min(10, (int)($_GET['seats'] ?? 1)));
$selectedPickup = (int)($_GET['pickup_id'] ?? 0);

// Fetch scheduled trips for this bus on selected date
$tripStmt = $db->prepare("
    SELECT t.*, 
           (SELECT COUNT(*) FROM `trip_pickup_points` tpp WHERE tpp.trip_id = t.id) as pickups_count
    FROM `trips` t
    WHERE t.bus_id = ? AND t.trip_date = ? AND t.status = 'scheduled'
    ORDER BY t.departure_time ASC
");
$tripStmt->execute([$busId, $selectedDate]);
$trips = $tripStmt->fetchAll();

// Fetch upcoming active trip dates for this bus (for quick switching)
$availDatesStmt = $db->prepare("
    SELECT DISTINCT t.trip_date
    FROM `trips` t
    WHERE t.bus_id = ? AND t.status = 'scheduled' AND t.trip_date >= CURDATE()
    ORDER BY t.trip_date ASC
    LIMIT 10
");
$availDatesStmt->execute([$busId]);
$busTripDates = $availDatesStmt->fetchAll(PDO::FETCH_COLUMN);

// Build 5-slot date strip (Today, Tomorrow, +2 days, +3 days, and selectedDate or next scheduled date)
$todayStr = date('Y-m-d');
$tomorrowStr = date('Y-m-d', strtotime('+1 day'));
$baseDates = [
    $todayStr,
    $tomorrowStr,
    date('Y-m-d', strtotime('+2 days')),
    date('Y-m-d', strtotime('+3 days'))
];

$dateStrip = $baseDates;
if (!in_array($selectedDate, $dateStrip, true)) {
    $dateStrip[] = $selectedDate;
} else {
    $extraScheduled = array_values(array_diff($busTripDates, $dateStrip));
    $dateStrip[] = !empty($extraScheduled) ? $extraScheduled[0] : date('Y-m-d', strtotime('+4 days'));
}
sort($dateStrip);

// Fetch Pickup Points mapped to these trips
$pickupMap = [];
if (!empty($trips)) {
    $tripIds = array_column($trips, 'id');
    $placeholders = implode(',', array_fill(0, count($tripIds), '?'));
    $pStmt = $db->prepare("
        SELECT tpp.trip_id, p.name as pickup_name, p.landmark, tpp.pickup_time
        FROM `trip_pickup_points` tpp
        JOIN `pickup_points` p ON tpp.pickup_point_id = p.id
        WHERE tpp.trip_id IN ($placeholders) AND p.is_active = 1
        ORDER BY p.display_order ASC
    ");
    $pStmt->execute($tripIds);
    while ($row = $pStmt->fetch()) {
        $pickupMap[$row['trip_id']][] = $row;
    }
}

$busImg = !empty($bus['image_url']) ? $bus['image_url'] : BASE_URL . '/assets/images/bus1_mockup.png';
if (!preg_match('#^https?://#i', $busImg) && !str_starts_with($busImg, '/')) {
    $busImg = BASE_URL . '/' . ltrim($busImg, '/');
}

$busType = $bus['bus_type'] ?? 'AC';
$isAC = (stripos($busType, 'AC') !== false && stripos($busType, 'Non-AC') === false);
$amenitiesList = array_filter(array_map('trim', explode(',', $bus['amenities'] ?? '')));
$badgeHighlight = 'Well Maintained';
foreach ($amenitiesList as $am) {
    if (stripos($am, 'Maintained') !== false || stripos($am, 'Driver') !== false || stripos($am, 'Sanitized') !== false) {
        $badgeHighlight = $am;
        break;
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- ================= 4-STEP PROGRESS BAR ================= -->
<div class="yatra-stepper-bar">
    <div class="container">
        <div class="yatra-stepper">
            <div class="yatra-step-item active">
                <span class="yatra-step-num">1</span>
                <span>Select Trip</span>
            </div>
            <div class="yatra-step-line"></div>
            <div class="yatra-step-item">
                <span class="yatra-step-num">2</span>
                <span>Seat Selection</span>
            </div>
            <div class="yatra-step-line"></div>
            <div class="yatra-step-item">
                <span class="yatra-step-num">3</span>
                <span>Traveller Details</span>
            </div>
            <div class="yatra-step-line"></div>
            <div class="yatra-step-item">
                <span class="yatra-step-num">4</span>
                <span>Payment</span>
            </div>
        </div>
    </div>
</div>

<!-- ================= MAIN CONTENT ================= -->
<div class="container my-4">

    <!-- Select Yatra Date Card -->
    <div class="yatra-date-card mb-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <span class="yatra-date-icon">
                    <i class="bi bi-calendar3"></i>
                </span>
                <h6 class="fw-extrabold text-dark mb-0" style="font-size: 1.05rem;">Select Yatra Date</h6>
            </div>

            <form method="GET" action="bus-details.php" class="m-0">
                <input type="hidden" name="id" value="<?= $bus['id'] ?>">
                <input type="hidden" name="seats" value="<?= $selectedSeats ?>">
                <input type="hidden" name="pickup_id" value="<?= $selectedPickup ?>">
                <div class="yatra-choose-date-btn">
                    <i class="bi bi-calendar-event"></i>
                    <span>Choose your travel date</span>
                    <input type="date" name="date" value="<?= htmlspecialchars($selectedDate) ?>" min="<?= date('Y-m-d') ?>" class="yatra-choose-date-input" onchange="this.form.submit()" aria-label="Choose your travel date">
                </div>
            </form>
        </div>

        <!-- 5-Tile Date Strip -->
        <div class="yatra-date-strip">
            <?php foreach ($dateStrip as $d):
                $isActive = ($selectedDate === $d);
                if ($d === $todayStr) {
                    $topLbl = 'Today';
                } elseif ($d === $tomorrowStr) {
                    $topLbl = 'Tomorrow';
                } else {
                    $topLbl = date('D', strtotime($d));
                }
                $midLbl = date('d M', strtotime($d));
                $botLbl = ($d === $todayStr || $d === $tomorrowStr) ? date('D', strtotime($d)) : date('Y', strtotime($d));
                $tileUrl = '?id=' . $bus['id'] . '&date=' . urlencode($d) . '&seats=' . $selectedSeats . '&pickup_id=' . $selectedPickup;
            ?>
                <a href="<?= $tileUrl ?>" class="yatra-date-tile <?= $isActive ? 'active' : '' ?>">
                    <?php if ($isActive): ?>
                        <span class="yatra-date-check"><i class="bi bi-check-lg"></i></span>
                    <?php endif; ?>
                    <span class="yd-top"><?= $topLbl ?></span>
                    <span class="yd-mid"><?= $midLbl ?></span>
                    <span class="yd-bot"><?= $botLbl ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Available Trips Heading Row -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h4 class="fw-extrabold text-dark mb-0" style="line-height: 1.2;">
                Available Trips for
                <span class="d-block" style="color: #881337;"><?= formatDate($selectedDate) ?></span>
            </h4>
        </div>
        <span class="yatra-departure-pill">
            <i class="bi bi-bus-front-fill"></i>
            <?= count($trips) ?> <?= count($trips) === 1 ? 'Departure' : 'Departures' ?> Scheduled
        </span>
    </div>

    <!-- Trips List -->
    <?php if (empty($trips)): ?>
        <div class="trip-detail-card p-5 text-center">
            <div class="display-5 text-muted mb-3"><i class="bi bi-calendar-x"></i></div>
            <h5 class="fw-bold text-dark">No scheduled trips found for <?= formatDate($selectedDate) ?></h5>
            <p class="text-muted small mb-3">This bus is not scheduled on this date. Choose another available date below or browse other yatra buses.</p>
            <?php if (!empty($busTripDates)): ?>
                <div class="d-flex flex-wrap justify-content-center gap-2 mb-3">
                    <?php foreach (array_slice($busTripDates, 0, 5) as $availD): ?>
                        <a href="?id=<?= $bus['id'] ?>&date=<?= urlencode($availD) ?>&seats=<?= $selectedSeats ?>&pickup_id=<?= $selectedPickup ?>"
                           class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold">
                            <?= formatDate($availD, 'D, d M') ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="mt-2">
                <a href="<?= BASE_URL ?>/index.php#available-buses" class="btn btn-devotional rounded-pill px-4">Browse All Buses</a>
            </div>
        </div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3">
            <?php foreach ($trips as $trip):
                $remainingSeats = max(0, $trip['total_capacity'] - $trip['booked_seats']);
                $occupancyPercent = calculateOccupancy($trip['booked_seats'], $trip['total_capacity']);
                $isSoldOut = ($remainingSeats <= 0);
                $isNearFull = ($occupancyPercent >= 70 && !$isSoldOut);
                $pickups = $pickupMap[$trip['id']] ?? [];
                $bookUrl = BASE_URL . '/book.php?trip_id=' . $trip['id'] . '&seats=' . $selectedSeats . '&pickup_id=' . $selectedPickup;
            ?>
                <div class="trip-detail-card <?= $isSoldOut ? 'opacity-75' : '' ?>">
                    <!-- Top Row: Bus Photo + Title + Service Badge + Specs -->
                    <div class="d-flex align-items-start gap-3 mb-3">
                        <div class="trip-bus-thumb">
                            <img src="<?= htmlspecialchars($busImg) ?>" alt="<?= htmlspecialchars($bus['name']) ?>" onerror="this.src='<?= BASE_URL ?>/assets/images/bus1_mockup.png'">
                        </div>

                        <div class="flex-grow-1 min-w-0">
                            <h4 class="fw-extrabold text-dark mb-1" style="font-size: 1.2rem;">
                                <?= htmlspecialchars($bus['name']) ?>
                            </h4>

                            <div class="mb-2">
                                <span class="trip-direct-pill">
                                    <i class="bi bi-bank2"></i> Direct Temple Service
                                </span>
                            </div>

                            <div class="trip-specs-inline">
                                <span class="d-inline-flex align-items-center gap-1">
                                    <i class="bi bi-snow" style="color: #881337;"></i>
                                    <?= $isAC ? 'AC' : 'Non-AC' ?>
                                </span>
                                <span class="d-inline-flex align-items-center gap-1">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="#881337">
                                        <path d="M4 18V21H7V18H17V21H20V18C20 16.3431 18.6569 15 17 15H7C5.34315 15 4 16.3431 4 18Z"/>
                                        <path d="M6 13V5C6 3.89543 6.89543 3 8 3H16C17.1046 3 18 3.89543 18 5V13H6Z"/>
                                    </svg>
                                    <?= $trip['total_capacity'] ?> Seats
                                </span>
                                <span class="d-inline-flex align-items-center gap-1">
                                    <i class="bi bi-wrench-adjustable" style="color: #881337;"></i>
                                    <?= htmlspecialchars($badgeHighlight) ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Middle Strip: Departure Time | Seats Booked | Availability Pill -->
                    <div class="trip-meta-strip">
                        <div class="trip-meta-block">
                            <i class="bi bi-clock fs-5" style="color: #881337;"></i>
                            <div>
                                <div class="trip-meta-label">Departure Time</div>
                                <div class="trip-meta-value"><?= formatTime($trip['departure_time']) ?></div>
                            </div>
                        </div>

                        <div class="trip-meta-block">
                            <svg width="19" height="19" viewBox="0 0 24 24" fill="#881337">
                                <path d="M4 18V21H7V18H17V21H20V18C20 16.3431 18.6569 15 17 15H7C5.34315 15 4 16.3431 4 18Z"/>
                                <path d="M6 13V5C6 3.89543 6.89543 3 8 3H16C17.1046 3 18 3.89543 18 5V13H6Z"/>
                            </svg>
                            <div>
                                <div class="trip-meta-label">Seats Booked</div>
                                <div class="trip-meta-value text-dark"><?= (int)$trip['booked_seats'] ?> / <?= (int)$trip['total_capacity'] ?></div>
                            </div>
                        </div>

                        <div>
                            <?php if ($isSoldOut): ?>
                                <span class="trip-avail-pill fast">
                                    <i class="bi bi-x-circle"></i>
                                    <span>Sold Out</span>
                                </span>
                            <?php elseif ($isNearFull): ?>
                                <span class="trip-avail-pill fast">
                                    <i class="bi bi-fire"></i>
                                    <span><?= $remainingSeats ?> Seats<br>Left</span>
                                </span>
                            <?php else: ?>
                                <span class="trip-avail-pill open">
                                    <i class="bi bi-check-circle"></i>
                                    <span><?= $remainingSeats ?> Seats<br>Available</span>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Fare & Book Seat Row -->
                    <div class="trip-fare-row">
                        <div>
                            <div class="small text-muted fw-semibold">Fare Per Seat</div>
                            <div class="trip-fare-amount"><?= formatCurrency($trip['rate_per_seat']) ?></div>
                            <div class="small text-muted">Taxes included</div>
                        </div>

                        <div class="border-start ps-3 d-flex align-items-center justify-content-end flex-grow-1 flex-sm-grow-0">
                            <?php if ($isSoldOut): ?>
                                <button class="btn btn-secondary rounded-pill px-4 py-2 fw-bold" disabled>
                                    Housefull
                                </button>
                            <?php else: ?>
                                <a href="<?= $bookUrl ?>" class="btn-book-seat-cta">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                        <path d="M4 18V21H7V18H17V21H20V18C20 16.3431 18.6569 15 17 15H7C5.34315 15 4 16.3431 4 18Z"/>
                                        <path d="M6 13V5C6 3.89543 6.89543 3 8 3H16C17.1046 3 18 3.89543 18 5V13H6Z"/>
                                    </svg>
                                    <span>Book Seat</span>
                                    <i class="bi bi-arrow-right"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Boarding Stops Footer -->
                    <?php if (!empty($pickups)): ?>
                        <div class="trip-stops-footer">
                            <span class="fw-bold text-dark d-inline-flex align-items-center gap-1">
                                <i class="bi bi-geo-alt-fill" style="color: #881337;"></i> Boarding Stops:
                            </span>
                            <?php foreach ($pickups as $p): ?>
                                <span class="trip-stop-chip">
                                    <?= htmlspecialchars($p['pickup_name']) ?><?= !empty($p['pickup_time']) ? ' (' . formatTime($p['pickup_time']) . ')' : '' ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
