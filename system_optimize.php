<?php
/**
 * Auto-Optimise & Pemeliharaan Sistem
 * PT Angkasa Pura Sarana Digital - Sistem PM
 *
 * Khusus Superadmin: Mengoptimasi database, membersihkan temporary storage,
 * menganalisis rasio kompresi brankas dokumen, dan memonitor kesehatan server.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/includes/icons.php';

// Strict RBAC: Hanya Superadmin yang berwenang
require_role('superadmin');

$pdo = get_db_connection();
$currentUser = current_user();
$page_title = 'Auto-Optimise & Pemeliharaan Sistem';

// Helper format bytes
function format_bytes_sys(int $bytes): string {
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($bytes, 1024));
    return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
}

if (!function_exists('format_time_ago_id')) {
    function format_time_ago_id(int $timestamp): string {
        $diff = time() - $timestamp;
        if ($diff < 60) return 'Baru saja';
        if ($diff < 3600) return floor($diff / 60) . ' menit lalu';
        if ($diff < 86400) return floor($diff / 3600) . ' jam lalu';
        if ($diff < 604800) return floor($diff / 86400) . ' hari lalu';
        if ($diff < 2592000) return floor($diff / 604800) . ' minggu lalu';
        return date('d M Y', $timestamp);
    }
}

// 1. Gather Database Metrics & Auto-Repair Status
$dbDriver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$repairHealth = auto_repair_database($pdo, false);
$dbSizeFormatted = '-';
$dbPath = __DIR__ . '/database/apsd.sqlite';
$isWal = false;

if ($dbDriver === 'sqlite') {
    if (file_exists($dbPath)) {
        $dbSizeFormatted = format_bytes_sys((int)filesize($dbPath));
    }
    try {
        $walCheck = $pdo->query("PRAGMA journal_mode;")->fetchColumn();
        $isWal = (strtolower((string)$walCheck) === 'wal');
    } catch (\Throwable $e) {}
} else {
    try {
        $q = $pdo->query("
            SELECT SUM(data_length + index_length) 
            FROM information_schema.TABLES 
            WHERE table_schema = DATABASE()
        ");
        $dbSizeFormatted = format_bytes_sys((int)$q->fetchColumn());
    } catch (\Throwable $e) {
        $dbSizeFormatted = 'Terkoneksi (MySQL)';
    }
}

// 2. Gather Document Vault Metrics
$docCount = 0;
$rawSizeTotal = 0;
$compSizeTotal = 0;
try {
    $qDocs = $pdo->query("SELECT COUNT(*) as c, SUM(file_size_raw) as raw_sz, SUM(file_size_compressed) as comp_sz FROM user_documents")->fetch();
    if ($qDocs) {
        $docCount = (int)($qDocs['c'] ?? 0);
        $rawSizeTotal = (int)($qDocs['raw_sz'] ?? 0);
        $compSizeTotal = (int)($qDocs['comp_sz'] ?? 0);
    }
} catch (\Throwable $e) {}

$savedVaultBytes = ($rawSizeTotal > $compSizeTotal) ? ($rawSizeTotal - $compSizeTotal) : 0;
$savedVaultPct = ($rawSizeTotal > 0) ? round(($savedVaultBytes / $rawSizeTotal) * 100, 1) : 0;

// 3. Gather Temp Storage Metrics
$tempDir = __DIR__ . '/uploads/temp';
$tempFilesCount = 0;
$tempFilesSize = 0;
if (is_dir($tempDir)) {
    $scanned = scandir($tempDir);
    foreach ($scanned as $f) {
        if ($f === '.' || $f === '..' || $f === '.gitignore' || $f === '.htaccess') continue;
        $fp = $tempDir . '/' . $f;
        if (is_file($fp)) {
            $tempFilesCount++;
            $tempFilesSize += (int)filesize($fp);
        }
    }
}

// 4. Gather External Shares Metrics
$activeShares = 0;
$expiredShares = 0;
try {
    if ($dbDriver === 'sqlite') {
        $activeShares = (int)$pdo->query("
            SELECT COUNT(*) FROM user_document_external_shares 
            WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > datetime('now', 'localtime'))
        ")->fetchColumn();
        $expiredShares = (int)$pdo->query("
            SELECT COUNT(*) FROM user_document_external_shares 
            WHERE is_active = 0 OR (expires_at IS NOT NULL AND expires_at <= datetime('now', 'localtime'))
        ")->fetchColumn();
    } else {
        $activeShares = (int)$pdo->query("
            SELECT COUNT(*) FROM user_document_external_shares 
            WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
        ")->fetchColumn();
        $expiredShares = (int)$pdo->query("
            SELECT COUNT(*) FROM user_document_external_shares 
            WHERE is_active = 0 OR (expires_at IS NOT NULL AND expires_at <= NOW())
        ")->fetchColumn();
    }
} catch (\Throwable $e) {}

// 5. Fetch Recent System Optimizations (Up to 50 records)
$recentOptimizations = [];
$countOpt = 0;
$countRepair = 0;
$countBackup = 0;
$countOther = 0;

try {
    $stmtOpt = $pdo->query("
        SELECT * FROM audit_logs 
        WHERE action_type = 'SYSTEM' 
        ORDER BY id DESC LIMIT 50
    ");
    $recentOptimizations = $stmtOpt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($recentOptimizations as &$opt) {
        $an = strtoupper((string)($opt['action_name'] ?? ''));
        if ($an === 'SYSTEM_OPTIMIZE') {
            $opt['category'] = 'opt';
            $opt['badge_color'] = 'var(--primary)';
            $opt['badge_bg'] = 'rgba(0, 128, 128, 0.12)';
            $opt['icon_name'] = 'refresh';
            $opt['label_title'] = 'Auto-Optimise Sistem';
            $countOpt++;
        } elseif (strpos($an, 'REPAIR') !== false) {
            $opt['category'] = 'repair';
            $opt['badge_color'] = '#059669';
            $opt['badge_bg'] = 'rgba(16, 185, 129, 0.12)';
            $opt['icon_name'] = 'shield';
            $opt['label_title'] = 'Perbaikan Basis Data';
            $countRepair++;
        } elseif (strpos($an, 'BACKUP') !== false || strpos($an, 'RESTORE') !== false) {
            $opt['category'] = 'backup';
            $opt['badge_color'] = '#0284c7';
            $opt['badge_bg'] = 'rgba(2, 132, 199, 0.12)';
            $opt['icon_name'] = 'package';
            $opt['label_title'] = 'Cadangan & Pemulihan';
            $countBackup++;
        } else {
            $opt['category'] = 'other';
            $opt['badge_color'] = '#d97706';
            $opt['badge_bg'] = 'rgba(217, 119, 6, 0.12)';
            $opt['icon_name'] = 'archive';
            $opt['label_title'] = 'Pemeliharaan Sistem';
            $countOther++;
        }
    }
    unset($opt);

} catch (\Throwable $e) {}

include __DIR__ . '/includes/header.php';
?>

<style>
/* Styling Elegan Khusus Auto-Optimise */
.opt-stat-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-sm);
  padding: 1.15rem 1.25rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.2s ease, border-color 0.2s ease;
}
.opt-stat-card:hover {
  transform: translateY(-2px);
  box-shadow: var(--shadow-md);
  border-color: var(--primary-border);
}
.opt-stat-icon {
  width: 46px;
  height: 46px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: transform 0.2s ease;
}
.opt-stat-card:hover .opt-stat-icon {
  transform: scale(1.08);
}

