<?php
/**
 * API: Manajemen Aset & Inventaris Perangkat
 * PT Angkasa Pura Sarana Digital - Sistem PM & NOC KNO
 *
 * Mendukung:
 * 1. Master Data Aset (CRUD untuk Admin & Superadmin)
 * 2. Kategori Aset Kustom (CRUD untuk Admin & Superadmin)
 * 3. Pembaruan Status & Laporan Kerusakan/Perbaikan (Semua User & Teknisi)
 * 4. Timeline Riwayat Kerusakan, Servis, Perbaikan, & Mutasi (Logbook Aset)
 * 5. Pencarian & Filter Cepat untuk Web & Mobile QR Scanner
 */

ob_start();
@ini_set('display_errors', '0');
error_reporting(E_ALL);

function send_inventory_json_response(array $data, int $statusCode = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../includes/audit.php';
    require_once __DIR__ . '/../includes/discord.php';
    require_once __DIR__ . '/../includes/image_compressor.php';

    if (!is_logged_in()) {
        send_inventory_json_response(['success' => false, 'message' => 'Sesi login tidak valid. Silakan masuk terlebih dahulu.'], 401);
    }

    $pdo = get_db_connection();
    $currentUser = current_user();
    $canManageMaster = has_role(['superadmin', 'admin']);
    $userFullName = $currentUser['full_name'] ?? $currentUser['username'] ?? 'User';
    $userId = (int)($currentUser['id'] ?? 0);

    $action = $_POST['action'] ?? $_GET['action'] ?? 'list';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        require_valid_csrf(true);
    }

    // Shared filter builder for list & export_csv
    $buildAssetFilter = static function () use (&$params): string {
        $search = trim($_GET['search'] ?? '');
        $categoryId = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? (int)$_GET['category_id'] : null;
        $siteId = isset($_GET['site_id']) && $_GET['site_id'] !== '' ? (int)$_GET['site_id'] : null;
        $status = trim($_GET['status'] ?? '');

        $where = [];
        $params = [];

        if (!empty($search)) {
            $where[] = "(a.name LIKE ? OR a.asset_code LIKE ? OR a.brand LIKE ? OR a.model_type LIKE ? OR a.serial_number LIKE ? OR a.ip_address LIKE ? OR a.mac_address LIKE ? OR a.location_detail LIKE ?)";
            $term = '%' . $search . '%';
            for ($i = 0; $i < 8; $i++) {
                $params[] = $term;
            }
        }

        if ($categoryId !== null) {
            $where[] = "a.category_id = ?";
            $params[] = $categoryId;
        }

        if ($siteId !== null) {
            $where[] = "a.site_id = ?";
            $params[] = $siteId;
        }

        if ($status === 'warranty_alert') {
            $limitDate = date('Y-m-d', strtotime('+90 days'));
            $where[] = "a.warranty_expiry IS NOT NULL AND a.warranty_expiry != '' AND a.warranty_expiry <= ?";
            $params[] = $limitDate;
        } elseif (!empty($status) && $status !== 'all') {
            $where[] = "a.status = ?";
            $params[] = $status;
        }

        return !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';
    };

    // =========================================================================
    // 1. ACTION: LIST ASSETS (Read by all)
    // =========================================================================
    if ($action === 'list') {
        $params = [];
        $whereSql = $buildAssetFilter();

        $sql = "
            SELECT a.*, 
                   s.site_name, s.site_id_str, s.region, s.city,
                   c.name AS cat_name, c.code AS cat_code, c.color AS cat_color, c.icon AS cat_icon
            FROM assets a
            LEFT JOIN sites s ON a.site_id = s.id
            LEFT JOIN asset_categories c ON a.category_id = c.id
            {$whereSql}
            ORDER BY a.updated_at DESC, a.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Calculate KPI summary
        $summary = [
            'total' => 0,
            'normal' => 0,
            'maintenance' => 0,
            'damaged' => 0,
            'standby' => 0,
            'decommissioned' => 0,
            'total_value' => 0.0
        ];

        // Overall summary across database
        $kpiStmt = $pdo->query("
            SELECT status, COUNT(*) as cnt, SUM(price) as total_val 
            FROM assets 
            GROUP BY status
        ");
        if ($kpiStmt) {
            while ($row = $kpiStmt->fetch(PDO::FETCH_ASSOC)) {
                $st = $row['status'] ?? 'normal';
                $cnt = (int)$row['cnt'];
                $val = (float)($row['total_val'] ?? 0);

                $summary['total'] += $cnt;
                $summary['total_value'] += $val;
                if (isset($summary[$st])) {
                    $summary[$st] = $cnt;
                }
            }
        }

        send_inventory_json_response([
            'success' => true,
            'assets' => $assets,
            'summary' => $summary,
            'total_filtered' => count($assets)
        ]);
    }

    // =========================================================================
    // 1B. ACTION: EXPORT CSV (Read by all, respects active filters)
    // =========================================================================
    elseif ($action === 'export_csv') {
        $params = [];
        $whereSql = $buildAssetFilter();

        $sql = "
            SELECT a.*, 
                   s.site_name,
                   c.name AS cat_name,
                   (SELECT COUNT(*) FROM asset_logs al WHERE al.asset_id = a.id) AS total_logs
            FROM assets a
            LEFT JOIN sites s ON a.site_id = s.id
            LEFT JOIN asset_categories c ON a.category_id = c.id
            {$whereSql}
            ORDER BY a.site_id ASC, a.asset_code ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $filename = 'inventaris_aset_' . date('Y-m-d') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, [
            'Kode Aset', 'Nama Perangkat', 'Kategori', 'Brand', 'Model/Tipe',
            'Nomor Seri (SN)', 'IP Address', 'MAC Address', 'Lokasi Site',
            'Posisi Rak / Detail', 'Status Kondisi', 'Tgl Pengadaan',
            'Garansi Berakhir', 'Status Garansi', 'Total Riwayat Log', 'Catatan'
        ]);

        $statusLabels = [
            'normal' => 'Normal',
            'maintenance' => 'Servis / Dirawat',
            'damaged' => 'Rusak / Gangguan',
            'standby' => 'Cadangan / Standby',
            'decommissioned' => 'Afkir / Nonaktif'
        ];
        $todayTs = strtotime(date('Y-m-d'));

        foreach ($rows as $r) {
            $warrantyState = '-';
            if (!empty($r['warranty_expiry'])) {
                $wTs = strtotime($r['warranty_expiry']);
                if ($wTs !== false) {
                    $diffDays = (int)floor(($wTs - $todayTs) / 86400);
                    if ($diffDays < 0) {
                        $warrantyState = 'Expired';
                    } elseif ($diffDays <= 90) {
                        $warrantyState = 'Segera Habis (' . $diffDays . ' hari)';
                    } else {
                        $warrantyState = 'Aktif';
                    }
                }
            }

            fputcsv($out, [
                $r['asset_code'] ?? '',
                $r['name'] ?? '',
                $r['cat_name'] ?? 'Lainnya',
                $r['brand'] ?? '',
                $r['model_type'] ?? '',
                $r['serial_number'] ?? '',
                $r['ip_address'] ?? '',
                $r['mac_address'] ?? '',
                $r['site_name'] ?? 'Gudang Cadangan',
                $r['location_detail'] ?? '',
                $statusLabels[$r['status'] ?? 'normal'] ?? ($r['status'] ?? ''),
                $r['purchase_date'] ?? '',
                $r['warranty_expiry'] ?? '',
                $warrantyState,
                (int)($r['total_logs'] ?? 0),
                $r['notes'] ?? ''
            ]);
        }
        fclose($out);
        exit;
    }

    // =========================================================================
    // 2. ACTION: GET ASSET DETAIL & TIMELINE
    // =========================================================================
    elseif ($action === 'detail') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $code = trim($_GET['code'] ?? '');

        if ($id <= 0 && empty($code)) {
            send_inventory_json_response(['success' => false, 'message' => 'Parameter ID atau Kode Aset tidak valid.'], 400);
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                SELECT a.*, s.site_name, s.site_id_str, s.region, s.city, s.address AS site_address,
                       c.name AS cat_name, c.code AS cat_code, c.color AS cat_color, c.icon AS cat_icon
                FROM assets a
                LEFT JOIN sites s ON a.site_id = s.id
                LEFT JOIN asset_categories c ON a.category_id = c.id
                WHERE a.id = ?
            ");
            $stmt->execute([$id]);
        } else {
            $stmt = $pdo->prepare("
                SELECT a.*, s.site_name, s.site_id_str, s.region, s.city, s.address AS site_address,
                       c.name AS cat_name, c.code AS cat_code, c.color AS cat_color, c.icon AS cat_icon
                FROM assets a
                LEFT JOIN sites s ON a.site_id = s.id
                LEFT JOIN asset_categories c ON a.category_id = c.id
                WHERE a.asset_code = ?
            ");
            $stmt->execute([$code]);
        }

        $asset = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$asset) {
            send_inventory_json_response(['success' => false, 'message' => 'Data perangkat aset tidak ditemukan.'], 404);
        }

        // Fetch logs timeline
        $logStmt = $pdo->prepare("
            SELECT * FROM asset_logs
            WHERE asset_id = ?
            ORDER BY log_date DESC, id DESC
        ");
        $logStmt->execute([(int)$asset['id']]);
        $logs = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        send_inventory_json_response([
            'success' => true,
            'asset' => $asset,
            'logs' => $logs
        ]);
    }

    // =========================================================================
    // 3. ACTION: SAVE MASTER ASSET (Admin & Superadmin only)
    // =========================================================================
    elseif ($action === 'save') {
        if (!$canManageMaster) {
            send_inventory_json_response(['success' => false, 'message' => 'Akses ditolak: Hanya Admin dan Superadmin yang berwenang mengelola data master aset.'], 403);
        }

        $id = (int)($_POST['id'] ?? 0);
        $assetCode = trim($_POST['asset_code'] ?? '');
        $name = trim($_POST['name'] ?? '');
        $categoryId = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
        $siteId = !empty($_POST['site_id']) ? (int)$_POST['site_id'] : null;
        $locationDetail = trim($_POST['location_detail'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $modelType = trim($_POST['model_type'] ?? '');
        $serialNumber = trim($_POST['serial_number'] ?? '');
        $macAddress = trim($_POST['mac_address'] ?? '');
        $ipAddress = trim($_POST['ip_address'] ?? '');
        $purchaseDate = !empty($_POST['purchase_date']) ? $_POST['purchase_date'] : null;
        $warrantyExpiry = !empty($_POST['warranty_expiry']) ? $_POST['warranty_expiry'] : null;
        $nextMaintenanceDate = !empty($_POST['next_maintenance_date']) ? $_POST['next_maintenance_date'] : null;
        $price = !empty($_POST['price']) ? (float)$_POST['price'] : 0.0;
        $status = trim($_POST['status'] ?? 'normal');
        $notes = trim($_POST['notes'] ?? '');

        if (empty($name)) {
            send_inventory_json_response(['success' => false, 'message' => 'Nama perangkat wajib diisi.'], 400);
        }

        $isAutoCode = empty($assetCode);
        // Auto-generate code if empty
        if ($isAutoCode) {
            $year = date('Y');
            $maxNumStmt = $pdo->query("SELECT MAX(id) FROM assets");
            $nextNum = ((int)$maxNumStmt->fetchColumn()) + 1;
            $assetCode = sprintf("AST-KNO-%s-%04d", $year, $nextNum);
        }

        // Check duplicate asset code
        if ($id > 0) {
            $chk = $pdo->prepare("SELECT id FROM assets WHERE asset_code = ? AND id != ?");
            $chk->execute([$assetCode, $id]);
        } else {
            $chk = $pdo->prepare("SELECT id FROM assets WHERE asset_code = ?");
            $chk->execute([$assetCode]);
        }
        if ($chk->fetch()) {
            send_inventory_json_response(['success' => false, 'message' => "Kode aset '{$assetCode}' sudah digunakan oleh perangkat lain."], 400);
        }

        // Get category name
        $categoryName = null;
        if ($categoryId) {
            $catStmt = $pdo->prepare("SELECT name FROM asset_categories WHERE id = ?");
            $catStmt->execute([$categoryId]);
            $categoryName = $catStmt->fetchColumn() ?: null;
        }

        // Handle photo upload
        $photoPath = null;
        if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['photo'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            if (!in_array($ext, $allowedExts, true)) {
                send_inventory_json_response(['success' => false, 'message' => 'Format foto tidak didukung. Gunakan JPG, PNG, atau WebP.'], 400);
            }

            $uploadDir = __DIR__ . '/../uploads/assets';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0777, true);
            }

            $fileName = 'asset_' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $assetCode) . '_' . date('Ymd_His') . '.' . $ext;
            $targetPath = $uploadDir . '/' . $fileName;

            $savedAssetImg = compress_and_save_image($file['tmp_name'], $targetPath, 1280, 82);
            if (!$savedAssetImg) {
                $savedAssetImg = move_uploaded_file($file['tmp_name'], $targetPath);
            }
            if ($savedAssetImg) {
                $photoPath = 'uploads/assets/' . $fileName;
            }
        }

        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            // Fetch old location before updating to detect relocation/mutation
            $oldLocStmt = $pdo->prepare("
                SELECT a.site_id, a.location_detail, s.site_name
                FROM assets a
                LEFT JOIN sites s ON a.site_id = s.id
                WHERE a.id = ?
            ");
            $oldLocStmt->execute([$id]);
            $oldAsset = $oldLocStmt->fetch(PDO::FETCH_ASSOC);

            // Update
            $updateSql = "
                UPDATE assets SET
                    asset_code = ?, name = ?, category_id = ?, category_name = ?, site_id = ?,
                    location_detail = ?, brand = ?, model_type = ?, serial_number = ?,
                    mac_address = ?, ip_address = ?, purchase_date = ?, warranty_expiry = ?,
                    next_maintenance_date = ?, price = ?, status = ?, notes = ?, updated_at = ?
            ";
            $updateParams = [
                $assetCode, $name, $categoryId, $categoryName, $siteId,
                $locationDetail, $brand, $modelType, $serialNumber,
                $macAddress, $ipAddress, $purchaseDate, $warrantyExpiry,
                $nextMaintenanceDate, $price, $status, $notes, $now
            ];

            if ($photoPath !== null) {
                $updateSql .= ", photo_path = ?";
                $updateParams[] = $photoPath;
            }

            $updateSql .= " WHERE id = ?";
            $updateParams[] = $id;

            $stmt = $pdo->prepare($updateSql);
            $stmt->execute($updateParams);

            // Auto-log location mutation if site or location_detail changed
            if ($oldAsset) {
                $oldSiteId = $oldAsset['site_id'] !== null ? (int)$oldAsset['site_id'] : null;
                $oldLocDetail = trim((string)($oldAsset['location_detail'] ?? ''));
                if ($oldSiteId !== $siteId || $oldLocDetail !== $locationDetail) {
                    $newSiteName = 'Gudang Cadangan';
                    if ($siteId) {
                        $nsStmt = $pdo->prepare("SELECT site_name FROM sites WHERE id = ?");
                        $nsStmt->execute([$siteId]);
                        $newSiteName = $nsStmt->fetchColumn() ?: 'Site #' . $siteId;
                    }
                    $oldSiteName = $oldAsset['site_name'] ?: 'Gudang Cadangan';
                    $oldFull = $oldSiteName . ($oldLocDetail ? " ({$oldLocDetail})" : '');
                    $newFull = $newSiteName . ($locationDetail ? " ({$locationDetail})" : '');

                    $mutStmt = $pdo->prepare("
                        INSERT INTO asset_logs (
                            asset_id, log_type, title, description, action_taken,
                            log_date, performed_by, resulting_status, created_by, created_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $mutStmt->execute([
                        $id,
                        'mutation',
                        'Mutasi / Perpindahan Lokasi Aset',
                        "Perangkat dipindahkan dari {$oldFull} ke {$newFull}.",
                        'Pembaruan lokasi penempatan pada master aset.',
                        $now,
                        $userFullName,
                        $status,
                        $userId,
                        $now
                    ]);
                }
            }

            log_audit_event('INVENTORY', 'ASSET_UPDATE', "Memperbarui data aset '{$name}' [{$assetCode}]", 'asset', $id);

            send_inventory_json_response([
                'success' => true,
                'message' => "Data aset '{$name}' berhasil diperbarui.",
                'asset_id' => $id
            ]);
        } else {
            // Insert (retry auto-code up to 3 times if concurrent insert causes duplicate key)
            $insertSql = "
                INSERT INTO assets (
                    asset_code, name, category_id, category_name, site_id,
                    location_detail, brand, model_type, serial_number,
                    mac_address, ip_address, purchase_date, warranty_expiry,
                    next_maintenance_date, price, status, photo_path, notes, created_by, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ";
            $inserted = false;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    $stmt = $pdo->prepare($insertSql);
                    $stmt->execute([
                        $assetCode, $name, $categoryId, $categoryName, $siteId,
                        $locationDetail, $brand, $modelType, $serialNumber,
                        $macAddress, $ipAddress, $purchaseDate, $warrantyExpiry,
                        $nextMaintenanceDate, $price, $status, $photoPath, $notes, $userId, $now, $now
                    ]);
                    $inserted = true;
                    break;
                } catch (\PDOException $eDup) {
                    $isDup = ($eDup->getCode() === '23000' || stripos($eDup->getMessage(), 'UNIQUE') !== false || stripos($eDup->getMessage(), 'Duplicate') !== false);
                    if ($isAutoCode && $isDup && $attempt < 2) {
                        $maxNumStmt = $pdo->query("SELECT MAX(id) FROM assets");
                        $nextNum = ((int)$maxNumStmt->fetchColumn()) + 1 + $attempt + 1;
                        $assetCode = sprintf("AST-KNO-%s-%04d", date('Y'), $nextNum);
                        continue;
                    }
                    throw $eDup;
                }
            }

            $newId = (int)$pdo->lastInsertId();

            // Record initial registration log
            $logStmt = $pdo->prepare("
                INSERT INTO asset_logs (
                    asset_id, log_type, title, description, action_taken,
                    log_date, performed_by, resulting_status, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $logStmt->execute([
                $newId,
                'inspection',
                'Pendaftaran Aset Baru ke Sistem',
                "Perangkat aset baru berhasil diinventarisasi ke sistem ICT Hub.",
                "Pemberian kode unik {$assetCode} dan verifikasi spesifikasi fisik.",
                $now,
                $userFullName,
                $status,
                $userId,
                $now
            ]);

            log_audit_event('INVENTORY', 'ASSET_CREATE', "Mendaftarkan aset baru '{$name}' [{$assetCode}]", 'asset', $newId);

            send_inventory_json_response([
                'success' => true,
                'message' => "Aset '{$name}' [{$assetCode}] berhasil didaftarkan.",
                'asset_id' => $newId
            ]);
        }
    }

    // =========================================================================
    // 4. ACTION: UPDATE STATUS & LAPOR KERUSAKAN/PERBAIKAN (Semua User & Teknisi)
    // =========================================================================
    elseif ($action === 'update_status') {
        $assetId = (int)($_POST['asset_id'] ?? 0);
        $newStatus = trim($_POST['new_status'] ?? '');
        $logType = trim($_POST['log_type'] ?? 'maintenance');
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $actionTaken = trim($_POST['action_taken'] ?? '');
        $partsReplaced = trim($_POST['parts_replaced'] ?? '');
        $cost = !empty($_POST['cost']) ? (float)$_POST['cost'] : 0.0;
        $performedBy = trim($_POST['performed_by'] ?? '');
        if (empty($performedBy)) {
            $performedBy = $userFullName;
        }

        if ($assetId <= 0) {
            send_inventory_json_response(['success' => false, 'message' => 'ID aset tidak valid.'], 400);
        }

        // Verify asset exists
        $assetStmt = $pdo->prepare("SELECT id, name, asset_code, status, site_id FROM assets WHERE id = ?");
        $assetStmt->execute([$assetId]);
        $asset = $assetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$asset) {
            send_inventory_json_response(['success' => false, 'message' => 'Perangkat aset tidak ditemukan.'], 404);
        }

        if (empty($newStatus)) {
            $newStatus = $asset['status'];
        }

        if (empty($title)) {
            if ($newStatus === 'damaged') {
                $title = 'Laporan Kerusakan / Gangguan Operasional';
            } elseif ($newStatus === 'maintenance') {
                $title = 'Pekerjaan Pemeliharaan / Servis Berkala';
            } else {
                $title = 'Catatan Pembaruan Kondisi Perangkat';
            }
        }

        // Handle photo evidence upload
        $photoEvidence = null;
        if (isset($_FILES['photo_evidence']) && $_FILES['photo_evidence']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['photo_evidence'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            if (!in_array($ext, $allowedExts, true)) {
                send_inventory_json_response(['success' => false, 'message' => 'Format foto tidak didukung. Gunakan JPG, PNG, atau WebP.'], 400);
            }

            $uploadDir = __DIR__ . '/../uploads/assets/logs';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0777, true);
            }

            $fileName = 'evidence_' . $assetId . '_' . date('Ymd_His') . '.' . $ext;
            $targetPath = $uploadDir . '/' . $fileName;

            $savedEvImg = compress_and_save_image($file['tmp_name'], $targetPath, 1280, 82);
            if (!$savedEvImg) {
                $savedEvImg = move_uploaded_file($file['tmp_name'], $targetPath);
            }
            if ($savedEvImg) {
                $photoEvidence = 'uploads/assets/logs/' . $fileName;
            }
        }

        $now = date('Y-m-d H:i:s');

        // 1. Update Asset Status & updated_at
        $upd = $pdo->prepare("UPDATE assets SET status = ?, updated_at = ? WHERE id = ?");
        $upd->execute([$newStatus, $now, $assetId]);

        // 2. Insert Timeline Record into asset_logs
        $logStmt = $pdo->prepare("
            INSERT INTO asset_logs (
                asset_id, log_type, title, description, action_taken, parts_replaced,
                cost, log_date, performed_by, photo_evidence, resulting_status, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $logStmt->execute([
            $assetId, $logType, $title, $description, $actionTaken, $partsReplaced,
            $cost, $now, $performedBy, $photoEvidence, $newStatus, $userId, $now
        ]);

        $logId = (int)$pdo->lastInsertId();

        // 3. Audit Log
        log_audit_event('INVENTORY', 'ASSET_STATUS_CHANGE', "Memperbarui status aset '{$asset['name']}' [{$asset['asset_code']}] dari '{$asset['status']}' ke '{$newStatus}': {$title}", 'asset', $assetId);

        // 4. Send Discord Notification to NOC channel if marked damaged or maintenance
        if (in_array($newStatus, ['damaged', 'maintenance'], true)) {
            try {
                $siteLabel = 'Gudang Cadangan';
                if (!empty($asset['site_id'])) {
                    $sStmt = $pdo->prepare("SELECT site_name FROM sites WHERE id = ?");
                    $sStmt->execute([$asset['site_id']]);
                    $siteLabel = $sStmt->fetchColumn() ?: 'Site #' . $asset['site_id'];
                }
                $isDamaged = ($newStatus === 'damaged');
                $baseUrl = function_exists('get_server_base_url') ? rtrim(get_server_base_url(), '/') : '';
                $assetUrl = $baseUrl ? ($baseUrl . '/inventory?code=' . urlencode($asset['asset_code'])) : '';

                $embedData = [
                    'title' => $isDamaged ? '🚨 LAPORAN KERUSAKAN / GANGGUAN ASET' : '🛠️ PERANGKAT SEDANG SERVIS / MAINTENANCE',
                    'description' =>
                        "**Perangkat:** `{$asset['name']}`\n" .
                        "**Kode Aset:** `{$asset['asset_code']}`\n" .
                        "**Lokasi Site:** {$siteLabel}\n" .
                        "**Keterangan:** {$title}\n" .
                        "**Pelapor:** `{$performedBy}`\n" .
                        "**Detail:**\n```\n" . ($description ?: 'Tidak ada keterangan tambahan.') . "\n```" .
                        (!empty($actionTaken) ? "\n**Tindakan:** " . $actionTaken : '') .
                        ($assetUrl ? "\n🔗 [Buka Detail Aset]({$assetUrl})" : ''),
                    'color' => $isDamaged ? 0xdc2626 : 0xf59e0b,
                    'timestamp' => date('c'),
                    'footer' => ['text' => 'ICT Hub • Sistem Manajemen Inventaris Aset']
                ];
                send_discord_notification('noc', $embedData);
            } catch (\Throwable $e) {}
        }

        send_inventory_json_response([
            'success' => true,
            'message' => "Status aset berhasil diperbarui ke '" . strtoupper($newStatus) . "' dan tercatat di buku riwayat.",
            'new_status' => $newStatus,
            'log_id' => $logId
        ]);
    }

    // =========================================================================
    // 4B. ACTION: SITE HEALTH SUMMARY (Read by all)
    // =========================================================================
    elseif ($action === 'site_health') {
        $sql = "
            SELECT 
                COALESCE(a.site_id, 0) AS site_id,
                COALESCE(s.site_name, 'Gudang Cadangan / Unassigned') AS site_name,
                COUNT(*) AS total_assets,
                SUM(CASE WHEN a.status = 'normal' THEN 1 ELSE 0 END) AS normal_cnt,
                SUM(CASE WHEN a.status = 'maintenance' THEN 1 ELSE 0 END) AS maintenance_cnt,
                SUM(CASE WHEN a.status = 'damaged' THEN 1 ELSE 0 END) AS damaged_cnt,
                SUM(CASE WHEN a.status = 'standby' THEN 1 ELSE 0 END) AS standby_cnt
            FROM assets a
            LEFT JOIN sites s ON a.site_id = s.id
            GROUP BY COALESCE(a.site_id, 0), COALESCE(s.site_name, 'Gudang Cadangan / Unassigned')
            ORDER BY damaged_cnt DESC, maintenance_cnt DESC, total_assets DESC
        ";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        send_inventory_json_response([
            'success' => true,
            'sites' => $rows
        ]);
    }

    // =========================================================================
    // 5. ACTION: DELETE ASSET (Admin & Superadmin only)
    // =========================================================================
    elseif ($action === 'delete') {
        if (!$canManageMaster) {
            send_inventory_json_response(['success' => false, 'message' => 'Akses ditolak: Hanya Admin dan Superadmin yang berwenang menghapus aset.'], 403);
        }

        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            send_inventory_json_response(['success' => false, 'message' => 'ID aset tidak valid.'], 400);
        }

        $stmt = $pdo->prepare("SELECT id, name, asset_code, photo_path FROM assets WHERE id = ?");
        $stmt->execute([$id]);
        $asset = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$asset) {
            send_inventory_json_response(['success' => false, 'message' => 'Aset tidak ditemukan.'], 404);
        }

        // Delete photo if exists
        if (!empty($asset['photo_path'])) {
            $fPath = __DIR__ . '/../' . ltrim($asset['photo_path'], '/\\');
            if (file_exists($fPath) && is_file($fPath)) {
                @unlink($fPath);
            }
        }

        // Delete logs
        $delLogs = $pdo->prepare("DELETE FROM asset_logs WHERE asset_id = ?");
        $delLogs->execute([$id]);

        // Delete asset
        $del = $pdo->prepare("DELETE FROM assets WHERE id = ?");
        $del->execute([$id]);

        log_audit_event('INVENTORY', 'ASSET_DELETE', "Menghapus aset '{$asset['name']}' [{$asset['asset_code']}]", 'asset', $id);

        send_inventory_json_response([
            'success' => true,
            'message' => "Aset '{$asset['name']}' [{$asset['asset_code']}] berhasil dihapus dari sistem."
        ]);
    }

    // =========================================================================
    // 6. ACTION: GET & MANAGE CATEGORIES (Custom Categories)
    // =========================================================================
    elseif ($action === 'categories') {
        $stmt = $pdo->query("
            SELECT c.*, COUNT(a.id) AS total_assets 
            FROM asset_categories c
            LEFT JOIN assets a ON c.id = a.category_id
            GROUP BY c.id
            ORDER BY c.name ASC
        ");
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

        send_inventory_json_response([
            'success' => true,
            'categories' => $categories
        ]);
    }

    elseif ($action === 'save_category') {
        if (!$canManageMaster) {
            send_inventory_json_response(['success' => false, 'message' => 'Akses ditolak: Hanya Admin dan Superadmin yang berwenang mengelola kategori.'], 403);
        }

        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['code'] ?? '');
        $icon = trim($_POST['icon'] ?? 'server');
        $color = trim($_POST['color'] ?? '#008080');
        $description = trim($_POST['description'] ?? '');

        if (empty($name)) {
            send_inventory_json_response(['success' => false, 'message' => 'Nama kategori wajib diisi.'], 400);
        }

        if (empty($code)) {
            $code = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $name));
        }

        if ($id > 0) {
            // Check duplicate code
            $chk = $pdo->prepare("SELECT id FROM asset_categories WHERE code = ? AND id != ?");
            $chk->execute([$code, $id]);
            if ($chk->fetch()) {
                send_inventory_json_response(['success' => false, 'message' => "Kode kategori '{$code}' sudah digunakan."], 400);
            }

            $stmt = $pdo->prepare("
                UPDATE asset_categories SET name = ?, code = ?, icon = ?, color = ?, description = ? WHERE id = ?
            ");
            $stmt->execute([$name, $code, $icon, $color, $description, $id]);

            // Sync category_name in assets table
            $sync = $pdo->prepare("UPDATE assets SET category_name = ? WHERE category_id = ?");
            $sync->execute([$name, $id]);

            log_audit_event('INVENTORY', 'CATEGORY_UPDATE', "Memperbarui kategori aset '{$name}'", 'category', $id);

            send_inventory_json_response(['success' => true, 'message' => "Kategori '{$name}' berhasil diperbarui."]);
        } else {
            $chk = $pdo->prepare("SELECT id FROM asset_categories WHERE code = ?");
            $chk->execute([$code]);
            if ($chk->fetch()) {
                send_inventory_json_response(['success' => false, 'message' => "Kode kategori '{$code}' sudah ada."], 400);
            }

            $now = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare("
                INSERT INTO asset_categories (name, code, icon, color, description, created_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$name, $code, $icon, $color, $description, $now]);

            log_audit_event('INVENTORY', 'CATEGORY_CREATE', "Menambahkan kategori aset baru '{$name}'", 'category', (int)$pdo->lastInsertId());

            send_inventory_json_response(['success' => true, 'message' => "Kategori '{$name}' berhasil ditambahkan."]);
        }
    }

    elseif ($action === 'delete_category') {
        if (!$canManageMaster) {
            send_inventory_json_response(['success' => false, 'message' => 'Akses ditolak: Hanya Admin dan Superadmin yang berwenang menghapus kategori.'], 403);
        }

        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            send_inventory_json_response(['success' => false, 'message' => 'ID kategori tidak valid.'], 400);
        }

        // Check if any asset is using this category
        $chk = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE category_id = ?");
        $chk->execute([$id]);
        $usedCount = (int)$chk->fetchColumn();
        if ($usedCount > 0) {
            send_inventory_json_response([
                'success' => false,
                'message' => "Kategori tidak dapat dihapus karena masih digunakan oleh {$usedCount} perangkat aset. Ubah kategori aset terlebih dahulu."
            ], 400);
        }

        $del = $pdo->prepare("DELETE FROM asset_categories WHERE id = ?");
        $del->execute([$id]);

        log_audit_event('INVENTORY', 'CATEGORY_DELETE', "Menghapus kategori aset ID {$id}", 'category', $id);

        send_inventory_json_response(['success' => true, 'message' => "Kategori berhasil dihapus."]);
    }

    // =========================================================================
    // 7. ACTION: DELETE LOG RECORD (Admin & Superadmin only)
    // =========================================================================
    elseif ($action === 'delete_log') {
        if (!$canManageMaster) {
            send_inventory_json_response(['success' => false, 'message' => 'Akses ditolak: Hanya Admin dan Superadmin yang berwenang menghapus riwayat.'], 403);
        }

        $logId = (int)($_POST['log_id'] ?? 0);
        if ($logId <= 0) {
            send_inventory_json_response(['success' => false, 'message' => 'ID log tidak valid.'], 400);
        }

        $stmt = $pdo->prepare("SELECT id, asset_id, title FROM asset_logs WHERE id = ?");
        $stmt->execute([$logId]);
        $log = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$log) {
            send_inventory_json_response(['success' => false, 'message' => 'Riwayat tidak ditemukan.'], 404);
        }

        $del = $pdo->prepare("DELETE FROM asset_logs WHERE id = ?");
        $del->execute([$logId]);

        send_inventory_json_response(['success' => true, 'message' => "Riwayat '{$log['title']}' berhasil dihapus."]);
    }

    // =========================================================================
    // 8. ACTION: AUTO-GENERATE NEXT ASSET CODE
    // =========================================================================
    elseif ($action === 'next_code') {
        $year = date('Y');
        $maxNumStmt = $pdo->query("SELECT MAX(id) FROM assets");
        $nextNum = ((int)$maxNumStmt->fetchColumn()) + 1;
        $assetCode = sprintf("AST-KNO-%s-%04d", $year, $nextNum);

        send_inventory_json_response(['success' => true, 'next_code' => $assetCode]);
    }

    else {
        send_inventory_json_response(['success' => false, 'message' => "Aksi '{$action}' tidak dikenali."], 400);
    }

} catch (Throwable $e) {
    send_inventory_json_response([
        'success' => false,
        'message' => 'Terjadi kesalahan sistem inventaris: ' . $e->getMessage()
    ], 500);
}
