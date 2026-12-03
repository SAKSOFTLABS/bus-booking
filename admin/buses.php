<?php
/**
 * Bus Management Module - Fleet, Browse & Upload Images, Amenities & Types
 */

require_once __DIR__ . '/includes/header.php';

$db = getDB();

// Helper: Resolve stored bus image path to displayable URL inside /admin/
function resolveBusImageDisplayUrl($path) {
    $path = trim((string)$path);
    if (empty($path)) {
        return BASE_URL . '/assets/images/bus1_mockup.png';
    }
    if (preg_match('#^https?://#i', $path) || str_starts_with($path, '/')) {
        return $path;
    }
    return BASE_URL . '/' . ltrim($path, '/');
}

// Helper: Clean up old uploaded bus photo if replaced
function cleanupUploadedBusImage($path) {
    $path = trim((string)$path);
    if (str_starts_with($path, 'assets/images/uploads/')) {
        $absPath = ROOT_PATH . '/' . $path;
        if (is_file($absPath)) {
            @unlink($absPath);
        }
    }
}

// Handle Add / Edit Bus POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'create' || $action === 'update') {
        $busId = (int)($_POST['bus_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $regNo = strtoupper(trim((string)($_POST['registration_number'] ?? '')));
        $capacity = (int)($_POST['total_capacity'] ?? 0);
        $defaultRate = (float)($_POST['default_rate_per_seat'] ?? 0);
        $busType = trim((string)($_POST['bus_type'] ?? '2+2 Pushback AC Deluxe'));
        $existingImageUrl = trim((string)($_POST['existing_image_url'] ?? ''));
        $amenities = trim((string)($_POST['amenities'] ?? 'AC, Pushback Seats, Sacred Chants, Water Bottle'));
        $rating = (float)($_POST['rating'] ?? 4.8);
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        // Fetch existing bus record on update to preserve current image & clean up if replaced
        $currentBus = null;
        if ($action === 'update' && $busId > 0) {
            $curStmt = $db->prepare("SELECT * FROM `buses` WHERE `id` = ? LIMIT 1");
            $curStmt->execute([$busId]);
            $currentBus = $curStmt->fetch();
            if ($currentBus && $existingImageUrl === '') {
                $existingImageUrl = (string)($currentBus['image_url'] ?? '');
            }
        }

        $imageUrl = ($existingImageUrl !== '') ? $existingImageUrl : 'assets/images/bus1_mockup.png';
        $uploadError = '';

        // Handle Browse & Upload Bus Image
        if (isset($_FILES['bus_image_file']) && $_FILES['bus_image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['bus_image_file'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $uploadError = 'Bus image upload failed (Error code: ' . (int)$file['error'] . ').';
            } elseif ($file['size'] > 5 * 1024 * 1024) {
                $uploadError = 'Bus image is too large. Maximum allowed size is 5 MB.';
            } else {
                $imgInfo = @getimagesize($file['tmp_name']);
                $allowedMimes = [
                    'image/png'  => 'png',
                    'image/jpeg' => 'jpg',
                    'image/webp' => 'webp',
                    'image/gif'  => 'gif'
                ];
                if ($imgInfo === false || empty($allowedMimes[$imgInfo['mime'] ?? ''])) {
                    $uploadError = 'Invalid image file. Please upload a valid JPG, PNG, WEBP, or GIF image.';
                } else {
                    $ext = $allowedMimes[$imgInfo['mime']];
                    $uploadDir = ROOT_PATH . '/assets/images/uploads';
                    if (!is_dir($uploadDir)) {
                        @mkdir($uploadDir, 0755, true);
                    }
                    if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
                        $uploadError = 'Upload directory (assets/images/uploads) is not writable on the server.';
                    } else {
                        $fileName = 'bus_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                        $destPath = $uploadDir . '/' . $fileName;
                        if (move_uploaded_file($file['tmp_name'], $destPath)) {
                            $imageUrl = 'assets/images/uploads/' . $fileName;
                        } else {
                            $uploadError = 'Failed to save uploaded bus image.';
                        }
                    }
                }
            }
        }

        if (!empty($uploadError)) {
            setFlash('error', $uploadError);
        } elseif (empty($name) || empty($regNo) || $capacity < 1) {
            setFlash('error', 'Please fill in all required fields (Name, Registration No, and Capacity >= 1).');
        } else {
            if ($action === 'create') {
                try {
                    $stmt = $db->prepare("
                        INSERT INTO `buses` 
                        (`name`, `registration_number`, `total_capacity`, `default_rate_per_seat`, `bus_type`, `image_url`, `amenities`, `rating`, `is_active`, `created_at`) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmt->execute([$name, $regNo, $capacity, $defaultRate, $busType, $imageUrl, $amenities, $rating, $isActive]);
                    setFlash('success', 'New Yatra bus added successfully!');
                } catch (PDOException $e) {
                    cleanupUploadedBusImage($imageUrl);
                    setFlash('error', 'Error adding bus. Registration number might already exist.');
                }
            } else {
                try {
                    $stmt = $db->prepare("
                        UPDATE `buses` 
                        SET `name` = ?, `registration_number` = ?, `total_capacity` = ?, `default_rate_per_seat` = ?, 
                            `bus_type` = ?, `image_url` = ?, `amenities` = ?, `rating` = ?, `is_active` = ? 
                        WHERE `id` = ?
                    ");
                    $stmt->execute([$name, $regNo, $capacity, $defaultRate, $busType, $imageUrl, $amenities, $rating, $isActive, $busId]);

                    // Cleanup previous uploaded image if replaced
                    if ($currentBus && ($currentBus['image_url'] ?? '') !== $imageUrl) {
                        cleanupUploadedBusImage($currentBus['image_url']);
                    }
                    setFlash('success', 'Yatra bus updated successfully!');
                } catch (PDOException $e) {
                    setFlash('error', 'Error updating bus: ' . $e->getMessage());
                }
            }
            header('Location: ' . BASE_URL . '/admin/buses.php');
            exit;
        }
    } elseif ($action === 'toggle_status') {
        $busId = (int)($_POST['bus_id'] ?? 0);
        $newStatus = (int)($_POST['status'] ?? 0);
        $stmt = $db->prepare("UPDATE `buses` SET `is_active` = ? WHERE `id` = ?");
        $stmt->execute([$newStatus, $busId]);
        setFlash('success', 'Bus status updated.');
        header('Location: ' . BASE_URL . '/admin/buses.php');
        exit;
    }
}

// Fetch all buses with aggregated trip statistics
$buses = $db->query("
    SELECT b.*,
           COUNT(t.id) as total_trips,
           COALESCE(SUM(t.booked_seats), 0) as total_seats_booked,
           COALESCE(SUM(t.total_capacity), 0) as cumulative_capacity
    FROM `buses` b
    LEFT JOIN `trips` t ON t.bus_id = b.id
    GROUP BY b.id
    ORDER BY b.id DESC
")->fetchAll();
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h3 class="fw-extrabold text-navy mb-1">Yatra Bus Fleet Management</h3>
        <p class="text-muted small mb-0">Configure buses, upload poster images, bus types, amenities, seat capacities, and default rates.</p>
    </div>
    <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold" id="btnAddNewBus" data-bs-toggle="modal" data-bs-target="#busModal">
        <i class="bi bi-plus-circle me-1"></i> Add New Bus
    </button>
</div>

<!-- Buses List Table Card -->
<div class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-header bg-white border-0 pt-4 px-4 pb-0 d-flex justify-content-between align-items-center">
        <h5 class="fw-bold mb-0"><i class="bi bi-bus-front text-primary me-2"></i> Registered Fleet (<?= count($buses) ?>)</h5>
        <button class="btn btn-sm btn-outline-secondary rounded-pill" onclick="exportTableToCSV('busTable', 'bus_fleet.csv')">
            <i class="bi bi-download me-1"></i> Export CSV
        </button>
    </div>

    <div class="card-body p-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="busTable">
                <thead class="table-light">
                    <tr>
                        <th>Poster</th>
                        <th>Bus Name</th>
                        <th>Type & Rating</th>
                        <th>Reg Number</th>
                        <th>Capacity</th>
                        <th>Default Rate</th>
                        <th>Bookings</th>
                        <th>Occupancy</th>
                        <th>Status</th>
                        <th class="text-end no-export">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($buses)): ?>
                        <tr><td colspan="10" class="text-center py-4 text-muted">No buses added yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($buses as $bus): 
                            $overallOcc = calculateOccupancy($bus['total_seats_booked'], $bus['cumulative_capacity']);
                            $bImg = resolveBusImageDisplayUrl($bus['image_url'] ?? '');
                            $busPayload = $bus;
                            $busPayload['display_image_url'] = $bImg;
                        ?>
                            <tr>
                                <td>
                                    <img src="<?= htmlspecialchars($bImg) ?>" alt="<?= htmlspecialchars($bus['name']) ?>"
                                         style="width: 60px; height: 42px; object-fit: cover; border-radius: 8px; border: 1px solid #e2e8f0;"
                                         onerror="this.src='<?= BASE_URL ?>/assets/images/bus1_mockup.png'">
                                </td>
                                <td>
                                    <strong class="text-navy d-block"><?= htmlspecialchars($bus['name']) ?></strong>
                                    <div class="text-muted small" style="font-size: 0.72rem;"><?= htmlspecialchars(mb_strimwidth($bus['amenities'] ?? '', 0, 40, '...')) ?></div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= htmlspecialchars($bus['bus_type'] ?? '2+2 AC') ?></span>
                                    <span class="badge bg-warning text-dark small ms-1">★ <?= $bus['rating'] ?? 4.8 ?></span>
                                </td>
                                <td><span class="badge bg-secondary-subtle text-dark border font-monospace"><?= htmlspecialchars($bus['registration_number']) ?></span></td>
                                <td><strong><?= $bus['total_capacity'] ?></strong> Seats</td>
                                <td><?= formatCurrency($bus['default_rate_per_seat']) ?></td>
                                <td>
                                    <span><?= $bus['total_seats_booked'] ?> seats</span>
                                    <div class="text-muted small"><?= $bus['total_trips'] ?> trip(s)</div>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="occupancy-progress flex-grow-1" style="width: 70px;">
                                            <div class="progress-bar <?= ($overallOcc >= 70) ? 'bg-danger' : 'bg-primary' ?>" style="width: <?= min(100, $overallOcc) ?>%"></div>
                                        </div>
                                        <span class="small fw-bold <?= ($overallOcc >= 70) ? 'text-danger' : 'text-dark' ?>"><?= $overallOcc ?>%</span>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($bus['is_active']): ?>
                                        <span class="badge bg-success-subtle text-success border border-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger">Deactivated</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end no-export">
                                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill me-1" 
                                            onclick='openEditBusModal(<?= htmlspecialchars(json_encode($busPayload), ENT_QUOTES, "UTF-8") ?>)'>
                                        <i class="bi bi-pencil-square"></i> Edit
                                    </button>
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="bus_id" value="<?= $bus['id'] ?>">
                                        <input type="hidden" name="status" value="<?= $bus['is_active'] ? 0 : 1 ?>">
                                        <?php if ($bus['is_active']): ?>
                                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill" title="Deactivate Bus">
                                                <i class="bi bi-power"></i>
                                            </button>
                                        <?php else: ?>
                                            <button type="submit" class="btn btn-sm btn-outline-success rounded-pill" title="Activate Bus">
                                                <i class="bi bi-check2"></i>
                                            </button>
                                        <?php endif; ?>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================= BUS ADD / EDIT MODAL ================= -->
<div class="modal fade" id="busModal" tabindex="-1" aria-labelledby="busModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content rounded-4 border-0 shadow">
            <form method="POST" id="busForm" enctype="multipart/form-data">
                <input type="hidden" name="action" id="busFormAction" value="create">
                <input type="hidden" name="bus_id" id="busFormId" value="">
                <input type="hidden" name="existing_image_url" id="busExistingImgInput" value="">

                <div class="modal-header bg-navy text-white border-0 py-3 px-4">
                    <h6 class="modal-title fw-bold" id="busModalLabel">Add New Bus</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body p-4">
                    <div class="row g-3 mb-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold">Bus Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" id="busNameInput" class="form-control" placeholder="e.g. Garuda Yatra AC Volvo Express" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">Registration Number <span class="text-danger">*</span></label>
                            <input type="text" name="registration_number" id="busRegInput" class="form-control font-monospace" placeholder="e.g. KL-01-CB-4050" required>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Bus Type / Class</label>
                            <input type="text" name="bus_type" id="busTypeInput" class="form-control" placeholder="e.g. Multi-Axle AC Airavat, 2+2 Pushback Deluxe">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Rating (★)</label>
                            <input type="number" step="0.1" name="rating" id="busRatingInput" class="form-control" value="4.8" min="1" max="5">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Total Capacity <span class="text-danger">*</span></label>
                            <input type="number" name="total_capacity" id="busCapInput" class="form-control" value="40" min="1" max="100" required>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold">
                                <i class="bi bi-cloud-arrow-up-fill text-primary me-1"></i> Bus Image (Browse &amp; Upload for Poster Card)
                            </label>
                            <input type="file" name="bus_image_file" id="busImgFileInput" class="form-control" accept="image/png,image/jpeg,image/webp,image/gif">
                            <div class="form-text small" id="busImgHelp">
                                Recommended: landscape bus photo (e.g. 1200×700 px), JPG / PNG / WEBP, max 5 MB.
                            </div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">Default Rate / Seat (<?= htmlspecialchars(APP_CURRENCY_SYMBOL) ?>)</label>
                            <input type="number" step="0.5" name="default_rate_per_seat" id="busRateInput" class="form-control" value="250.00" min="0" required>
                        </div>
                    </div>

                    <!-- Live Bus Poster Preview -->
                    <div class="mb-3">
                        <label class="form-label small fw-bold d-block">Bus Poster Preview</label>
                        <div class="rounded-3 overflow-hidden border shadow-sm" style="height: 150px; background: #292524;">
                            <img id="liveBusImgPreview" src="<?= BASE_URL ?>/assets/images/bus1_mockup.png" alt="Bus Preview" class="w-100 h-100 object-fit-cover">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Amenities & Features (Comma separated)</label>
                        <input type="text" name="amenities" id="busAmenitiesInput" class="form-control" placeholder="e.g. AC, Pushback Seats, Sacred Bhajan Audio, Mineral Water">
                    </div>

                    <div class="form-check form-switch mt-3">
                        <input class="form-check-input" type="checkbox" name="is_active" id="busActiveInput" value="1" checked>
                        <label class="form-check-label small fw-bold" for="busActiveInput">Bus is Active for Scheduling</label>
                    </div>
                </div>

                <div class="modal-footer border-0 p-3 bg-light">
                    <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold" id="busSubmitBtn">Save Bus</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const DEFAULT_BUS_PREVIEW = '<?= BASE_URL ?>/assets/images/bus1_mockup.png';

function resolveBusPreviewUrl(url) {
    if (!url) return DEFAULT_BUS_PREVIEW;
    if (/^https?:\/\//i.test(url) || url.startsWith('/') || url.startsWith('data:')) {
        return url;
    }
    return BASE_URL + '/' + url.replace(/^\/+/, '');
}

// Live preview on file browse
document.getElementById('busImgFileInput')?.addEventListener('change', function () {
    const file = this.files && this.files[0];
    if (!file) {
        const existing = document.getElementById('busExistingImgInput').value;
        document.getElementById('liveBusImgPreview').src = resolveBusPreviewUrl(existing);
        return;
    }
    const reader = new FileReader();
    reader.onload = function (e) {
        document.getElementById('liveBusImgPreview').src = e.target.result;
    };
    reader.readAsDataURL(file);
});

function openEditBusModal(bus) {
    document.getElementById('busForm').reset();
    document.getElementById('busModalLabel').textContent = 'Edit Bus: ' + bus.name;
    document.getElementById('busFormAction').value = 'update';
    document.getElementById('busFormId').value = bus.id;
    document.getElementById('busNameInput').value = bus.name;
    document.getElementById('busRegInput').value = bus.registration_number;
    document.getElementById('busCapInput').value = bus.total_capacity;
    document.getElementById('busRateInput').value = bus.default_rate_per_seat;
    document.getElementById('busTypeInput').value = bus.bus_type || '2+2 Pushback AC Deluxe';
    document.getElementById('busRatingInput').value = bus.rating || 4.8;
    document.getElementById('busExistingImgInput').value = bus.image_url || '';
    document.getElementById('liveBusImgPreview').src = bus.display_image_url || resolveBusPreviewUrl(bus.image_url);
    document.getElementById('busAmenitiesInput').value = bus.amenities || '';
    document.getElementById('busActiveInput').checked = (parseInt(bus.is_active) === 1);
    document.getElementById('busImgHelp').textContent = 'Upload a new photo to replace the current bus image, or leave empty to keep the existing image. (Max 5 MB)';
    document.getElementById('busSubmitBtn').textContent = 'Update Bus';

    const modal = new bootstrap.Modal(document.getElementById('busModal'));
    modal.show();
}

// Reset modal on add click
document.getElementById('btnAddNewBus')?.addEventListener('click', function () {
    document.getElementById('busModalLabel').textContent = 'Add New Bus';
    document.getElementById('busFormAction').value = 'create';
    document.getElementById('busFormId').value = '';
    document.getElementById('busExistingImgInput').value = '';
    document.getElementById('busForm').reset();
    document.getElementById('liveBusImgPreview').src = DEFAULT_BUS_PREVIEW;
    document.getElementById('busImgHelp').textContent = 'Recommended: landscape bus photo (e.g. 1200×700 px), JPG / PNG / WEBP, max 5 MB.';
    document.getElementById('busSubmitBtn').textContent = 'Save Bus';
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