/* History Filter Bar */
.opt-filter-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 0.85rem 1.25rem;
  background: var(--bg-alt);
  border-bottom: 1px solid var(--border);
}
.opt-chip-btn {
  padding: 0.35rem 0.75rem;
  border-radius: 9999px;
  font-size: 0.76rem;
  font-weight: 700;
  border: 1px solid var(--border);
  background: var(--bg-card);
  color: var(--text-muted);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  transition: all 0.15s ease;
}
.opt-chip-btn:hover {
  border-color: var(--primary);
  color: var(--primary);
}
.opt-chip-btn.active {
  background: var(--primary);
  color: #ffffff;
  border-color: var(--primary);
}

/* History Row Items */
.opt-history-list {
  display: flex;
  flex-direction: column;
}
.opt-history-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1.1rem 1.35rem;
  border-bottom: 1px solid var(--border);
  gap: 1rem;
  background: var(--bg-card);
  transition: background 0.18s ease;
}
.opt-history-item:last-child {
  border-bottom: none;
}
.opt-history-item:hover {
  background: var(--bg-alt);
}
.opt-item-left {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
  flex: 1;
}
.opt-item-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.opt-item-details {
  display: flex;
  flex-direction: column;
  min-width: 0;
  gap: 3px;
}
.opt-item-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.opt-action-title {
  font-size: 0.88rem;
  font-weight: 800;
  color: var(--text-main);
}
.opt-desc-text {
  font-size: 0.82rem;
  color: var(--text-main);
  line-height: 1.45;
  margin-top: 2px;
  word-break: break-word;
}
.opt-meta-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  font-size: 0.76rem;
  color: var(--text-subtle);
  margin-top: 2px;
}

