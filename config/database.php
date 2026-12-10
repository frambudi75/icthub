<?php
/**
 * Dual Database Configuration & Auto Migration (MySQL & SQLite)
 * PT Angkasa Pura Sarana Digital - Sistem PM
 */

// Enforce Indonesia Western Time (WIB) across all application features
if (date_default_timezone_get() !== 'Asia/Jakarta') {
    date_default_timezone_set('Asia/Jakarta');
}

// Load local .env configuration if present (only for variables not already defined in system/docker environment)
$envPath = __DIR__ . '/../.env';
if (file_exists($envPath)) {
    $envLines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($envLines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($envKey, $envVal) = explode('=', $line, 2);
            $envKey = trim($envKey);
            $envVal = trim($envVal, " \t\n\r\0\x0B\"'");
            if (getenv($envKey) === false) {
                putenv("{$envKey}={$envVal}");
                $_ENV[$envKey] = $envVal;
                $_SERVER[$envKey] = $envVal;
            }
        }
    }
}

function get_db_connection() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $connection = strtolower(getenv('DB_CONNECTION') ?: 'sqlite');

    if ($connection === 'mysql') {
        $pdo = connect_mysql();
    } else {
        $pdo = connect_sqlite();
    }

    return $pdo;
}

/**
 * Production MySQL / MariaDB Connection with Auto-Retry & Auto-Migration
 */
function connect_mysql(): PDO {
    $dbHost = getenv('DB_HOST') ?: '127.0.0.1';
    $dbPort = getenv('DB_PORT') ?: '3306';
    $dbName = getenv('DB_DATABASE') ?: 'apsd_pm';
    $dbUser = getenv('DB_USERNAME') ?: 'root';
    $dbPass = getenv('DB_PASSWORD') ?: '';

    $maxRetries = 10;
    $retryDelay = 2; // seconds
    $pdo = null;

    for ($i = 0; $i < $maxRetries; $i++) {
        try {
            $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5
            ];
            if (defined('\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')) {
                $options[constant('\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')] = true;
            } else {
                $options[1000] = true; // 1000 is MySQL buffered query attribute across all PHP versions
            }
            $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
            break;
        } catch (PDOException $e) {
            // Error 1049: Unknown database - try creating it
            $isUnknownDb = ($e->getCode() == 1049)
                || (isset($e->errorInfo[1]) && $e->errorInfo[1] == 1049)
                || (strpos($e->getMessage(), '1049') !== false)
                || (stripos($e->getMessage(), 'Unknown database') !== false);

            if ($isUnknownDb) {
                try {
                    $rootPdo = new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $dbUser, $dbPass);
                    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    $rootOptions = [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                    ];
                    if (defined('\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')) {
                        $rootOptions[constant('\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')] = true;
                    } else {
                        $rootOptions[1000] = true;
                    }
                    $pdo = new PDO($dsn, $dbUser, $dbPass, $rootOptions);
                    break;
                } catch (Exception $ex) {
                    // Retry on next loop
                }
            }

            if ($i === $maxRetries - 1) {
                die("Koneksi MySQL gagal ({$dbHost}:{$dbPort}): " . htmlspecialchars($e->getMessage()));
            }
            sleep($retryDelay);
        }
    }

    // Enforce WIB (+07:00) on MySQL/MariaDB session so NOW() and CURRENT_TIMESTAMP match Asia/Jakarta
    try {
        $pdo->exec("SET time_zone = '+07:00'");
    } catch (\Throwable $eTz) {}

    auto_repair_database($pdo, false);
    return $pdo;
}

/**
 * Local Development SQLite Connection with WAL mode & Auto-Repair
 */
function connect_sqlite(): PDO {
    $dbDir = __DIR__ . '/../database';
    if (!is_dir($dbDir)) {
        @mkdir($dbDir, 0777, true);
    }
    @chmod($dbDir, 0777);

    $dbPath = $dbDir . '/apsd.sqlite';
    $isNew = !file_exists($dbPath);
    if (file_exists($dbPath)) {
        @chmod($dbPath, 0666);
    }

    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // WAL mode & busy timeout for robust concurrency
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        auto_repair_database($pdo, $isNew);
        return $pdo;
    } catch (PDOException $e) {
        die("Koneksi SQLite gagal: " . htmlspecialchars($e->getMessage()));
    }
}

/**
 * Auto-Repair & Self-Healing Database Subsystem
 * Memeriksa keberadaan 15 tabel utama, mereparasi tabel yang hilang/terhapus,
 * memulihkan kolom skema baru (schema drift), memverifikasi data default (superadmin, settings, operators, sites),
 * dan mereparasi tabel yang mengalami crash / corrupt.
 */
