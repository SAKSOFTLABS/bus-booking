<?php
/**
 * Admin Console: Web Push Notifications, Templates, Scheduling & Subscriber Analytics
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/webpush.php';

// AJAX Endpoint: Delivery Details Modal Data
if (isset($_GET['ajax_details'])) {
    AuthService::requireAdminAuth();
    WebPushService::ensureSchema();
    header('Content-Type: application/json; charset=utf-8');

    $nid = (int)$_GET['ajax_details'];
    $db = getDB();
    $nStmt = $db->prepare("SELECT * FROM `push_notifications` WHERE `id` = ? LIMIT 1");
    $nStmt->execute([$nid]);
    $campaign = $nStmt->fetch();

    if (!$campaign) {
        echo json_encode(['success' => false, 'message' => 'Notification campaign not found.']);
        exit;
    }

    $dStmt = $db->prepare("
        SELECT d.*, s.browser_name, s.platform, s.endpoint, u.name AS full_name, u.phone
        FROM `push_notification_deliveries` d
        LEFT JOIN `push_subscriptions` s ON d.subscription_id = s.id
        LEFT JOIN `customers` u ON s.user_id = u.id
        WHERE d.notification_id = ?
        ORDER BY d.id DESC
        LIMIT 200
    ");
    $dStmt->execute([$nid]);
    $deliveries = $dStmt->fetchAll();

    foreach ($deliveries as &$row) {
        if (!empty($row['endpoint']) && strlen($row['endpoint']) > 55) {
            $row['endpoint_short'] = substr($row['endpoint'], 0, 42) . '...' . substr($row['endpoint'], -10);
        } else {
            $row['endpoint_short'] = $row['endpoint'] ?? '';
        }
        unset($row['endpoint']);
    }

    echo json_encode([
        'success' => true,
        'campaign' => $campaign,
        'deliveries' => $deliveries
    ]);
    exit;
}

require_once __DIR__ . '/includes/header.php';

WebPushService::ensureSchema();
$db = getDB();
$csrfToken = getCsrfToken();

$activeTab = $_GET['tab'] ?? ($_POST['tab'] ?? 'compose');
if (!in_array($activeTab, ['compose', 'history', 'subscribers', 'templates'], true)) {
    $activeTab = 'compose';
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedToken)) {
        setFlash('danger', 'Security verification (CSRF) failed. Please refresh and try again.');
        header('Location: ' . BASE_URL . '/admin/push-notifications.php?tab=' . urlencode($activeTab));
        exit;
    }

    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'send_notification') {
            $sendMode = $_POST['send_mode'] ?? 'immediate';
            $imageUrl = trim((string)($_POST['image_url'] ?? ''));
            $iconUrl = trim((string)($_POST['icon_url'] ?? ''));

            // Handle optional uploaded notification image
            if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
                $tmpPath = $_FILES['image_file']['tmp_name'];
                $size = (int)$_FILES['image_file']['size'];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($tmpPath);
                $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

                if (!isset($allowedMimes[$mime])) {
                    throw new RuntimeException('Uploaded image must be JPG, PNG, WEBP, or GIF.');
                }
                if ($size > 2 * 1024 * 1024) {
                    throw new RuntimeException('Notification image must be under 2 MB.');
                }

                $uploadDir = ROOT_PATH . '/assets/images/uploads/push';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0755, true);
                }
                $filename = 'push_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$mime];
                $dest = $uploadDir . '/' . $filename;
                if (!move_uploaded_file($tmpPath, $dest)) {
                    throw new RuntimeException('Failed to save uploaded notification image.');
                }
                $imageUrl = 'assets/images/uploads/push/' . $filename;
            }

            $scheduledAt = null;
            if ($sendMode === 'scheduled') {
                $schedDate = trim((string)($_POST['scheduled_date'] ?? ''));
                $schedTime = trim((string)($_POST['scheduled_time'] ?? ''));
                $scheduledAt = ($schedDate !== '' && $schedTime !== '') ? ($schedDate . ' ' . $schedTime . ':00') : '';
            }

            $result = WebPushService::createAndProcessNotification([
                'title' => $_POST['title'] ?? '',
                'message' => $_POST['message'] ?? '',
                'image_url' => $imageUrl,
                'icon_url' => $iconUrl,
                'target_url' => $_POST['target_url'] ?? 'index.php',
                'audience_type' => $_POST['audience_type'] ?? 'all',
                'selected_user_ids' => $_POST['selected_user_ids'] ?? [],
                'send_mode' => $sendMode,
                'scheduled_at' => $scheduledAt,
                'idempotency_key' => $_POST['idempotency_key'] ?? '',
                'admin_id' => $admin['id'] ?? null,
                'test_subscription_id' => !empty($_POST['test_subscription_id']) ? (int)$_POST['test_subscription_id'] : null
            ]);

            if (!empty($result['scheduled'])) {
                setFlash('success', $result['message']);
                $activeTab = 'history';
            } elseif (!empty($result['in_app_only'])) {
                setFlash('success', 'Notification posted to respective users\' Header Notification Bell! (0 active browser push subscriptions matched.)');
                $activeTab = 'history';
            } elseif (!empty($result['success'])) {
                $msg = "Notification dispatched! Targeted: {$result['total_targeted']}, Push Service Accepted: {$result['accepted_count']}, Failed: {$result['failed_count']}";
                if (!empty($result['expired_deactivated'])) {
                    $msg .= " (Auto-deactivated {$result['expired_deactivated']} expired subscriptions)";
                }
                setFlash('success', $msg);
                $activeTab = 'history';
            } else {
                setFlash('warning', $result['message'] ?? 'No notifications could be dispatched.');
            }
        } elseif ($action === 'cancel_scheduled') {
            $nid = (int)($_POST['notification_id'] ?? 0);
            $stmt = $db->prepare("UPDATE `push_notifications` SET `status` = 'cancelled' WHERE `id` = ? AND `status` = 'pending'");
            $stmt->execute([$nid]);
            setFlash($stmt->rowCount() > 0 ? 'success' : 'warning', $stmt->rowCount() > 0 ? "Scheduled notification #{$nid} cancelled." : 'Unable to cancel (already processed or not found).');
            $activeTab = 'history';
        } elseif ($action === 'run_due_now') {
            $processed = WebPushService::runDueScheduledNotifications();
            setFlash('success', 'Processed ' . count($processed) . ' due scheduled notification(s).');
            $activeTab = 'history';
        } elseif ($action === 'toggle_subscription') {
            $sid = (int)($_POST['subscription_id'] ?? 0);
            $newState = (int)($_POST['new_state'] ?? 0);
            $db->prepare("UPDATE `push_subscriptions` SET `is_active` = ? WHERE `id` = ?")->execute([$newState ? 1 : 0, $sid]);
            setFlash('success', $newState ? 'Subscription reactivated.' : 'Subscription deactivated.');
            $activeTab = 'subscribers';
        } elseif ($action === 'delete_subscription') {
            $sid = (int)($_POST['subscription_id'] ?? 0);
            $db->prepare("DELETE FROM `push_subscriptions` WHERE `id` = ?")->execute([$sid]);
            setFlash('success', 'Subscription removed permanently.');
            $activeTab = 'subscribers';
        } elseif ($action === 'cleanup_inactive') {
            $deleted = $db->exec("DELETE FROM `push_subscriptions` WHERE `is_active` = 0");
            setFlash('success', "Removed {$deleted} inactive/expired subscription record(s).");
            $activeTab = 'subscribers';
        } elseif ($action === 'update_template') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $tplTitle = trim((string)($_POST['template_title'] ?? ''));
            $tplMsg = trim((string)($_POST['template_message'] ?? ''));
            $tplUrl = sanitizeTargetUrl($_POST['template_url'] ?? 'index.php', 'index.php');
            if ($tplTitle === '' || $tplMsg === '') {
                throw new RuntimeException('Template title and message cannot be empty.');
            }
            $db->prepare("UPDATE `push_templates` SET `title` = ?, `message` = ?, `target_url` = ? WHERE `id` = ?")
               ->execute([$tplTitle, $tplMsg, $tplUrl, $tid]);
            setFlash('success', 'Notification template updated.');
            $activeTab = 'templates';
        } elseif ($action === 'update_vapid_subject') {
            $subj = trim((string)($_POST['vapid_subject'] ?? ''));
            if (!preg_match('#^(mailto:|https://)#i', $subj)) {
                throw new RuntimeException('VAPID Subject must start with mailto: or https://');
            }
            $db->prepare("UPDATE `settings` SET `vapid_subject` = ? WHERE `id` = 1")->execute([$subj]);
            setFlash('success', 'VAPID contact subject updated.');
            $activeTab = 'templates';
        } elseif ($action === 'rotate_vapid_keys') {
            $keys = WebPushService::generateVapidKeys();
            $db->prepare("UPDATE `settings` SET `vapid_public_key` = ?, `vapid_private_key` = ? WHERE `id` = 1")
               ->execute([$keys['publicKey'], $keys['privateKey']]);
            setFlash('warning', 'New VAPID keypair generated and saved. Note: existing browser subscriptions tied to the previous key will automatically refresh on their next visit.');
            $activeTab = 'templates';
        }
    } catch (Throwable $e) {
        setFlash('danger', $e->getMessage());
    }

    header('Location: ' . BASE_URL . '/admin/push-notifications.php?tab=' . urlencode($activeTab));
    exit;
}

// --- Analytics Queries (Module 4D) ---
$subStats = $db->query("
    SELECT
        COUNT(*) AS total_subs,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_subs,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS inactive_subs,
        SUM(CASE WHEN is_active = 1 AND user_id IS NOT NULL THEN 1 ELSE 0 END) AS registered_active,
        SUM(CASE WHEN is_active = 1 AND user_id IS NULL THEN 1 ELSE 0 END) AS guest_active
    FROM `push_subscriptions`
")->fetch();

$notifStats = $db->query("
    SELECT
        SUM(CASE WHEN status IN ('sent', 'partial', 'failed') THEN 1 ELSE 0 END) AS total_campaigns,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_scheduled,
        COALESCE(SUM(accepted_count), 0) AS total_accepted,
        COALESCE(SUM(failed_count), 0) AS total_failed,
        COALESCE(SUM(click_count), 0) AS total_clicks
    FROM `push_notifications`
")->fetch();

$totalAccepted = (int)($notifStats['total_accepted'] ?? 0);
$totalClicks = (int)($notifStats['total_clicks'] ?? 0);
$ctrPercent = $totalAccepted > 0 ? round(($totalClicks / $totalAccepted) * 100, 1) : 0;

// --- Templates & VAPID ---
$templates = $db->query("SELECT * FROM `push_templates` ORDER BY `id` ASC")->fetchAll();
$vapidConfig = WebPushService::getVapidConfig();

// --- Registered Customers for Selected Users Targeting & Test Subscribers ---
$registeredUsersForTargeting = $db->query("
    SELECT u.id, u.name AS full_name, u.phone, COUNT(ps.id) AS active_devices
    FROM `customers` u
    LEFT JOIN `push_subscriptions` ps ON ps.user_id = u.id AND ps.is_active = 1
    GROUP BY u.id
    ORDER BY active_devices DESC, u.name ASC, u.id DESC
")->fetchAll();

$activeSubscribersForTest = $db->query("
    SELECT ps.id, ps.browser_name, ps.platform, ps.subscribed_at, u.name AS full_name, u.phone
    FROM `push_subscriptions` ps
    LEFT JOIN `customers` u ON ps.user_id = u.id
    WHERE ps.is_active = 1
    ORDER BY ps.id DESC
    LIMIT 50
")->fetchAll();

// --- Pending Scheduled Campaigns (Module 6) ---
$pendingScheduled = $db->query("
    SELECT * FROM `push_notifications`
    WHERE `status` = 'pending' AND `send_mode` = 'scheduled'
    ORDER BY `scheduled_at` ASC
")->fetchAll();

// --- History Tab Filtering, Sorting & Pagination (Module 4B) ---
$hSearch = trim((string)($_GET['h_search'] ?? ''));
$hStatus = trim((string)($_GET['h_status'] ?? ''));
$hFrom = trim((string)($_GET['h_from'] ?? ''));
$hTo = trim((string)($_GET['h_to'] ?? ''));
$hSort = $_GET['h_sort'] ?? 'newest';
$hPage = max(1, (int)($_GET['h_page'] ?? 1));
$hLimit = 15;
$hOffset = ($hPage - 1) * $hLimit;

$hWhere = ["1=1"];
$hParams = [];
if ($hSearch !== '') {
    $hWhere[] = "(title LIKE ? OR message LIKE ?)";
    $hParams[] = "%{$hSearch}%";
    $hParams[] = "%{$hSearch}%";
}
if ($hStatus !== '' && in_array($hStatus, ['pending', 'processing', 'sent', 'partial', 'failed', 'cancelled'], true)) {
    $hWhere[] = "status = ?";
    $hParams[] = $hStatus;
}
if ($hFrom !== '') {
    $hWhere[] = "DATE(COALESCE(sent_at, scheduled_at, created_at)) >= ?";
    $hParams[] = $hFrom;
}
if ($hTo !== '') {
    $hWhere[] = "DATE(COALESCE(sent_at, scheduled_at, created_at)) <= ?";
    $hParams[] = $hTo;
}
$hWhereSql = implode(' AND ', $hWhere);

$hSortMap = [
    'newest' => 'id DESC',
    'oldest' => 'id ASC',
    'targeted_desc' => 'total_targeted DESC, id DESC',
    'accepted_desc' => 'accepted_count DESC, id DESC',
    'clicks_desc' => 'click_count DESC, id DESC'
];
$hOrderSql = $hSortMap[$hSort] ?? 'id DESC';

$hCountStmt = $db->prepare("SELECT COUNT(*) FROM `push_notifications` WHERE {$hWhereSql}");
$hCountStmt->execute($hParams);
$hTotalRows = (int)$hCountStmt->fetchColumn();
$hTotalPages = max(1, (int)ceil($hTotalRows / $hLimit));

$hListStmt = $db->prepare("SELECT * FROM `push_notifications` WHERE {$hWhereSql} ORDER BY {$hOrderSql} LIMIT {$hLimit} OFFSET {$hOffset}");
$hListStmt->execute($hParams);
$historyRows = $hListStmt->fetchAll();

// --- Subscribers Tab Filtering & Pagination (Module 4C) ---
$sSearch = trim((string)($_GET['s_search'] ?? ''));
$sStatus = trim((string)($_GET['s_status'] ?? ''));
$sType = trim((string)($_GET['s_type'] ?? ''));
$sBrowser = trim((string)($_GET['s_browser'] ?? ''));
$sPlatform = trim((string)($_GET['s_platform'] ?? ''));
$sPage = max(1, (int)($_GET['s_page'] ?? 1));
$sLimit = 20;
$sOffset = ($sPage - 1) * $sLimit;

$sWhere = ["1=1"];
$sParams = [];
if ($sSearch !== '') {
    $sWhere[] = "(ps.device_info LIKE ? OR ps.endpoint LIKE ? OR u.name LIKE ? OR u.phone LIKE ?)";
    $like = "%{$sSearch}%";
    array_push($sParams, $like, $like, $like, $like);
}
if ($sStatus === 'active') {
    $sWhere[] = "ps.is_active = 1";
} elseif ($sStatus === 'inactive') {
    $sWhere[] = "ps.is_active = 0";
}
if ($sType === 'registered') {
    $sWhere[] = "ps.user_id IS NOT NULL";
} elseif ($sType === 'guest') {
    $sWhere[] = "ps.user_id IS NULL";
}
if ($sBrowser !== '') {
    $sWhere[] = "ps.browser_name = ?";
    $sParams[] = $sBrowser;
}
if ($sPlatform !== '') {
    $sWhere[] = "ps.platform = ?";
    $sParams[] = $sPlatform;
}
$sWhereSql = implode(' AND ', $sWhere);

$sCountStmt = $db->prepare("
    SELECT COUNT(*)
    FROM `push_subscriptions` ps
    LEFT JOIN `customers` u ON ps.user_id = u.id
    WHERE {$sWhereSql}
");
$sCountStmt->execute($sParams);
$sTotalRows = (int)$sCountStmt->fetchColumn();
$sTotalPages = max(1, (int)ceil($sTotalRows / $sLimit));

$sListStmt = $db->prepare("
    SELECT ps.*, u.name AS full_name, u.phone
    FROM `push_subscriptions` ps
    LEFT JOIN `customers` u ON ps.user_id = u.id
    WHERE {$sWhereSql}
    ORDER BY ps.id DESC
    LIMIT {$sLimit} OFFSET {$sOffset}
");
$sListStmt->execute($sParams);
$subscriberRows = $sListStmt->fetchAll();

$distinctBrowsers = $db->query("SELECT DISTINCT browser_name FROM `push_subscriptions` WHERE browser_name IS NOT NULL ORDER BY browser_name")->fetchAll(PDO::FETCH_COLUMN);
$distinctPlatforms = $db->query("SELECT DISTINCT platform FROM `push_subscriptions` WHERE platform IS NOT NULL ORDER BY platform")->fetchAll(PDO::FETCH_COLUMN);

$defaultLogoUrl = APP_LOGO;
if (!preg_match('#^https?://#i', $defaultLogoUrl) && !str_starts_with($defaultLogoUrl, '/')) {
    $defaultLogoUrl = BASE_URL . '/' . ltrim($defaultLogoUrl, '/');
}
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h3 class="fw-bold mb-1" style="color: #881337;"><i class="bi bi-broadcast-pin me-2"></i>Web Push Notifications</h3>
        <p class="text-muted small mb-0">Engage devotees with instant browser &amp; mobile push alerts, scheduled announcements, and subscriber insights.</p>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <span class="badge rounded-pill <?= $vapidConfig['isConfigured'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger' ?> px-3 py-2">
            <i class="bi bi-shield-check me-1"></i><?= $vapidConfig['isConfigured'] ? 'VAPID Keys Active' : 'VAPID Missing' ?>
        </span>
        <button type="button" id="adminSubscribeSelfBtn" class="btn btn-sm btn-outline-danger rounded-pill fw-bold px-3">
            <i class="bi bi-bell-plus me-1"></i> Subscribe This Browser for Testing
        </button>
    </div>
</div>

<!-- Module 4D: Notification Analytics Cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #881337 !important;">
            <div class="text-muted small fw-semibold mb-1">Total Subscribers</div>
            <div class="fs-3 fw-bold text-dark"><?= (int)($subStats['total_subs'] ?? 0) ?></div>
            <div class="small text-success fw-semibold"><?= (int)($subStats['active_subs'] ?? 0) ?> Active &bull; <?= (int)($subStats['inactive_subs'] ?? 0) ?> Inactive</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #ea580c !important;">
            <div class="text-muted small fw-semibold mb-1">Subscriber Split</div>
            <div class="fs-4 fw-bold text-dark"><?= (int)($subStats['registered_active'] ?? 0) ?> <span class="fs-6 text-muted fw-normal">/ <?= (int)($subStats['guest_active'] ?? 0) ?></span></div>
            <div class="small text-muted">Registered / Guest (Active)</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #FFC107 !important;">
            <div class="text-muted small fw-semibold mb-1">Notifications Sent</div>
            <div class="fs-3 fw-bold text-dark"><?= (int)($notifStats['total_campaigns'] ?? 0) ?></div>
            <div class="small text-warning fw-semibold"><?= (int)($notifStats['pending_scheduled'] ?? 0) ?> Scheduled Pending</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #16a34a !important;">
            <div class="text-muted small fw-semibold mb-1" title="HTTP 200/201/202 accepted by push service (FCM/Mozilla/Apple)">Push Service Accepted</div>
            <div class="fs-3 fw-bold text-success"><?= $totalAccepted ?></div>
            <div class="text-muted" style="font-size: 0.7rem; line-height: 1.2;">Accepted by gateway (device display depends on online state)</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #dc2626 !important;">
            <div class="text-muted small fw-semibold mb-1">Failed Push Requests</div>
            <div class="fs-3 fw-bold text-danger"><?= (int)($notifStats['total_failed'] ?? 0) ?></div>
            <div class="small text-muted">Auto-cleaned if 404/410</div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100" style="border-top: 3px solid #0284c7 !important;">
            <div class="text-muted small fw-semibold mb-1">Click-Throughs</div>
            <div class="fs-3 fw-bold text-primary"><?= $totalClicks ?></div>
            <div class="small text-primary fw-semibold"><?= $ctrPercent ?>% CTR (vs accepted)</div>
        </div>
    </div>
</div>

<!-- Navigation Tabs -->
<ul class="nav nav-pills gap-2 mb-4 bg-white p-2 rounded-4 shadow-sm border">
    <li class="nav-item">
        <a class="nav-link rounded-pill fw-bold <?= $activeTab === 'compose' ? 'active' : 'text-dark' ?>"
           style="<?= $activeTab === 'compose' ? 'background:#881337; color:#fff;' : '' ?>"
           href="?tab=compose"><i class="bi bi-send-fill me-1"></i> Send &amp; Schedule</a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill fw-bold <?= $activeTab === 'history' ? 'active' : 'text-dark' ?>"
           style="<?= $activeTab === 'history' ? 'background:#881337; color:#fff;' : '' ?>"
           href="?tab=history"><i class="bi bi-clock-history me-1"></i> History &amp; Scheduled
            <?php if ((int)($notifStats['pending_scheduled'] ?? 0) > 0): ?>
                <span class="badge bg-warning text-dark ms-1"><?= (int)$notifStats['pending_scheduled'] ?></span>
            <?php endif; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill fw-bold <?= $activeTab === 'subscribers' ? 'active' : 'text-dark' ?>"
           style="<?= $activeTab === 'subscribers' ? 'background:#881337; color:#fff;' : '' ?>"
           href="?tab=subscribers"><i class="bi bi-people-fill me-1"></i> Subscribers (<?= (int)($subStats['active_subs'] ?? 0) ?>)</a>
    </li>
    <li class="nav-item">
        <a class="nav-link rounded-pill fw-bold <?= $activeTab === 'templates' ? 'active' : 'text-dark' ?>"
           style="<?= $activeTab === 'templates' ? 'background:#881337; color:#fff;' : '' ?>"
           href="?tab=templates"><i class="bi bi-file-earmark-richtext me-1"></i> Templates &amp; VAPID Setup</a>
    </li>
</ul>

<?php if ($activeTab === 'compose'): ?>
<!-- ==================== TAB A: SEND & SCHEDULE NOTIFICATION ==================== -->
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom py-3 px-4">
                <h5 class="fw-bold mb-0" style="color: #881337;"><i class="bi bi-megaphone-fill me-2 text-warning"></i>Compose Push Notification</h5>
            </div>
            <div class="card-body p-4">
                <form id="pushComposeForm" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="send_notification">
                    <input type="hidden" name="tab" value="compose">
                    <input type="hidden" name="send_mode" id="formSendMode" value="immediate">
                    <input type="hidden" name="idempotency_key" id="formIdempotencyKey" value="<?= htmlspecialchars(bin2hex(random_bytes(16))) ?>">

                    <!-- Quick Template Selector -->
                    <div class="mb-3 p-3 rounded-3" style="background: #fdf2f5; border: 1px solid #f2c6d4;">
                        <label class="form-label small fw-bold text-dark mb-1"><i class="bi bi-lightning-charge-fill text-warning me-1"></i>Load Saved Template (Optional)</label>
                        <select id="templatePicker" class="form-select form-select-sm">
                            <option value="">-- Choose a notification template to auto-fill --</option>
                            <?php foreach ($templates as $tpl): ?>
                                <option value="<?= (int)$tpl['id'] ?>"
                                        data-title="<?= htmlspecialchars($tpl['title']) ?>"
                                        data-message="<?= htmlspecialchars($tpl['message']) ?>"
                                        data-url="<?= htmlspecialchars($tpl['target_url'] ?? 'index.php') ?>">
                                    <?= htmlspecialchars($tpl['name']) ?> &mdash; <?= htmlspecialchars($tpl['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">Notification Title <span class="text-danger">*</span></label>
                        <input type="text" name="title" id="notifTitle" class="form-control" maxlength="160" required placeholder="e.g., New Temple Trip Available!">
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between">
                            <label class="form-label fw-bold small">Notification Message <span class="text-danger">*</span></label>
                            <span class="small text-muted" id="msgCharCount">0 chars</span>
                        </div>
                        <textarea name="message" id="notifMessage" class="form-control" rows="3" maxlength="500" required placeholder="Enter a clear, concise pilgrimage announcement..."></textarea>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Target URL (Destination on Click)</label>
                            <input type="text" name="target_url" id="notifTargetUrl" class="form-control" value="index.php" placeholder="index.php or https://bus.mykshethra.com/...">
                            <div class="mt-1 d-flex gap-1 flex-wrap">
                                <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill py-0 px-2 quick-url-btn" data-url="index.php">Home</button>
                                <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill py-0 px-2 quick-url-btn" data-url="index.php#available-buses">Available Buses</button>
                                <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill py-0 px-2 quick-url-btn" data-url="my-bookings.php">My Bookings</button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Notification Icon URL</label>
                            <input type="text" name="icon_url" id="notifIconUrl" class="form-control" value="<?= htmlspecialchars(APP_LOGO) ?>">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Notification Banner Image URL (Optional)</label>
                            <input type="text" name="image_url" id="notifImageUrl" class="form-control" placeholder="https://... or leave blank">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small">Or Upload Image (JPG/PNG/WEBP, max 2MB)</label>
                            <input type="file" name="image_file" id="notifImageFile" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                        </div>
                    </div>

                    <!-- Audience Selection -->
                    <div class="mb-3">
                        <label class="form-label fw-bold small">Audience Selection</label>
                        <div class="row g-2">
                            <div class="col-6 col-sm-3">
                                <input type="radio" class="btn-check audience-radio" name="audience_type" id="audAll" value="all" checked>
                                <label class="btn btn-outline-secondary w-100 py-2 small fw-semibold" for="audAll">All Subscribers (<?= (int)($subStats['active_subs'] ?? 0) ?>)</label>
                            </div>
                            <div class="col-6 col-sm-3">
                                <input type="radio" class="btn-check audience-radio" name="audience_type" id="audReg" value="registered">
                                <label class="btn btn-outline-secondary w-100 py-2 small fw-semibold" for="audReg">Registered (<?= (int)($subStats['registered_active'] ?? 0) ?>)</label>
                            </div>
                            <div class="col-6 col-sm-3">
                                <input type="radio" class="btn-check audience-radio" name="audience_type" id="audGuest" value="guest">
                                <label class="btn btn-outline-secondary w-100 py-2 small fw-semibold" for="audGuest">Guests (<?= (int)($subStats['guest_active'] ?? 0) ?>)</label>
                            </div>
                            <div class="col-6 col-sm-3">
                                <input type="radio" class="btn-check audience-radio" name="audience_type" id="audSel" value="selected">
                                <label class="btn btn-outline-secondary w-100 py-2 small fw-semibold" for="audSel">Selected Users</label>
                            </div>
                        </div>
                    </div>

                    <!-- Selected Users Multi-Select (hidden unless 'selected') -->
                    <div id="selectedUsersBox" class="mb-3 p-3 rounded-3 bg-light border d-none">
                        <label class="form-label small fw-bold mb-1">Choose Registered Subscribers (Hold Ctrl/Cmd to multi-select)</label>
                        <select name="selected_user_ids[]" id="selectedUserSelect" class="form-select form-select-sm" multiple size="5">
                            <?php foreach ($registeredUsersForTargeting as $u): ?>
                                <option value="<?= (int)$u['id'] ?>">
                                    <?= htmlspecialchars(($u['full_name'] ?: 'Devotee') . ' (' . $u['phone'] . ') - ' . ((int)$u['active_devices'] > 0 ? $u['active_devices'] . ' push device(s)' : 'Header Bell only')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (empty($registeredUsersForTargeting)): ?>
                            <div class="text-muted small mt-1">No registered devotees found yet.</div>
                        <?php endif; ?>
                    </div>

                    <!-- Schedule & Test Targeting -->
                    <div class="row g-3 mb-4 pt-2 border-top">
                        <div class="col-md-6">
                            <label class="form-label fw-bold small"><i class="bi bi-calendar-event me-1 text-danger"></i>Schedule Date &amp; Time (For Scheduling)</label>
                            <div class="d-flex gap-2">
                                <input type="date" name="scheduled_date" id="schedDate" class="form-control form-control-sm" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>">
                                <input type="time" name="scheduled_time" id="schedTime" class="form-control form-control-sm" value="<?= date('H:i', strtotime('+1 hour')) ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small"><i class="bi bi-bug me-1 text-warning"></i>Test Device (For Send Test Button)</label>
                            <select name="test_subscription_id" id="testSubSelect" class="form-select form-select-sm">
                                <?php if (empty($activeSubscribersForTest)): ?>
                                    <option value="">No active subscribers available</option>
                                <?php else: ?>
                                    <?php foreach ($activeSubscribersForTest as $ts): ?>
                                        <option value="<?= (int)$ts['id'] ?>">
                                            #<?= (int)$ts['id'] ?> &mdash; <?= htmlspecialchars(($ts['full_name'] ? $ts['full_name'] . ' (' . $ts['phone'] . ')' : 'Guest') . ' | ' . $ts['browser_name'] . ' / ' . $ts['platform']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                    </div>

                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-outline-dark rounded-pill fw-bold px-3 trigger-confirm-btn" data-mode="test" <?= empty($activeSubscribersForTest) ? 'disabled' : '' ?>>
                            <i class="bi bi-send-check me-1"></i> Send Test Notification
                        </button>
                        <button type="button" class="btn rounded-pill fw-bold px-4 text-white trigger-confirm-btn" style="background: linear-gradient(135deg, #881337 0%, #c2410c 100%);" data-mode="immediate">
                            <i class="bi bi-send-fill me-1"></i> Send Now
                        </button>
                        <button type="button" class="btn btn-warning rounded-pill fw-bold px-4 trigger-confirm-btn" data-mode="scheduled">
                            <i class="bi bi-clock-fill me-1"></i> Schedule Notification
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Live Notification Preview Column -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-4 p-4 sticky-top" style="top: 84px;">
            <h6 class="fw-bold text-uppercase small text-muted mb-3"><i class="bi bi-phone me-1"></i>Live Browser / Android Preview</h6>
            <div class="rounded-4 border p-3 bg-light">
                <div class="d-flex align-items-center gap-2 mb-2 text-muted" style="font-size: 0.74rem;">
                    <img id="previewIconSmall" src="<?= htmlspecialchars($defaultLogoUrl) ?>" alt="icon" style="width:16px;height:16px;border-radius:4px;object-fit:cover;">
                    <span>Chrome &bull; <?= htmlspecialchars(parse_url(BASE_URL, PHP_URL_HOST) ?: 'bus.mykshethra.com') ?> &bull; now</span>
                </div>
                <div class="d-flex align-items-start gap-3">
                    <div class="flex-grow-1">
                        <div id="previewTitle" class="fw-bold text-dark mb-1" style="font-size: 0.95rem;">New Temple Trip Available!</div>
                        <div id="previewBody" class="text-secondary small" style="line-height: 1.4;">Your notification message preview will appear right here as you type.</div>
                    </div>
                    <img id="previewIconMain" src="<?= htmlspecialchars($defaultLogoUrl) ?>" alt="icon" style="width:46px;height:46px;border-radius:10px;object-fit:cover;flex-shrink:0;">
                </div>
                <img id="previewBannerImg" src="" alt="Banner Preview" class="img-fluid rounded-3 mt-3 d-none" style="max-height: 180px; width: 100%; object-fit: cover;">
            </div>
            <div class="alert alert-light border mt-3 mb-0 small text-muted">
                <i class="bi bi-info-circle-fill text-warning me-1"></i>
                Clicking this notification navigates devotees safely to <code id="previewUrlTag">index.php</code>, focusing an existing tab when open or opening a new tab.
            </div>
            <div class="mt-3 d-flex align-items-center justify-content-between p-2 rounded-3 bg-light border">
                <span class="small fw-semibold text-dark"><i class="bi bi-music-note-beamed text-danger me-1"></i>Notification Alert Tone</span>
                <button type="button" id="adminTestSoundBtn" class="btn btn-sm btn-outline-danger rounded-pill fw-bold">
                    <i class="bi bi-volume-up-fill me-1"></i> Play Sound
                </button>
            </div>
        </div>
    </div>
</div>

<?php elseif ($activeTab === 'history'): ?>
<!-- ==================== TAB B: HISTORY & SCHEDULED QUEUE ==================== -->
<?php if (!empty($pendingScheduled)): ?>
<div class="card border-0 shadow-sm rounded-4 mb-4 border-start border-4 border-warning">
    <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-calendar2-week-fill text-warning me-2"></i>Scheduled Queue (Pending)</h5>
        <form method="POST" class="d-inline">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="run_due_now">
            <input type="hidden" name="tab" value="history">
            <button type="submit" class="btn btn-sm btn-outline-primary rounded-pill fw-bold">
                <i class="bi bi-play-circle me-1"></i> Run Due Queue Now
            </button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Title &amp; Message</th>
                    <th>Audience</th>
                    <th>Scheduled For</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pendingScheduled as $sched): ?>
                <tr>
                    <td>
                        <div class="fw-bold text-dark"><?= htmlspecialchars($sched['title']) ?></div>
                        <div class="small text-muted text-truncate" style="max-width: 360px;"><?= htmlspecialchars($sched['message']) ?></div>
                    </td>
                    <td><span class="badge bg-secondary-subtle text-dark text-uppercase"><?= htmlspecialchars($sched['audience_type']) ?></span></td>
                    <td class="fw-semibold small"><?= date('d M Y, h:i A', strtotime($sched['scheduled_at'])) ?></td>
                    <td><span class="badge bg-warning text-dark">Pending</span></td>
                    <td class="text-end">
                        <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this scheduled notification?');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="cancel_scheduled">
                            <input type="hidden" name="notification_id" value="<?= (int)$sched['id'] ?>">
                            <input type="hidden" name="tab" value="history">
                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill">Cancel</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="card border-0 shadow-sm rounded-4">
    <div class="card-header bg-white border-bottom py-3 px-4">
        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="tab" value="history">
            <div class="col-md-3">
                <label class="form-label small fw-bold mb-1">Search</label>
                <input type="text" name="h_search" class="form-control form-control-sm" value="<?= htmlspecialchars($hSearch) ?>" placeholder="Title or message...">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Status</label>
                <select name="h_status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <?php foreach (['sent', 'partial', 'pending', 'failed', 'cancelled'] as $st): ?>
                        <option value="<?= $st ?>" <?= $hStatus === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">From Date</label>
                <input type="date" name="h_from" class="form-control form-control-sm" value="<?= htmlspecialchars($hFrom) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">To Date</label>
                <input type="date" name="h_to" class="form-control form-control-sm" value="<?= htmlspecialchars($hTo) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Sort By</label>
                <select name="h_sort" class="form-select form-select-sm">
                    <option value="newest" <?= $hSort === 'newest' ? 'selected' : '' ?>>Newest First</option>
                    <option value="oldest" <?= $hSort === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                    <option value="targeted_desc" <?= $hSort === 'targeted_desc' ? 'selected' : '' ?>>Most Targeted</option>
                    <option value="accepted_desc" <?= $hSort === 'accepted_desc' ? 'selected' : '' ?>>Most Accepted</option>
                    <option value="clicks_desc" <?= $hSort === 'clicks_desc' ? 'selected' : '' ?>>Most Clicks</option>
                </select>
            </div>
            <div class="col-md-1 d-grid">
                <button type="submit" class="btn btn-sm btn-dark rounded-pill fw-bold">Filter</button>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Notification Title</th>
                    <th>Message</th>
                    <th>Audience</th>
                    <th>Sent / Scheduled Date</th>
                    <th>Targeted</th>
                    <th>Accepted</th>
                    <th>Failed</th>
                    <th>Clicks</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($historyRows)): ?>
                    <tr><td colspan="10" class="text-center text-muted py-5">No push notification records found.</td></tr>
                <?php else: ?>
                    <?php foreach ($historyRows as $row):
                        $badgeMap = [
                            'sent' => 'bg-success',
                            'partial' => 'bg-warning text-dark',
                            'pending' => 'bg-info text-dark',
                            'processing' => 'bg-primary',
                            'failed' => 'bg-danger',
                            'cancelled' => 'bg-secondary'
                        ];
                        $bClass = $badgeMap[$row['status']] ?? 'bg-secondary';
                        $displayDt = $row['sent_at'] ?: ($row['scheduled_at'] ?: $row['created_at']);
                    ?>
                    <tr>
                        <td class="fw-bold text-dark">
                            <?= htmlspecialchars($row['title']) ?>
                            <?php if ($row['send_mode'] === 'test'): ?>
                                <span class="badge bg-dark-subtle text-dark ms-1">Test</span>
                            <?php elseif ($row['send_mode'] === 'scheduled'): ?>
                                <span class="badge bg-info-subtle text-dark ms-1">Scheduled</span>
                            <?php endif; ?>
                        </td>
                        <td><div class="small text-muted text-truncate" style="max-width: 240px;"><?= htmlspecialchars($row['message']) ?></div></td>
                        <td><span class="badge bg-light text-dark border text-uppercase"><?= htmlspecialchars($row['audience_type']) ?></span></td>
                        <td class="small"><?= date('d M Y, h:i A', strtotime($displayDt)) ?></td>
                        <td class="fw-semibold"><?= (int)$row['total_targeted'] ?></td>
                        <td class="fw-bold text-success"><?= (int)$row['accepted_count'] ?></td>
                        <td class="fw-bold text-danger"><?= (int)$row['failed_count'] ?></td>
                        <td class="fw-bold text-primary"><?= (int)$row['click_count'] ?></td>
                        <td><span class="badge <?= $bClass ?>"><?= ucfirst($row['status']) ?></span></td>
                        <td class="text-end">
                            <button type="button" class="btn btn-sm btn-outline-dark rounded-pill view-details-btn" data-id="<?= (int)$row['id'] ?>">
                                View Details
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($hTotalPages > 1): ?>
    <div class="card-footer bg-white border-top py-3 d-flex justify-content-between align-items-center">
        <small class="text-muted">Showing page <?= $hPage ?> of <?= $hTotalPages ?> (<?= $hTotalRows ?> total)</small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <?php for ($p = 1; $p <= $hTotalPages; $p++): ?>
                    <li class="page-item <?= $p === $hPage ? 'active' : '' ?>">
                        <a class="page-link" href="?tab=history&h_search=<?= urlencode($hSearch) ?>&h_status=<?= urlencode($hStatus) ?>&h_from=<?= urlencode($hFrom) ?>&h_to=<?= urlencode($hTo) ?>&h_sort=<?= urlencode($hSort) ?>&h_page=<?= $p ?>"><?= $p ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php elseif ($activeTab === 'subscribers'): ?>
<!-- ==================== TAB C: SUBSCRIBER MANAGEMENT ==================== -->
<div class="card border-0 shadow-sm rounded-4">
    <div class="card-header bg-white border-bottom py-3 px-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="d-flex gap-2 flex-wrap">
                <span class="badge bg-dark rounded-pill px-3 py-2">Total: <?= (int)($subStats['total_subs'] ?? 0) ?></span>
                <span class="badge bg-success rounded-pill px-3 py-2">Active: <?= (int)($subStats['active_subs'] ?? 0) ?></span>
                <span class="badge bg-primary rounded-pill px-3 py-2">Registered Users: <?= (int)($subStats['registered_active'] ?? 0) ?></span>
                <span class="badge bg-warning text-dark rounded-pill px-3 py-2">Guests: <?= (int)($subStats['guest_active'] ?? 0) ?></span>
                <span class="badge bg-secondary rounded-pill px-3 py-2">Inactive: <?= (int)($subStats['inactive_subs'] ?? 0) ?></span>
            </div>
            <?php if ((int)($subStats['inactive_subs'] ?? 0) > 0): ?>
            <form method="POST" onsubmit="return confirm('Permanently delete all inactive/expired subscriptions?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="cleanup_inactive">
                <input type="hidden" name="tab" value="subscribers">
                <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill fw-bold">
                    <i class="bi bi-trash3 me-1"></i> Remove All Invalid / Inactive
                </button>
            </form>
            <?php endif; ?>
        </div>

        <form method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="tab" value="subscribers">
            <div class="col-md-3">
                <label class="form-label small fw-bold mb-1">Search Subscribers</label>
                <input type="text" name="s_search" class="form-control form-control-sm" value="<?= htmlspecialchars($sSearch) ?>" placeholder="Name, phone, device...">
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Account Type</label>
                <select name="s_type" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="registered" <?= $sType === 'registered' ? 'selected' : '' ?>>Registered Users</option>
                    <option value="guest" <?= $sType === 'guest' ? 'selected' : '' ?>>Guest Subscribers</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Status</label>
                <select name="s_status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="active" <?= $sStatus === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $sStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Browser</label>
                <select name="s_browser" class="form-select form-select-sm">
                    <option value="">All Browsers</option>
                    <?php foreach ($distinctBrowsers as $b): ?>
                        <option value="<?= htmlspecialchars($b) ?>" <?= $sBrowser === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold mb-1">Platform</label>
                <select name="s_platform" class="form-select form-select-sm">
                    <option value="">All Platforms</option>
                    <?php foreach ($distinctPlatforms as $pl): ?>
                        <option value="<?= htmlspecialchars($pl) ?>" <?= $sPlatform === $pl ? 'selected' : '' ?>><?= htmlspecialchars($pl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1 d-grid">
                <button type="submit" class="btn btn-sm btn-dark rounded-pill fw-bold">Go</button>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>ID</th>
                    <th>Subscriber</th>
                    <th>Browser / Platform</th>
                    <th>Device Info</th>
                    <th>Status</th>
                    <th>Subscribed / Last Used</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($subscriberRows)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-5">No push subscribers found.</td></tr>
                <?php else: ?>
                    <?php foreach ($subscriberRows as $sub): ?>
                    <tr>
                        <td class="fw-bold">#<?= (int)$sub['id'] ?></td>
                        <td>
                            <?php if ($sub['user_id']): ?>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($sub['full_name'] ?: 'Registered User') ?></div>
                                <div class="small text-muted"><?= htmlspecialchars($sub['phone'] ?? ('User #' . $sub['user_id'])) ?></div>
                            <?php else: ?>
                                <span class="badge bg-warning-subtle text-dark border border-warning-subtle">Guest Visitor</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge bg-light text-dark border"><?= htmlspecialchars($sub['browser_name']) ?></span>
                            <span class="badge bg-light text-secondary border"><?= htmlspecialchars($sub['platform']) ?></span>
                        </td>
                        <td class="small text-muted"><?= htmlspecialchars($sub['device_info']) ?></td>
                        <td>
                            <?php if ((int)$sub['is_active'] === 1): ?>
                                <span class="badge bg-success-subtle text-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-danger-subtle text-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <div>Sub: <?= date('d M Y, h:i A', strtotime($sub['subscribed_at'])) ?></div>
                            <div class="text-muted">Used: <?= $sub['last_used_at'] ? date('d M Y, h:i A', strtotime($sub['last_used_at'])) : 'Never' ?></div>
                        </td>
                        <td class="text-end">
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="toggle_subscription">
                                <input type="hidden" name="subscription_id" value="<?= (int)$sub['id'] ?>">
                                <input type="hidden" name="new_state" value="<?= (int)$sub['is_active'] === 1 ? 0 : 1 ?>">
                                <input type="hidden" name="tab" value="subscribers">
                                <button type="submit" class="btn btn-sm btn-outline-secondary rounded-pill">
                                    <?= (int)$sub['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </form>
                            <form method="POST" class="d-inline ms-1" onsubmit="return confirm('Delete this subscriber permanently?');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_subscription">
                                <input type="hidden" name="subscription_id" value="<?= (int)$sub['id'] ?>">
                                <input type="hidden" name="tab" value="subscribers">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($sTotalPages > 1): ?>
    <div class="card-footer bg-white border-top py-3 d-flex justify-content-between align-items-center">
        <small class="text-muted">Showing page <?= $sPage ?> of <?= $sTotalPages ?> (<?= $sTotalRows ?> subscribers)</small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <?php for ($p = 1; $p <= $sTotalPages; $p++): ?>
                    <li class="page-item <?= $p === $sPage ? 'active' : '' ?>">
                        <a class="page-link" href="?tab=subscribers&s_search=<?= urlencode($sSearch) ?>&s_status=<?= urlencode($sStatus) ?>&s_type=<?= urlencode($sType) ?>&s_browser=<?= urlencode($sBrowser) ?>&s_platform=<?= urlencode($sPlatform) ?>&s_page=<?= $p ?>"><?= $p ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php else: ?>
<!-- ==================== TAB D: TEMPLATES & VAPID SETUP ==================== -->
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom py-3 px-4">
                <h5 class="fw-bold mb-0" style="color: #881337;"><i class="bi bi-file-earmark-richtext me-2 text-warning"></i>Reusable Notification Templates</h5>
            </div>
            <div class="card-body p-4 d-flex flex-column gap-3">
                <?php foreach ($templates as $tpl): ?>
                <form method="POST" class="p-3 rounded-4 border bg-light">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_template">
                    <input type="hidden" name="template_id" value="<?= (int)$tpl['id'] ?>">
                    <input type="hidden" name="tab" value="templates">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold text-dark"><?= htmlspecialchars($tpl['name']) ?></span>
                        <code class="small text-muted"><?= htmlspecialchars($tpl['slug']) ?></code>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Title</label>
                        <input type="text" name="template_title" class="form-control form-control-sm" value="<?= htmlspecialchars($tpl['title']) ?>" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Message</label>
                        <textarea name="template_message" class="form-control form-control-sm" rows="2" required><?= htmlspecialchars($tpl['message']) ?></textarea>
                    </div>
                    <div class="d-flex gap-2 align-items-end">
                        <div class="flex-grow-1">
                            <label class="form-label small fw-semibold mb-1">Default Destination URL</label>
                            <input type="text" name="template_url" class="form-control form-control-sm" value="<?= htmlspecialchars($tpl['target_url'] ?? 'index.php') ?>">
                        </div>
                        <button type="submit" class="btn btn-sm btn-dark rounded-pill fw-bold px-3">Save Template</button>
                    </div>
                </form>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-4 mb-4">
            <div class="card-header bg-white border-bottom py-3 px-4">
                <h5 class="fw-bold mb-0" style="color: #881337;"><i class="bi bi-key-fill me-2 text-warning"></i>VAPID Keys &amp; Security</h5>
            </div>
            <div class="card-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-bold">VAPID Public Key (Safe for Frontend)</label>
                    <input type="text" class="form-control form-control-sm font-monospace bg-light" value="<?= htmlspecialchars($vapidConfig['publicKey']) ?>" readonly>
                    <div class="form-text">Private VAPID key is stored securely on the server only and never exposed to browsers.</div>
                </div>

                <form method="POST" class="mb-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_vapid_subject">
                    <input type="hidden" name="tab" value="templates">
                    <label class="form-label small fw-bold">VAPID Contact Subject</label>
                    <div class="input-group input-group-sm">
                        <input type="text" name="vapid_subject" class="form-control" value="<?= htmlspecialchars($vapidConfig['subject']) ?>" required>
                        <button type="submit" class="btn btn-dark fw-bold">Save</button>
                    </div>
                </form>

                <form method="POST" onsubmit="return confirm('Rotate VAPID keys? Existing subscribers will re-subscribe automatically when they next open the site.');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="rotate_vapid_keys">
                    <input type="hidden" name="tab" value="templates">
                    <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill fw-bold">
                        <i class="bi bi-arrow-repeat me-1"></i> Regenerate VAPID Keypair
                    </button>
                </form>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4">
            <div class="card-header bg-white border-bottom py-3 px-4">
                <h5 class="fw-bold mb-0" style="color: #881337;"><i class="bi bi-clock-fill me-2 text-warning"></i>Server Scheduler (Cron Setup)</h5>
            </div>
            <div class="card-body p-4 small">
                <p class="text-muted">To automatically send scheduled notifications without keeping an admin browser open, add this cron job in cPanel (every 1 minute):</p>
                <div class="p-2 rounded bg-dark text-warning font-monospace mb-3" style="font-size: 0.78rem; word-break: break-all;">
                    * * * * * php <?= htmlspecialchars(ROOT_PATH . '/api/push/cron.php') ?> &gt;/dev/null 2&gt;&amp;1
                </div>
                <p class="text-muted mb-1">Or trigger via secured HTTP cron URL:</p>
                <div class="p-2 rounded bg-light border font-monospace" style="font-size: 0.74rem; word-break: break-all;">
                    <?= htmlspecialchars(BASE_URL . '/api/push/cron.php?token=' . $vapidConfig['cronToken']) ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Confirmation Dialog Modal Before Sending/Scheduling -->
<div class="modal fade" id="confirmSendModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header text-white border-0" style="background: #881337;">
                <h5 class="modal-title fw-bold"><i class="bi bi-shield-check me-2 text-warning"></i>Confirm Push Notification</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small mb-3" id="confirmModeSummary">Review the details before dispatching:</p>
                <div class="p-3 rounded-3 bg-light border">
                    <div class="mb-2"><span class="small text-muted d-block">Title</span><strong id="confTitle"></strong></div>
                    <div class="mb-2"><span class="small text-muted d-block">Message</span><span id="confMsg" class="small"></span></div>
                    <div class="mb-2"><span class="small text-muted d-block">Audience</span><span id="confAudience" class="badge bg-dark"></span></div>
                    <div><span class="small text-muted d-block">Target URL</span><code id="confUrl" class="small"></code></div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="confirmSubmitBtn" class="btn rounded-pill px-4 fw-bold text-white" style="background: #881337;">Confirm &amp; Proceed</button>
            </div>
        </div>
    </div>
</div>

<!-- Notification History Details Modal -->
<div class="modal fade" id="notifDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom">
                <h5 class="modal-title fw-bold" style="color: #881337;">Campaign Delivery Logs</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4" id="notifDetailsBody">
                <div class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Loading logs...</div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const baseUrl = <?= json_encode(BASE_URL) ?>;
    const vapidPubKey = <?= json_encode($vapidConfig['publicKey']) ?>;
    const defaultBellSoundUrl = baseUrl + '/assets/audio/notification-bell.mp3';

    function playAdminBellSound(src) {
        try {
            const audio = new Audio(src || defaultBellSoundUrl);
            audio.play().catch(() => {});
        } catch (e) {}
    }

    const adminTestSoundBtn = document.getElementById('adminTestSoundBtn');
    if (adminTestSoundBtn) {
        adminTestSoundBtn.addEventListener('click', () => playAdminBellSound());
    }

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.data && event.data.type === 'MK_PUSH_RECEIVED') {
                playAdminBellSound(event.data.sound);
            }
        });
    }

    // --- Admin Self-Subscribe Helper for Instant Testing ---
    const selfSubBtn = document.getElementById('adminSubscribeSelfBtn');
    if (selfSubBtn) {
        selfSubBtn.addEventListener('click', async function () {
            if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                alert('This browser does not support Web Push notifications.');
                return;
            }
            if (!vapidPubKey) {
                alert('VAPID keys are not configured.');
                return;
            }
            selfSubBtn.disabled = true;
            selfSubBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Subscribing...';
            try {
                const perm = await Notification.requestPermission();
                if (perm !== 'granted') {
                    alert('Notification permission was not granted (' + perm + ').');
                    selfSubBtn.disabled = false;
                    selfSubBtn.innerHTML = '<i class="bi bi-bell-plus me-1"></i> Subscribe This Browser for Testing';
                    return;
                }
                const reg = await navigator.serviceWorker.register(baseUrl + '/service-worker.js', { scope: baseUrl ? (baseUrl + '/') : '/' });
                const readyReg = await navigator.serviceWorker.ready;
                let sub = await readyReg.pushManager.getSubscription();
                if (!sub) {
                    const pad = '='.repeat((4 - (vapidPubKey.length % 4)) % 4);
                    const b64 = (vapidPubKey + pad).replace(/-/g, '+').replace(/_/g, '/');
                    const raw = window.atob(b64);
                    const keyArr = new Uint8Array(raw.length);
                    for (let i = 0; i < raw.length; i++) keyArr[i] = raw.charCodeAt(i);
                    sub = await readyReg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyArr });
                }
                const resp = await fetch(baseUrl + '/api/push/subscribe.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ subscription: sub.toJSON() })
                });
                const resJson = await resp.json();
                if (resJson.success) {
                    alert('Browser subscribed! Subscription ID #' + resJson.data.subscription_id + ' is ready for testing.');
                    window.location.reload();
                } else {
                    alert(resJson.message || 'Failed to subscribe.');
                }
            } catch (err) {
                alert('Error: ' + err.message);
            } finally {
                selfSubBtn.disabled = false;
                selfSubBtn.innerHTML = '<i class="bi bi-bell-plus me-1"></i> Subscribe This Browser for Testing';
            }
        });
    }

    // --- Compose Form & Live Preview ---
    const titleInput = document.getElementById('notifTitle');
    const msgInput = document.getElementById('notifMessage');
    const urlInput = document.getElementById('notifTargetUrl');
    const iconInput = document.getElementById('notifIconUrl');
    const imgInput = document.getElementById('notifImageUrl');
    const tplPicker = document.getElementById('templatePicker');
    const selectedBox = document.getElementById('selectedUsersBox');

    function updatePreview() {
        const pTitle = document.getElementById('previewTitle');
        const pBody = document.getElementById('previewBody');
        const pUrl = document.getElementById('previewUrlTag');
        const pBanner = document.getElementById('previewBannerImg');
        const charCount = document.getElementById('msgCharCount');

        if (pTitle && titleInput) pTitle.textContent = titleInput.value.trim() || 'New Temple Trip Available!';
        if (pBody && msgInput) pBody.textContent = msgInput.value.trim() || 'Your notification message preview will appear right here as you type.';
        if (charCount && msgInput) charCount.textContent = msgInput.value.length + ' chars';
        if (pUrl && urlInput) pUrl.textContent = urlInput.value.trim() || 'index.php';

        if (pBanner && imgInput) {
            const val = imgInput.value.trim();
            if (val) {
                pBanner.src = val.startsWith('http') || val.startsWith('/') ? val : (baseUrl + '/' + val);
                pBanner.classList.remove('d-none');
            } else {
                pBanner.classList.add('d-none');
            }
        }
    }

    [titleInput, msgInput, urlInput, iconInput, imgInput].forEach(el => {
        if (el) el.addEventListener('input', updatePreview);
    });

    if (tplPicker) {
        tplPicker.addEventListener('change', function () {
            const opt = this.options[this.selectedIndex];
            if (!opt || !opt.value) return;
            titleInput.value = opt.dataset.title || '';
            msgInput.value = opt.dataset.message || '';
            urlInput.value = opt.dataset.url || 'index.php';
            updatePreview();
        });
    }

    document.querySelectorAll('.quick-url-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            if (urlInput) {
                urlInput.value = this.dataset.url;
                updatePreview();
            }
        });
    });

    document.querySelectorAll('.audience-radio').forEach(r => {
        r.addEventListener('change', function () {
            if (!selectedBox) return;
            selectedBox.classList.toggle('d-none', !(this.value === 'selected' && this.checked));
        });
    });

    // --- Confirmation Modal before Send / Schedule / Test ---
    const composeForm = document.getElementById('pushComposeForm');
    const confirmModalEl = document.getElementById('confirmSendModal');
    const confirmModal = confirmModalEl ? new bootstrap.Modal(confirmModalEl) : null;

    document.querySelectorAll('.trigger-confirm-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            if (!composeForm || !confirmModal) return;
            if (!composeForm.reportValidity()) return;

            const mode = this.dataset.mode;
            document.getElementById('formSendMode').value = mode;
            document.getElementById('confTitle').textContent = titleInput.value.trim();
            document.getElementById('confMsg').textContent = msgInput.value.trim();
            document.getElementById('confUrl').textContent = urlInput.value.trim() || 'index.php';

            const checkedAud = document.querySelector('.audience-radio:checked');
            let audText = checkedAud ? checkedAud.value.toUpperCase() : 'ALL';
            const summaryEl = document.getElementById('confirmModeSummary');

            if (mode === 'test') {
                const ts = document.getElementById('testSubSelect');
                audText = 'TEST DEVICE: ' + (ts && ts.selectedIndex >= 0 ? ts.options[ts.selectedIndex].text : '');
                summaryEl.textContent = 'This will immediately send a single test notification to the chosen device.';
            } else if (mode === 'scheduled') {
                const sd = document.getElementById('schedDate').value;
                const st = document.getElementById('schedTime').value;
                summaryEl.textContent = 'This notification will be queued and automatically dispatched on ' + sd + ' at ' + st + '.';
            } else {
                summaryEl.textContent = 'This notification will be sent immediately to all matching active subscribers.';
            }
            document.getElementById('confAudience').textContent = audText;
            confirmModal.show();
        });
    });

    const confirmSubmitBtn = document.getElementById('confirmSubmitBtn');
    if (confirmSubmitBtn && composeForm) {
        confirmSubmitBtn.addEventListener('click', function () {
            confirmSubmitBtn.disabled = true;
            confirmSubmitBtn.textContent = 'Processing...';
            composeForm.submit();
        });
    }

    // --- View Campaign Delivery Details Modal ---
    const detailsModalEl = document.getElementById('notifDetailsModal');
    const detailsModal = detailsModalEl ? new bootstrap.Modal(detailsModalEl) : null;
    const detailsBody = document.getElementById('notifDetailsBody');

    document.querySelectorAll('.view-details-btn').forEach(btn => {
        btn.addEventListener('click', async function () {
            if (!detailsModal || !detailsBody) return;
            const nid = this.dataset.id;
            detailsBody.innerHTML = '<div class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Loading delivery logs...</div>';
            detailsModal.show();

            try {
                const res = await fetch(baseUrl + '/admin/push-notifications.php?ajax_details=' + encodeURIComponent(nid));
                const data = await res.json();
                if (!data.success) {
                    detailsBody.innerHTML = '<div class="alert alert-danger">' + (data.message || 'Unable to load details.') + '</div>';
                    return;
                }
                const c = data.campaign;
                let rowsHtml = '';
                if (!data.deliveries || data.deliveries.length === 0) {
                    rowsHtml = '<tr><td colspan="6" class="text-center text-muted py-3">No per-device delivery records logged yet.</td></tr>';
                } else {
                    data.deliveries.forEach(d => {
                        const subLabel = d.full_name ? (d.full_name + ' (' + d.phone + ')') : 'Guest Visitor';
                        const statusCls = d.status === 'accepted' ? 'bg-success' : (d.status === 'expired' ? 'bg-warning text-dark' : 'bg-danger');
                        rowsHtml += `<tr>
                            <td>#${d.subscription_id}</td>
                            <td>${subLabel}</td>
                            <td>${d.browser_name || '-'} / ${d.platform || '-'}</td>
                            <td><span class="badge ${statusCls}">${d.status} (HTTP ${d.http_status})</span></td>
                            <td class="small">${d.clicked_at ? '<span class="text-primary fw-bold">' + d.clicked_at + '</span>' : '<span class="text-muted">No click</span>'}</td>
                            <td class="small text-danger">${d.error_message || '-'}</td>
                        </tr>`;
                    });
                }

                detailsBody.innerHTML = `
                    <div class="p-3 rounded-3 bg-light border mb-3">
                        <div class="fw-bold text-dark fs-6">${c.title}</div>
                        <div class="small text-muted mb-2">${c.message}</div>
                        <div class="d-flex gap-3 flex-wrap small">
                            <span><strong>Targeted:</strong> ${c.total_targeted}</span>
                            <span class="text-success"><strong>Push Service Accepted:</strong> ${c.accepted_count}</span>
                            <span class="text-danger"><strong>Failed:</strong> ${c.failed_count}</span>
                            <span class="text-primary"><strong>Clicks:</strong> ${c.click_count}</span>
                        </div>
                        ${c.error_summary ? '<div class="alert alert-warning py-1 px-2 small mt-2 mb-0">' + c.error_summary + '</div>' : ''}
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light">
                                <tr><th>Sub ID</th><th>Subscriber</th><th>Client</th><th>Push Result</th><th>Click-Through</th><th>Gateway Note</th></tr>
                            </thead>
                            <tbody>${rowsHtml}</tbody>
                        </table>
                    </div>`;
            } catch (err) {
                detailsBody.innerHTML = '<div class="alert alert-danger">Error loading logs: ' + err.message + '</div>';
            }
        });
    });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