@media (max-width: 768px) {
  .opt-history-item {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>

<div class="container py-4">

  <!-- Breadcrumb & Top Bar -->
  <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
    <div>
      <div style="font-size: 0.8rem; color: var(--text-subtle); display: flex; align-items: center; gap: 6px;">
        <a href="./" style="color: inherit; text-decoration: none;">Dashboard</a>
        <span>/</span>
        <span>Master Data</span>
        <span>/</span>
        <span style="color: var(--primary); font-weight: 600;">Auto-Optimise</span>
      </div>
      <h2 style="font-size: 1.45rem; font-weight: 800; color: var(--text-main); margin-top: 0.25rem; letter-spacing: -0.02em; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('refresh', 24, 'text-primary') ?>
        <span>Auto-Optimise &amp; Pemeliharaan Sistem</span>
        <span class="badge" style="font-size: 0.68rem; font-weight: 700; background: rgba(16, 185, 129, 0.12); color: #059669; border: 1px solid rgba(16, 185, 129, 0.25); padding: 3px 8px; border-radius: 6px;">
          Status: Optimal
        </span>
      </h2>
      <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0.2rem 0 0 0;">
        Pusat pemeliharaan basis data mandiri, defragmentasi disk, pembersihan file temporary, dan audit trail kinerja sistem.
      </p>
    </div>

    <!-- Quick Action Buttons -->
    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
      <a href="backup" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; min-height: 40px;" title="Buka Pusat Cadangan &amp; Pemulihan">
        <?= app_icon('package', 15) ?>
        <span>Cadangan Sistem</span>
      </a>
      <a href="audit_log?action_type=SYSTEM" class="btn btn-primary-soft btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; min-height: 40px;" title="Buka Rekam Jejak Audit Log">
        <?= app_icon('shield', 15) ?>
        <span>Audit Log Sistem</span>
      </a>
      <button type="button" class="btn btn-secondary btn-sm" onclick="window.location.reload()" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; min-height: 40px;" title="Segarkan Data Metrik">
        <?= app_icon('refresh', 14) ?>
        <span>Segarkan</span>
      </button>
    </div>
  </div>

  <!-- Summary Statistics Grid (4 Cards) -->
  <div class="stats-grid mb-4" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
    <!-- Stat 1: Database Size -->
    <div class="opt-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Kapasitas Basis Data</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: var(--primary); margin: 0.2rem 0 0.15rem 0;"><?= $dbSizeFormatted ?></p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);"><?= strtoupper($dbDriver) ?><?= $isWal ? ' (WAL Mode)' : '' ?> &bull; <?= $repairHealth['existing_count'] ?>/<?= $repairHealth['total_required'] ?> Tabel Utuh</span>
      </div>
      <div class="opt-stat-icon" style="background: var(--primary-subtle); color: var(--primary);">
        <?= app_icon('database', 22) ?>
      </div>
    </div>

    <!-- Stat 2: Vault Compression Savings -->
    <div class="opt-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Hemat Kompresi Vault</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: #059669; margin: 0.2rem 0 0.15rem 0;"><?= format_bytes_sys($savedVaultBytes) ?></p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);"><?= $savedVaultPct ?>% hemat dari <?= number_format($docCount) ?> dokumen</span>
      </div>
      <div class="opt-stat-icon" style="background: #dcfce7; color: #16a34a;">
        <?= app_icon('folder', 22) ?>
      </div>
    </div>

    <!-- Stat 3: Temporary Files -->
    <div class="opt-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Berkas Sementara (Temp)</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: #d97706; margin: 0.2rem 0 0.15rem 0;"><?= number_format($tempFilesCount) ?> file</p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);">Kapasitas: <?= format_bytes_sys($tempFilesSize) ?></span>
      </div>
      <div class="opt-stat-icon" style="background: #fef3c7; color: #d97706;">
        <?= app_icon('trash', 22) ?>
      </div>
    </div>

    <!-- Stat 4: External Shares -->
    <div class="opt-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Tautan Berbagi Publik</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: #0284c7; margin: 0.2rem 0 0.15rem 0;"><?= number_format($activeShares) ?> aktif</p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);"><?= number_format($expiredShares) ?> kadaluwarsa / nonaktif</span>
      </div>
      <div class="opt-stat-icon" style="background: #e0f2fe; color: #0284c7;">
        <?= app_icon('share', 22) ?>
      </div>
    </div>
  </div>

  <!-- Main Execution Card -->
  <div class="card" style="border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); overflow: hidden; box-shadow: var(--shadow-sm); margin-bottom: 1.5rem;">
    <div style="padding: 1.25rem 1.5rem; background: var(--bg-alt); border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 1rem;">
      <div>
        <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin-bottom: 4px; display: flex; align-items: center; gap: 8px;">
          <span>Eksekusi Pemeliharaan &amp; Auto-Optimise</span>
          <span class="badge" style="background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 0.72rem; font-weight: 700;">1-Click Maintenance</span>
        </h3>
        <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0; max-width: 720px;">
          Lakukan defragmentasi basis data, pemangkasan WAL log, pembersihan file temp lama, dan penonaktifan tautan dokumen yang telah expired secara terpusat.
        </p>
      </div>

      <div>
        <button id="btn_run_optimize" class="btn btn-primary" style="font-size: 0.9rem; font-weight: 800; padding: 0.65rem 1.35rem; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 2px 8px rgba(0, 128, 128, 0.25);">
          <span id="btn_opt_icon"><?= app_icon('refresh', 16) ?></span>
          <span id="btn_opt_text">Jalankan Auto-Optimise Sekarang</span>
        </button>
      </div>
    </div>

    <div style="padding: 1.25rem 1.5rem;">
      <!-- Operations Checklist (5 items) -->
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; margin-bottom: 1.25rem;">
        <div style="padding: 10px 14px; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border); display: flex; align-items: flex-start; gap: 8px;">
          <span style="color: #059669; margin-top: 2px; flex-shrink: 0;"><?= app_icon('shield', 16) ?></span>
          <div style="font-size: 0.82rem;">
            <strong style="color: var(--text-main); display: block;">Auto-Repair &amp; Integritas Skema</strong>
            <span style="color: var(--text-subtle);">Memverifikasi seluruh <?= $repairHealth['total_required'] ?> tabel sistem dan memperbaiki tabel yang hilang secara otomatis.</span>
          </div>
        </div>

        <div style="padding: 10px 14px; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border); display: flex; align-items: flex-start; gap: 8px;">
          <span style="color: #059669; margin-top: 2px; flex-shrink: 0;"><?= app_icon('check-circle', 16) ?></span>
          <div style="font-size: 0.82rem;">
            <strong style="color: var(--text-main); display: block;">Defragmentasi Basis Data</strong>
            <span style="color: var(--text-subtle);"><?= $dbDriver === 'mysql' ? 'Menjalankan MySQL OPTIMIZE TABLE untuk defragmentasi tabel dan reorganisasi indeks.' : 'Menjalankan SQLite VACUUM &amp; WAL truncate untuk mengembalikan ruang kosong fisik disk.' ?></span>
          </div>
        </div>

        <div style="padding: 10px 14px; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border); display: flex; align-items: flex-start; gap: 8px;">
          <span style="color: #059669; margin-top: 2px; flex-shrink: 0;"><?= app_icon('check-circle', 16) ?></span>
          <div style="font-size: 0.82rem;">
            <strong style="color: var(--text-main); display: block;">Pembersihan File Temp (&gt; 24 Jam)</strong>
            <span style="color: var(--text-subtle);">Menghapus potongan berkas sementara sisa upload lampau yang menumpuk di server.</span>
          </div>
        </div>

        <div style="padding: 10px 14px; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border); display: flex; align-items: flex-start; gap: 8px;">
          <span style="color: #059669; margin-top: 2px; flex-shrink: 0;"><?= app_icon('check-circle', 16) ?></span>
          <div style="font-size: 0.82rem;">
            <strong style="color: var(--text-main); display: block;">Pengarsipan Tautan Eksternal</strong>
            <span style="color: var(--text-subtle);">Menonaktifkan token tautan publik yang telah melewati masa berlaku secara otomatis.</span>
          </div>
        </div>
      </div>

      <!-- Live Terminal / Console Box -->
      <div id="optimize_console_wrapper" style="display: none;">
        <div style="font-size: 0.82rem; font-weight: 700; color: var(--text-main); margin-bottom: 6px; display: flex; align-items: center; justify-content: space-between;">
          <span style="display: flex; align-items: center; gap: 6px;">
            <span class="spinner-border spinner-border-sm text-primary" style="width: 13px; height: 13px;"></span>
            <span>Log Eksekusi Real-time:</span>
          </span>
          <span id="opt_time_badge" class="badge" style="background: var(--primary-subtle); color: var(--primary); font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 6px;">0 ms</span>
        </div>
        <div id="optimize_console" style="background: #0f172a; color: #38bdf8; font-family: 'Consolas', 'Courier New', monospace; font-size: 0.82rem; padding: 1rem 1.25rem; border-radius: 8px; min-height: 120px; max-height: 260px; overflow-y: auto; line-height: 1.6; border: 1px solid #1e293b;">
        </div>
      </div>
    </div>
  </div>

  <!-- Bottom Grid: Background Automation & Server Environment -->
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
    <!-- Automation Card -->
    <div class="card" style="margin-bottom: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.25rem; box-shadow: var(--shadow-sm);">
      <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
        <span style="color: #0284c7;"><?= app_icon('clock', 18) ?></span>
        <h4 style="font-size: 0.96rem; font-weight: 800; color: var(--text-main); margin: 0;">
          Penjadwalan Otomatis (Task Scheduler &amp; Cron)
        </h4>
      </div>
      <p style="font-size: 0.82rem; color: var(--text-subtle); margin-bottom: 1rem;">
        Jalankan script CLI <code style="font-size: 0.8rem; background: var(--bg-alt); padding: 2px 6px; border-radius: 4px; border: 1px solid var(--border);">cron_optimize.php</code> secara terjadwal (misal: setiap Minggu pukul 02:00 WIB) agar sistem tetap bersih secara otomatis.
      </p>

      <div style="background: var(--bg-alt); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 0.85rem 1rem; margin-bottom: 0.85rem;">
        <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; margin-bottom: 4px;">
          Windows Task Scheduler (XAMPP):
        </div>
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
          <code id="cmd_windows" style="font-size: 0.78rem; color: var(--text-main); word-break: break-all;">
            C:\xampp\php\php.exe <?= htmlspecialchars(__DIR__) ?>\cron_optimize.php
          </code>
          <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copySnippetText('cmd_windows', this)" style="padding: 2px 10px; font-size: 0.75rem; flex-shrink: 0;" title="Salin Perintah">
            Salin
          </button>
        </div>
      </div>

      <div style="background: var(--bg-alt); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 0.85rem 1rem;">
        <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; margin-bottom: 4px;">
          Linux Crontab (Server / Docker):
        </div>
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
          <code id="cmd_linux" style="font-size: 0.78rem; color: var(--text-main); word-break: break-all;">
            0 2 * * 0 docker compose exec -T web php cron_optimize.php &gt; /dev/null 2&gt;&amp;1
          </code>
          <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copySnippetText('cmd_linux', this)" style="padding: 2px 10px; font-size: 0.75rem; flex-shrink: 0;" title="Salin Perintah">
            Salin
          </button>
        </div>
      </div>
    </div>

    <!-- Server Specs Card -->
    <div class="card" style="margin-bottom: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.25rem; box-shadow: var(--shadow-sm);">
      <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 12px;">
        <span style="color: #9333ea;"><?= app_icon('settings', 18) ?></span>
        <h4 style="font-size: 0.96rem; font-weight: 800; color: var(--text-main); margin: 0;">
          Informasi Lingkungan Server
        </h4>
      </div>

      <ul style="list-style: none; padding: 0; margin: 0; font-size: 0.82rem; line-height: 2.1;">
        <li style="display: flex; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 4px; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Versi PHP:</span>
          <strong style="color: var(--text-main);"><?= PHP_VERSION ?></strong>
        </li>
        <li style="display: flex; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 4px; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Sistem Operasi:</span>
          <strong style="color: var(--text-main);"><?= PHP_OS_FAMILY ?> (<?= php_uname('s') ?>)</strong>
        </li>
        <li style="display: flex; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 4px; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Driver Database:</span>
          <strong style="color: var(--text-main);"><?= strtoupper($dbDriver) ?><?= $isWal ? ' (WAL Mode)' : '' ?></strong>
        </li>
        <li style="display: flex; justify-content: space-between; border-bottom: 1px solid var(--border); padding-bottom: 4px; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Memory Limit:</span>
          <strong style="color: var(--text-main);"><?= ini_get('memory_limit') ?></strong>
        </li>
        <li style="display: flex; justify-content: space-between;">
          <span style="color: var(--text-subtle);">Max Upload Size:</span>
          <strong style="color: var(--text-main);"><?= ini_get('upload_max_filesize') ?></strong>
        </li>
      </ul>
    </div>
  </div>

  <!-- ======================================================== -->
  <!-- TABEL RIWAYAT PEMELIHARAAN SISTEM (FOKUS UTAMA USER) -->
  <!-- ======================================================== -->
  <div class="card" style="border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden; background: var(--bg-card); box-shadow: var(--shadow-sm); margin-bottom: 1.5rem;">
    
    <!-- Filter Bar Riwayat -->
    <div class="opt-filter-bar">
      <!-- Search Input -->
      <div style="position: relative; min-width: 260px; flex: 1; max-width: 420px;">
        <span style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--text-muted); pointer-events: none;">
          <?= app_icon('search', 15) ?>
        </span>
        <input type="text" id="search_opt_history" class="form-control form-control-sm" placeholder="Cari catatan pemeliharaan..." style="padding-left: 32px; border-radius: var(--radius-md); font-size: 0.82rem;" onkeyup="filterOptHistory()">
      </div>

      <!-- Filter Chips -->
      <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
        <button type="button" class="opt-chip-btn active" data-cat="all" onclick="setOptFilter('all', this)">
          <span>Semua</span>
          <span style="opacity: 0.8;">(<?= count($recentOptimizations) ?>)</span>
        </button>
        <button type="button" class="opt-chip-btn" data-cat="opt" onclick="setOptFilter('opt', this)">
          <span>Auto-Optimise</span>
          <span style="opacity: 0.8;">(<?= $countOpt ?>)</span>
        </button>
        <button type="button" class="opt-chip-btn" data-cat="repair" onclick="setOptFilter('repair', this)">
          <span>Perbaikan Skema</span>
          <span style="opacity: 0.8;">(<?= $countRepair ?>)</span>
        </button>
        <button type="button" class="opt-chip-btn" data-cat="backup" onclick="setOptFilter('backup', this)">
          <span>Cadangan</span>
          <span style="opacity: 0.8;">(<?= $countBackup ?>)</span>
        </button>
      </div>

      <!-- Audit Log Link -->
      <div style="display: flex; align-items: center; gap: 8px;">
        <a href="audit_log?action_type=SYSTEM" class="btn btn-secondary btn-sm" style="font-size: 0.76rem; font-weight: 700; padding: 4px 10px; display: inline-flex; align-items: center; gap: 5px;">
          <span>Lihat Semua di Audit Log</span>
          <?= app_icon('arrow-right', 12) ?>
        </a>
      </div>
    </div>

    <!-- History Items Container -->
    <div class="opt-history-list" id="opt_list_container">
      <?php if (empty($recentOptimizations)): ?>
        <div style="text-align: center; padding: 3rem 1.5rem; background: var(--bg-card);" id="opt_empty_state">
          <div style="width: 56px; height: 56px; border-radius: 50%; background: var(--primary-subtle); color: var(--primary); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 0.85rem;">
            <?= app_icon('refresh', 28) ?>
          </div>
          <h4 style="font-size: 1rem; font-weight: 800; color: var(--text-main); margin-bottom: 0.35rem;">
            Belum Ada Catatan Pemeliharaan
          </h4>
          <p style="font-size: 0.82rem; color: var(--text-subtle); max-width: 400px; margin: 0 auto;">
            Jalankan tombol <strong>Auto-Optimise Sekarang</strong> di atas untuk memulai siklus pemeliharaan pertama Anda.
          </p>
        </div>
      <?php else: ?>
        <?php foreach ($recentOptimizations as $opt): ?>
          <?php $ts = strtotime($opt['created_at']); ?>
          <div class="opt-history-item" data-category="<?= htmlspecialchars($opt['category'] ?? 'other') ?>" data-text="<?= htmlspecialchars(strtolower(($opt['action_name'] ?? '') . ' ' . ($opt['description'] ?? '') . ' ' . ($opt['username'] ?? ''))) ?>">
            
            <!-- Left Info -->
            <div class="opt-item-left">
              <div class="opt-item-icon" style="background: <?= $opt['badge_bg'] ?>; color: <?= $opt['badge_color'] ?>;">
                <?= app_icon($opt['icon_name'], 20) ?>
              </div>

              <div class="opt-item-details">
                <div class="opt-item-title-row">
                  <span class="opt-action-title"><?= htmlspecialchars($opt['label_title']) ?></span>

                  <!-- Action Code Badge -->
                  <span class="badge" style="background: var(--bg-alt); border: 1px solid var(--border); color: var(--text-subtle); font-size: 0.68rem; font-family: monospace; padding: 2px 6px;">
                    <?= htmlspecialchars($opt['action_name']) ?>
                  </span>

                  <!-- Relative Time Badge -->
                  <span class="badge" style="background: var(--primary-subtle); color: var(--primary); font-size: 0.68rem; font-weight: 700; padding: 2px 7px;">
                    <?= format_time_ago_id($ts) ?>
                  </span>
                </div>

                <!-- Description -->
                <div class="opt-desc-text">
                  <?= htmlspecialchars($opt['description'] ?? '-') ?>
                </div>

                <!-- Meta Row -->
                <div class="opt-meta-row">
                  <!-- Timestamp -->
                  <span style="display: inline-flex; align-items: center; gap: 4px;">
                    <?= app_icon('clock', 13, 'text-muted') ?>
                    <span><?= date('d/m/Y H:i:s', $ts) ?> WIB</span>
                  </span>
                  <span>&bull;</span>
                  <!-- User -->
                  <span style="display: inline-flex; align-items: center; gap: 4px;">
                    <?= app_icon('user', 13, 'text-muted') ?>
                    <strong><?= htmlspecialchars($opt['username'] ?? 'Superadmin') ?></strong>
                  </span>
                  <?php if (!empty($opt['ip_address'])): ?>
                    <span>&bull;</span>
                    <span style="font-family: monospace; color: var(--text-subtle);">IP: <?= htmlspecialchars($opt['ip_address']) ?></span>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <!-- Right Status -->
            <div style="flex-shrink: 0; text-align: right;">
              <span class="badge" style="background: rgba(16, 185, 129, 0.12); color: #059669; border: 1px solid rgba(16, 185, 129, 0.25); font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 9999px; display: inline-flex; align-items: center; gap: 5px;">
                <span style="width: 6px; height: 6px; border-radius: 50%; background: #10b981;"></span>
                <span>Sukses</span>
              </span>
            </div>

          </div>
        <?php endforeach; ?>

        <!-- Not Found State -->
        <div id="opt_filter_not_found" style="display: none; text-align: center; padding: 2.5rem 1rem; color: var(--text-subtle);">
          <?= app_icon('search', 26, 'text-muted mb-2') ?>
          <p style="margin: 0; font-size: 0.88rem; font-weight: 600;">Tidak ditemukan catatan pemeliharaan yang cocok dengan pencarian Anda.</p>
        </div>
      <?php endif; ?>
    </div>

    <!-- Pagination Footer -->
    <div id="opt_pagination_wrapper" style="padding: 0.85rem 1.25rem; background: var(--bg-alt); border-top: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
      <div id="opt_pagination_info" style="font-size: 0.78rem; color: var(--text-subtle); font-weight: 600;">
        Menampilkan 0 - 0 dari 0 catatan
      </div>
      <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
        <button type="button" class="btn btn-sm btn-secondary" id="btn_opt_prev" onclick="changeOptPage(-1)" style="font-size: 0.75rem; font-weight: 700; padding: 3px 10px;">
          &laquo; Sebelumnya
        </button>
        <div id="opt_page_numbers" style="display: inline-flex; align-items: center; gap: 4px;"></div>
        <button type="button" class="btn btn-sm btn-secondary" id="btn_opt_next" onclick="changeOptPage(1)" style="font-size: 0.75rem; font-weight: 700; padding: 3px 10px;">
          Selanjutnya &raquo;
        </button>
      </div>
    </div>

  </div>

