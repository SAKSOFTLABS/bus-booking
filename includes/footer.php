<?php
/**
 * Customer Public Footer - Hindu Devotional Theme
 */
?>
<footer class="bg-maroon text-light pt-5 pb-4 mt-auto border-top border-4 border-warning">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-4 col-md-6">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <img src="<?= htmlspecialchars($brandLogoUrl ?? (BASE_URL . '/' . ltrim(APP_LOGO, '/'))) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>" class="temple-logo-mark bg-white p-1" onerror="this.outerHTML='<div class=\'brand-icon\'><i class=\'bi bi-flower1\'></i></div>'">
                    <div>
                        <span class="fs-4 fw-bold text-white"><?= htmlspecialchars(APP_NAME) ?></span>
                        <div class="text-warning small"><?= htmlspecialchars(APP_CAPTION) ?></div>
                    </div>
                </div>
                <p class="text-white-50 small">
                    Dedicated temple pilgrimage express bus services. Travel with divine peace, devotional music, comfortable seating, and punctual arrival for holy Temple Darshan.
                </p>
                <div class="d-flex gap-2 flex-wrap">
                    <span class="badge bg-warning text-dark fw-bold">Daily Temple Special</span>
                    <span class="badge bg-danger border border-warning text-white">Direct Yatra Route</span>
                    <span class="badge bg-light text-dark">Instant Devotee Pass</span>
                </div>
            </div>

            <div class="col-lg-3 col-md-6">
                <h6 class="text-warning fw-bold mb-3"><i class="bi bi-compass me-1"></i> Quick Navigation</h6>
                <ul class="list-unstyled text-white-50 small mb-0 d-flex flex-column gap-2">
                    <li><a href="<?= BASE_URL ?>/index.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> All Yatra Buses</a></li>
                    <li><a href="<?= BASE_URL ?>/my-bookings.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> Devotee OTP Login</a></li>
                    <li><a href="<?= BASE_URL ?>/my-bookings.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> My Yatra Passes & Tickets</a></li>
                    <li><a href="<?= BASE_URL ?>/admin/login.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> Admin Portal</a></li>
                    <li><a href="<?= BASE_URL ?>/privacy-policy.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> Privacy Policy</a></li>
                    <li><a href="<?= BASE_URL ?>/refund-and-cancel-policy.php" class="text-white-50 text-decoration-none hover-white"><i class="bi bi-chevron-right text-warning me-1"></i> Refund and Cancel Policy</a></li>
                </ul>
            </div>

            <div class="col-lg-5 col-md-12">
                <h6 class="text-warning fw-bold mb-3"><i class="bi bi-geo-alt-fill me-1"></i> Sacred Temple Destination</h6>
                <div class="card bg-dark bg-opacity-50 border-warning p-3 text-white small">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-bank2 text-warning fs-4 mt-1"></i>
                        <div>
                            <strong class="text-warning fs-6"><?= htmlspecialchars($settings['destination_name'] ?? 'Sacred Temple Destination') ?></strong>
                            <div class="mt-1 text-white-50"><i class="bi bi-pin-map text-warning me-1"></i> <?= htmlspecialchars($settings['destination_landmark'] ?? '') ?></div>
                            <div class="mt-1 text-white-50"><?= htmlspecialchars($settings['destination_address'] ?? '') ?></div>
                            <div class="mt-2 text-warning fw-bold"><i class="bi bi-telephone-fill me-1"></i> Helpline: <?= htmlspecialchars($settings['destination_contact'] ?? '') ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <hr class="border-warning opacity-25 my-4">

        <div class="row align-items-center small text-white-50">
            <div class="col-md-6 text-center text-md-start">
                &copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?>. Holy Pilgrimage Transport Services.
            </div>
            <div class="col-md-6 text-center text-md-end mt-2 mt-md-0">
                <a href="<?= BASE_URL ?>/privacy-policy.php" class="text-white-50 text-decoration-none hover-white me-2">Privacy Policy</a>
                <span class="text-white-50 me-2">&bull;</span>
                <a href="<?= BASE_URL ?>/refund-and-cancel-policy.php" class="text-white-50 text-decoration-none hover-white me-2">Refund and Cancel Policy</a>
                <span class="text-white-50 me-2">&bull;</span>
                <span class="text-warning">Comfortable, Safe & Punctual Pilgrimage Bus Services</span>
            </div>
        </div>
    </div>
</footer>

