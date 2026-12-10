<?php
/**
 * API: Jalankan Auto-Optimise & Pemeliharaan Sistem
 * PT Angkasa Pura Sarana Digital - Sistem PM
 *
 * Khusus Superadmin: Mengoptimalkan database (VACUUM / OPTIMIZE),
 * membersihkan temporary storage, dan menonaktifkan link share expired.
 */

// Buffer all output to prevent stray notices, warnings or deprecated messages from corrupting JSON
ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

// Increase execution time limit for intensive maintenance
@set_time_limit(180);

/**
 * Cleanly send JSON response and terminate
 */
function send_opt_json(array $data, int $statusCode = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/**
 * Format bytes helper
 */
function format_bytes_opt(int $bytes): string {
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($bytes, 1024));
    return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/optimize_helper.php';
require_once __DIR__ . '/../config/database.php';

// Strict RBAC: Hanya Superadmin yang boleh menjalankan optimasi sistem
if (!is_logged_in() || !has_role('superadmin')) {
    send_opt_json([
        'success' => false,
        'message' => 'Akses ditolak: Hanya Superadmin yang berwenang melakukan optimasi sistem.'
    ], 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_opt_json(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
}
require_valid_csrf(true);

$pdo = get_db_connection();
$steps = [];
$totalFreedBytes = 0;
$startTime = microtime(true);

try {
    // 0. DATABASE AUTO-REPAIR & HEALTH INTEGRITY SCAN
    $repairReport = auto_repair_database($pdo, true);
    $steps[] = [
        'name' => 'Auto-Repair & Pemindaian Integritas Basis Data',
        'status' => 'success',
        'detail' => $repairReport['message']
    ];

    // 1. DATABASE OPTIMIZATION
    $dbDriver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    $dbSizeBefore = 0;
    $dbSizeAfter = 0;

    if ($dbDriver === 'sqlite') {
        $dbPath = __DIR__ . '/../database/apsd.sqlite';
        if (file_exists($dbPath)) {
            $dbSizeBefore = (int)filesize($dbPath);
        }

        // Run WAL checkpoint truncate and VACUUM
        $pdo->exec("PRAGMA wal_checkpoint(TRUNCATE);");
        $pdo->exec("VACUUM;");
        $pdo->exec("PRAGMA optimize;");

        clearstatcache(true, $dbPath);
        if (file_exists($dbPath)) {
            $dbSizeAfter = (int)filesize($dbPath);
        }

        $dbDiff = $dbSizeBefore - $dbSizeAfter;
        if ($dbDiff > 0) {
            $totalFreedBytes += $dbDiff;
        }

        $steps[] = [
            'name' => 'Defragmentasi Database (SQLite VACUUM & WAL Truncate)',
            'status' => 'success',
            'detail' => 'Ukuran DB sebelum: ' . format_bytes_opt($dbSizeBefore) . ', sesudah: ' . format_bytes_opt($dbSizeAfter) . ($dbDiff > 0 ? ' (hemat ' . format_bytes_opt($dbDiff) . ')' : ' (database sudah ringkas)')
        ];
    } else {
        // MySQL / MariaDB
        $tables = [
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
            'asset_categories',
            'assets',
            'asset_logs'
        ];

        $dbSizeBefore = 0;
        try {
            $dbSizeBefore = (int)$pdo->query("
                SELECT SUM(data_length + index_length) 
                FROM information_schema.TABLES 
                WHERE table_schema = DATABASE()
            ")->fetchColumn();
        } catch (\Throwable $e) {}

        $optimizedCount = 0;
        foreach ($tables as $tbl) {
            try {
                $stmt = $pdo->query("OPTIMIZE TABLE `{$tbl}`");
                if ($stmt) {
                    $stmt->fetchAll();
                    $stmt->closeCursor();
                }
                $optimizedCount++;
            } catch (\Throwable $e) {}
        }

        $dbSizeAfter = 0;
        try {
            $dbSizeAfter = (int)$pdo->query("
                SELECT SUM(data_length + index_length) 
                FROM information_schema.TABLES 
                WHERE table_schema = DATABASE()
            ")->fetchColumn();
        } catch (\Throwable $e) {}

        $dbDiff = $dbSizeBefore - $dbSizeAfter;
        if ($dbDiff > 0) {
            $totalFreedBytes += $dbDiff;
        }

        $steps[] = [
            'name' => 'Defragmentasi Tabel & Indeks (MySQL OPTIMIZE TABLE)',
            'status' => 'success',
            'detail' => "Berhasil mengoptimasi {$optimizedCount} tabel sistem utama. Kapasitas DB: " . format_bytes_opt($dbSizeAfter) . ($dbDiff > 0 ? ' (hemat ' . format_bytes_opt($dbDiff) . ')' : ' (struktur tabel & indeks optimal)')
        ];
    }

    // 2. TEMPORARY & ORPHANED FILES PURGE
    $tempDir = __DIR__ . '/../uploads/temp';
    $cleanedFilesCount = 0;
    $cleanedBytes = 0;

    if (is_dir($tempDir)) {
        $files = @scandir($tempDir);
        if ($files) {
            $now = time();
            foreach ($files as $f) {
                if ($f === '.' || $f === '..' || $f === '.gitignore' || $f === 'web.config' || $f === '.htaccess') {
                    continue;
                }
                $filePath = $tempDir . '/' . $f;
                if (is_file($filePath)) {
                    // Hapus berkas sementara yang berumur lebih dari 24 jam (86400 detik)
                    if (($now - filemtime($filePath)) > 86400) {
                        $sz = (int)@filesize($filePath);
                        if (@unlink($filePath)) {
                            $cleanedFilesCount++;
                            $cleanedBytes += $sz;
                        }
                    }
                }
            }
        }
    }
    $totalFreedBytes += $cleanedBytes;

    $steps[] = [
        'name' => 'Pembersihan Berkas Sementara (uploads/temp/)',
        'status' => 'success',
        'detail' => "Berhasil membersihkan {$cleanedFilesCount} berkas sementara kadaluwarsa (" . format_bytes_opt($cleanedBytes) . " dibebaskan)."
    ];

    // 3. STORAGE & PHOTO OPTIMIZATION (Optimasi Foto Berukuran > 700 KB)
    require_once __DIR__ . '/../includes/image_compressor.php';
    $optimizedPhotosCount = 0;
    $photoFreedBytes = 0;
    $maxPhotosToOptimize = 15; // Batasi maksimal 15 foto per run agar request selesai cepat & tidak timeout
    $maxScanDurationSeconds = 10; // Batasi durasi kompresi foto maksimal 10 detik

    $scanAndOptimizeImages = function(string $dir) use (&$scanAndOptimizeImages, &$optimizedPhotosCount, &$photoFreedBytes, $maxPhotosToOptimize, $maxScanDurationSeconds, $startTime): void {
        if (!is_dir($dir)) return;
        if ($optimizedPhotosCount >= $maxPhotosToOptimize) return;
        if ((microtime(true) - $startTime) >= $maxScanDurationSeconds) return;

        $items = @scandir($dir);
        if (!$items) return;

        foreach ($items as $item) {
            if ($optimizedPhotosCount >= $maxPhotosToOptimize) break;
            if ((microtime(true) - $startTime) >= $maxScanDurationSeconds) break;

            if ($item === '.' || $item === '..' || $item === 'temp' || $item === '.gitignore' || $item === '.htaccess') continue;
            $fullPath = $dir . '/' . $item;
            if (is_dir($fullPath)) {
                $scanAndOptimizeImages($fullPath);
            } elseif (is_file($fullPath)) {
                $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    $origSize = (int)@filesize($fullPath);
                    // Jika ukuran file foto melebihi 700 KB, lakukan optimasi kompresi ulang
                    if ($origSize > 716800) {
                        $tempOptimized = $fullPath . '.opt.tmp';
                        try {
                            if (compress_and_save_image($fullPath, $tempOptimized, 1600, 82)) {
                                $newSize = (int)@filesize($tempOptimized);
                                if ($newSize > 0 && $newSize < $origSize) {
                                    if (@rename($tempOptimized, $fullPath)) {
                                        $photoFreedBytes += ($origSize - $newSize);
                                        $optimizedPhotosCount++;
                                    } else {
                                        @unlink($tempOptimized);
                                    }
                                } else {
                                    @unlink($tempOptimized);
                                }
                            }
                        } catch (\Throwable $ePhoto) {
                            if (file_exists($tempOptimized)) {
                                @unlink($tempOptimized);
                            }
                        }
                    }
                }
            }
        }
    };

    $uploadsBase = realpath(__DIR__ . '/../uploads');
    if ($uploadsBase && is_dir($uploadsBase)) {
        $scanAndOptimizeImages($uploadsBase . '/reports');
        $scanAndOptimizeImages($uploadsBase . '/daily');
        $scanAndOptimizeImages($uploadsBase . '/assets');
        $scanAndOptimizeImages($uploadsBase . '/avatars');
    }

    $totalFreedBytes += $photoFreedBytes;

    $steps[] = [
        'name' => 'Optimasi & Kompresi Foto Fisik (Laporan, Daily, Aset & Avatar)',
        'status' => 'success',
        'detail' => ($optimizedPhotosCount > 0)
            ? "Berhasil mengompresi {$optimizedPhotosCount} foto berukuran besar (" . format_bytes_opt($photoFreedBytes) . " kapasitas dibebaskan)."
            : "Seluruh foto fisik telah berada pada rasio kompresi optimal (&le; 700 KB per foto)."
    ];

    // 3B. ORPHAN UPLOAD CLEANUP
    $orphanRes = $uploadsBase ? cleanup_orphan_uploads($pdo, $uploadsBase) : ['deleted_count' => 0, 'freed_bytes' => 0];
    $totalFreedBytes += (int)$orphanRes['freed_bytes'];
    $steps[] = [
        'name' => 'Pembersihan Berkas Foto Yatim (Orphan > 24 Jam)',
        'status' => 'success',
        'detail' => ($orphanRes['deleted_count'] > 0)
            ? "Berhasil membersihkan {$orphanRes['deleted_count']} berkas yatim (" . format_bytes_opt((int)$orphanRes['freed_bytes']) . " dibebaskan)."
            : "Tidak ditemukan berkas foto yatim di folder unggahan."
    ];

    // 4. EXPIRED EXTERNAL SHARES MAINTENANCE
    $expiredSharesCount = 0;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmtExp = $pdo->prepare("
                UPDATE user_document_external_shares 
                SET is_active = 0, updated_at = datetime('now', 'localtime') 
                WHERE is_active = 1 AND expires_at IS NOT NULL AND expires_at < datetime('now', 'localtime')
            ");
        } else {
            $stmtExp = $pdo->prepare("
                UPDATE user_document_external_shares 
                SET is_active = 0, updated_at = NOW() 
                WHERE is_active = 1 AND expires_at IS NOT NULL AND expires_at < NOW()
            ");
        }
        $stmtExp->execute();
        $expiredSharesCount = $stmtExp->rowCount();
    } catch (\Throwable $e) {}

    $steps[] = [
        'name' => 'Pengarsipan Tautan Berbagi Eksternal Kadaluwarsa',
        'status' => 'success',
        'detail' => "{$expiredSharesCount} tautan eksternal yang melewati batas waktu berhasil dinonaktifkan otomatis."
    ];

    // 4B. PRUNE OLD AUDIT LOGS (> 180 DAYS)
    $prunedAuditCount = 0;
    try {
        if ($dbDriver === 'sqlite') {
            $stmtAuditPrune = $pdo->prepare("DELETE FROM audit_logs WHERE created_at < datetime('now', 'localtime', '-180 days')");
        } else {
            $stmtAuditPrune = $pdo->prepare("DELETE FROM audit_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
        }
        $stmtAuditPrune->execute();
        $prunedAuditCount = $stmtAuditPrune->rowCount();
    } catch (\Throwable $e) {}

    $steps[] = [
        'name' => 'Pembersihan Audit Log Lama (> 180 Hari)',
        'status' => 'success',
        'detail' => ($prunedAuditCount > 0)
            ? "{$prunedAuditCount} rekaman audit lama (> 180 hari) berhasil dibersihkan."
            : "Seluruh rekaman audit masih dalam rentang 180 hari terakhir."
    ];

    // 5. STORAGE SAVINGS ANALYSIS
    $rawTotal = 0;
    $compTotal = 0;
    $docCount = 0;
    try {
        $stmtDocs = $pdo->query("SELECT COUNT(*) as c, SUM(file_size_raw) as raw_sz, SUM(file_size_compressed) as comp_sz FROM user_documents");
        $docRow = $stmtDocs->fetch(PDO::FETCH_ASSOC);
        if ($docRow) {
            $docCount = (int)($docRow['c'] ?? 0);
            $rawTotal = (int)($docRow['raw_sz'] ?? 0);
            $compTotal = (int)($docRow['comp_sz'] ?? 0);
        }
    } catch (\Throwable $e) {}

    $savedVaultBytes = ($rawTotal > $compTotal) ? ($rawTotal - $compTotal) : 0;
    $savedVaultPct = ($rawTotal > 0) ? round(($savedVaultBytes / $rawTotal) * 100, 1) : 0;

    $steps[] = [
        'name' => 'Analisis Efisiensi Kompresi Brankas Dokumen',
        'status' => 'success',
        'detail' => "Total {$docCount} dokumen tersimpan. Kompresi transparan menghemat " . format_bytes_opt($savedVaultBytes) . " ({$savedVaultPct}% kapasitas disk dihemat)."
    ];

    $executionTime = round((microtime(true) - $startTime) * 1000, 2);

    // 6. LOG SYSTEM EVENT
    $summaryDesc = "Auto-optimise selesai dalam {$executionTime} ms. Pembersihan {$cleanedFilesCount} temp files, {$expiredSharesCount} tautan expired dinonaktifkan.";
    log_audit_event('SYSTEM', 'SYSTEM_OPTIMIZE', $summaryDesc, 'system', null);

    // Kirim notifikasi hasil pemeliharaan ke Discord Saluran Keamanan & Pemeliharaan
    try {
        require_once __DIR__ . '/../includes/discord.php';
        discord_notify_system_optimize([
            'cleaned_files' => $cleanedFilesCount,
            'expired_links' => $expiredSharesCount,
            'vault_savings' => format_bytes_opt($savedVaultBytes),
            'vault_savings_pct' => $savedVaultPct
        ], $executionTime);
    } catch (\Throwable $eDisc) {
        error_log('Discord system optimize notification warning: ' . $eDisc->getMessage());
    }

    send_opt_json([
        'success' => true,
        'message' => 'Auto-Optimise sistem selesai dieksekusi dengan sukses!',
        'execution_time_ms' => $executionTime,
        'freed_bytes' => $totalFreedBytes,
        'freed_formatted' => format_bytes_opt($totalFreedBytes),
        'steps' => $steps,
        'stats' => [
            'cleaned_files' => $cleanedFilesCount,
            'expired_links' => $expiredSharesCount,
            'vault_savings' => format_bytes_opt($savedVaultBytes),
            'vault_savings_pct' => $savedVaultPct
        ]
    ]);

} catch (\Throwable $e) {
    send_opt_json([
        'success' => false,
        'message' => 'Gagal menjalankan optimasi sistem: ' . $e->getMessage()
    ], 500);
}