</div>

<script>
// Filter, Search, & Pagination Controller
let activeOptCategory = 'all';
let currentOptPage = 1;
const optPageSize = 10;
let matchingItems = [];

function setOptFilter(cat, btn) {
  activeOptCategory = cat;
  document.querySelectorAll('.opt-chip-btn').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  currentOptPage = 1;
  filterOptHistory();
}

function filterOptHistory() {
  const search = (document.getElementById('search_opt_history').value || '').toLowerCase().trim();
  const allItems = Array.from(document.querySelectorAll('.opt-history-item'));
  
  matchingItems = allItems.filter(item => {
    const cat = item.getAttribute('data-category');
    const text = item.getAttribute('data-text');
    const matchCat = (activeOptCategory === 'all' || cat === activeOptCategory);
    const matchSearch = (!search || text.includes(search));
    return matchCat && matchSearch;
  });

  const notFound = document.getElementById('opt_filter_not_found');
  if (notFound) {
    notFound.style.display = (allItems.length > 0 && matchingItems.length === 0) ? 'block' : 'none';
  }

  // Hide all items first
  allItems.forEach(item => { item.style.display = 'none'; });

  renderOptPagination();
}

function renderOptPagination() {
  const totalItems = matchingItems.length;
  const totalPages = Math.ceil(totalItems / optPageSize) || 1;
  
  if (currentOptPage > totalPages) currentOptPage = totalPages;
  if (currentOptPage < 1) currentOptPage = 1;

  const startIndex = (currentOptPage - 1) * optPageSize;
  const endIndex = Math.min(startIndex + optPageSize, totalItems);

  // Show only items for current page
  for (let i = startIndex; i < endIndex; i++) {
    if (matchingItems[i]) {
      matchingItems[i].style.display = 'flex';
    }
  }

  // Update info text
  const infoEl = document.getElementById('opt_pagination_info');
  const paginWrapper = document.getElementById('opt_pagination_wrapper');
  
  if (totalItems === 0) {
    if (infoEl) infoEl.textContent = 'Tidak ada catatan pemeliharaan yang ditampilkan';
    if (paginWrapper) paginWrapper.style.display = 'none';
    return;
  } else {
    if (paginWrapper) paginWrapper.style.display = 'flex';
    if (infoEl) infoEl.textContent = 'Menampilkan ' + (startIndex + 1) + ' - ' + endIndex + ' dari ' + totalItems + ' catatan';
  }

  // Prev / Next button states
  const btnPrev = document.getElementById('btn_opt_prev');
  const btnNext = document.getElementById('btn_opt_next');
  if (btnPrev) btnPrev.disabled = (currentOptPage <= 1);
  if (btnNext) btnNext.disabled = (currentOptPage >= totalPages);

  // Render Page Number Buttons
  const numbersBox = document.getElementById('opt_page_numbers');
  if (numbersBox) {
    numbersBox.innerHTML = '';
    
    // Determine page window (max 5 visible buttons)
    let startPage = Math.max(1, currentOptPage - 2);
    let endPage = Math.min(totalPages, startPage + 4);
    if (endPage - startPage < 4) {
      startPage = Math.max(1, endPage - 4);
    }

    for (let p = startPage; p <= endPage; p++) {
      const pBtn = document.createElement('button');
      pBtn.type = 'button';
      pBtn.className = 'btn btn-sm ' + (p === currentOptPage ? 'btn-primary' : 'btn-secondary');
      pBtn.style.padding = '2px 8px';
      pBtn.style.fontSize = '0.74rem';
      pBtn.style.fontWeight = '700';
      pBtn.style.minWidth = '28px';
      pBtn.textContent = p;
      pBtn.onclick = () => {
        currentOptPage = p;
        // Hide all again, slice new page
        matchingItems.forEach(it => { it.style.display = 'none'; });
        renderOptPagination();
      };
      numbersBox.appendChild(pBtn);
    }
  }
}