<!-- ================= MOBILE BOTTOM NAVIGATION BAR (MOCKUP ACCURACY) ================= -->
<div class="mobile-bottom-nav d-md-none">
    <a href="<?= BASE_URL ?>/index.php" class="mobile-nav-item <?= (basename($_SERVER['PHP_SELF']) == 'index.php') ? 'active' : '' ?>">
        <i class="bi bi-house-door-fill"></i>
        <span>Home</span>
    </a>
    <a href="<?= BASE_URL ?>/my-bookings.php" class="mobile-nav-item <?= (basename($_SERVER['PHP_SELF']) == 'my-bookings.php') ? 'active' : '' ?>">
        <i class="bi bi-search"></i>
        <span>My Bookings</span>
    </a>
    <button type="button" class="mobile-nav-item" data-bs-toggle="modal" data-bs-target="#templeInfoModal">
        <i class="bi bi-bank2"></i>
        <span>Temple Info</span>
    </button>
    <button type="button" class="mobile-nav-item" data-bs-toggle="modal" data-bs-target="#aboutYatraModal">
        <i class="bi bi-file-earmark-text"></i>
        <span>About</span>
    </button>
    <a href="<?= BASE_URL ?>/my-bookings.php" class="mobile-nav-item">
        <i class="bi bi-person"></i>
        <span>Profile</span>
    </a>
</div>

<!-- Temple Darshan Information Modal -->
<div class="modal fade" id="templeInfoModal" tabindex="-1" aria-labelledby="templeInfoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom bg-warning bg-opacity-10">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-bank2 text-warning fs-4"></i>
                    <div>
                        <h5 class="modal-title fw-bold text-dark mb-0" id="templeInfoModalLabel">Temple Darshan Details</h5>
                        <small class="text-muted">Auspicious Pilgrimage Information</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="small text-muted text-uppercase fw-bold">Fixed Sacred Destination</label>
                    <h5 class="fw-bold text-navy mb-1"><?= htmlspecialchars($settings['destination_name'] ?? 'Sri Padmanabhaswamy Mahakshetram') ?></h5>
                    <p class="text-muted small mb-0"><i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= htmlspecialchars($settings['destination_landmark'] ?? 'East Nada Main Gopuram Arrival Bay') ?></p>
                </div>
                <hr class="my-3">
                <?php
                $popupMorningTiming = (isset($settings['darshan_morning_timing']) && $settings['darshan_morning_timing'] !== null)
                    ? trim((string)$settings['darshan_morning_timing'])
                    : '03:30 AM to 12:00 PM (Usha Pooja, Nirmalya Darshan)';
                $popupEveningTiming = (isset($settings['darshan_evening_timing']) && $settings['darshan_evening_timing'] !== null)
                    ? trim((string)$settings['darshan_evening_timing'])
                    : '05:00 PM to 08:30 PM (Deeparadhana & Athazha Pooja)';
                $popupDarshanNotice = (isset($settings['darshan_notice']) && $settings['darshan_notice'] !== null)
                    ? trim((string)$settings['darshan_notice'])
                    : 'Please follow traditional temple dress code (Dhoti/Mundu for men, Sarees/Salwar for women).';
                ?>
                <?php if ($popupMorningTiming !== '' || $popupEveningTiming !== ''): ?>
                <div class="mb-3">
                    <label class="small text-muted text-uppercase fw-bold mb-1">Holy Darshan Timings</label>
                    <div class="bg-light p-3 rounded-3 small">
                        <?php if ($popupMorningTiming !== ''): ?>
                        <div class="d-flex align-items-center gap-2 <?= ($popupEveningTiming !== '') ? 'mb-2' : '' ?>">
                            <i class="bi bi-sun text-warning fs-5"></i>
                            <div><strong>Morning Pooja:</strong> <?= htmlspecialchars($popupMorningTiming) ?></div>
                        </div>
                        <?php endif; ?>
                        <?php if ($popupEveningTiming !== ''): ?>
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-moon-stars text-primary fs-5"></i>
                            <div><strong>Evening Pooja:</strong> <?= htmlspecialchars($popupEveningTiming) ?></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="small text-muted text-uppercase fw-bold mb-1">Pilgrimage Helpline</label>
                    <div class="d-flex align-items-center gap-2 text-danger fw-bold">
                        <i class="bi bi-telephone-fill"></i>
                        <span><?= htmlspecialchars($settings['destination_contact'] ?? '+91 94470 10808') ?></span>
                    </div>
                </div>
                <?php if ($popupDarshanNotice !== ''): ?>
                <div class="alert alert-warning mb-0 small">
                    <i class="bi bi-info-circle-fill me-1"></i> <?= nl2br(htmlspecialchars($popupDarshanNotice)) ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-warning rounded-pill px-4 fw-bold text-dark w-100" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- About Yatra Modal -->
<div class="modal fade" id="aboutYatraModal" tabindex="-1" aria-labelledby="aboutYatraModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom bg-light">
                <h5 class="modal-title fw-bold text-dark mb-0" id="aboutYatraModalLabel">About <?= htmlspecialchars(APP_NAME) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 text-muted small">
                <p><strong><?= htmlspecialchars(APP_NAME) ?></strong> is dedicated to organizing convenient, safe, and spiritually enriching bus transit directly from your boarding stops to the sacred temple.</p>
                <div class="d-flex flex-column gap-2 my-3">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill text-success"></i> Direct travel to temple gates without transit changes
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill text-success"></i> Punctual departures aligned with auspicious Darshan timings
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill text-success"></i> Comfortable AC & Pushback Deluxe seating
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill text-success"></i> Instant mobile OTP booking & WhatsApp Yatra pass
                    </div>
                </div>
                <p class="mb-0">Designed for families, senior citizens, and pilgrimage groups looking for a peaceful journey.</p>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-dark rounded-pill px-4 fw-bold w-100" data-bs-dismiss="modal">Understood</button>
            </div>
        </div>
    </div>
