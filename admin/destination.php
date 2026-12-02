<?php
/**
 * Temple SetUp - Website Brand Identity, Menu Logo, Hero Banner & Fixed Destination (Admin Panel)
 */

require_once __DIR__ . '/includes/header.php';

$db = getDB();

// Auto-ensure branding columns exist on existing live databases
try {
    $existingCols = $db->query("SHOW COLUMNS FROM `settings`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('brand_name', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `brand_name` VARCHAR(150) NULL DEFAULT 'Temple Yatra'");
    }
    if (!in_array('brand_caption', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `brand_caption` VARCHAR(200) NULL DEFAULT 'A Divine Journey Together'");
    }
    if (!in_array('brand_logo', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `brand_logo` VARCHAR(255) NULL DEFAULT 'assets/images/temple_logo.png'");
    }
    if (!in_array('darshan_morning_timing', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `darshan_morning_timing` VARCHAR(255) NULL DEFAULT '03:30 AM to 12:00 PM (Usha Pooja, Nirmalya Darshan)'");
    }
    if (!in_array('darshan_evening_timing', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `darshan_evening_timing` VARCHAR(255) NULL DEFAULT '05:00 PM to 08:30 PM (Deeparadhana & Athazha Pooja)'");
    }
    if (!in_array('darshan_notice', $existingCols, true)) {
        $db->exec("ALTER TABLE `settings` ADD COLUMN `darshan_notice` TEXT NULL");
    }
} catch (Exception $e) {
    // Proceed gracefully if columns already exist or ALTER is restricted
}

// Fetch fresh settings row directly so newly added columns are always present
$currentSettings = $db->query("SELECT * FROM `settings` WHERE id = 1 LIMIT 1")->fetch() ?: $settings;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_destination') {
    // Brand Identity fields
    $brandName = trim((string)($_POST['brand_name'] ?? 'Temple Yatra'));
    $brandCaption = trim((string)($_POST['brand_caption'] ?? 'A Divine Journey Together'));
    $brandLogo = trim((string)($currentSettings['brand_logo'] ?? 'assets/images/temple_logo.png'));

    // Optional reset logo to default
    if (!empty($_POST['reset_logo'])) {
        $brandLogo = 'assets/images/temple_logo.png';
    }

    // Handle 1:1 Menu Logo Upload
    $uploadError = '';
    if (isset($_FILES['brand_logo_file']) && $_FILES['brand_logo_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['brand_logo_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $uploadError = 'Logo upload failed (Error code: ' . (int)$file['error'] . ').';
        } elseif ($file['size'] > 2 * 1024 * 1024) {
            $uploadError = 'Logo file is too large. Maximum allowed size is 2 MB.';
        } else {
            $imgInfo = @getimagesize($file['tmp_name']);
            $allowedMimes = [
                'image/png'  => 'png',
                'image/jpeg' => 'jpg',
                'image/webp' => 'webp',
                'image/gif'  => 'gif'
            ];
            if ($imgInfo === false || empty($allowedMimes[$imgInfo['mime'] ?? ''])) {
                $uploadError = 'Invalid logo image. Please upload a valid PNG, JPG, WEBP, or GIF image (1:1 square recommended).';
            } else {
                $ext = $allowedMimes[$imgInfo['mime']];
                $uploadDir = ROOT_PATH . '/assets/images/uploads';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0755, true);
                }
                if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
                    $uploadError = 'Upload directory (assets/images/uploads) is not writable on the server.';
                } else {
                    $fileName = 'logo_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                    $destPath = $uploadDir . '/' . $fileName;
                    if (move_uploaded_file($file['tmp_name'], $destPath)) {
                        // Remove old uploaded logo if it was in uploads/
                        $oldLogo = (string)($currentSettings['brand_logo'] ?? '');
                        if (str_starts_with($oldLogo, 'assets/images/uploads/')) {
                            $oldAbs = ROOT_PATH . '/' . $oldLogo;
                            if (is_file($oldAbs)) {
                                @unlink($oldAbs);
                            }
                        }
                        $brandLogo = 'assets/images/uploads/' . $fileName;
                    } else {
                        $uploadError = 'Failed to save uploaded logo image.';
                    }
                }
            }
        }
    }

    // Destination fields
    $name = trim((string)($_POST['destination_name'] ?? ''));
    $landmark = trim((string)($_POST['destination_landmark'] ?? ''));
    $address = trim((string)($_POST['destination_address'] ?? ''));
    $contact = trim((string)($_POST['destination_contact'] ?? ''));

    // Hero Section fields
    $heroTitle = trim((string)($_POST['hero_title'] ?? ''));
    $heroSubtitle = trim((string)($_POST['hero_subtitle'] ?? ''));
    $heroBadge = trim((string)($_POST['hero_badge_text'] ?? ''));
    $heroBtnText = trim((string)($_POST['hero_btn_text'] ?? 'Book Yatra Bus Now'));
    $heroBtnLink = trim((string)($_POST['hero_btn_link'] ?? '#available-buses'));

    // Holy Darshan Timings Popup Window fields
    $darshanMorning = trim((string)($_POST['darshan_morning_timing'] ?? ''));
    $darshanEvening = trim((string)($_POST['darshan_evening_timing'] ?? ''));
    $darshanNotice = trim((string)($_POST['darshan_notice'] ?? ''));
    $darshanInfo = trim(implode(' | ', array_filter([
        $darshanMorning ? 'Morning Pooja: ' . $darshanMorning : '',
        $darshanEvening ? 'Evening Pooja: ' . $darshanEvening : ''
    ])));

    if (!empty($uploadError)) {
        setFlash('error', $uploadError);
    } elseif (empty($name)) {
        setFlash('error', 'Destination temple name is required.');
    } elseif (empty($brandName)) {
        setFlash('error', 'Website Brand Name is required.');
    } else {
        $stmt = $db->prepare("
            UPDATE `settings` 
            SET `brand_name` = ?, `brand_caption` = ?, `brand_logo` = ?,
                `destination_name` = ?, `destination_landmark` = ?, `destination_address` = ?, `destination_contact` = ?,
                `hero_title` = ?, `hero_subtitle` = ?, `hero_badge_text` = ?, `hero_btn_text` = ?, `hero_btn_link` = ?,
                `temple_darshan_info` = ?, `darshan_morning_timing` = ?, `darshan_evening_timing` = ?, `darshan_notice` = ?
            WHERE id = 1
        ");
        $stmt->execute([
            $brandName, $brandCaption, $brandLogo,
            $name, $landmark, $address, $contact,
            $heroTitle, $heroSubtitle, $heroBadge, $heroBtnText, $heroBtnLink,
            $darshanInfo, $darshanMorning, $darshanEvening, $darshanNotice
        ]);
        setFlash('success', 'Temple SetUp updated successfully!');
        header('Location: ' . BASE_URL . '/admin/destination.php');
        exit;
    }
}

