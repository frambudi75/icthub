<?php
/**
 * CLI Background Cron Script: Auto-Optimise & Pemeliharaan Sistem
 * PT Angkasa Pura Sarana Digital - Sistem PM
 *
 * Cara Penggunaan di Windows Task Scheduler / Linux Cron:
 * Windows: php.exe c:\xampp\htdocs\apsd\cron_optimize.php
 * Linux:   php /var/www/html/cron_optimize.php
 *
 * Disarankan dijalankan berkala (misal: setiap hari Minggu pukul 02:00 WIB).
 */

if (php_sapi_name() !== 'cli' && empty($_GET['cron_key'])) {
    http_response_code(403);
    die("Script ini hanya dapat dijalankan melalui CLI / Task Scheduler background.\n");
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/includes/optimize_helper.php';

echo "[" . date('Y-m-d H:i:s') . "] Memulai proses auto-optimise APSD...\n";

$startTime = microtime(true);
$pdo = get_db_connection();
$freedBytes = 0;
$cleanedFiles = 0;
$expiredLinks = 0;

try {
    // 0. Auto-Repair & Integrity Scan
    $repairReport = auto_repair_database($pdo, true);
    echo "- Auto-Repair basis data: {$repairReport['message']}\n";

    // 1. Optimize Database
    $driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    if ($driver === 'sqlite') {
        $dbPath = __DIR__ . '/database/apsd.sqlite';
        $szBefore = file_exists($dbPath) ? filesize($dbPath) : 0;

        $pdo->exec("PRAGMA wal_checkpoint(TRUNCATE);");
        $pdo->exec("VACUUM;");
        $pdo->exec("PRAGMA optimize;");

        clearstatcache(true, $dbPath);
        $szAfter = file_exists($dbPath) ? filesize($dbPath) : 0;
        $diff = max(0, $szBefore - $szAfter);
        $freedBytes += $diff;
        echo "- SQLite VACUUM & WAL checkpoint selesai (hemat: {$diff} bytes).\n";
    } else {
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
        $optimizedCount = 0;
        foreach ($tables as $t) {
            try {
                $stmt = $pdo->query("OPTIMIZE TABLE `{$t}`");
                if ($stmt) {
                    $stmt->fetchAll();
                    $stmt->closeCursor();
                }
                $optimizedCount++;
            } catch (Exception $e) {}
        }
        echo "- MySQL OPTIMIZE TABLE selesai ({$optimizedCount} tabel dioptimasi).\n";
    }

    // 2. Clean Temp Files (> 24 hours)
    $tempDir = __DIR__ . '/uploads/temp';
    if (is_dir($tempDir)) {
        $files = scandir($tempDir);
        $now = time();
        foreach ($files as $f) {
            if ($f === '.' || $f === '..' || $f === '.gitignore' || $f === '.htaccess') continue;
            $p = $tempDir . '/' . $f;
            if (is_file($p) && ($now - filemtime($p)) > 86400) {
                $sz = filesize($p);
                if (@unlink($p)) {
                    $cleanedFiles++;
                    $freedBytes += $sz;
                }
            }
        }
    }
    echo "- Pembersihan temp files selesai ({$cleanedFiles} files dihapus).\n";

    // 3. Optimize Large Photos (> 700 KB) in uploads/
    require_once __DIR__ . '/includes/image_compressor.php';
    $optimizedPhotos = 0;
    $photoFreed = 0;
    $scanPhotos = function(string $dir) use (&$scanPhotos, &$optimizedPhotos, &$photoFreed): void {
        if (!is_dir($dir)) return;
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === 'temp' || $item === '.gitignore' || $item === '.htaccess') continue;
            $fullPath = $dir . '/' . $item;
            if (is_dir($fullPath)) {
                $scanPhotos($fullPath);
            } elseif (is_file($fullPath)) {
                $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    $sz = (int)filesize($fullPath);
                    if ($sz > 716800) {
                        $tmp = $fullPath . '.opt.tmp';
                        if (compress_and_save_image($fullPath, $tmp, 1600, 82)) {
                            $newSz = (int)filesize($tmp);
                            if ($newSz > 0 && $newSz < $sz) {
                                rename($tmp, $fullPath);
                                $photoFreed += ($sz - $newSz);
                                $optimizedPhotos++;
                            } else {
                                @unlink($tmp);
                            }
                        }
                    }
                }
            }
        }
    };
    $uploadsBase = realpath(__DIR__ . '/uploads');
    if ($uploadsBase && is_dir($uploadsBase)) {
        $scanPhotos($uploadsBase . '/reports');
        $scanPhotos($uploadsBase . '/daily');
        $scanPhotos($uploadsBase . '/assets');
        $scanPhotos($uploadsBase . '/avatars');
    }
    if ($optimizedPhotos > 0) {
        $freedBytes += $photoFreed;
        echo "- Optimasi foto selesai ({$optimizedPhotos} foto dikompresi, hemat: {$photoFreed} bytes).\n";
    }

    // 3B. Cleanup Orphan Upload Files (> 24 hours)
    if ($uploadsBase && is_dir($uploadsBase)) {
        $orphanRes = cleanup_orphan_uploads($pdo, $uploadsBase);
        if (!empty($orphanRes['deleted_count'])) {
            $freedBytes += (int)$orphanRes['freed_bytes'];
            echo "- Pembersihan foto yatim selesai ({$orphanRes['deleted_count']} file dihapus, hemat: {$orphanRes['freed_bytes']} bytes).\n";
        }
    }

    // 4. Deactivate Expired Shares
    try {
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
        $expiredLinks = $stmtExp->rowCount();
    } catch (Exception $e) {}

    // 4B. Prune Old Audit Logs (> 180 days) to keep query fast
    $prunedAuditLogs = 0;
    try {
        if ($driver === 'sqlite') {
            $stmtAuditPrune = $pdo->prepare("DELETE FROM audit_logs WHERE created_at < datetime('now', 'localtime', '-180 days')");
        } else {
            $stmtAuditPrune = $pdo->prepare("DELETE FROM audit_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
        }
        $stmtAuditPrune->execute();
        $prunedAuditLogs = $stmtAuditPrune->rowCount();
        if ($prunedAuditLogs > 0) {
            echo "- Pembersihan audit log lama (>180 hari): {$prunedAuditLogs} baris dihapus.\n";
        }
    } catch (Exception $e) {}
    echo "- Pengarsipan link expired selesai ({$expiredLinks} links dinonaktifkan).\n";

    $elapsed = round((microtime(true) - $startTime) * 1000, 2);

    // 4. Log to Audit Trail
    log_audit_event(
        'SYSTEM',
        'CRON_OPTIMIZE',
        "Optimasi terjadwal (Cron/CLI) selesai dalam {$elapsed} ms. {$cleanedFiles} temp files dibersihkan, {$expiredLinks} link dinonaktifkan.",
        'system',
        null,
        null,
        'Cron/Scheduler',
        'system'
    );

    // Kirim notifikasi ke Discord Saluran Keamanan & Pemeliharaan
    try {
        require_once __DIR__ . '/includes/discord.php';
        discord_notify_system_optimize([
            'cleaned_files' => $cleanedFiles,
            'expired_links' => $expiredLinks,
            'vault_savings' => '0 B',
            'vault_savings_pct' => 0
        ], $elapsed);
    } catch (Throwable $eDisc) {
        // Abaikan jika Discord tidak tersedia saat cron berjalan
    }

    echo "[" . date('Y-m-d H:i:s') . "] Sukses! Waktu eksekusi: {$elapsed} ms. Selesai.\n";
    exit(0);

} catch (Exception $e) {
    echo "[" . date('Y-m-d H:i:s') . "] Error: " . $e->getMessage() . "\n";
    exit(1);
}