</div>

<!-- Notification Center Modal -->
<div class="modal fade" id="notificationCenterModal" tabindex="-1" aria-labelledby="notificationModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom bg-light">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-bell-fill text-danger fs-5"></i>
                    <h5 class="modal-title fw-bold text-dark mb-0" id="notificationModalLabel">Notifications & Alerts</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex flex-column gap-3">
                    <div class="d-flex justify-content-between align-items-center pt-1">
                        <span class="small fw-bold text-uppercase text-muted" style="letter-spacing: 0.4px;">Your Notifications</span>
                        <button type="button" id="mkHeaderMarkAllReadBtn" class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold d-none" style="color: #881337;">
                            <i class="bi bi-check2-all me-1"></i>Mark all read
                        </button>
                    </div>
                    <div id="mkHeaderNotifList" class="d-flex flex-column gap-2" style="max-height: 360px; overflow-y: auto;">
                        <div class="text-center text-muted small py-3">
                            <span class="spinner-border spinner-border-sm me-1"></span> Loading notifications...
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold w-100" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<?php
$isHomePage = (basename($_SERVER['PHP_SELF'] ?? '') === 'index.php');
$pushCustomer = isset($customer) ? $customer : (class_exists('AuthService') ? AuthService::getCustomer() : null);
if ($isHomePage):
?>
<!-- Custom First-Visit Web Push Permission Popup -->
<div id="mkPushPromptPopup" class="mk-push-popup d-none" role="dialog" aria-labelledby="mkPushPopupHeading" aria-modal="false">
    <button type="button" id="mkPushCloseBtn" class="mk-push-close-btn" aria-label="Close notification prompt">
        <i class="bi bi-x-lg"></i>
    </button>
    <div class="d-flex align-items-start gap-3">
        <div class="mk-push-bell-wrap flex-shrink-0">
            <i class="bi bi-bell-fill mk-push-bell-icon"></i>
            <span class="mk-push-bell-pulse"></span>
        </div>
        <div class="flex-grow-1 pe-2">
            <h6 id="mkPushPopupHeading" class="mk-push-heading mb-1">Stay Updated with My Kshethra Yathra</h6>
            <p class="mk-push-desc mb-3">Get instant updates about temple trips, new departures, booking confirmations and important announcements.</p>
            <div id="mkPushPopupActions" class="d-flex align-items-center gap-2 flex-wrap">
                <button type="button" id="mkPushEnableBtn" class="btn mk-push-enable-btn">
                    <i class="bi bi-bell-fill me-1"></i> Enable Notifications
                </button>
                <button type="button" id="mkPushLaterBtn" class="btn btn-link text-muted text-decoration-none btn-sm fw-semibold px-2">
                    Maybe Later
                </button>
            </div>
            <div id="mkPushFeedback" class="mk-push-feedback d-none"></div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
    window.MK_PUSH_CONFIG = {
        baseUrl: <?= json_encode(BASE_URL) ?>,
        isHomePage: <?= $isHomePage ? 'true' : 'false' ?>,
        customerId: <?= $pushCustomer ? (int)$pushCustomer['id'] : 'null' ?>
    };
</script>

<!-- PWA Install App Fallback Instructions Modal -->
<div class="modal fade" id="mkInstallGuideModal" tabindex="-1" aria-labelledby="mkInstallGuideModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header text-white border-0" style="background: #881337;">
                <div class="d-flex align-items-center gap-2">
                    <img src="<?= BASE_URL ?>/assets/images/pwa-icon-192.png" alt="<?= htmlspecialchars(APP_NAME) ?>" class="rounded-3" style="width: 32px; height: 32px;">
                    <h5 class="modal-title fw-bold mb-0" id="mkInstallGuideModalLabel">Install <?= htmlspecialchars(APP_NAME) ?></h5>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" id="mkInstallGuideBody"></div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary rounded-pill px-4 fw-bold w-100" data-bs-dismiss="modal">Got It</button>
            </div>
        </div>
    </div>
</div>

<!-- Bootstrap 5 JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- Main App JS -->
<script src="<?= BASE_URL ?>/assets/js/main.js?v=<?= @filemtime(ROOT_PATH . '/assets/js/main.js') ?: time() ?>"></script>
<!-- PWA Install Manager -->
<script src="<?= BASE_URL ?>/assets/js/pwa-install.js?v=<?= @filemtime(ROOT_PATH . '/assets/js/pwa-install.js') ?: time() ?>"></script>
<!-- Web Push Notification Manager -->
<script src="<?= BASE_URL ?>/assets/js/web-push.js?v=<?= @filemtime(ROOT_PATH . '/assets/js/web-push.js') ?: time() ?>"></script>
</body>
</html>