$settings = $currentSettings;
$displayBrandName = !empty($settings['brand_name']) ? $settings['brand_name'] : 'Temple Yatra';
$displayBrandCaption = !empty($settings['brand_caption']) ? $settings['brand_caption'] : 'A Divine Journey Together';
$displayBrandLogo = !empty($settings['brand_logo']) ? $settings['brand_logo'] : 'assets/images/temple_logo.png';
$displayLogoUrl = (preg_match('#^https?://#i', $displayBrandLogo) || str_starts_with($displayBrandLogo, '/'))
    ? $displayBrandLogo
    : BASE_URL . '/' . ltrim($displayBrandLogo, '/');
$displayMorningTiming = array_key_exists('darshan_morning_timing', $settings) && $settings['darshan_morning_timing'] !== null
    ? $settings['darshan_morning_timing']
    : '03:30 AM to 12:00 PM (Usha Pooja, Nirmalya Darshan)';
$displayEveningTiming = array_key_exists('darshan_evening_timing', $settings) && $settings['darshan_evening_timing'] !== null
    ? $settings['darshan_evening_timing']
    : '05:00 PM to 08:30 PM (Deeparadhana & Athazha Pooja)';
$displayDarshanNotice = array_key_exists('darshan_notice', $settings) && $settings['darshan_notice'] !== null
    ? $settings['darshan_notice']
    : 'Please follow traditional temple dress code (Dhoti/Mundu for men, Sarees/Salwar for women).';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h3 class="fw-extrabold text-navy mb-1">Temple SetUp</h3>
        <p class="text-muted small mb-0">Manage website brand name, caption, 1:1 menu logo, homepage announcement banner, and fixed temple destination details.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="save_destination">

            <!-- Card 1: Website Brand Identity & Menu Logo -->
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-primary text-white">Branding</span>
                        <h5 class="fw-bold mb-0 text-navy">Website Brand & Menu Logo</h5>
                    </div>
                    <p class="text-muted small mb-0">Customize the brand name, tagline caption, and square (1:1) navigation menu logo.</p>
                </div>
                <div class="card-body p-4">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Website Brand Name <span class="text-danger">*</span></label>
                            <input type="text" name="brand_name" id="brandNameInput" class="form-control fw-bold" value="<?= htmlspecialchars($displayBrandName) ?>" required placeholder="e.g. Temple Yatra">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Brand Caption</label>
                            <input type="text" name="brand_caption" id="brandCaptionInput" class="form-control" value="<?= htmlspecialchars($displayBrandCaption) ?>" placeholder="e.g. A Divine Journey Together">
                        </div>
                    </div>

                    <div class="mb-0">
                        <label class="form-label small fw-bold">Menu Logo (1:1 Square — Browse & Upload)</label>
                        <div class="d-flex align-items-center gap-3 flex-wrap p-3 bg-light rounded-3 border">
                            <div class="flex-shrink-0">
                                <img src="<?= htmlspecialchars($displayLogoUrl) ?>" alt="Current Logo" id="logoUploadPreview"
                                     style="width: 64px; height: 64px; aspect-ratio: 1 / 1; object-fit: cover; border-radius: 10px; border: 2px solid #f59e0b; background: #fff;">
                            </div>
                            <div class="flex-grow-1">
                                <input type="file" name="brand_logo_file" id="brandLogoFileInput" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp,image/gif">
                                <div class="form-text small mt-1">
                                    Recommended: <strong>1:1 square image</strong> (e.g. 256×256 or 512×512 px), PNG / JPG / WEBP, max 2 MB.
                                </div>
                                <?php if ($displayBrandLogo !== 'assets/images/temple_logo.png'): ?>
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="checkbox" name="reset_logo" value="1" id="resetLogoCheck">
                                        <label class="form-check-label small text-muted" for="resetLogoCheck">Reset to default temple logo</label>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 2: Homepage Hero & Top Announcement Section -->
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-danger text-white">Banner</span>
                        <h5 class="fw-bold mb-0 text-navy">Homepage Announcement & Hero Text</h5>
                    </div>
                    <p class="text-muted small mb-0">Manage the top announcement bar, hero banner title, spiritual badge subtitle, and darshan notes.</p>
                </div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Hero Spiritual Badge Subtitle</label>
                        <input type="text" name="hero_badge_text" id="heroBadgeInput" class="form-control" value="<?= htmlspecialchars($settings['hero_badge_text'] ?? '') ?>" placeholder="e.g. Daily Temple Special • Safe & Punctual Transit">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Hero Banner Title <span class="text-danger">*</span></label>
                        <input type="text" name="hero_title" id="heroTitleInput" class="form-control fw-bold" value="<?= htmlspecialchars($settings['hero_title'] ?? '') ?>" required placeholder="e.g. Visit the Divine Abode - Temple Yatra">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Hero Description / Subtitle</label>
                        <textarea name="hero_subtitle" class="form-control" rows="2" placeholder="Brief devotional description for devotees"><?= htmlspecialchars($settings['hero_subtitle'] ?? '') ?></textarea>
                    </div>

                    <div class="row g-3 mb-0">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Hero Button Text</label>
                            <input type="text" name="hero_btn_text" class="form-control" value="<?= htmlspecialchars($settings['hero_btn_text'] ?? 'Book Yatra Bus Now') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Hero Button Link / URL <span class="text-danger">*</span></label>
                            <input type="text" name="hero_btn_link" class="form-control font-monospace" value="<?= htmlspecialchars($settings['hero_btn_link'] ?? '#available-buses') ?>" placeholder="e.g. #available-buses or /bus/bus-details.php?id=1">
                            <div class="form-text small">Anchor link (e.g. <code>#available-buses</code>) or specific URL.</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 3: Holy Darshan Timings Popup Window -->
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-info text-dark fw-bold">Temple Info Popup</span>
                        <h5 class="fw-bold mb-0 text-navy">Holy Darshan Timings Popup Window</h5>
                    </div>
                    <p class="text-muted small mb-0">Controls the Morning Pooja, Evening Pooja, and guidelines shown in the "Temple Info" popup window.</p>
                </div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-bold"><i class="bi bi-sun text-warning me-1"></i> Morning Pooja Timing</label>
                        <input type="text" name="darshan_morning_timing" class="form-control" value="<?= htmlspecialchars($displayMorningTiming) ?>" placeholder="e.g. 03:30 AM to 12:00 PM (Usha Pooja, Nirmalya Darshan)">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold"><i class="bi bi-moon-stars text-primary me-1"></i> Evening Pooja Timing</label>
                        <input type="text" name="darshan_evening_timing" class="form-control" value="<?= htmlspecialchars($displayEveningTiming) ?>" placeholder="e.g. 05:00 PM to 08:30 PM (Deeparadhana & Athazha Pooja)">
                    </div>

                    <div class="mb-0">
                        <label class="form-label small fw-bold"><i class="bi bi-info-circle-fill text-warning me-1"></i> Temple Dress Code / Guidelines Notice</label>
                        <textarea name="darshan_notice" class="form-control" rows="2" placeholder="e.g. Please follow traditional temple dress code (Dhoti/Mundu for men, Sarees/Salwar for women)."><?= htmlspecialchars($displayDarshanNotice) ?></textarea>
                        <div class="form-text small">Leave blank to hide the notice box in the Temple Info popup.</div>
                    </div>
                </div>
            </div>

            <!-- Card 3: Predefined Fixed Temple Destination -->
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-header bg-white border-0 pt-4 px-4 pb-0">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-warning text-dark fw-bold">Destination</span>
                        <h5 class="fw-bold mb-0 text-navy">Sacred Temple Details</h5>
                    </div>
                    <p class="text-muted small mb-0">The single predefined service destination shown across passes and boarding stops.</p>
                </div>
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Temple Destination Name <span class="text-danger">*</span></label>
                        <input type="text" name="destination_name" class="form-control" value="<?= htmlspecialchars($settings['destination_name']) ?>" required placeholder="e.g. Sri Padmanabhaswamy Mahakshetram">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Arrival Landmark / Gopuram Entrance</label>
                        <input type="text" name="destination_landmark" class="form-control" value="<?= htmlspecialchars($settings['destination_landmark']) ?>" placeholder="e.g. East Nada (Kizhakkekotta) Main Gopuram Arrival Bay">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Temple Full Address</label>
                        <textarea name="destination_address" class="form-control" rows="2"><?= htmlspecialchars($settings['destination_address']) ?></textarea>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-bold">Yatra Helpline Contact</label>
                        <input type="text" name="destination_contact" class="form-control" value="<?= htmlspecialchars($settings['destination_contact']) ?>" placeholder="e.g. +91 94470 10808">
                    </div>

                    <button type="submit" class="btn btn-primary rounded-pill px-5 fw-bold">
                        <i class="bi bi-check2-circle me-1"></i> Save Temple SetUp
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Live Preview Card -->
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 sticky-top bg-white" style="top: 85px;">
            <div class="card-header bg-navy text-white p-4 rounded-top-4">
                <h5 class="fw-bold mb-0"><i class="bi bi-eye me-1 text-warning"></i> Customer Live Preview</h5>
                <small class="text-white-50">How header & destination look on website</small>
            </div>
            <div class="card-body p-4">
                <!-- Menu Header Brand Preview -->
                <div class="p-3 bg-white rounded-3 border mb-3 d-flex align-items-center gap-2 shadow-sm">
                    <img src="<?= htmlspecialchars($displayLogoUrl) ?>" alt="Logo Preview" id="livePreviewLogo"
                         style="width: 42px; height: 42px; aspect-ratio: 1 / 1; object-fit: cover; border-radius: 8px; border: 1px solid #e2e8f0;">
                    <div>
                        <strong class="d-block text-dark lh-1" id="livePreviewBrandName"><?= htmlspecialchars($displayBrandName) ?></strong>
                        <small class="text-muted" id="livePreviewBrandCaption" style="font-size: 0.72rem;"><?= htmlspecialchars($displayBrandCaption) ?></small>
                    </div>
                </div>

                <!-- Top Announcement Preview -->
                <div class="p-3 bg-light rounded-3 border mb-3">
                    <span class="badge bg-warning text-dark mb-1 small" id="livePreviewBadge"><?= htmlspecialchars($settings['hero_badge_text'] ?? 'Daily Temple Special') ?></span>
                    <h6 class="fw-bold text-navy mt-1 mb-1" id="livePreviewHeroTitle"><?= htmlspecialchars($settings['hero_title']) ?></h6>
                    <p class="small text-muted mb-2"><?= htmlspecialchars($settings['hero_subtitle']) ?></p>
                    <a href="#" class="btn btn-sm btn-danger rounded-pill px-3 fw-bold disabled">
                        <?= htmlspecialchars($settings['hero_btn_text'] ?? 'Book Yatra Bus') ?> →
                    </a>
                </div>

                <div class="p-3 bg-danger bg-opacity-10 border border-danger rounded-3">
                    <div class="d-flex align-items-center gap-1 text-danger fw-bold small mb-1">
                        <i class="bi bi-bank2 me-1"></i> Fixed Temple Destination
                    </div>
                    <strong class="text-navy d-block"><?= htmlspecialchars($settings['destination_name']) ?></strong>
                    <div class="small text-muted mt-1"><?= htmlspecialchars($settings['destination_landmark']) ?></div>
                    <div class="small text-danger fw-bold mt-2"><i class="bi bi-telephone-fill me-1"></i> <?= htmlspecialchars($settings['destination_contact']) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const fileInput = document.getElementById('brandLogoFileInput');
    const uploadPreview = document.getElementById('logoUploadPreview');
    const liveLogo = document.getElementById('livePreviewLogo');
    const brandNameInput = document.getElementById('brandNameInput');
    const brandCaptionInput = document.getElementById('brandCaptionInput');
    const heroTitleInput = document.getElementById('heroTitleInput');
    const heroBadgeInput = document.getElementById('heroBadgeInput');

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            const file = this.files && this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function (e) {
                if (uploadPreview) uploadPreview.src = e.target.result;
                if (liveLogo) liveLogo.src = e.target.result;
            };
            reader.readAsDataURL(file);
        });
    }

    brandNameInput?.addEventListener('input', function () {
        document.getElementById('livePreviewBrandName').textContent = this.value || 'Temple Yatra';
    });
    brandCaptionInput?.addEventListener('input', function () {
        document.getElementById('livePreviewBrandCaption').textContent = this.value || 'A Divine Journey Together';
    });
    heroTitleInput?.addEventListener('input', function () {
        document.getElementById('livePreviewHeroTitle').textContent = this.value;
    });
    heroBadgeInput?.addEventListener('input', function () {
        document.getElementById('livePreviewBadge').textContent = this.value;
    });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