function auto_repair_database(PDO $pdo, bool $forceCheck = false): array {
    static $dbVerifiedInProcess = false;

    $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    $requiredTables = [
        'sites',
        'pm_reports',
        'pm_indoor_details',
        'pm_outdoor_details',
        'pm_photos',
        'users',
        'operators',
        'daily_shifts',
        'daily_activities',
        'daily_activity_photos',
        'system_settings',
        'user_documents',
        'user_document_shares',
        'user_document_external_shares',
        'audit_logs',
        'kpi_evaluations',
        'broadcast_notifications',
        'broadcast_user_reads',
        'personal_tasks',
        'national_holidays',
        'asset_categories',
        'assets',
        'asset_logs'
    ];

    $report = [
        'driver' => $driver,
        'is_healthy' => true,
        'total_required' => count($requiredTables),
        'existing_count' => 0,
        'missing_tables' => [],
        'repaired_tables' => [],
        'corrupted_tables' => [],
        'columns_fixed' => [],
        'seeds_restored' => [],
        'message' => 'Basis data dalam kondisi optimal dan seluruh tabel utuh.'
    ];

    // Fast cross-worker file flag guard for standard web requests (skips metadata queries for 1 hour)
    $flagDir = __DIR__ . '/../uploads/temp';
    $flagFile = $flagDir . '/.db_verified_' . $driver;
    if (!$forceCheck) {
        if ($dbVerifiedInProcess || (file_exists($flagFile) && (time() - (int)@filemtime($flagFile)) < 3600)) {
            $dbVerifiedInProcess = true;
        if (!is_dir($flagDir)) {
            @mkdir($flagDir, 0777, true);
        }
        @file_put_contents($flagFile, date('c'));
            $report['existing_count'] = count($requiredTables);
            return $report;
        }
    }

    try {
        // 1. Dapatkan daftar tabel saat ini
        $existingTables = [];
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            $existingTables = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        } else {
            $stmt = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
            $existingTables = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        }

        $existingLower = array_map('strtolower', $existingTables);
        $missing = [];
        foreach ($requiredTables as $t) {
            if (!in_array(strtolower($t), $existingLower)) {
                $missing[] = $t;
            }
        }

        $report['existing_count'] = count($existingTables);
        $report['missing_tables'] = $missing;

        // 2. Jika ada tabel yang hilang, lakukan auto-creation skema
        if (!empty($missing) || $forceCheck) {
            if (!empty($missing)) {
                $report['is_healthy'] = false;
            }
            if ($driver === 'sqlite') {
                init_sqlite_schema($pdo, false);
            } else {
                init_mysql_schema($pdo);
            }
            $report['repaired_tables'] = $missing;
        }

        // 3. Verifikasi & Perbaikan Kolom Skema (Schema Drift Recovery)
        $columnPatches = [
            'users' => [
                'email' => 'VARCHAR(100) NULL',
                'phone' => 'VARCHAR(50) NULL',
                'signature_path' => 'VARCHAR(255) NULL',
                'jabatan' => "VARCHAR(100) NULL DEFAULT 'Teknisi Jaga NOC'"
            ],
            'daily_shifts' => [
                'signature_path' => 'VARCHAR(255) NULL'
            ],
            'daily_activity_photos' => [
                'caption_2' => 'VARCHAR(255) NULL'
            ],
            'pm_reports' => [
                'custom_logo_path' => 'VARCHAR(255) NULL'
            ],
            'broadcast_notifications' => [
                'expires_at' => 'DATETIME NULL'
            ]
        ];

        foreach ($columnPatches as $table => $cols) {
            if (in_array(strtolower($table), $existingLower) || !empty($missing)) {
                foreach ($cols as $colName => $colDef) {
                    $hasCol = false;
                    try {
                        if ($driver === 'sqlite') {
                            $colCheck = $pdo->query("PRAGMA table_info(`{$table}`);")->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($colCheck as $c) {
                                if (strcasecmp($c['name'], $colName) === 0) {
                                    $hasCol = true;
                                    break;
                                }
                            }
                        } else {
                            $qCol = $pdo->prepare("
                                SELECT COLUMN_NAME 
                                FROM information_schema.COLUMNS 
                                WHERE TABLE_SCHEMA = DATABASE() 
                                  AND TABLE_NAME = ? 
                                  AND COLUMN_NAME = ?
                            ");
                            $qCol->execute([$table, $colName]);
                            $hasCol = (bool)$qCol->fetch();
                        }

                        if (!$hasCol) {
                            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$colName}` {$colDef}");
                            $report['columns_fixed'][] = "{$table}.{$colName}";
                        }
                    } catch (Exception $eCol) {
                        // Kolom mungkin sudah ada atau gagal alter
                    }
                }
            }
        }

        // 4. Verifikasi & Pemulihan Seeder Default HANYA jika tabel benar-benar kosong (0 baris)
        // Data produksi yang sudah berjalan TIDAK AKAN PERNAH diubah, disentuh, atau di-reset.
        try {
            $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            if ($userCount === 0) {
                seed_default_users_if_empty($pdo);
                $report['seeds_restored'][] = 'users (tabel kosong dipulihkan)';
            }
        } catch (Exception $e) {}

        try {
            $setCount = (int)$pdo->query("SELECT COUNT(*) FROM system_settings")->fetchColumn();
            if ($setCount === 0) {
                seed_default_settings_if_empty($pdo);
                $report['seeds_restored'][] = 'system_settings (tabel kosong dipulihkan)';
            }
        } catch (Exception $e) {}

        try {
            $opCount = (int)$pdo->query("SELECT COUNT(*) FROM operators")->fetchColumn();
            if ($opCount === 0) {
                seed_default_operators_if_empty($pdo);
                $report['seeds_restored'][] = 'operators (tabel kosong dipulihkan)';
            }
        } catch (Exception $e) {}

        try {
            $siteCount = (int)$pdo->query("SELECT COUNT(*) FROM sites")->fetchColumn();
            if ($siteCount === 0) {
                seed_default_sites_if_empty($pdo);
                $report['seeds_restored'][] = 'sites (tabel kosong dipulihkan)';
            }
        } catch (Exception $e) {}

        try {
            $holidayCount = (int)$pdo->query("SELECT COUNT(*) FROM national_holidays")->fetchColumn();
            if ($holidayCount === 0) {
                seed_default_national_holidays_if_empty($pdo);
                $report['seeds_restored'][] = 'national_holidays (tabel kosong dipulihkan)';
            }
        } catch (Exception $e) {}

        // 5. Pemeriksaan Kerusakan / Corrupted Tables (jika $forceCheck = true)
        if ($forceCheck) {
            if ($driver === 'sqlite') {
                try {
                    $integ = $pdo->query("PRAGMA integrity_check;")->fetchAll(PDO::FETCH_COLUMN);
                    if (!empty($integ) && strtolower($integ[0]) !== 'ok') {
                        $pdo->exec("PRAGMA quick_check;");
                        $pdo->exec("REINDEX;");
                        $pdo->exec("VACUUM;");
                        $report['corrupted_tables'][] = 'sqlite_integrity (diperbaiki dengan REINDEX & VACUUM)';
                        $report['is_healthy'] = false;
                    }
                } catch (Exception $e) {
                    $report['corrupted_tables'][] = 'sqlite_error: ' . $e->getMessage();
                }
            } else {
                foreach ($requiredTables as $tbl) {
                    try {
                        $checkStmt = $pdo->query("CHECK TABLE `{$tbl}` FAST");
                        $checkRows = $checkStmt ? $checkStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                        $isCorrupt = false;
                        foreach ($checkRows as $row) {
                            $msg = strtolower($row['Msg_text'] ?? '');
                            if (strpos($msg, 'corrupt') !== false || strpos($msg, 'error') !== false || strpos($msg, 'crashed') !== false) {
                                $isCorrupt = true;
                                break;
                            }
                        }
                        if ($isCorrupt) {
                            try {
                                $pdo->query("REPAIR TABLE `{$tbl}` EXTENDED");
                                $pdo->query("OPTIMIZE TABLE `{$tbl}`");
                                $report['corrupted_tables'][] = $tbl;
                                $report['is_healthy'] = false;
                            } catch (Exception $eRep) {}
                        }
                    } catch (Exception $eCheck) {}
                }
            }
        }

        // Susun pesan status akhir
        $repairedTotal = count($report['repaired_tables']) + count($report['corrupted_tables']) + count($report['columns_fixed']) + count($report['seeds_restored']);
        if ($repairedTotal > 0) {
            $report['is_healthy'] = true;
            $details = [];
            if (!empty($report['repaired_tables'])) $details[] = count($report['repaired_tables']) . ' tabel dibuat ulang (' . implode(', ', $report['repaired_tables']) . ')';
            if (!empty($report['corrupted_tables'])) $details[] = count($report['corrupted_tables']) . ' tabel diperbaiki (' . implode(', ', $report['corrupted_tables']) . ')';
            if (!empty($report['columns_fixed'])) $details[] = count($report['columns_fixed']) . ' kolom diselaraskan (' . implode(', ', $report['columns_fixed']) . ')';
            if (!empty($report['seeds_restored'])) $details[] = count($report['seeds_restored']) . ' data default dipulihkan (' . implode(', ', $report['seeds_restored']) . ')';
            $report['message'] = "Auto-Repair berhasil: " . implode('; ', $details) . ".";
        } else {
            $report['message'] = "Seluruh " . count($requiredTables) . " tabel sistem utuh, sehat, dan terverifikasi.";
        }

        $dbVerifiedInProcess = true;
        if (!is_dir($flagDir)) {
            @mkdir($flagDir, 0777, true);
        }
        @file_put_contents($flagFile, date('c'));
    } catch (Exception $eGlobal) {
        $report['is_healthy'] = false;
        $report['message'] = "Peringatan auto-repair: " . $eGlobal->getMessage();
    }

    return $report;
}

/**
 * Helper: Eksekusi query dengan proteksi auto-repair seketika jika tabel terhapus / error
 */
function db_safe_execute(PDO $pdo, callable $callback) {
    try {
        return $callback($pdo);
    } catch (PDOException $e) {
        $msg = strtolower($e->getMessage());
        if (strpos($msg, "doesn't exist") !== false || strpos($msg, "no such table") !== false || strpos($msg, "crashed") !== false || strpos($msg, "corrupt") !== false) {
            auto_repair_database($pdo, true);
            return $callback($pdo);
        }
        throw $e;
    }
}

/**
 * MySQL Schema Initialization
 */
function init_mysql_schema(PDO $pdo) {
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");
    } catch (Exception $e) {}
    // 1. Table sites
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sites (
            id INT AUTO_INCREMENT PRIMARY KEY,
            site_id_str VARCHAR(100) NULL,
            site_name VARCHAR(255) NOT NULL,
            location_detail VARCHAR(255) NULL,
            region VARCHAR(100) NULL,
            province VARCHAR(100) NULL,
            city VARCHAR(100) NULL,
            address TEXT NULL,
            latitude VARCHAR(50) NULL,
            longitude VARCHAR(50) NULL,
            site_height VARCHAR(50) NULL,
            tower_type VARCHAR(100) NULL,
            site_type VARCHAR(100) NULL,
            anchor_tenant VARCHAR(100) DEFAULT 'APSD',
            total_tenant INT DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sites_name (site_name),
            INDEX idx_sites_code (site_id_str)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 2. Table pm_reports
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_type VARCHAR(20) NOT NULL,
            site_id INT NULL,
            form_no VARCHAR(50) DEFAULT '1',
            effective_date VARCHAR(50) DEFAULT '01-Jul-25',
            period VARCHAR(50) DEFAULT 'Jul-25',
            report_date DATE NOT NULL,
            inspection_time VARCHAR(20) NULL,
            timezone VARCHAR(10) DEFAULT 'WIB',
            inspector_name VARCHAR(100) NOT NULL,
            inspector_phone VARCHAR(50) NULL,
            team_leader VARCHAR(100) NULL,
            om_vendor VARCHAR(150) DEFAULT 'PT. Naer Tunas Indonesia',
            operator VARCHAR(100) DEFAULT 'TELKOMSEL',
            custom_logo_path VARCHAR(255) NULL,
            notes TEXT NULL,
            status VARCHAR(20) DEFAULT 'completed',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_rep_type (report_type),
            INDEX idx_rep_date (report_date),
            INDEX idx_rep_site (site_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 3. Table pm_indoor_details
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_indoor_details (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL UNIQUE,
            site_snapshot_json LONGTEXT NULL,
            checklist_json LONGTEXT NULL,
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 4. Table pm_outdoor_details
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_outdoor_details (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL UNIQUE,
            site_snapshot_json LONGTEXT NULL,
            tenant_list_json LONGTEXT NULL,
            grounding_json LONGTEXT NULL,
            tower_json LONGTEXT NULL,
            lighting_fence_other_json LONGTEXT NULL,
            structural_json LONGTEXT NULL,
            tenant_ac_json LONGTEXT NULL,
            tenant_electrical_json LONGTEXT NULL,
            pln_function_json LONGTEXT NULL,
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 5. Table pm_photos
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_photos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_id INT NOT NULL,
            slot_code VARCHAR(20) NOT NULL,
            title VARCHAR(255) NOT NULL,
            image_path VARCHAR(255) NULL,
            measurement_value VARCHAR(100) NULL,
            is_na TINYINT DEFAULT 0,
            page_group VARCHAR(10) NULL,
            uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_photo_rep (report_id),
            INDEX idx_photo_slot (report_id, slot_code),
            INDEX idx_photo_grp (report_id, page_group),
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 6. Table users (Authentication & RBAC)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(100) NOT NULL,
            email VARCHAR(100) NULL,
            phone VARCHAR(50) NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'user',
            is_active INT NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            last_login DATETIME NULL,
            INDEX idx_users_username (username),
            INDEX idx_users_role (role)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    try { $pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(100) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(50) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN signature_path VARCHAR(255) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN jabatan VARCHAR(100) NULL DEFAULT 'Teknisi Jaga NOC'"); } catch (Exception $e) {}

    // 7. Table operators (Master Operator / Tenant)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS operators (
            id INT AUTO_INCREMENT PRIMARY KEY,
            operator_code VARCHAR(50) NOT NULL UNIQUE,
            operator_name VARCHAR(100) NOT NULL,
            brand_name VARCHAR(50) NOT NULL,
            logo_path VARCHAR(255) NULL,
            is_active INT NOT NULL DEFAULT 1,
            display_order INT DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_op_code (operator_code),
            INDEX idx_op_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 8. Table daily_shifts (NOC Shift Logbook Sessions)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_shifts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            technician_name VARCHAR(100) NOT NULL,
            shift_date DATE NOT NULL,
            shift_type VARCHAR(20) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            INDEX idx_shift_user (user_id),
            INDEX idx_shift_date (shift_date),
            INDEX idx_shift_type (shift_type),
            INDEX idx_shift_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    try { $pdo->exec("ALTER TABLE daily_shifts ADD COLUMN signature_path VARCHAR(255) NULL"); } catch (Exception $e) {}

    // 9. Table daily_activities (Individual activities within a shift)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_activities (
            id INT AUTO_INCREMENT PRIMARY KEY,
            shift_id INT NOT NULL,
            user_id INT NOT NULL,
            activity_time VARCHAR(20) NOT NULL,
            category VARCHAR(50) NOT NULL,
            location VARCHAR(150) NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_act_shift (shift_id),
            INDEX idx_act_user (user_id),
            INDEX idx_act_cat (category),
            FOREIGN KEY (shift_id) REFERENCES daily_shifts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 10. Table daily_activity_photos (Dynamic photo attachments per activity)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_activity_photos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            activity_id INT NOT NULL,
            photo_path VARCHAR(255) NOT NULL,
            caption VARCHAR(255) NULL,
            caption_2 VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_actphoto_act (activity_id),
            FOREIGN KEY (activity_id) REFERENCES daily_activities(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    try { $pdo->exec("ALTER TABLE daily_activity_photos ADD COLUMN caption_2 VARCHAR(255) NULL"); } catch (Exception $e) {}

    // 11. Table system_settings (System Preferences & Default Leader)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(50) PRIMARY KEY,
            setting_value TEXT NULL,
            setting_label VARCHAR(100) NULL,
            setting_group VARCHAR(50) DEFAULT 'general',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 12. Table user_documents (Personal & Shared Document Vault)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_documents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            category VARCHAR(100) NOT NULL DEFAULT 'Lainnya',
            description TEXT NULL,
            original_filename VARCHAR(255) NOT NULL,
            stored_filename VARCHAR(255) NOT NULL,
            file_size_raw BIGINT NOT NULL,
            file_size_compressed BIGINT NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_ext VARCHAR(20) NOT NULL,
            is_compressed TINYINT NOT NULL DEFAULT 1,
            privacy_type VARCHAR(20) NOT NULL DEFAULT 'private',
            expiry_date DATE NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_doc_user (user_id),
            INDEX idx_doc_cat (category),
            INDEX idx_doc_privacy (privacy_type),
            INDEX idx_doc_expiry (expiry_date),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 13. Table user_document_shares (Document Sharing Permissions)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_document_shares (
            id INT AUTO_INCREMENT PRIMARY KEY,
            document_id INT NOT NULL,
            shared_with_user_id INT NOT NULL,
            shared_by_user_id INT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_share_doc (document_id),
            INDEX idx_share_target (shared_with_user_id),
            INDEX idx_share_owner (shared_by_user_id),
            UNIQUE KEY uq_doc_shared_user (document_id, shared_with_user_id),
            FOREIGN KEY (document_id) REFERENCES user_documents(id) ON DELETE CASCADE,
            FOREIGN KEY (shared_with_user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 14. Table user_document_external_shares (Public / External Share Links)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_document_external_shares (
            id INT AUTO_INCREMENT PRIMARY KEY,
            document_id INT NOT NULL,
            created_by_user_id INT NOT NULL,
            share_token VARCHAR(64) NOT NULL UNIQUE,
            has_pin TINYINT NOT NULL DEFAULT 0,
            pin_hash VARCHAR(255) NULL,
            expires_at DATETIME NULL,
            access_count INT NOT NULL DEFAULT 0,
            last_accessed_at DATETIME NULL,
            is_active TINYINT NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_extshare_token (share_token),
            INDEX idx_extshare_doc (document_id),
            INDEX idx_extshare_active (is_active),
            INDEX idx_extshare_expires (expires_at),
            FOREIGN KEY (document_id) REFERENCES user_documents(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 15. Table audit_logs (System Security & Activity Trail)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS audit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            username VARCHAR(100) NULL,
            user_role VARCHAR(50) NULL,
            action_type VARCHAR(50) NOT NULL,
            action_name VARCHAR(100) NOT NULL,
            target_type VARCHAR(50) NULL,
            target_id VARCHAR(100) NULL,
            description TEXT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_audit_created (created_at),
            INDEX idx_audit_action_type (action_type),
            INDEX idx_audit_action_name (action_name),
            INDEX idx_audit_user (user_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 16. Table kpi_evaluations (Annual Performance Appraisal & Metrics)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kpi_evaluations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            period_year VARCHAR(10) NOT NULL,
            shifts_count INT DEFAULT 0,
            completed_shifts INT DEFAULT 0,
            shift_score DECIMAL(5,2) DEFAULT 0.00,
            activities_count INT DEFAULT 0,
            activity_score DECIMAL(5,2) DEFAULT 0.00,
            photos_count INT DEFAULT 0,
            photo_score DECIMAL(5,2) DEFAULT 0.00,
            pm_count INT DEFAULT 0,
            pm_score DECIMAL(5,2) DEFAULT 0.00,
            system_score DECIMAL(5,2) DEFAULT 0.00,
            sop_score DECIMAL(5,2) DEFAULT 10.00,
            troubleshooting_score DECIMAL(5,2) DEFAULT 10.00,
            response_score DECIMAL(5,2) DEFAULT 10.00,
            initiative_score DECIMAL(5,2) DEFAULT 10.00,
            review_score DECIMAL(5,2) DEFAULT 40.00,
            total_score DECIMAL(5,2) DEFAULT 0.00,
            grade VARCHAR(5) DEFAULT 'C',
            feedback_notes TEXT NULL,
            status ENUM('draft', 'published') DEFAULT 'draft',
            published_at DATETIME NULL,
            published_by INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY unique_user_year (user_id, period_year),
            INDEX idx_kpi_user (user_id),
            INDEX idx_kpi_year (period_year),
            INDEX idx_kpi_status (status),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 17. Table broadcast_notifications (System Announcements / Push Notifications)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS broadcast_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sender_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            type ENUM('info', 'warning', 'urgent', 'maintenance') DEFAULT 'info',
            target_role VARCHAR(50) DEFAULT 'all',
            action_url VARCHAR(255) NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NULL,
            INDEX idx_broadcast_active (is_active),
            INDEX idx_broadcast_created (created_at),
            INDEX idx_broadcast_expires (expires_at),
            FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 18. Table broadcast_user_reads (Tracks read & dismissed status per user)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS broadcast_user_reads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            broadcast_id INT NOT NULL,
            user_id INT NOT NULL,
            read_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            dismissed_at DATETIME NULL,
            UNIQUE KEY unique_user_broadcast (user_id, broadcast_id),
            INDEX idx_read_user (user_id),
            INDEX idx_read_broadcast (broadcast_id),
            FOREIGN KEY (broadcast_id) REFERENCES broadcast_notifications(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 19. Table personal_tasks (Private Workspace Kanban & Calendar)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS personal_tasks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            notes TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'todo',
            priority VARCHAR(20) NOT NULL DEFAULT 'medium',
            due_date DATE NULL,
            position INT NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            INDEX idx_task_user_status (user_id, status),
            INDEX idx_task_user_due (user_id, due_date),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 20. Table national_holidays (Indonesian National Holidays & Collective Leave)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS national_holidays (
            id INT AUTO_INCREMENT PRIMARY KEY,
            holiday_date DATE NOT NULL UNIQUE,
            holiday_name VARCHAR(255) NOT NULL,
            is_joint_leave TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_holiday_date (holiday_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 21. Table asset_categories (Customizable hardware & facility categories)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asset_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            code VARCHAR(50) NOT NULL UNIQUE,
            icon VARCHAR(50) DEFAULT 'server',
            color VARCHAR(30) DEFAULT '#008080',
            description TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cat_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 22. Table assets (Enterprise Hardware & Telecom Asset Master)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS assets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            asset_code VARCHAR(64) NOT NULL UNIQUE,
            name VARCHAR(255) NOT NULL,
            category_id INT NULL,
            category_name VARCHAR(100) NULL,
            site_id INT NULL,
            location_detail VARCHAR(255) NULL,
            brand VARCHAR(100) NULL,
            model_type VARCHAR(100) NULL,
            serial_number VARCHAR(100) NULL,
            mac_address VARCHAR(100) NULL,
            ip_address VARCHAR(45) NULL,
            purchase_date DATE NULL,
            warranty_expiry DATE NULL,
            next_maintenance_date DATE NULL,
            price DECIMAL(15,2) DEFAULT 0,
            status VARCHAR(30) DEFAULT 'normal',
            photo_path VARCHAR(255) NULL,
            notes TEXT NULL,
            created_by INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_asset_code (asset_code),
            INDEX idx_asset_status (status),
            INDEX idx_asset_site (site_id),
            INDEX idx_asset_cat (category_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    try { $pdo->exec("ALTER TABLE assets ADD COLUMN next_maintenance_date DATE NULL"); } catch (\Throwable $e) {}

    // 23. Table asset_logs (Maintenance, breakdown, repair, and relocation timeline)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asset_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            asset_id INT NOT NULL,
            log_type VARCHAR(30) NOT NULL DEFAULT 'maintenance',
            title VARCHAR(255) NOT NULL,
            description TEXT NULL,
            action_taken TEXT NULL,
            parts_replaced TEXT NULL,
            cost DECIMAL(15,2) DEFAULT 0,
            log_date DATETIME NOT NULL,
            performed_by VARCHAR(100) NULL,
            photo_evidence VARCHAR(255) NULL,
            resulting_status VARCHAR(30) NULL,
            created_by INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_log_asset (asset_id),
            INDEX idx_log_date (log_date),
            INDEX idx_log_type (log_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    seed_default_sites_if_empty($pdo);
    seed_default_users_if_empty($pdo);
    seed_default_operators_if_empty($pdo);
    seed_default_settings_if_empty($pdo);
    seed_default_national_holidays_if_empty($pdo);
    seed_default_asset_categories_if_empty($pdo);
    seed_default_assets_if_empty($pdo);

    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
    } catch (Exception $e) {}
}

/**
 * SQLite Schema Initialization
 */
function init_sqlite_schema(PDO $pdo, bool $isNew = false) {
    // 1. Table sites
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            site_id_str VARCHAR(100) NULL,
            site_name VARCHAR(255) NOT NULL,
            location_detail VARCHAR(255) NULL,
            region VARCHAR(100) NULL,
            province VARCHAR(100) NULL,
            city VARCHAR(100) NULL,
            address TEXT NULL,
            latitude VARCHAR(50) NULL,
            longitude VARCHAR(50) NULL,
            site_height VARCHAR(50) NULL,
            tower_type VARCHAR(100) NULL,
            site_type VARCHAR(100) NULL,
            anchor_tenant VARCHAR(100) DEFAULT 'APSD',
            total_tenant INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // 2. Table pm_reports
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_type VARCHAR(20) NOT NULL,
            site_id INTEGER NULL,
            form_no VARCHAR(50) DEFAULT '1',
            effective_date VARCHAR(50) DEFAULT '01-Jul-25',
            period VARCHAR(50) DEFAULT 'Jul-25',
            report_date DATE NOT NULL,
            inspection_time VARCHAR(20) NULL,
            timezone VARCHAR(10) DEFAULT 'WIB',
            inspector_name VARCHAR(100) NOT NULL,
            inspector_phone VARCHAR(50) NULL,
            team_leader VARCHAR(100) NULL,
            om_vendor VARCHAR(150) DEFAULT 'PT. Naer Tunas Indonesia',
            operator VARCHAR(100) DEFAULT 'TELKOMSEL',
            custom_logo_path VARCHAR(255) NULL,
            notes TEXT NULL,
            status VARCHAR(20) DEFAULT 'completed',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");

    try {
        $pdo->exec("ALTER TABLE pm_reports ADD COLUMN custom_logo_path VARCHAR(255) NULL");
    } catch (Exception $e) {}

    // 3. Table pm_indoor_details
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_indoor_details (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL UNIQUE,
            site_snapshot_json TEXT NULL,
            checklist_json TEXT NULL,
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        )
    ");

    // 4. Table pm_outdoor_details
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_outdoor_details (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL UNIQUE,
            site_snapshot_json TEXT NULL,
            tenant_list_json TEXT NULL,
            grounding_json TEXT NULL,
            tower_json TEXT NULL,
            lighting_fence_other_json TEXT NULL,
            structural_json TEXT NULL,
            tenant_ac_json TEXT NULL,
            tenant_electrical_json TEXT NULL,
            pln_function_json TEXT NULL,
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        )
    ");

    // 5. Table pm_photos
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pm_photos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL,
            slot_code VARCHAR(20) NOT NULL,
            title VARCHAR(255) NOT NULL,
            image_path VARCHAR(255) NULL,
            measurement_value VARCHAR(100) NULL,
            is_na INTEGER DEFAULT 0,
            page_group VARCHAR(10) NULL,
            uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (report_id) REFERENCES pm_reports(id) ON DELETE CASCADE
        )
    ");

    // 6. Performance Indexing
    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_pm_reports_type ON pm_reports(report_type);
        CREATE INDEX IF NOT EXISTS idx_pm_reports_date ON pm_reports(report_date);
        CREATE INDEX IF NOT EXISTS idx_pm_reports_site_id ON pm_reports(site_id);
        CREATE INDEX IF NOT EXISTS idx_pm_photos_report_id ON pm_photos(report_id);
        CREATE INDEX IF NOT EXISTS idx_pm_photos_report_slot ON pm_photos(report_id, slot_code);
        CREATE INDEX IF NOT EXISTS idx_pm_photos_page_group ON pm_photos(report_id, page_group);
        CREATE INDEX IF NOT EXISTS idx_sites_site_name ON sites(site_name);
        CREATE INDEX IF NOT EXISTS idx_sites_site_id_str ON sites(site_id_str);
    ");

    // 7. Table users (Authentication & RBAC)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            full_name VARCHAR(100) NOT NULL,
            email VARCHAR(100) NULL,
            phone VARCHAR(50) NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'user',
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_login DATETIME NULL
        );
        CREATE INDEX IF NOT EXISTS idx_users_username ON users(username);
        CREATE INDEX IF NOT EXISTS idx_users_role ON users(role);
    ");
    try { $pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(100) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(50) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN signature_path VARCHAR(255) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN jabatan VARCHAR(100) NULL DEFAULT 'Teknisi Jaga NOC'"); } catch (Exception $e) {}

    // 8. Table operators (Master Operator / Tenant)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS operators (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            operator_code VARCHAR(50) NOT NULL UNIQUE,
            operator_name VARCHAR(100) NOT NULL,
            brand_name VARCHAR(50) NOT NULL,
            logo_path VARCHAR(255) NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            display_order INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_op_code ON operators(operator_code);
        CREATE INDEX IF NOT EXISTS idx_op_active ON operators(is_active);
    ");

    // 9. Table daily_shifts (NOC Shift Logbook Sessions)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_shifts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            technician_name VARCHAR(100) NOT NULL,
            shift_date DATE NOT NULL,
            shift_type VARCHAR(20) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            notes TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL
        );
        CREATE INDEX IF NOT EXISTS idx_shift_user ON daily_shifts(user_id);
        CREATE INDEX IF NOT EXISTS idx_shift_date ON daily_shifts(shift_date);
        CREATE INDEX IF NOT EXISTS idx_shift_type ON daily_shifts(shift_type);
        CREATE INDEX IF NOT EXISTS idx_shift_status ON daily_shifts(status);
    ");
    try { $pdo->exec("ALTER TABLE daily_shifts ADD COLUMN signature_path VARCHAR(255) NULL"); } catch (Exception $e) {}

    // 10. Table daily_activities (Individual activities within a shift)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_activities (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shift_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            activity_time VARCHAR(20) NOT NULL,
            category VARCHAR(50) NOT NULL,
            location VARCHAR(150) NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (shift_id) REFERENCES daily_shifts(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_act_shift ON daily_activities(shift_id);
        CREATE INDEX IF NOT EXISTS idx_act_user ON daily_activities(user_id);
        CREATE INDEX IF NOT EXISTS idx_act_cat ON daily_activities(category);
    ");

    // 11. Table daily_activity_photos (Dynamic photo attachments per activity)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_activity_photos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            activity_id INTEGER NOT NULL,
            photo_path VARCHAR(255) NOT NULL,
            caption VARCHAR(255) NULL,
            caption_2 VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (activity_id) REFERENCES daily_activities(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_actphoto_act ON daily_activity_photos(activity_id);
    ");
    try { $pdo->exec("ALTER TABLE daily_activity_photos ADD COLUMN caption_2 VARCHAR(255) NULL"); } catch (Exception $e) {}

    // 12. Table system_settings (System Preferences & Default Leader)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(50) PRIMARY KEY,
            setting_value TEXT NULL,
            setting_label VARCHAR(100) NULL,
            setting_group VARCHAR(50) DEFAULT 'general',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // 13. Table user_documents (Personal & Shared Document Vault)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title VARCHAR(255) NOT NULL,
            category VARCHAR(100) NOT NULL DEFAULT 'Lainnya',
            description TEXT NULL,
            original_filename VARCHAR(255) NOT NULL,
            stored_filename VARCHAR(255) NOT NULL,
            file_size_raw INTEGER NOT NULL,
            file_size_compressed INTEGER NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_ext VARCHAR(20) NOT NULL,
            is_compressed INTEGER NOT NULL DEFAULT 1,
            privacy_type VARCHAR(20) NOT NULL DEFAULT 'private',
            expiry_date DATE NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_doc_user ON user_documents(user_id);
        CREATE INDEX IF NOT EXISTS idx_doc_cat ON user_documents(category);
        CREATE INDEX IF NOT EXISTS idx_doc_privacy ON user_documents(privacy_type);
        CREATE INDEX IF NOT EXISTS idx_doc_expiry ON user_documents(expiry_date);
    ");

    // 14. Table user_document_shares (Document Sharing Permissions)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_document_shares (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            document_id INTEGER NOT NULL,
            shared_with_user_id INTEGER NOT NULL,
            shared_by_user_id INTEGER NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (document_id) REFERENCES user_documents(id) ON DELETE CASCADE,
            FOREIGN KEY (shared_with_user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_share_doc ON user_document_shares(document_id);
        CREATE INDEX IF NOT EXISTS idx_share_target ON user_document_shares(shared_with_user_id);
        CREATE INDEX IF NOT EXISTS idx_share_owner ON user_document_shares(shared_by_user_id);
        CREATE UNIQUE INDEX IF NOT EXISTS uq_doc_shared_user ON user_document_shares(document_id, shared_with_user_id);
    ");

    // 15. Table user_document_external_shares (Public / External Share Links)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_document_external_shares (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            document_id INTEGER NOT NULL,
            created_by_user_id INTEGER NOT NULL,
            share_token VARCHAR(64) NOT NULL UNIQUE,
            has_pin INTEGER NOT NULL DEFAULT 0,
            pin_hash VARCHAR(255) NULL,
            expires_at DATETIME NULL,
            access_count INTEGER NOT NULL DEFAULT 0,
            last_accessed_at DATETIME NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (document_id) REFERENCES user_documents(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_extshare_token ON user_document_external_shares(share_token);
        CREATE INDEX IF NOT EXISTS idx_extshare_doc ON user_document_external_shares(document_id);
        CREATE INDEX IF NOT EXISTS idx_extshare_active ON user_document_external_shares(is_active);
        CREATE INDEX IF NOT EXISTS idx_extshare_expires ON user_document_external_shares(expires_at);
    ");

    // 16. Table audit_logs (System Security & Activity Trail)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NULL,
            username VARCHAR(100) NULL,
            user_role VARCHAR(50) NULL,
            action_type VARCHAR(50) NOT NULL,
            action_name VARCHAR(100) NOT NULL,
            target_type VARCHAR(50) NULL,
            target_id VARCHAR(100) NULL,
            description TEXT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        );
        CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at);
        CREATE INDEX IF NOT EXISTS idx_audit_action_type ON audit_logs(action_type);
        CREATE INDEX IF NOT EXISTS idx_audit_action_name ON audit_logs(action_name);
        CREATE INDEX IF NOT EXISTS idx_audit_user ON audit_logs(user_id);
    ");

    // 17. Table kpi_evaluations (Annual Performance Appraisal & Metrics)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kpi_evaluations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            period_year VARCHAR(10) NOT NULL,
            shifts_count INTEGER DEFAULT 0,
            completed_shifts INTEGER DEFAULT 0,
            shift_score REAL DEFAULT 0.0,
            activities_count INTEGER DEFAULT 0,
            activity_score REAL DEFAULT 0.0,
            photos_count INTEGER DEFAULT 0,
            photo_score REAL DEFAULT 0.0,
            pm_count INTEGER DEFAULT 0,
            pm_score REAL DEFAULT 0.0,
            system_score REAL DEFAULT 0.0,
            sop_score REAL DEFAULT 10.0,
            troubleshooting_score REAL DEFAULT 10.0,
            response_score REAL DEFAULT 10.0,
            initiative_score REAL DEFAULT 10.0,
            review_score REAL DEFAULT 40.0,
            total_score REAL DEFAULT 0.0,
            grade VARCHAR(5) DEFAULT 'C',
            feedback_notes TEXT NULL,
            status VARCHAR(20) DEFAULT 'draft',
            published_at DATETIME NULL,
            published_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_kpi_user_year ON kpi_evaluations(user_id, period_year);
        CREATE INDEX IF NOT EXISTS idx_kpi_year ON kpi_evaluations(period_year);
        CREATE INDEX IF NOT EXISTS idx_kpi_status ON kpi_evaluations(status);
    ");

    // 18. Table broadcast_notifications (System Announcements / Push Notifications)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS broadcast_notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sender_id INTEGER NOT NULL,
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            type VARCHAR(50) DEFAULT 'info',
            target_role VARCHAR(50) DEFAULT 'all',
            action_url VARCHAR(255) NULL,
            is_active INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NULL,
            FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_broadcast_active ON broadcast_notifications(is_active);
        CREATE INDEX IF NOT EXISTS idx_broadcast_created ON broadcast_notifications(created_at);
        CREATE INDEX IF NOT EXISTS idx_broadcast_expires ON broadcast_notifications(expires_at);
    ");

    // 19. Table broadcast_user_reads
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS broadcast_user_reads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            broadcast_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            read_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            dismissed_at DATETIME NULL,
            FOREIGN KEY (broadcast_id) REFERENCES broadcast_notifications(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_unique_user_broadcast ON broadcast_user_reads(user_id, broadcast_id);
    ");

    // 20. Table personal_tasks (Private Workspace Kanban & Calendar)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS personal_tasks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            notes TEXT,
            status TEXT NOT NULL DEFAULT 'todo',
            priority TEXT NOT NULL DEFAULT 'medium',
            due_date TEXT,
            position INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_task_user_status ON personal_tasks(user_id, status);
        CREATE INDEX IF NOT EXISTS idx_task_user_due ON personal_tasks(user_id, due_date);
    ");

    // 21. Table national_holidays (Indonesian National Holidays & Collective Leave)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS national_holidays (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            holiday_date TEXT NOT NULL UNIQUE,
            holiday_name TEXT NOT NULL,
            is_joint_leave INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_holiday_date ON national_holidays(holiday_date);
    ");

    // 22. Table asset_categories (Customizable hardware & facility categories)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asset_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            code TEXT NOT NULL UNIQUE,
            icon TEXT DEFAULT 'server',
            color TEXT DEFAULT '#008080',
            description TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_asset_cat_code ON asset_categories(code);
    ");

    // 23. Table assets (Enterprise Hardware & Telecom Asset Master)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_code TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            category_id INTEGER NULL,
            category_name TEXT NULL,
            site_id INTEGER NULL,
            location_detail TEXT NULL,
            brand TEXT NULL,
            model_type TEXT NULL,
            serial_number TEXT NULL,
            mac_address TEXT NULL,
            ip_address TEXT NULL,
            purchase_date TEXT NULL,
            warranty_expiry TEXT NULL,
            next_maintenance_date TEXT NULL,
            price REAL DEFAULT 0,
            status TEXT DEFAULT 'normal',
            photo_path TEXT NULL,
            notes TEXT NULL,
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_asset_code ON assets(asset_code);
        CREATE INDEX IF NOT EXISTS idx_asset_status ON assets(status);
        CREATE INDEX IF NOT EXISTS idx_asset_site ON assets(site_id);
    ");
    try { $pdo->exec("ALTER TABLE assets ADD COLUMN next_maintenance_date TEXT NULL"); } catch (\Throwable $e) {}

    // 24. Table asset_logs (Maintenance, breakdown, repair, and relocation timeline)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asset_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            log_type TEXT NOT NULL DEFAULT 'maintenance',
            title TEXT NOT NULL,
            description TEXT NULL,
            action_taken TEXT NULL,
            parts_replaced TEXT NULL,
            cost REAL DEFAULT 0,
            log_date DATETIME NOT NULL,
            performed_by TEXT NULL,
            photo_evidence TEXT NULL,
            resulting_status TEXT NULL,
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_asset_log_asset ON asset_logs(asset_id);
        CREATE INDEX IF NOT EXISTS idx_asset_log_date ON asset_logs(log_date);
        CREATE INDEX IF NOT EXISTS idx_asset_log_type ON asset_logs(log_type);
    ");

    seed_default_sites_if_empty($pdo);
    seed_default_users_if_empty($pdo);
    seed_default_operators_if_empty($pdo);
    seed_default_settings_if_empty($pdo);
    seed_default_national_holidays_if_empty($pdo);
    seed_default_asset_categories_if_empty($pdo);
    seed_default_assets_if_empty($pdo);
}

/**
 * Seed Default Master Sites if table has zero rows
 */
function seed_default_sites_if_empty(PDO $pdo) {
    $count = $pdo->query("SELECT COUNT(*) FROM sites")->fetchColumn();
    if ($count == 0) {
        $stmt = $pdo->prepare("
            INSERT INTO sites (
                site_id_str, site_name, location_detail, region, province, city, 
                address, latitude, longitude, site_height, tower_type, site_type, anchor_tenant, total_tenant
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        // Seed 1: Indoor Kualanamu
        $stmt->execute([
            '',
            'IBC Bandara International KUALANAMU',
            'Server Domestik',
            'Deli Serdang',
            'Sumatra Utara',
            'Medan',
            'Jl. Bandara Kuala Namu, Ps. Enam Kuala Namu, Kec. Beringin, Kabupaten Deli Serdang, Sumatera Utara',
            '3.618278',
            '98.861139',
            '-',
            'Non Pole',
            'Indoor',
            'TELKOMSEL',
            1
        ]);

        // Seed 2: Outdoor Pole 2 Kualanamu
        $stmt->execute([
            'APSD-DSER-078-08',
            'Bandara Kualanamu Pole 2',
            'Area Pole 2',
            'Sumbagut',
            'Sumatra Utara',
            'Medan',
            'Jl. Bandara Kuala Namu, Ps. Enam Kuala Namu, Kec. Beringin, Kabupaten Deli Serdang, Sumatera Utara 20553',
            '3.618278',
            '98.861139',
            '18',
            'Pole PJU 18 m',
            'Green Field',
            'APSD',
            1
        ]);
    }
}

/**
 * Seed Default Users if table has zero rows
 */
function seed_default_users_if_empty(PDO $pdo) {
    try {
        $count = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        if ($count == 0) {
            $stmt = $pdo->prepare("
                INSERT INTO users (username, password_hash, full_name, role, is_active)
                VALUES (?, ?, ?, ?, ?)
            ");

            // 1. Superadmin (Super Administrator KNO)
            $stmt->execute([
                'superadmin',
                password_hash('admin123', PASSWORD_BCRYPT),
                'Super Administrator KNO',
                'superadmin',
                1
            ]);

            // 2. Admin (Administrator SBU ICT)
            $stmt->execute([
                'admin',
                password_hash('admin123', PASSWORD_BCRYPT),
                'Administrator SBU ICT',
                'admin',
                1
            ]);

            // 3. User biasa (Teknisi Lapangan KNO)
            $stmt->execute([
                'teknisi',
                password_hash('admin123', PASSWORD_BCRYPT),
                'Teknisi Lapangan KNO',
                'user',
                1
            ]);
        }
    } catch (Exception $e) {
        // Ignored if table already exists or initializing
    }
}

/**
 * Seed Default Operators if table has zero rows
 */
function seed_default_operators_if_empty(PDO $pdo) {
    try {
        $count = $pdo->query("SELECT COUNT(*) FROM operators")->fetchColumn();
        if ($count == 0) {
            $stmt = $pdo->prepare("
                INSERT INTO operators (operator_code, operator_name, brand_name, logo_path, is_active, display_order)
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            $defaults = [
                ['telkomsel', 'TELKOMSEL', 'Telkomsel', 'assets/img/logo_telkomsel.png?v=2', 1, 1],
                ['ias', 'IASS SBU ICT KNO', 'IASS', 'assets/img/logo_ias.png?v=2', 1, 2],
                ['indosat', 'INDOSAT OOREDOO', 'Indosat', 'assets/img/logo_indosat.svg', 1, 3],
                ['xl', 'XL AXIATA', 'XL', 'assets/img/logo_xl.svg', 1, 4],
                ['smartfren', 'SMARTFREN TELECOM', 'Smartfren', 'assets/img/logo_smartfren.svg', 1, 5]
            ];

            foreach ($defaults as $row) {
                $stmt->execute($row);
            }
        }
    } catch (Exception $e) {
        // Ignored if table already exists or initializing
    }
}

/**
 * Get all active operators for form dropdowns & synchronization
 */
function get_all_active_operators(PDO $pdo): array {
    try {
        $stmt = $pdo->query("SELECT * FROM operators WHERE is_active = 1 ORDER BY display_order ASC, id ASC");
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($results)) {
            return $results;
        }
    } catch (Exception $e) {
        // Fallback below
    }

    return [
        ['operator_code' => 'telkomsel', 'operator_name' => 'TELKOMSEL', 'brand_name' => 'Telkomsel', 'logo_path' => 'assets/img/logo_telkomsel.png?v=2'],
        ['operator_code' => 'ias', 'operator_name' => 'IASS SBU ICT KNO', 'brand_name' => 'IASS', 'logo_path' => 'assets/img/logo_ias.png?v=2'],
        ['operator_code' => 'indosat', 'operator_name' => 'INDOSAT OOREDOO', 'brand_name' => 'Indosat', 'logo_path' => 'assets/img/logo_indosat.svg'],
        ['operator_code' => 'xl', 'operator_name' => 'XL AXIATA', 'brand_name' => 'XL', 'logo_path' => 'assets/img/logo_xl.svg'],
        ['operator_code' => 'smartfren', 'operator_name' => 'SMARTFREN TELECOM', 'brand_name' => 'Smartfren', 'logo_path' => 'assets/img/logo_smartfren.svg'],
    ];
}

/**
 * Seed Default System Settings (Default Team Leader, WhatsApp, O&M Vendor)
 */
function seed_default_settings_if_empty(PDO $pdo) {
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM system_settings")->fetchColumn();
        if ($count > 0) {
            return; // Data pengaturan produksi sudah ada, JANGAN ubah apapun!
        }

        $defaults = [
            ['default_team_leader', 'Eko Sulistyo', 'Nama Default Team Leader / Supervisor', 'leader'],
            ['default_leader_role', 'Supervisor / Team Leader NOC KNO', 'Jabatan / Posisi Leader', 'leader'],
            ['default_om_vendor', 'PT. Naer Tunas Indonesia', 'Default Vendor O&M', 'general'],
            ['whatsapp_target_phone', '', 'Nomor WhatsApp Tujuan Laporan (opsional)', 'notification'],
            ['company_name', 'IASS SBU ICT KNO', 'Nama Perusahaan', 'general'],
            ['unit_name', 'IASS SBU ICT KNO', 'Unit Kerja / Wilayah', 'general'],
            ['shift_oh_time', '08:00 - 17:00 WIB', 'Jam Kerja Office Hour (OH)', 'shift'],
            ['shift_pagi_time', '08:00 - 20:00 WIB', 'Jam Kerja Operasional Shift Pagi', 'shift'],
            ['shift_malam_time', '20:00 - 08:00 WIB', 'Jam Kerja Operasional Shift Malam', 'shift'],
            ['activity_categories', 'Monitoring, Patroli, Troubleshooting, Maintenance, Administrasi, Lainnya', 'Daftar Kategori Kegiatan Harian NOC', 'shift'],
            ['app_title', 'IASS SBU ICT KNO', 'Nama / Judul Aplikasi (Sidebar & Navigasi)', 'branding'],
            ['app_subtitle', 'Sistem PM & NOC', 'Sub-judul / Tagline Aplikasi', 'branding'],
            ['app_logo_path', 'assets/img/logo_ias.png?v=3', 'File Logo Aplikasi (Sidebar & Header)', 'branding'],
            ['report_left_logo_path', 'assets/img/logo_ias.png', 'File Logo PDF Laporan (Kop Sebelah Kiri)', 'branding'],
            ['discord_webhook_noc', '', 'Webhook URL Saluran NOC', 'notification'],
            ['discord_webhook_security', '', 'Webhook URL Saluran Keamanan', 'notification'],
            ['discord_webhook_backup', '', 'Webhook URL Saluran Cadangan', 'notification'],
            ['discord_notify_shift_complete', '1', 'Notif Discord Shift Selesai', 'notification'],
            ['discord_notify_doc_upload', '1', 'Notif Discord Upload Dokumen', 'notification'],
            ['discord_notify_system_optimize', '1', 'Notif Discord Auto Optimise', 'notification'],
            ['discord_notify_login_failed', '1', 'Notif Discord Login Gagal', 'notification'],
        ];

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("INSERT OR IGNORE INTO system_settings (setting_key, setting_value, setting_label, setting_group) VALUES (?, ?, ?, ?)");
        } else {
            $stmt = $pdo->prepare("INSERT IGNORE INTO system_settings (setting_key, setting_value, setting_label, setting_group) VALUES (?, ?, ?, ?)");
        }

        foreach ($defaults as $row) {
            $stmt->execute($row);
        }
    } catch (Exception $e) {
        // Table not ready or initialized
    }
}

/**
 * Seed Indonesian National Holidays & Collective Leave (SKB 3 Menteri)
 */
function seed_default_national_holidays_if_empty(PDO $pdo) {
    try {
        $count = $pdo->query("SELECT COUNT(*) FROM national_holidays")->fetchColumn();
        if ($count > 0) {
            return;
        }

        $holidays = [
            // 2025
            ['2025-01-01', 'Tahun Baru 2025 Masehi', 0],
            ['2025-01-27', 'Isra Mi\'raj Nabi Muhammad SAW', 0],
            ['2025-01-28', 'Cuti Bersama Tahun Baru Imlek', 1],
            ['2025-01-29', 'Tahun Baru Imlek 2576 Kongzili', 0],
            ['2025-03-28', 'Cuti Bersama Hari Suci Nyepi', 1],
            ['2025-03-29', 'Hari Suci Nyepi (Tahun Baru Saka 1947)', 0],
            ['2025-03-31', 'Hari Raya Idul Fitri 1446 H', 0],
            ['2025-04-01', 'Hari Raya Idul Fitri 1446 H', 0],
            ['2025-04-02', 'Cuti Bersama Idul Fitri 1446 H', 1],
            ['2025-04-03', 'Cuti Bersama Idul Fitri 1446 H', 1],
            ['2025-04-04', 'Cuti Bersama Idul Fitri 1446 H', 1],
            ['2025-04-07', 'Cuti Bersama Idul Fitri 1446 H', 1],
            ['2025-04-18', 'Wafat Yesus Kristus', 0],
            ['2025-04-20', 'Hari Paskah', 0],
            ['2025-05-01', 'Hari Buruh Internasional', 0],
            ['2025-05-12', 'Hari Raya Waisak 2569 BE', 0],
            ['2025-05-13', 'Cuti Bersama Hari Raya Waisak', 1],
            ['2025-05-29', 'Kenaikan Yesus Kristus', 0],
            ['2025-05-30', 'Cuti Bersama Kenaikan Yesus Kristus', 1],
            ['2025-06-01', 'Hari Lahir Pancasila', 0],
            ['2025-06-06', 'Hari Raya Idul Adha 1446 H', 0],
            ['2025-06-09', 'Cuti Bersama Idul Adha 1446 H', 1],
            ['2025-06-27', '1 Muharam Tahun Baru Islam 1447 H', 0],
            ['2025-08-17', 'Proklamasi Kemerdekaan RI', 0],
            ['2025-09-05', 'Maulid Nabi Muhammad SAW', 0],
            ['2025-12-25', 'Hari Raya Natal', 0],
            ['2025-12-26', 'Cuti Bersama Hari Raya Natal', 1],

            // 2026
            ['2026-01-01', 'Tahun Baru 2026 Masehi', 0],
            ['2026-01-16', 'Isra Mi\'raj Nabi Muhammad SAW', 0],
            ['2026-02-16', 'Cuti Bersama Tahun Baru Imlek', 1],
            ['2026-02-17', 'Tahun Baru Imlek 2577 Kongzili', 0],
            ['2026-03-19', 'Cuti Bersama Hari Suci Nyepi', 1],
            ['2026-03-20', 'Hari Suci Nyepi (Tahun Baru Saka 1948)', 0],
            ['2026-03-21', 'Hari Raya Idul Fitri 1447 H', 0],
            ['2026-03-22', 'Hari Raya Idul Fitri 1447 H', 0],
            ['2026-03-23', 'Cuti Bersama Idul Fitri 1447 H', 1],
            ['2026-03-24', 'Cuti Bersama Idul Fitri 1447 H', 1],
            ['2026-03-25', 'Cuti Bersama Idul Fitri 1447 H', 1],
            ['2026-04-03', 'Wafat Yesus Kristus (Jumat Agung)', 0],
            ['2026-04-05', 'Kebangkitan Yesus Kristus (Paskah)', 0],
            ['2026-05-01', 'Hari Buruh Internasional', 0],
            ['2026-05-14', 'Kenaikan Yesus Kristus', 0],
            ['2026-05-15', 'Cuti Bersama Kenaikan Yesus Kristus', 1],
            ['2026-05-27', 'Hari Raya Idul Adha 1447 H', 0],
            ['2026-05-28', 'Cuti Bersama Idul Adha 1447 H', 1],
            ['2026-05-31', 'Hari Raya Waisak 2570 BE', 0],
            ['2026-06-01', 'Hari Lahir Pancasila', 0],
            ['2026-06-02', 'Cuti Bersama Hari Raya Waisak', 1],
            ['2026-06-16', 'Tahun Baru Islam 1448 H', 0],
            ['2026-08-17', 'Hari Kemerdekaan RI (HUT ke-81)', 0],
            ['2026-08-25', 'Maulid Nabi Muhammad SAW', 0],
            ['2026-12-24', 'Cuti Bersama Hari Raya Natal', 1],
            ['2026-12-25', 'Hari Raya Natal', 0],

            // 2027
            ['2027-01-01', 'Tahun Baru 2027 Masehi', 0],
            ['2027-01-06', 'Isra Mi\'raj Nabi Muhammad SAW', 0],
            ['2027-02-06', 'Tahun Baru Imlek 2578 Kongzili', 0],
            ['2027-03-09', 'Hari Suci Nyepi (Tahun Baru Saka 1949)', 0],
            ['2027-03-10', 'Hari Raya Idul Fitri 1448 H', 0],
            ['2027-03-11', 'Hari Raya Idul Fitri 1448 H', 0],
            ['2027-03-26', 'Wafat Yesus Kristus', 0],
            ['2027-05-01', 'Hari Buruh Internasional', 0],
            ['2027-05-06', 'Kenaikan Yesus Kristus', 0],
            ['2027-05-17', 'Hari Raya Idul Adha 1448 H', 0],
            ['2027-05-20', 'Hari Raya Waisak 2571 BE', 0],
            ['2027-06-01', 'Hari Lahir Pancasila', 0],
            ['2027-06-06', 'Tahun Baru Islam 1449 H', 0],
            ['2027-08-15', 'Maulid Nabi Muhammad SAW', 0],
            ['2027-08-17', 'Hari Kemerdekaan RI (HUT ke-82)', 0],
            ['2027-12-25', 'Hari Raya Natal', 0]
        ];

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("INSERT OR IGNORE INTO national_holidays (holiday_date, holiday_name, is_joint_leave) VALUES (?, ?, ?)");
        } else {
            $stmt = $pdo->prepare("INSERT IGNORE INTO national_holidays (holiday_date, holiday_name, is_joint_leave) VALUES (?, ?, ?)");
        }

        foreach ($holidays as $h) {
            $stmt->execute($h);
        }
    } catch (Exception $e) {}
}

require_once __DIR__ . '/../includes/icons.php';

/**
 * Get shift metadata helper
 */
function get_shift_info(string $type): array {
    $ohTime = get_system_setting('shift_oh_time', '08:00 - 17:00 WIB');
    $pagiTime = get_system_setting('shift_pagi_time', '08:00 - 20:00 WIB');
    $malamTime = get_system_setting('shift_malam_time', '20:00 - 08:00 WIB');

    switch (strtolower($type)) {
        case 'oh':
        case 'office_hour':
            return [
                'code' => 'oh',
                'name' => 'Office Hour (OH)',
                'time' => $ohTime,
                'icon' => '🏢',
                'svg_icon' => app_icon('building', 14),
                'badge_class' => 'shift-badge-oh',
                'category' => 'Office Hour'
            ];
        case 'malam':
            return [
                'code' => 'malam',
                'name' => 'Operasional Shift Malam',
                'time' => $malamTime,
                'icon' => '🌙',
                'svg_icon' => app_icon('moon', 14),
                'badge_class' => 'shift-badge-malam',
                'category' => 'Operasional'
            ];
        case 'pagi':
        default:
            return [
                'code' => 'pagi',
                'name' => 'Operasional Shift Pagi',
                'time' => $pagiTime,
                'icon' => '☀️',
                'svg_icon' => app_icon('sun', 14),
                'badge_class' => 'shift-badge-pagi',
                'category' => 'Operasional'
            ];
    }
}

/**
 * Global memory cache for system settings
 */
$GLOBALS['_SYSTEM_SETTINGS_CACHE'] = [];

/**
 * Clear or invalidate system settings cache
 */
function clear_system_setting_cache(?string $key = null): void {
    if ($key === null) {
        $GLOBALS['_SYSTEM_SETTINGS_CACHE'] = [];
    } else {
        unset($GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key]);
    }
}

/**
 * Get system setting value by key with optional fallback
 */
function get_system_setting(string $key, ?string $default = '', bool $forceRefresh = false): ?string {
    if (!$forceRefresh && isset($GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key])) {
        return $GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key];
    }
    try {
        $pdo = get_db_connection();
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null && trim((string)$val) !== '') {
            $GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key] = (string)$val;
            return $GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key];
        }
    } catch (Exception $e) {}
    $GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key] = $default;
    return $default;
}

/**
 * Update or insert system setting with instant cache update
 */
function set_system_setting(string $key, string $value): bool {
    // Invalidate and update global cache immediately
    $GLOBALS['_SYSTEM_SETTINGS_CACHE'][$key] = $value;
    try {
        $pdo = get_db_connection();
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at) 
                VALUES (?, ?, datetime('now', 'localtime'))
                ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = datetime('now', 'localtime')
            ");
            return $stmt->execute([$key, $value]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
            ");
            return $stmt->execute([$key, $value]);
        }
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Get kop surat logo for official printable reports & PDFs
 * Reads strictly from the right setting in settings.php (report_left_logo_path)
 */
function get_report_kop_logo(): string {
    $reportLogo = trim(get_system_setting('report_left_logo_path', 'assets/img/logo_ias.png'));
    $cleanPath = preg_replace('/\?.*$/', '', $reportLogo);
    $fullPath = __DIR__ . '/../' . ltrim($cleanPath, '/\\');
    if (!empty($cleanPath) && file_exists($fullPath)) {
        return $cleanPath;
    }
    return 'assets/img/logo_ias.png';
}

/**
 * Backward compatibility alias for get_report_kop_logo
 */
function get_effective_report_logo(): string {
    return get_report_kop_logo();
}

/**
 * Get application logo URL for browser tab bar / taskbar favicon
 * Reads strictly from the left setting in settings.php (app_logo_path)
 * Automatically adds filemtime query string to prevent stale browser tab icon caching
 */
function get_app_favicon_url(): string {
    $appLogo = trim(get_system_setting('app_logo_path', 'assets/img/logo_ias.png?v=3'));
    $cleanPath = preg_replace('/\?.*$/', '', $appLogo);
    $fullPath = __DIR__ . '/../' . ltrim($cleanPath, '/\\');
    if (!empty($cleanPath) && file_exists($fullPath)) {
        return $cleanPath . '?v=' . filemtime($fullPath);
    }
    return $appLogo;
}

/**
 * Seed Default Asset Categories if empty
 */
function seed_default_asset_categories_if_empty(PDO $pdo): void {
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM asset_categories")->fetchColumn();
        if ($count === 0) {
            $categories = [
                ['Network / Jaringan', 'network', 'wifi', '#0284c7', 'Perangkat aktif jaringan data: Switch, Router, AP, Transceiver SFP, ODF'],
                ['Power & MEP', 'power', 'cpu', '#f59e0b', 'Sistem kelistrikan: Genset, UPS, Rectifier, Battery Bank, ATS, Panel MDP'],
                ['Cooling & HVAC', 'cooling', 'refresh', '#06b6d4', 'Sistem pendingin suhu ruang server & shelter: AC Presisi, AC Split'],
                ['Radio & Transmisi', 'radio', 'tower', '#8b5cf6', 'Perangkat link transmisi: Radio MW, Antena Sektoral, Feeder, Modem'],
                ['Server & Komputasi', 'server', 'server', '#10b981', 'Perangkat server fisik: Rack Server, Storage NAS/SAN, Server NVR'],
                ['Keamanan & Fasilitas', 'security', 'shield', '#ec4899', 'Fasilitas keamanan: Kamera CCTV, Access Door Lock, Sensor Kebakaran']
            ];

            $stmt = $pdo->prepare("
                INSERT INTO asset_categories (name, code, icon, color, description, created_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $now = date('Y-m-d H:i:s');
            foreach ($categories as $cat) {
                $stmt->execute([$cat[0], $cat[1], $cat[2], $cat[3], $cat[4], $now]);
            }
        }
    } catch (Exception $e) {}
}

/**
 * Seed Sample Assets if empty for immediate live testing
 */
function seed_default_assets_if_empty(PDO $pdo): void {
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM assets")->fetchColumn();
        if ($count === 0) {
            // Get site 1 id if available
            $siteId = $pdo->query("SELECT id FROM sites LIMIT 1")->fetchColumn() ?: null;

            // Get category IDs
            $catMap = [];
            $catStmt = $pdo->query("SELECT id, code, name FROM asset_categories");
            if ($catStmt) {
                while ($r = $catStmt->fetch(PDO::FETCH_ASSOC)) {
                    $catMap[$r['code']] = $r;
                }
            }

            $netCatId = $catMap['network']['id'] ?? null;
            $netCatName = $catMap['network']['name'] ?? 'Network / Jaringan';

            $pwrCatId = $catMap['power']['id'] ?? null;
            $pwrCatName = $catMap['power']['name'] ?? 'Power & MEP';

            $srvCatId = $catMap['server']['id'] ?? null;
            $srvCatName = $catMap['server']['name'] ?? 'Server & Komputasi';

            $now = date('Y-m-d H:i:s');

            $stmt = $pdo->prepare("
                INSERT INTO assets (
                    asset_code, name, category_id, category_name, site_id, location_detail,
                    brand, model_type, serial_number, mac_address, ip_address,
                    purchase_date, warranty_expiry, price, status, notes, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");

            // Asset 1: Core Switch
            $stmt->execute([
                'AST-KNO-2026-0001',
                'Core Switch 48-Port Gigabit PoE+',
                $netCatId,
                $netCatName,
                $siteId,
                'Rack Server 01 - U12-U13',
                'Cisco Systems',
                'Catalyst 2960X-48FPS-L',
                'FOC2348V0B1',
                '70:69:5A:21:44:A0',
                '192.168.10.2',
                '2024-03-15',
                '2027-03-15',
                45000000,
                'normal',
                'Switch backbone utama distribusi jaringan terminal bandara.',
                $now
            ]);
            $asset1Id = $pdo->lastInsertId();

            // Asset 2: UPS Online
            $stmt->execute([
                'AST-KNO-2026-0002',
                'Online UPS 3000VA / 2700W Smart-UPS',
                $pwrCatId,
                $pwrCatName,
                $siteId,
                'Ruang Baterai Lt 1 (Samping Rack 01)',
                'Schneider Electric (APC)',
                'SRT3000XLI',
                'AS2104381920',
                null,
                '192.168.10.8',
                '2023-11-20',
                '2026-11-20',
                32500000,
                'normal',
                'Catu daya cadangan darurat rack server & transmisi bandara.',
                $now
            ]);
            $asset2Id = $pdo->lastInsertId();

            // Asset 3: Server NVR
            $stmt->execute([
                'AST-KNO-2026-0003',
                'NVR Storage Server 64-Channel 8-Bay HDD',
                $srvCatId,
                $srvCatName,
                $siteId,
                'Rack Server 02 - U08',
                'Hikvision',
                'DS-9664NI-I8',
                'DS966420230911A',
                'E4:AA:EC:90:12:F4',
                '192.168.10.15',
                '2024-01-10',
                '2027-01-10',
                28000000,
                'normal',
                'Perekam CCTV kamera perimeter dan tiang apron.',
                $now
            ]);
            $asset3Id = $pdo->lastInsertId();

            // Log sample maintenance for asset 1
            if ($asset1Id) {
                $logStmt = $pdo->prepare("
                    INSERT INTO asset_logs (
                        asset_id, log_type, title, description, action_taken, parts_replaced,
                        cost, log_date, performed_by, resulting_status, created_by, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $logStmt->execute([
                    $asset1Id,
                    'maintenance',
                    'Pemeliharaan Rutin & Pembersihan Debu Kipas',
                    'Pembersihan debu modul fan blower dan penataan ulang patch cord fiber optik.',
                    'Pembersihan air duster & verifikasi suhu switch (Normal 36°C).',
                    '-',
                    0,
                    date('Y-m-d H:i:s', strtotime('-14 days')),
                    'Super Administrator KNO',
                    'normal',
                    $now
                ]);
            }
        }
    } catch (Exception $e) {}
}