function changeOptPage(direction) {
  const totalPages = Math.ceil(matchingItems.length / optPageSize) || 1;
  const newPage = currentOptPage + direction;
  if (newPage >= 1 && newPage <= totalPages) {
    currentOptPage = newPage;
    matchingItems.forEach(it => { it.style.display = 'none'; });
    renderOptPagination();
  }
}

// Initial Pagination Boot
window.addEventListener('DOMContentLoaded', () => {
  filterOptHistory();
});

// Copy Code Snippet
function copySnippetText(elementId, btnEl) {
  const el = document.getElementById(elementId);
  if (!el) return;
  const text = el.textContent.trim();
  navigator.clipboard.writeText(text).then(() => {
    const orig = btnEl.innerHTML;
    btnEl.innerHTML = '<span style="color: #10b981; font-weight: 700;">Tersalin!</span>';
    setTimeout(() => { btnEl.innerHTML = orig; }, 1500);
  }).catch(() => {
    alert('Perintah:\n' + text);
  });
}

// Auto-Optimise Execution Handler
document.getElementById('btn_run_optimize').addEventListener('click', function() {
  const btn = this;
  const icon = document.getElementById('btn_opt_icon');
  const text = document.getElementById('btn_opt_text');
  const consoleWrap = document.getElementById('optimize_console_wrapper');
  const consoleBox = document.getElementById('optimize_console');
  const badge = document.getElementById('opt_time_badge');

  if (btn.disabled) return;
  if (!confirm('Jalankan proses Auto-Optimise basis data dan pemeliharaan storage sekarang?')) {
    return;
  }

  btn.disabled = true;
  icon.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="width: 14px; height: 14px; border-width: 2px;"></span>';
  text.textContent = 'Sedang Mengoptimasi Sistem...';

  consoleWrap.style.display = 'block';
  consoleBox.innerHTML = '<div style="color: #94a3b8;">[' + new Date().toLocaleTimeString() + '] Memulai inisialisasi tugas pemeliharaan...</div>';

  fetch('api/run_system_optimize.php', {
    method: 'POST',
    headers: {
      'Accept': 'application/json'
    }
  })
  .then(async (res) => {
    const rawText = await res.text();
    let data;
    try {
      data = JSON.parse(rawText);
    } catch (parseErr) {
      const cleanSnippet = rawText.replace(/<[^>]*>?/gm, ' ').replace(/\s+/g, ' ').trim().substring(0, 300);
      throw new Error(cleanSnippet || ('HTTP ' + res.status + ' ' + res.statusText));
    }
    return data;
  })
  .then(data => {
    btn.disabled = false;
    icon.innerHTML = '<?= addslashes(app_icon('refresh', 16)) ?>';
    text.textContent = 'Jalankan Auto-Optimise Sekarang';

    if (data.success) {
      badge.textContent = data.execution_time_ms + ' ms';
      badge.style.background = 'rgba(16, 185, 129, 0.15)';
      badge.style.color = '#059669';

      let out = '<div style="color: #4ade80; font-weight: bold;">[' + new Date().toLocaleTimeString() + '] ' + data.message + '</div>';
      
      if (Array.isArray(data.steps)) {
        data.steps.forEach((s, idx) => {
          out += '<div style="margin-top: 6px; color: #f8fafc;"><strong>' + (idx + 1) + '. ' + s.name + '</strong></div>';
          out += '<div style="color: #cbd5e1; padding-left: 14px;">&bull; ' + s.detail + '</div>';
        });
      }

      out += '<div style="margin-top: 8px; color: #38bdf8; font-weight: bold;">[Ringkasan] Total kapasitas dibebaskan: ' + data.freed_formatted + ' | Selesai dalam ' + data.execution_time_ms + ' ms.</div>';
      consoleBox.innerHTML = out;

      alert('Auto-Optimise sistem selesai dieksekusi dengan sukses!\nTotal kapasitas dibebaskan: ' + data.freed_formatted);
      setTimeout(() => {
        window.location.reload();
      }, 1500);
    } else {
      badge.textContent = 'Gagal';
      badge.style.background = 'rgba(239, 68, 68, 0.15)';
      badge.style.color = '#dc2626';
      consoleBox.innerHTML += '<div style="color: #f87171; font-weight: bold; margin-top: 8px;">[' + new Date().toLocaleTimeString() + '] Gagal: ' + (data.message || 'Terjadi kesalahan sistem') + '</div>';
      alert('Gagal menjalankan optimasi: ' + (data.message || 'Terjadi kesalahan sistem'));
    }
  })
  .catch(err => {
    btn.disabled = false;
    icon.innerHTML = '<?= addslashes(app_icon('refresh', 16)) ?>';
    text.textContent = 'Jalankan Auto-Optimise Sekarang';
    consoleBox.innerHTML += '<div style="color: #f87171; font-weight: bold; margin-top: 8px;">[Error Jaringan] ' + err.message + '</div>';
    alert('Terjadi kesalahan koneksi atau server: ' + err.message);
  });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
