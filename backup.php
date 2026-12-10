<?php
/**
 * Cadangan & Pemulihan Sistem (Disaster Recovery Vault)
 * PT Angkasa Pura Sarana Digital - Sistem PM
 *
 * Khusus Superadmin: Mengontrol pencadangan basis data, berkas unggahan,
 * pengiriman otomatis ke Discord dalam bentuk batch, serta riwayat cadangan lokal.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/backup_helper.php';
require_once __DIR__ . '/includes/icons.php';

// Strict RBAC: Hanya Superadmin yang berwenang
require_role('superadmin');

$pdo = get_db_connection();
$page_title = 'Cadangan & Pemulihan Sistem';

// 1. Metrik Basis Data
$dbDriver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$dbSizeFormatted = '-';
$tableCount = 0;
if ($dbDriver === 'sqlite') {
    $dbPath = __DIR__ . '/database/apsd.sqlite';
    if (file_exists($dbPath)) {
        $dbSizeFormatted = format_backup_bytes((int)filesize($dbPath));
    }
    try {
        $tableCount = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
    } catch (\Throwable $e) {
        $tableCount = 15;
    }
} else {
    try {
        $q = $pdo->query("SELECT SUM(data_length + index_length), COUNT(*) FROM information_schema.TABLES WHERE table_schema = DATABASE()");
        $row = $q->fetch(PDO::FETCH_NUM);
        $dbSizeFormatted = format_backup_bytes((int)($row[0] ?? 0));
        $tableCount = (int)($row[1] ?? 15);
    } catch (\Throwable $e) {
        $dbSizeFormatted = 'Terkoneksi (MySQL)';
        $tableCount = 15;
    }
}

// 2. Metrik Berkas Unggahan (Storage)
$uploadsDir = __DIR__ . '/uploads';
$uploadsCount = 0;
$uploadsTotalBytes = 0;

function scan_uploads_stats(string $dir, int &$count, int &$bytes): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    foreach ($items as $it) {
        if ($it === '.' || $it === '..' || $it === '.gitignore' || $it === '.htaccess' || $it === 'temp') continue;
        $p = $dir . '/' . $it;
        if (is_dir($p)) {
            scan_uploads_stats($p, $count, $bytes);
        } elseif (is_file($p)) {
            $count++;
            $bytes += (int)filesize($p);
        }
    }
}
scan_uploads_stats($uploadsDir, $uploadsCount, $uploadsTotalBytes);
$uploadsSizeFormatted = format_backup_bytes($uploadsTotalBytes);

// 3. Status Webhook Discord
$backupWebhook = get_system_setting('discord_webhook_backup', '');
$securityWebhook = get_system_setting('discord_webhook_security', '');
$activeWebhook = !empty($backupWebhook) ? $backupWebhook : $securityWebhook;
$isDiscordReady = !empty($activeWebhook) && filter_var($activeWebhook, FILTER_VALIDATE_URL);
$discordChannelType = !empty($backupWebhook) ? 'Saluran Khusus Cadangan' : (!empty($securityWebhook) ? 'Saluran Keamanan (Fallback)' : 'Belum Disetel');

// 4. Riwayat Berkas Cadangan Lokal
$backups = get_backup_history();
$totalBackupFiles = count($backups);
$totalBackupStorage = 0;

$countFull = 0;
$countDb = 0;
$countFiles = 0;
$countOther = 0;

foreach ($backups as &$b) {
    $totalBackupStorage += $b['size'];
    $fn = strtolower($b['filename']);
    if (strpos($fn, '_full_') !== false) {
        $b['category'] = 'full';
        $b['badge_color'] = '#0284c7';
        $b['badge_bg'] = 'rgba(2, 132, 199, 0.12)';
        $b['icon_name'] = 'package';
        $b['type_label'] = 'Full Disaster Recovery';
        $countFull++;
    } elseif (strpos($fn, '_db_') !== false || substr($fn, -4) === '.sql' || substr($fn, -7) === '.sql.gz') {
        $b['category'] = 'db';
        $b['badge_color'] = 'var(--primary)';
        $b['badge_bg'] = 'rgba(0, 128, 128, 0.12)';
        $b['icon_name'] = 'database';
        $b['type_label'] = 'Basis Data SQL';
        $countDb++;
    } elseif (strpos($fn, '_files_') !== false) {
        $b['category'] = 'files';
        $b['badge_color'] = '#059669';
        $b['badge_bg'] = 'rgba(5, 150, 105, 0.12)';
        $b['icon_name'] = 'folder';
        $b['type_label'] = 'Berkas Unggahan (Media)';
        $countFiles++;
    } else {
        $b['category'] = 'other';
        $b['badge_color'] = '#d97706';
        $b['badge_bg'] = 'rgba(217, 119, 6, 0.12)';
        $b['icon_name'] = 'archive';
        $b['type_label'] = 'Arsip Cadangan';
        $countOther++;
    }
}
unset($b);

$totalBackupStorageFormatted = format_backup_bytes($totalBackupStorage);

// Helper hitung selisih waktu ramah (Indonesian relative time)
function format_time_ago_id(int $timestamp): string {
    $diff = time() - $timestamp;
    if ($diff < 60) return 'Baru saja';
    if ($diff < 3600) return floor($diff / 60) . ' menit yang lalu';
    if ($diff < 86400) return floor($diff / 3600) . ' jam yang lalu';
    if ($diff < 604800) return floor($diff / 86400) . ' hari yang lalu';
    if ($diff < 2592000) return floor($diff / 604800) . ' minggu yang lalu';
    return date('d M Y', $timestamp);
}

include __DIR__ . '/includes/header.php';
?>

<style>
/* Custom Styling Khusus Halaman Cadangan & Pemulihan */
.backup-hero-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 1.35rem 1.5rem;
  box-shadow: var(--shadow-sm);
  margin-bottom: 1.5rem;
  position: relative;
  overflow: hidden;
}
.backup-hero-card::after {
  content: '';
  position: absolute;
  top: -40px;
  right: -40px;
  width: 140px;
  height: 140px;
  background: radial-gradient(circle, rgba(0, 128, 128, 0.1) 0%, transparent 70%);
  border-radius: 50%;
  pointer-events: none;
}
.backup-stat-card {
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
.backup-stat-card:hover {
  transform: translateY(-2px);
  box-shadow: var(--shadow-md);
  border-color: var(--primary-border);
}
.backup-stat-icon {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: transform 0.2s ease;
}
.backup-stat-card:hover .backup-stat-icon {
  transform: scale(1.08);
}

/* Navigasi Tab Modern */
.backup-nav-tabs {
  display: flex;
  align-items: center;
  gap: 8px;
  border-bottom: 1px solid var(--border);
  padding-bottom: 0.5rem;
  margin-bottom: 1.5rem;
  overflow-x: auto;
  white-space: nowrap;
}
.backup-tab-btn {
  background: transparent;
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  padding: 0.55rem 1rem;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--text-muted);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  transition: all 0.2s ease;
  text-decoration: none;
}
.backup-tab-btn:hover {
  background: var(--bg-alt);
  color: var(--text-main);
}
.backup-tab-btn.active {
  background: var(--primary-subtle);
  color: var(--primary);
  border-color: var(--primary-border);
}
.backup-tab-badge {
  font-size: 0.7rem;
  padding: 1px 7px;
  border-radius: 9999px;
  background: var(--bg-card);
  border: 1px solid var(--border);
  color: var(--text-main);
  font-weight: 800;
}
.backup-tab-btn.active .backup-tab-badge {
  background: var(--primary);
  color: #ffffff;
  border-color: var(--primary);
}

/* Filter Bar Riwayat */
.backup-filter-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 0.85rem 1.25rem;
  background: var(--bg-alt);
  border-bottom: 1px solid var(--border);
}
.backup-chip-btn {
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
.backup-chip-btn:hover {
  border-color: var(--primary);
  color: var(--primary);
}
.backup-chip-btn.active {
  background: var(--primary);
  color: #ffffff;
  border-color: var(--primary);
}

/* History Card Items */
.backup-history-list {
  display: flex;
  flex-direction: column;
}
.backup-history-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1.1rem 1.35rem;
  border-bottom: 1px solid var(--border);
  gap: 1rem;
  background: var(--bg-card);
  transition: background 0.18s ease, transform 0.18s ease;
}
.backup-history-item:last-child {
  border-bottom: none;
}
.backup-history-item:hover {
  background: var(--bg-alt);
}
.backup-item-left {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 0;
  flex: 1;
}
.backup-item-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}
.backup-item-details {
  display: flex;
  flex-direction: column;
  min-width: 0;
  gap: 3px;
}
.backup-item-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.backup-filename {
  font-size: 0.88rem;
  font-weight: 700;
  font-family: 'Consolas', 'Courier New', monospace;
  color: var(--text-main);
  word-break: break-all;
}
.backup-meta-row {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  font-size: 0.76rem;
  color: var(--text-subtle);
}
.backup-actions-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}
.btn-action-icon-text {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 0.38rem 0.7rem;
  font-size: 0.77rem;
  font-weight: 700;
  border-radius: var(--radius-sm);
  transition: all 0.18s ease;
  white-space: nowrap;
}
.btn-action-icon-text:hover {
  transform: translateY(-1px);
}

/* Modal Pemulihan Data */
.restore-modal-backdrop {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.65);
  backdrop-filter: blur(4px);
  z-index: 1050;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}
.restore-modal-box {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  max-width: 540px;
  width: 100%;
  box-shadow: var(--shadow-lg);
  overflow: hidden;
  animation: modalPopIn 0.25s cubic-bezier(0.16, 1, 0.3, 1);
}
@keyframes modalPopIn {
  from { opacity: 0; transform: scale(0.95) translateY(10px); }
  to { opacity: 1; transform: scale(1) translateY(0); }
}

@media (max-width: 768px) {
  .backup-history-item {
    flex-direction: column;
    align-items: flex-start;
  }
  .backup-actions-group {
    width: 100%;
    justify-content: flex-start;
    flex-wrap: wrap;
    margin-top: 6px;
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
        <span style="color: var(--primary); font-weight: 600;">Cadangan &amp; Pemulihan</span>
      </div>
      <h2 style="font-size: 1.45rem; font-weight: 800; color: var(--text-main); margin-top: 0.25rem; letter-spacing: -0.02em; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('package', 24, 'text-primary') ?>
        <span>Pusat Cadangan &amp; Pemulihan Sistem</span>
        <span class="badge" style="font-size: 0.68rem; font-weight: 700; background: rgba(14, 165, 233, 0.12); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.25); padding: 3px 8px; border-radius: 6px;">
          Disaster Recovery
        </span>
      </h2>
      <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0.2rem 0 0 0;">
        Pusat kontrol pencadangan mandiri, arsip riwayat berkas di server, pemulihan data instan (*one-click restore*), dan transmisi batch ke Discord.
      </p>
    </div>

    <!-- Quick Action Header Buttons -->
    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
      <button type="button" class="btn btn-primary btn-sm" onclick="switchBackupTab('create')" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; min-height: 40px;">
        <?= app_icon('plus', 15) ?>
        <span>Buat Cadangan Baru</span>
      </button>
      <a href="system_optimize" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; min-height: 40px;" title="Buka Modul Auto-Optimise Basis Data">
        <?= app_icon('refresh', 14) ?>
        <span>Auto-Optimise</span>
      </a>
      <a href="settings" class="btn btn-primary-soft btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; min-height: 40px;" title="Konfigurasi Saluran Webhook Discord">
        <?= app_icon('settings', 14) ?>
        <span>Pengaturan Webhook</span>
      </a>
    </div>
  </div>

  <!-- Summary Statistics Grid -->
  <div class="stats-grid mb-4" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
    <!-- Stat 1: Database Size -->
    <div class="backup-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Kapasitas Basis Data</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: var(--primary); margin: 0.2rem 0 0.15rem 0;"><?= $dbSizeFormatted ?></p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);"><?= strtoupper($dbDriver) ?> &bull; <?= $tableCount ?> Tabel Aktif</span>
      </div>
      <div class="backup-stat-icon" style="background: var(--primary-subtle); color: var(--primary);">
        <?= app_icon('database', 22) ?>
      </div>
    </div>

    <!-- Stat 2: Uploads Storage -->
    <div class="backup-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Berkas Unggahan Fisik</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: #059669; margin: 0.2rem 0 0.15rem 0;"><?= $uploadsSizeFormatted ?></p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);"><?= number_format($uploadsCount) ?> foto &amp; dokumen tersimpan</span>
      </div>
      <div class="backup-stat-icon" style="background: #dcfce7; color: #16a34a;">
        <?= app_icon('folder', 22) ?>
      </div>
    </div>

    <!-- Stat 3: Discord Status -->
    <div class="backup-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Saluran Cadangan Discord</span>
        <p style="font-size: 1.25rem; font-weight: 800; color: <?= $isDiscordReady ? '#0284c7' : '#dc2626' ?>; margin: 0.35rem 0 0.15rem 0;">
          <?= $isDiscordReady ? 'Siap Digunakan' : 'Belum Disetel' ?>
        </p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);">
          <?= htmlspecialchars($discordChannelType) ?>
        </span>
      </div>
      <div class="backup-stat-icon" style="background: <?= $isDiscordReady ? '#e0f2fe' : '#fee2e2' ?>; color: <?= $isDiscordReady ? '#0284c7' : '#dc2626' ?>;">
        <?= app_icon('cloud', 22) ?>
      </div>
    </div>

    <!-- Stat 4: Stored Backups -->
    <div class="backup-stat-card">
      <div>
        <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; letter-spacing: 0.03em;">Cadangan di Server</span>
        <p style="font-size: 1.6rem; font-weight: 800; color: #d97706; margin: 0.2rem 0 0.15rem 0;"><?= number_format($totalBackupFiles) ?> berkas</p>
        <span style="font-size: 0.72rem; color: var(--text-subtle);">Kapasitas: <?= $totalBackupStorageFormatted ?></span>
      </div>
      <div class="backup-stat-icon" style="background: #fef3c7; color: #d97706;">
        <?= app_icon('archive', 22) ?>
      </div>
    </div>
  </div>

  <!-- Live Operation Console Box (Realtime terminal logs) -->
  <div id="backup_console_wrapper" class="card mb-4" style="display: none; border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden; background: var(--bg-card); box-shadow: var(--shadow-sm);">
    <div style="padding: 0.85rem 1.25rem; background: var(--bg-alt); border-bottom: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between;">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span id="console_spinner" class="spinner-border spinner-border-sm text-primary" role="status" style="width: 14px; height: 14px; border-width: 2px;"></span>
        <strong id="console_status_title" style="font-size: 0.88rem; color: var(--text-main);">Memproses Tindakan Sistem...</strong>
      </div>
      <div style="display: flex; align-items: center; gap: 8px;">
        <span id="console_time_badge" class="badge" style="background: var(--primary-subtle); color: var(--primary); font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 6px;">0s</span>
        <button type="button" class="btn btn-sm btn-secondary" onclick="hideConsoleBox()" style="padding: 2px 8px; font-size: 0.72rem;">Tutup</button>
      </div>
    </div>
    <div id="backup_console" style="background: #0f172a; color: #38bdf8; font-family: 'Consolas', 'Courier New', monospace; font-size: 0.82rem; padding: 1rem 1.25rem; min-height: 120px; max-height: 240px; overflow-y: auto; line-height: 1.6;">
    </div>
  </div>

  <!-- Segmented Navigation Tabs -->
  <div class="backup-nav-tabs">
    <button type="button" class="backup-tab-btn active" id="tab_btn_history" onclick="switchBackupTab('history')">
      <?= app_icon('archive', 16) ?>
      <span>Daftar Riwayat Cadangan</span>
      <span class="backup-tab-badge" id="tab_badge_count"><?= $totalBackupFiles ?></span>
    </button>
    <button type="button" class="backup-tab-btn" id="tab_btn_create" onclick="switchBackupTab('create')">
      <?= app_icon('plus', 16) ?>
      <span>Buat Cadangan Baru</span>
    </button>
    <button type="button" class="backup-tab-btn" id="tab_btn_restore" onclick="switchBackupTab('restore')">
      <?= app_icon('upload', 16) ?>
      <span>Unggah &amp; Pulihkan Berkas</span>
    </button>
    <button type="button" class="backup-tab-btn" id="tab_btn_guide" onclick="switchBackupTab('guide')">
      <?= app_icon('info', 16) ?>
      <span>Panduan Disaster Recovery</span>
    </button>
  </div>

  <!-- ======================================================== -->
  <!-- TAB 1: DAFTAR RIWAYAT CADANGAN (FOKUS UTAMA USER) -->
  <!-- ======================================================== -->
  <div id="tab_content_history" class="backup-tab-pane">
    <div class="card mb-4" style="border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden; background: var(--bg-card); box-shadow: var(--shadow-sm);">
      
      <!-- Filter Bar -->
      <div class="backup-filter-bar">
        <!-- Search Input -->
        <div style="position: relative; min-width: 260px; flex: 1; max-width: 420px;">
          <span style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--text-muted); pointer-events: none;">
            <?= app_icon('search', 15) ?>
          </span>
          <input type="text" id="search_backup" class="form-control form-control-sm" placeholder="Cari nama berkas cadangan..." style="padding-left: 32px; border-radius: var(--radius-md); font-size: 0.82rem;" onkeyup="filterBackupHistory()">
        </div>

        <!-- Category Filter Chips -->
        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
          <button type="button" class="backup-chip-btn active" data-cat="all" onclick="setHistoryFilter('all', this)">
            <span>Semua</span>
            <span style="opacity: 0.8;">(<?= $totalBackupFiles ?>)</span>
          </button>
          <button type="button" class="backup-chip-btn" data-cat="full" onclick="setHistoryFilter('full', this)">
            <span>Full System</span>
            <span style="opacity: 0.8;">(<?= $countFull ?>)</span>
          </button>
          <button type="button" class="backup-chip-btn" data-cat="db" onclick="setHistoryFilter('db', this)">
            <span>Basis Data</span>
            <span style="opacity: 0.8;">(<?= $countDb ?>)</span>
          </button>
          <button type="button" class="backup-chip-btn" data-cat="files" onclick="setHistoryFilter('files', this)">
            <span>Unggahan</span>
            <span style="opacity: 0.8;">(<?= $countFiles ?>)</span>
          </button>
        </div>

        <!-- Quick Reload / Storage Badge -->
        <div style="display: flex; align-items: center; gap: 8px;">
          <span class="badge" style="background: var(--bg-card); border: 1px solid var(--border); color: var(--text-main); font-size: 0.74rem; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
            Total: <?= $totalBackupStorageFormatted ?>
          </span>
          <button type="button" class="btn btn-secondary btn-sm" onclick="window.location.reload()" title="Muat Ulang Riwayat" style="padding: 3px 8px;">
            <?= app_icon('refresh', 13) ?>
          </button>
        </div>
      </div>

      <!-- History Items Container -->
      <div class="backup-history-list" id="backup_list_container">
        <?php if (empty($backups)): ?>
          <!-- Empty State -->
          <div style="text-align: center; padding: 3.5rem 1.5rem; background: var(--bg-card);" id="backup_empty_state">
            <div style="width: 64px; height: 64px; border-radius: 50%; background: var(--primary-subtle); color: var(--primary); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 1rem;">
              <?= app_icon('archive', 32) ?>
            </div>
            <h4 style="font-size: 1.05rem; font-weight: 800; color: var(--text-main); margin-bottom: 0.35rem;">
              Belum Ada Berkas Cadangan Tersimpan
            </h4>
            <p style="font-size: 0.84rem; color: var(--text-subtle); max-width: 440px; margin: 0 auto 1.25rem auto;">
              Belum ada berkas cadangan di folder <code style="font-size: 0.78rem;">backups/</code>. Buat cadangan pertama untuk menjamin keamanan sistem Anda.
            </p>
            <button type="button" class="btn btn-primary btn-sm" onclick="switchBackupTab('create')" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; padding: 0.5rem 1.2rem;">
              <?= app_icon('plus', 15) ?>
              <span>Buat Cadangan Sekarang</span>
            </button>
          </div>
        <?php else: ?>
          <?php foreach ($backups as $b): ?>
            <div class="backup-history-item" data-category="<?= htmlspecialchars($b['category']) ?>" data-filename="<?= htmlspecialchars(strtolower($b['filename'])) ?>">
              
              <!-- Left Info -->
              <div class="backup-item-left">
                <div class="backup-item-icon" style="background: <?= $b['badge_bg'] ?>; color: <?= $b['badge_color'] ?>;">
                  <?= app_icon($b['icon_name'], 22) ?>
                </div>
                
                <div class="backup-item-details">
                  <div class="backup-item-title-row">
                    <span class="backup-filename"><?= htmlspecialchars($b['filename']) ?></span>
                    
                    <!-- Copy Filename Button -->
                    <button type="button" class="btn btn-sm btn-link text-muted p-0" onclick="copyToClipboard('<?= htmlspecialchars(addslashes($b['filename'])) ?>', this)" title="Salin nama berkas">
                      <?= app_icon('copy', 13) ?>
                    </button>

                    <!-- Type Badge -->
                    <span class="badge" style="background: <?= $b['badge_bg'] ?>; color: <?= $b['badge_color'] ?>; font-size: 0.68rem; font-weight: 800; padding: 2px 8px; border-radius: 4px;">
                      <?= htmlspecialchars($b['type_label']) ?>
                    </span>
                  </div>

                  <div class="backup-meta-row">
                    <!-- Size -->
                    <span style="font-weight: 700; color: var(--text-main); display: inline-flex; align-items: center; gap: 4px;">
                      <?= app_icon('archive', 13, 'text-muted') ?>
                      <span><?= $b['size_formatted'] ?></span>
                    </span>
                    <span>&bull;</span>
                    <!-- Created Date -->
                    <span style="display: inline-flex; align-items: center; gap: 4px;">
                      <?= app_icon('calendar', 13, 'text-muted') ?>
                      <span><?= date('d M Y, H:i:s', $b['timestamp']) ?> WIB</span>
                    </span>
                    <span>&bull;</span>
                    <!-- Relative Time -->
                    <span class="badge" style="background: var(--bg-alt); border: 1px solid var(--border); color: var(--text-subtle); font-size: 0.68rem; font-weight: 600;">
                      <?= format_time_ago_id($b['timestamp']) ?>
                    </span>
                  </div>
                </div>
              </div>

              <!-- Right Actions Group -->
              <div class="backup-actions-group">
                <!-- Unduh -->
                <a href="api/run_backup?action=download&filename=<?= urlencode($b['filename']) ?>" class="btn btn-outline-primary btn-sm btn-action-icon-text" title="Unduh berkas ke komputer">
                  <?= app_icon('download', 14) ?>
                  <span>Unduh</span>
                </a>

                <!-- Kirim Discord -->
                <button type="button" class="btn btn-secondary btn-sm btn-action-icon-text" onclick="sendExistingToDiscord('<?= htmlspecialchars(addslashes($b['filename'])) ?>')" title="Kirim ulang ke saluran Discord (Multi-Batch)">
                  <?= app_icon('cloud', 14) ?>
                  <span>Discord</span>
                </button>

                <!-- Pulihkan (Restore Button) -->
                <button type="button" class="btn btn-warning-soft btn-sm btn-action-icon-text" onclick="openRestoreModal('<?= htmlspecialchars(addslashes($b['filename'])) ?>', '<?= htmlspecialchars(addslashes($b['size_formatted'])) ?>', '<?= htmlspecialchars(addslashes($b['type_label'])) ?>')" style="background: rgba(245, 158, 11, 0.12); color: #b45309; border: 1px solid rgba(245, 158, 11, 0.3);" title="Pulihkan data sistem dari berkas ini">
                  <?= app_icon('rotate-ccw', 14) ?>
                  <span>Pulihkan</span>
                </button>

                <!-- Hapus -->
                <button type="button" class="btn btn-outline-danger btn-sm" onclick="deleteBackup('<?= htmlspecialchars(addslashes($b['filename'])) ?>')" style="padding: 0.38rem 0.6rem; border-radius: var(--radius-sm);" title="Hapus berkas dari server">
                  <?= app_icon('trash', 14) ?>
                </button>
              </div>

            </div>
          <?php endforeach; ?>

          <!-- Filter Not Found State (Hidden by default) -->
          <div id="filter_not_found" style="display: none; text-align: center; padding: 2.5rem 1rem; color: var(--text-subtle);">
            <?= app_icon('search', 28, 'text-muted mb-2') ?>
            <p style="margin: 0; font-size: 0.88rem; font-weight: 600;">Tidak ditemukan berkas yang cocok dengan pencarian Anda.</p>
          </div>

        <?php endif; ?>
      </div>

      <!-- Pagination Footer -->
      <div id="backup_pagination_wrapper" style="padding: 0.85rem 1.25rem; background: var(--bg-alt); border-top: 1px solid var(--border); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
        <div id="backup_pagination_info" style="font-size: 0.78rem; color: var(--text-subtle); font-weight: 600;">
          Menampilkan 0 - 0 dari 0 berkas
        </div>
        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
          <button type="button" class="btn btn-sm btn-secondary" id="btn_backup_prev" onclick="changeBackupPage(-1)" style="font-size: 0.75rem; font-weight: 700; padding: 3px 10px;">
            &laquo; Sebelumnya
          </button>
          <div id="backup_page_numbers" style="display: inline-flex; align-items: center; gap: 4px;"></div>
          <button type="button" class="btn btn-sm btn-secondary" id="btn_backup_next" onclick="changeBackupPage(1)" style="font-size: 0.75rem; font-weight: 700; padding: 3px 10px;">
            Selanjutnya &raquo;
          </button>
        </div>
      </div>

    </div>
  </div>

  <!-- ======================================================== -->
  <!-- TAB 2: BUAT CADANGAN BARU (3 INTERACTIVE ACTION CARDS) -->
  <!-- ======================================================== -->
  <div id="tab_content_create" class="backup-tab-pane" style="display: none;">
    <div class="mb-4">
      <div style="margin-bottom: 1.15rem;">
        <h3 style="font-size: 1.12rem; font-weight: 800; color: var(--text-main); margin-bottom: 4px;">
          Pilihan Paket Pencadangan Sistem
        </h3>
        <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0;">
          Pilih jenis data yang ingin dicadangkan. Berkas otomatis tersimpan di server dan siap diunduh ke komputer atau dikirimkan ke Discord secara otomatis.
        </p>
      </div>

      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1.25rem;">
        
        <!-- Option 1: Database Only -->
        <div class="card" style="border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.35rem; display: flex; flex-direction: column; justify-content: space-between; box-shadow: var(--shadow-sm); transition: transform 0.2s ease;">
          <div>
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 10px;">
              <div style="width: 40px; height: 40px; border-radius: 10px; background: var(--primary-subtle); color: var(--primary); display: flex; align-items: center; justify-content: center;">
                <?= app_icon('database', 20) ?>
              </div>
              <div>
                <h4 style="font-size: 1rem; font-weight: 800; color: var(--text-main); margin: 0;">
                  1. Basis Data Saja
                </h4>
                <span class="badge" style="background: rgba(0, 128, 128, 0.1); color: var(--primary); font-size: 0.68rem; font-weight: 700;">Format: .sql.gz</span>
              </div>
            </div>
            <p style="font-size: 0.82rem; color: var(--text-subtle); line-height: 1.5; margin-bottom: 1rem;">
              Mengekspor seluruh skema <?= $tableCount ?> tabel, data pengguna, catatan shift, logbook kegiatan, formulir PM, serta audit log ke dalam format SQL terkompresi. Eksekusi sangat cepat (&lt; 1 detik).
            </p>
            <ul style="font-size: 0.78rem; color: var(--text-main); padding-left: 18px; margin-bottom: 1.25rem; line-height: 1.6;">
              <li>Struktur tabel relasional lengkap</li>
              <li>Seluruh logbook NOC &amp; checklist PM</li>
              <li>Ukuran ringkas (~15 KB - 5 MB)</li>
            </ul>
          </div>

          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: auto;">
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="startBackupProcess('db', 'download')" style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 700; min-height: 42px;">
              <?= app_icon('download', 14) ?>
              <span>Buat &amp; Unduh Database</span>
            </button>
            <button type="button" class="btn btn-primary-soft btn-sm" onclick="startBackupProcess('db', 'discord')" <?= !$isDiscordReady ? 'disabled title="Webhook Discord belum diisi"' : '' ?> style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 700; min-height: 42px;">
              <?= app_icon('cloud', 14) ?>
              <span>Kirim Database ke Discord</span>
            </button>
          </div>
        </div>

        <!-- Option 2: Uploads Only -->
        <div class="card" style="border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.35rem; display: flex; flex-direction: column; justify-content: space-between; box-shadow: var(--shadow-sm); transition: transform 0.2s ease;">
          <div>
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 10px;">
              <div style="width: 40px; height: 40px; border-radius: 10px; background: #dcfce7; color: #16a34a; display: flex; align-items: center; justify-content: center;">
                <?= app_icon('folder', 20) ?>
              </div>
              <div>
                <h4 style="font-size: 1rem; font-weight: 800; color: var(--text-main); margin: 0;">
                  2. Berkas Unggahan Saja
                </h4>
                <span class="badge" style="background: rgba(16, 185, 129, 0.1); color: #059669; font-size: 0.68rem; font-weight: 700;">Format: .zip</span>
              </div>
            </div>
            <p style="font-size: 0.82rem; color: var(--text-subtle); line-height: 1.5; margin-bottom: 1rem;">
              Mengemas seluruh foto dokumentasi kegiatan harian, foto temuan laporan PM indoor/outdoor, logo sistem, serta berkas brankas dokumen ke dalam arsip ZIP utuh.
            </p>
            <ul style="font-size: 0.78rem; color: var(--text-main); padding-left: 18px; margin-bottom: 1.25rem; line-height: 1.6;">
              <li>Foto dokumentasi kegiatan &amp; PM (<?= number_format($uploadsCount) ?> file)</li>
              <li>Seluruh dokumen PDF/Word di Brankas</li>
              <li>Kapasitas fisik: <?= $uploadsSizeFormatted ?></li>
            </ul>
          </div>

          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: auto;">
            <button type="button" class="btn btn-outline-primary btn-sm" onclick="startBackupProcess('files', 'download')" style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 700; min-height: 42px;">
              <?= app_icon('download', 14) ?>
              <span>Buat &amp; Unduh Berkas ZIP</span>
            </button>
            <button type="button" class="btn btn-primary-soft btn-sm" onclick="startBackupProcess('files', 'discord')" <?= !$isDiscordReady ? 'disabled title="Webhook Discord belum diisi"' : '' ?> style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 700; min-height: 42px;">
              <?= app_icon('cloud', 14) ?>
              <span>Kirim ke Discord (Auto Batch)</span>
            </button>
          </div>
        </div>

        <!-- Option 3: Full Backup Master (Highlighted) -->
        <div class="card" style="border: 2px solid var(--primary); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.35rem; display: flex; flex-direction: column; justify-content: space-between; box-shadow: var(--shadow-md); position: relative; transition: transform 0.2s ease;">
          <span style="position: absolute; top: -11px; right: 14px; background: linear-gradient(135deg, var(--primary) 0%, #0284c7 100%); color: #ffffff; font-size: 0.68rem; font-weight: 800; padding: 2px 9px; border-radius: 6px; text-transform: uppercase; letter-spacing: 0.04em;">
            Rekomendasi Utama
          </span>
          <div>
            <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 10px;">
              <div style="width: 40px; height: 40px; border-radius: 10px; background: #e0f2fe; color: #0284c7; display: flex; align-items: center; justify-content: center;">
                <?= app_icon('package', 20) ?>
              </div>
              <div>
                <h4 style="font-size: 1rem; font-weight: 800; color: var(--text-main); margin: 0;">
                  3. Cadangan Penuh Sistem
                </h4>
                <span class="badge" style="background: rgba(2, 132, 199, 0.12); color: #0284c7; font-size: 0.68rem; font-weight: 700;">Full Disaster Recovery</span>
              </div>
            </div>
            <p style="font-size: 0.82rem; color: var(--text-subtle); line-height: 1.5; margin-bottom: 1rem;">
              Paket cadangan pemulihan bencana (*Disaster Recovery*) terlengkap: Dump basis data SQL, seluruh foto kegiatan, berkas brankas, manifest metadata, dan struktur konfigurasi.
            </p>
            <ul style="font-size: 0.78rem; color: var(--text-main); padding-left: 18px; margin-bottom: 1.25rem; line-height: 1.6;">
              <li>Basis Data SQL + Seluruh Berkas Fisik</li>
              <li>Dapat dipulihkan langsung dengan 1 klik</li>
              <li>Otomatis dipecah jika dikirim ke Discord</li>
            </ul>
          </div>

          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: auto;">
            <button type="button" class="btn btn-primary btn-sm" onclick="startBackupProcess('full', 'download')" style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 800; min-height: 42px;">
              <?= app_icon('download', 14) ?>
              <span>Buat &amp; Unduh Cadangan Penuh</span>
            </button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="startBackupProcess('full', 'discord')" <?= !$isDiscordReady ? 'disabled title="Webhook Discord belum diisi"' : '' ?> style="display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-weight: 700; min-height: 42px; border: 1px solid var(--border);">
              <?= app_icon('cloud', 14) ?>
              <span>Kirim ke Discord (Multi-Batch)</span>
            </button>
          </div>
        </div>

      </div>
    </div>
  </div>

  <!-- ======================================================== -->
  <!-- TAB 3: UNGGAH & PULIHKAN BERKAS -->
  <!-- ======================================================== -->
  <div id="tab_content_restore" class="backup-tab-pane" style="display: none;">
    <div class="card mb-4" style="border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.5rem; box-shadow: var(--shadow-sm);">
      <div style="max-width: 640px; margin: 0 auto; text-align: center;">
        
        <div style="width: 56px; height: 56px; border-radius: 16px; background: rgba(245, 158, 11, 0.12); color: #d97706; display: inline-flex; align-items: center; justify-content: center; margin-bottom: 1rem;">
          <?= app_icon('upload', 28) ?>
        </div>
        
        <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin-bottom: 0.35rem;">
          Unggah Berkas Cadangan dari Komputer
        </h3>
        <p style="font-size: 0.84rem; color: var(--text-subtle); margin-bottom: 1.5rem; line-height: 1.5;">
          Punya berkas cadangan dari server lain atau arsip lama di komputer Anda? Unggah ke server untuk disimpan di riwayat atau langsung dipulihkan (*restore*) ke sistem.
        </p>

        <!-- Upload Form Container -->
        <form id="upload_backup_form" onsubmit="handleBackupUpload(event)" style="border: 2px dashed var(--border); border-radius: var(--radius-lg); padding: 2rem 1.5rem; background: var(--bg-alt); transition: border-color 0.2s ease;">
          <input type="file" id="backup_file_input" name="backup_file" accept=".zip,.sql,.gz" required style="display: none;" onchange="updateSelectedFileName(this)">
          
          <label for="backup_file_input" style="cursor: pointer; display: flex; flex-direction: column; align-items: center; gap: 8px;">
            <div style="width: 44px; height: 44px; border-radius: 12px; background: var(--bg-card); border: 1px solid var(--border); display: flex; align-items: center; justify-content: center; color: var(--primary);">
              <?= app_icon('folder-plus', 22) ?>
            </div>
            <strong id="upload_file_label" style="font-size: 0.92rem; color: var(--text-main);">Pilih Berkas Cadangan (.zip / .sql.gz / .sql)</strong>
            <span style="font-size: 0.76rem; color: var(--text-subtle);">Maksimal ukuran upload sesuai konfigurasi PHP server</span>
          </label>

          <div id="upload_action_area" style="margin-top: 1.25rem; display: none;">
            <button type="submit" id="btn_submit_upload" class="btn btn-primary btn-sm" style="font-weight: 700; padding: 0.45rem 1.25rem; display: inline-flex; align-items: center; gap: 6px;">
              <?= app_icon('upload', 14) ?>
              <span>Unggah Berkas ke Server</span>
            </button>
          </div>
        </form>

        <div style="margin-top: 1.5rem; font-size: 0.78rem; color: var(--text-subtle); text-align: left; background: var(--bg-alt); padding: 0.85rem 1rem; border-radius: var(--radius-md); border: 1px solid var(--border);">
          <strong style="color: var(--text-main); display: block; margin-bottom: 4px;">Informasi Keamanan:</strong>
          Setelah berkas berhasil diunggah, berkas akan muncul di tab <strong>Daftar Riwayat Cadangan</strong>. Anda dapat memeriksa nama, ukuran, dan menekan tombol <strong>Pulihkan</strong> dengan konfirmasi keamanan.
        </div>

      </div>
    </div>
  </div>

  <!-- ======================================================== -->
  <!-- TAB 4: PANDUAN PEMULIHAN DATA (DISASTER RECOVERY GUIDE) -->
  <!-- ======================================================== -->
  <div id="tab_content_guide" class="backup-tab-pane" style="display: none;">
    <div class="card" style="border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--bg-card); padding: 1.5rem; box-shadow: var(--shadow-sm);">
      <h4 style="font-size: 1.05rem; font-weight: 800; color: var(--text-main); margin-bottom: 0.5rem; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('info', 18, 'text-primary') ?>
        <span>Panduan Pemulihan Bencana (*Disaster Recovery Guide*)</span>
      </h4>
      <p style="font-size: 0.84rem; color: var(--text-subtle); margin-bottom: 1.25rem;">
        Langkah-langkah teknis jika Anda perlu memulihkan sistem secara manual langsung dari terminal server atau menggabungkan berkas multi-part dari Discord.
      </p>

      <div style="font-size: 0.84rem; color: var(--text-subtle); line-height: 1.6;">
        <!-- Step 1 -->
        <div style="margin-bottom: 1.25rem;">
          <strong style="color: var(--text-main); font-size: 0.9rem;">1. Menggabungkan Berkas Multi-Batch Discord:</strong>
          <p style="margin: 0.25rem 0 0.5rem 0;">
            Discord membatasi ukuran unggahan 25 MB. Berkas cadangan yang dipecah memiliki ekstensi <code style="background: var(--bg-alt); padding: 1px 5px; border-radius: 4px;">.part01_of_03</code>, dst. Gabungkan kembali dengan satu baris perintah:
          </p>
          <div style="background: #0f172a; color: #38bdf8; border-radius: 8px; padding: 0.75rem 1rem; font-family: monospace; font-size: 0.8rem; margin-bottom: 0.5rem;">
            <div style="color: #94a3b8; font-size: 0.72rem; margin-bottom: 4px;"># Windows Command Prompt (CMD):</div>
            copy /b "backup_apsd_full_*.part*" "backup_apsd_full.zip"
          </div>
          <div style="background: #0f172a; color: #38bdf8; border-radius: 8px; padding: 0.75rem 1rem; font-family: monospace; font-size: 0.8rem;">
            <div style="color: #94a3b8; font-size: 0.72rem; margin-bottom: 4px;"># Linux / Server Terminal (Bash):</div>
            cat backup_apsd_full_*.part* &gt; backup_apsd_full.zip
          </div>
        </div>

        <!-- Step 2 -->
        <div>
          <strong style="color: var(--text-main); font-size: 0.9rem;">2. Eksekusi Restore Manual ke MySQL / SQLite:</strong>
          <p style="margin: 0.25rem 0 0.5rem 0;">
            Jika web server down, Anda dapat mengeksekusi dump SQL langsung ke server basis data:
          </p>
          <div style="background: #0f172a; color: #38bdf8; border-radius: 8px; padding: 0.75rem 1rem; font-family: monospace; font-size: 0.8rem; margin-bottom: 0.5rem;">
            <div style="color: #94a3b8; font-size: 0.72rem; margin-bottom: 4px;"># Lingkungan Docker Container:</div>
            docker compose exec -T db mysql -u apsd_user -papsd_password_2026 apsd_pm &lt; database.sql
          </div>
          <div style="background: #0f172a; color: #38bdf8; border-radius: 8px; padding: 0.75rem 1rem; font-family: monospace; font-size: 0.8rem;">
            <div style="color: #94a3b8; font-size: 0.72rem; margin-bottom: 4px;"># Lingkungan XAMPP Windows:</div>
            C:\xampp\mysql\bin\mysql.exe -u root apsd_pm &lt; database.sql
          </div>
        </div>
      </div>
    </div>
  </div>

</div>

<!-- ======================================================== -->
<!-- MODAL KONFIRMASI PEMULIHAN SISTEM (SAFE RESTORE MODAL) -->
<!-- ======================================================== -->
<div id="restore_confirm_modal" class="restore-modal-backdrop" onclick="if(event.target===this) closeRestoreModal()">
  <div class="restore-modal-box">
    
    <!-- Modal Header -->
    <div style="padding: 1.15rem 1.35rem; background: rgba(245, 158, 11, 0.08); border-bottom: 1px solid rgba(245, 158, 11, 0.25); display: flex; align-items: center; justify-content: space-between;">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span style="color: #d97706;"><?= app_icon('alert-triangle', 20) ?></span>
        <strong style="font-size: 0.96rem; color: var(--text-main);">Konfirmasi Pemulihan Sistem</strong>
      </div>
      <button type="button" class="btn btn-sm btn-link text-muted p-0" onclick="closeRestoreModal()" style="font-size: 1.3rem; line-height: 1; text-decoration: none;">&times;</button>
    </div>

    <!-- Modal Body -->
    <div style="padding: 1.35rem;">
      <div style="background: rgba(239, 68, 68, 0.08); border: 1px solid rgba(239, 68, 68, 0.2); border-radius: var(--radius-md); padding: 0.85rem 1rem; margin-bottom: 1.15rem; font-size: 0.82rem; color: #b91c1c; line-height: 1.5;">
        <strong>PERINGATAN:</strong> Tindakan ini akan menimpa basis data yang sedang aktif dengan skema dan rekaman data dari berkas cadangan terpilih.
      </div>

      <div style="background: var(--bg-alt); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 0.85rem 1rem; margin-bottom: 1.15rem; font-size: 0.82rem;">
        <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Nama Berkas:</span>
          <strong id="modal_restore_filename" style="font-family: monospace; color: var(--text-main); word-break: break-all;">-</strong>
        </div>
        <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
          <span style="color: var(--text-subtle);">Tipe Cadangan:</span>
          <span id="modal_restore_type" style="font-weight: 700; color: var(--primary);">-</span>
        </div>
        <div style="display: flex; justify-content: space-between;">
          <span style="color: var(--text-subtle);">Kapasitas:</span>
          <span id="modal_restore_size" style="font-weight: 700; color: var(--text-main);">-</span>
        </div>
      </div>

      <!-- Safety Backup Option Checkbox -->
      <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; font-size: 0.82rem; color: var(--text-main); margin-bottom: 1.15rem;">
        <input type="checkbox" id="chk_safety_backup" checked style="margin-top: 2px;">
        <span><strong>Buat cadangan darurat (Safety Backup) otomatis</strong> sebelum proses pemulihan berjalan (Sangat Disarankan).</span>
      </label>

      <!-- Confirmation Word Input -->
      <div style="margin-bottom: 1.25rem;">
        <label for="input_restore_confirm" style="display: block; font-size: 0.78rem; font-weight: 700; color: var(--text-subtle); margin-bottom: 4px;">
          Ketik kata <code style="color: #dc2626; font-size: 0.84rem;">PULIHKAN</code> untuk konfirmasi:
        </label>
        <input type="text" id="input_restore_confirm" class="form-control form-control-sm" placeholder="PULIHKAN" onkeyup="checkRestoreConfirmWord(this.value)">
      </div>

      <!-- Modal Actions -->
      <div style="display: flex; align-items: center; justify-content: flex-end; gap: 8px;">
        <button type="button" class="btn btn-secondary btn-sm" onclick="closeRestoreModal()" style="font-weight: 600; min-height: 38px;">
          Batal
        </button>
        <button type="button" id="btn_execute_restore" class="btn btn-danger btn-sm" disabled onclick="executeRestoreProcess()" style="font-weight: 700; min-height: 38px; display: inline-flex; align-items: center; gap: 6px;">
          <?= app_icon('rotate-ccw', 14) ?>
          <span>Lanjutkan Pemulihan Sekarang</span>
        </button>
      </div>
    </div>

  </div>
</div>

<script>
let consoleTimer = null;
let secondsElapsed = 0;
let currentRestoreTarget = null;

// Tab Switching
function switchBackupTab(tabId) {
  const tabs = ['history', 'create', 'restore', 'guide'];
  tabs.forEach(t => {
    const btn = document.getElementById('tab_btn_' + t);
    const content = document.getElementById('tab_content_' + t);
    if (btn) btn.classList.toggle('active', t === tabId);
    if (content) content.style.display = (t === tabId) ? 'block' : 'none';
  });
  window.location.hash = '#' + tabId;
}

// Check initial hash
window.addEventListener('DOMContentLoaded', () => {
  const hash = window.location.hash.replace('#', '');
  if (['history', 'create', 'restore', 'guide'].includes(hash)) {
    switchBackupTab(hash);
  }
});

// Console Logger
function logToConsole(msg, color = '#38bdf8') {
  const wrapper = document.getElementById('backup_console_wrapper');
  const box = document.getElementById('backup_console');
  if (wrapper) wrapper.style.display = 'block';
  const d = new Date().toLocaleTimeString();
  box.innerHTML += '<div style="color: ' + color + ';">[' + d + '] ' + msg + '</div>';
  box.scrollTop = box.scrollHeight;
}

function hideConsoleBox() {
  const wrapper = document.getElementById('backup_console_wrapper');
  if (wrapper) wrapper.style.display = 'none';
}

async function safeFetchJson(url, options) {
  const res = await fetch(url, options);
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch (e) {
    let cleanText = text.replace(/<[^>]*>?/gm, ' ').replace(/\s+/g, ' ').trim();
    if (cleanText.length > 250) cleanText = cleanText.substring(0, 250) + '...';
    throw new Error(cleanText || ('Respons server tidak valid (Status HTTP ' + res.status + ')'));
  }
}

// Copy to clipboard helper
function copyToClipboard(text, btnEl) {
  navigator.clipboard.writeText(text).then(() => {
    const origHtml = btnEl.innerHTML;
    btnEl.innerHTML = '<span style="color: #10b981; font-size: 0.72rem; font-weight: 700;">Tersalin!</span>';
    setTimeout(() => { btnEl.innerHTML = origHtml; }, 1500);
  }).catch(() => {
    alert('Nama berkas: ' + text);
  });
}

// Filter History List (Chips, Realtime Search, & Pagination)
let activeFilterCategory = 'all';
let currentBackupPage = 1;
const backupPageSize = 10;
let matchingBackupItems = [];

function setHistoryFilter(cat, btn) {
  activeFilterCategory = cat;
  document.querySelectorAll('.backup-chip-btn').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  currentBackupPage = 1;
  filterBackupHistory();
}

function filterBackupHistory() {
  const search = (document.getElementById('search_backup').value || '').toLowerCase().trim();
  const allItems = Array.from(document.querySelectorAll('.backup-history-item'));

  matchingBackupItems = allItems.filter(item => {
    const cat = item.getAttribute('data-category');
    const fn = item.getAttribute('data-filename');
    const matchCat = (activeFilterCategory === 'all' || cat === activeFilterCategory);
    const matchSearch = (!search || fn.includes(search));
    return matchCat && matchSearch;
  });

  const notFound = document.getElementById('filter_not_found');
  if (notFound) {
    notFound.style.display = (allItems.length > 0 && matchingBackupItems.length === 0) ? 'block' : 'none';
  }

  allItems.forEach(item => { item.style.display = 'none'; });
  renderBackupPagination();
}

function renderBackupPagination() {
  const totalItems = matchingBackupItems.length;
  const totalPages = Math.ceil(totalItems / backupPageSize) || 1;

  if (currentBackupPage > totalPages) currentBackupPage = totalPages;
  if (currentBackupPage < 1) currentBackupPage = 1;

  const startIndex = (currentBackupPage - 1) * backupPageSize;
  const endIndex = Math.min(startIndex + backupPageSize, totalItems);

  for (let i = startIndex; i < endIndex; i++) {
    if (matchingBackupItems[i]) {
      matchingBackupItems[i].style.display = 'flex';
    }
  }

  const infoEl = document.getElementById('backup_pagination_info');
  const paginWrapper = document.getElementById('backup_pagination_wrapper');

  if (totalItems === 0) {
    if (infoEl) infoEl.textContent = 'Tidak ada berkas yang ditampilkan';
    if (paginWrapper) paginWrapper.style.display = 'none';
    return;
  } else {
    if (paginWrapper) paginWrapper.style.display = 'flex';
    if (infoEl) infoEl.textContent = 'Menampilkan ' + (startIndex + 1) + ' - ' + endIndex + ' dari ' + totalItems + ' berkas';
  }

  const btnPrev = document.getElementById('btn_backup_prev');
  const btnNext = document.getElementById('btn_backup_next');
  if (btnPrev) btnPrev.disabled = (currentBackupPage <= 1);
  if (btnNext) btnNext.disabled = (currentBackupPage >= totalPages);

  const numbersBox = document.getElementById('backup_page_numbers');
  if (numbersBox) {
    numbersBox.innerHTML = '';
    let startPage = Math.max(1, currentBackupPage - 2);
    let endPage = Math.min(totalPages, startPage + 4);
    if (endPage - startPage < 4) startPage = Math.max(1, endPage - 4);

    for (let p = startPage; p <= endPage; p++) {
      const pBtn = document.createElement('button');
      pBtn.type = 'button';
      pBtn.className = 'btn btn-sm ' + (p === currentBackupPage ? 'btn-primary' : 'btn-secondary');
      pBtn.style.padding = '2px 8px';
      pBtn.style.fontSize = '0.74rem';
      pBtn.style.fontWeight = '700';
      pBtn.style.minWidth = '28px';
      pBtn.textContent = p;
      pBtn.onclick = () => {
        currentBackupPage = p;
        matchingBackupItems.forEach(it => { it.style.display = 'none'; });
        renderBackupPagination();
      };
      numbersBox.appendChild(pBtn);
    }
  }
}

function changeBackupPage(direction) {
  const totalPages = Math.ceil(matchingBackupItems.length / backupPageSize) || 1;
  const newPage = currentBackupPage + direction;
  if (newPage >= 1 && newPage <= totalPages) {
    currentBackupPage = newPage;
    matchingBackupItems.forEach(it => { it.style.display = 'none'; });
    renderBackupPagination();
  }
}

window.addEventListener('DOMContentLoaded', () => {
  filterBackupHistory();
});

// Start Backup Process
function startBackupProcess(type, target) {
  const isDiscord = (target === 'discord');
  const label = type === 'db' ? 'Basis Data Saja' : (type === 'files' ? 'Berkas Unggahan' : 'Cadangan Penuh Sistem');
  
  if (!confirm('Mulai proses pembuatan ' + label + (isDiscord ? ' dan kirim otomatis ke Discord?' : ' dan unduh ke perangkat?'))) {
    return;
  }

  const wrapper = document.getElementById('backup_console_wrapper');
  const box = document.getElementById('backup_console');
  const spinner = document.getElementById('console_spinner');
  const title = document.getElementById('console_status_title');
  const timeBadge = document.getElementById('console_time_badge');

  wrapper.style.display = 'block';
  box.innerHTML = '';
  spinner.style.display = 'inline-block';
  title.textContent = 'Memulai Pembuatan Cadangan ' + label + '...';
  
  secondsElapsed = 0;
  timeBadge.textContent = '0s';
  clearInterval(consoleTimer);
  consoleTimer = setInterval(() => {
    secondsElapsed++;
    timeBadge.textContent = secondsElapsed + 's';
  }, 1000);

  logToConsole('Inisialisasi modul pencadangan (' + label + ')...', '#94a3b8');

  safeFetchJson('api/run_backup.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ action: 'create_async', type: type })
  })
  .then(startRes => {
    if (!startRes.success || !startRes.job_id) throw new Error(startRes.message || 'Gagal memulai cadangan');
    logToConsole('Proses latar belakang dimulai (Anti-Timeout Cloudflare)...', '#38bdf8');
    return pollBackupJob(startRes.job_id, title);
  })
  .then(res => {
    if (!res.success || !res.data) throw new Error(res.message || 'Gagal membuat cadangan');

    const data = res.data;
    logToConsole('Arsip berhasil dibuat: ' + data.filename + ' (' + data.size_formatted + ')', '#4ade80');
    logToConsole('Integritas SHA-256: ' + data.sha256, '#cbd5e1');

    if (isDiscord) {
      logToConsole('Memulai pengiriman arsip ke Saluran Discord...', '#38bdf8');
      title.textContent = 'Mengirim Berkas Cadangan ke Discord...';

      return safeFetchJson('api/run_backup.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ action: 'send_discord_async', filename: data.filename })
      })
      .then(sRes => {
        if (!sRes.success || !sRes.job_id) throw new Error(sRes.message || 'Gagal memulai pengiriman Discord');
        return pollBackupJob(sRes.job_id, title);
      })
      .then(dRes => {
        clearInterval(consoleTimer);
        spinner.style.display = 'none';
        const dData = dRes.data || dRes;

        if (dRes.success) {
          title.textContent = 'Cadangan Sukses Terkirim ke Discord!';
          logToConsole('SUKSES: ' + (dData.message || dRes.message), '#4ade80');
          alert('Pencadangan sukses!\nBerkas telah terkirim ke Discord dalam ' + (dData.total_parts || 1) + ' bagian.');
          setTimeout(() => { window.location.reload(); }, 1500);
        } else {
          title.textContent = 'Peringatan Pengiriman Discord';
          logToConsole('GAGAL: ' + (dData.message || dRes.message), '#f87171');
          alert('Arsip tersimpan di server, namun gagal terkirim ke Discord:\n' + (dData.message || dRes.message));
          setTimeout(() => { window.location.reload(); }, 2000);
        }
      });
    } else {
      clearInterval(consoleTimer);
      spinner.style.display = 'none';
      title.textContent = 'Pencadangan Selesai!';
      logToConsole('Memulai pengunduhan berkas ke komputer...', '#4ade80');
      
      window.location.href = 'api/run_backup.php?action=download&filename=' + encodeURIComponent(data.filename);

      setTimeout(() => { window.location.reload(); }, 2000);
    }
  })
  .catch(err => {
    clearInterval(consoleTimer);
    spinner.style.display = 'none';
    title.textContent = 'Proses Terhenti Karena Kesalahan';
    logToConsole('ERROR: ' + err.message, '#f87171');
    alert('Terjadi kesalahan pencadangan:\n' + err.message);
  });
}

function pollBackupJob(jobId, titleEl) {
  let lastStep = '';
  return new Promise((resolve, reject) => {
    const check = () => {
      safeFetchJson('api/run_backup.php?action=job_status&job_id=' + encodeURIComponent(jobId) + '&t=' + Date.now())
        .then(st => {
          if (st.step && st.step !== lastStep) {
            lastStep = st.step;
            logToConsole(st.step, '#94a3b8');
            if (titleEl) titleEl.textContent = st.step;
          }
          if (st.status === 'done') {
            resolve(st);
          } else if (st.status === 'error') {
            reject(new Error(st.message || 'Proses gagal di latar belakang.'));
          } else {
            setTimeout(check, 2500);
          }
        })
        .catch(() => {
          setTimeout(check, 3000);
        });
    };
    setTimeout(check, 1500);
  });
}

// Send existing backup to Discord
function sendExistingToDiscord(filename) {
  if (!confirm('Kirim berkas cadangan "' + filename + '" ke saluran Discord sekarang?')) return;

  const wrapper = document.getElementById('backup_console_wrapper');
  const box = document.getElementById('backup_console');
  const spinner = document.getElementById('console_spinner');
  const title = document.getElementById('console_status_title');
  const timeBadge = document.getElementById('console_time_badge');

  wrapper.style.display = 'block';
  box.innerHTML = '';
  spinner.style.display = 'inline-block';
  title.textContent = 'Mengirim Berkas Cadangan ke Discord...';
  
  secondsElapsed = 0;
  timeBadge.textContent = '0s';
  clearInterval(consoleTimer);
  consoleTimer = setInterval(() => {
    secondsElapsed++;
    timeBadge.textContent = secondsElapsed + 's';
  }, 1000);

  logToConsole('Mempersiapkan pengiriman berkas: ' + filename, '#38bdf8');

  safeFetchJson('api/run_backup.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ action: 'send_discord_async', filename: filename })
  })
  .then(sRes => {
    if (!sRes.success || !sRes.job_id) throw new Error(sRes.message || 'Gagal memulai pengiriman Discord');
    return pollBackupJob(sRes.job_id, title);
  })
  .then(res => {
    clearInterval(consoleTimer);
    spinner.style.display = 'none';
    const dData = res.data || res;

    if (res.success) {
      title.textContent = 'Cadangan Sukses Terkirim ke Discord!';
      logToConsole('SUKSES: ' + (dData.message || res.message), '#4ade80');
      alert('Berkas cadangan "' + filename + '" berhasil dikirim ke Discord dalam ' + (dData.total_parts || 1) + ' bagian.');
    } else {
      title.textContent = 'Gagal Mengirim ke Discord';
      logToConsole('GAGAL: ' + (dData.message || res.message), '#f87171');
      alert('Gagal mengirim ke Discord:\n' + (dData.message || res.message));
    }
  })
  .catch(err => {
    clearInterval(consoleTimer);
    spinner.style.display = 'none';
    title.textContent = 'Kesalahan Jaringan';
    logToConsole('ERROR: ' + err.message, '#f87171');
    alert('Terjadi kesalahan: ' + err.message);
  });
}

// Delete Backup
function deleteBackup(filename) {
  if (!confirm('Hapus berkas cadangan "' + filename + '" dari server secara permanen?')) return;

  safeFetchJson('api/run_backup.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ action: 'delete', filename: filename })
  })
  .then(res => {
    if (res.success) {
      alert(res.message);
      window.location.reload();
    } else {
      alert('Gagal menghapus: ' + res.message);
    }
  })
  .catch(err => {
    alert('Terjadi kesalahan: ' + err.message);
  });
}

// Restore Modal Handling
function openRestoreModal(filename, size, type) {
  currentRestoreTarget = filename;
  document.getElementById('modal_restore_filename').textContent = filename;
  document.getElementById('modal_restore_size').textContent = size;
  document.getElementById('modal_restore_type').textContent = type;
  document.getElementById('input_restore_confirm').value = '';
  document.getElementById('btn_execute_restore').disabled = true;
  document.getElementById('restore_confirm_modal').style.display = 'flex';
}

function closeRestoreModal() {
  document.getElementById('restore_confirm_modal').style.display = 'none';
  currentRestoreTarget = null;
}

function checkRestoreConfirmWord(val) {
  const btn = document.getElementById('btn_execute_restore');
  btn.disabled = (val.trim().toUpperCase() !== 'PULIHKAN');
}

// Execute Restore Process
function executeRestoreProcess() {
  if (!currentRestoreTarget) return;
  const filename = currentRestoreTarget;
  const withSafety = document.getElementById('chk_safety_backup').checked;

  closeRestoreModal();

  const wrapper = document.getElementById('backup_console_wrapper');
  const box = document.getElementById('backup_console');
  const spinner = document.getElementById('console_spinner');
  const title = document.getElementById('console_status_title');
  const timeBadge = document.getElementById('console_time_badge');

  wrapper.style.display = 'block';
  box.innerHTML = '';
  spinner.style.display = 'inline-block';
  title.textContent = 'Memulai Pemulihan Sistem...';
  
  secondsElapsed = 0;
  timeBadge.textContent = '0s';
  clearInterval(consoleTimer);
  consoleTimer = setInterval(() => {
    secondsElapsed++;
    timeBadge.textContent = secondsElapsed + 's';
  }, 1000);

  logToConsole('Inisialisasi proses pemulihan dari berkas: ' + filename, '#f59e0b');
  if (withSafety) {
    logToConsole('Membuat cadangan darurat (Safety Backup) otomatis...', '#38bdf8');
  }

  safeFetchJson('api/run_backup.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      action: 'restore',
      filename: filename,
      safety_backup: withSafety ? '1' : '0'
    })
  })
  .then(res => {
    clearInterval(consoleTimer);
    spinner.style.display = 'none';

    if (res.success) {
      title.textContent = 'Pemulihan Sistem Berhasil!';
      logToConsole('SUKSES: ' + res.message, '#4ade80');
      if (res.safety_backup) {
        logToConsole('Safety Backup tersimpan: ' + res.safety_backup, '#cbd5e1');
      }
      alert('Pemulihan Sukses!\n\n' + res.message + '\n\nHalaman akan dimuat ulang untuk memperbarui sistem.');
      setTimeout(() => { window.location.reload(); }, 1500);
    } else {
      title.textContent = 'Gagal Memulihkan Sistem';
      logToConsole('ERROR: ' + res.message, '#f87171');
      alert('Gagal memulihkan sistem:\n' + res.message);
    }
  })
  .catch(err => {
    clearInterval(consoleTimer);
    spinner.style.display = 'none';
    title.textContent = 'Kesalahan Saat Pemulihan';
    logToConsole('ERROR: ' + err.message, '#f87171');
    alert('Terjadi kesalahan fatal:\n' + err.message);
  });
}

// Upload Backup File Handling
function updateSelectedFileName(input) {
  const label = document.getElementById('upload_file_label');
  const actionArea = document.getElementById('upload_action_area');
  if (input.files && input.files[0]) {
    label.textContent = 'Berkas dipilih: ' + input.files[0].name + ' (' + (input.files[0].size / 1024 / 1024).toFixed(2) + ' MB)';
    actionArea.style.display = 'block';
  } else {
    label.textContent = 'Pilih Berkas Cadangan (.zip / .sql.gz / .sql)';
    actionArea.style.display = 'none';
  }
}

function handleBackupUpload(e) {
  e.preventDefault();
  const input = document.getElementById('backup_file_input');
  if (!input.files || !input.files[0]) {
    alert('Silakan pilih berkas cadangan terlebih dahulu.');
    return;
  }

  const formData = new FormData();
  formData.append('action', 'upload');
  formData.append('backup_file', input.files[0]);

  const btn = document.getElementById('btn_submit_upload');
  btn.disabled = true;
  btn.innerHTML = 'Mengunggah berkas...';

  logToConsole('Mengunggah berkas cadangan ke server...', '#38bdf8');

  fetch('api/run_backup.php', {
    method: 'POST',
    body: formData
  })
  .then(res => res.json())
  .then(data => {
    btn.disabled = false;
    btn.innerHTML = 'Unggah Berkas ke Server';

    if (data.success) {
      logToConsole('SUKSES: ' + data.message, '#4ade80');
      alert(data.message);
      window.location.hash = '#history';
      window.location.reload();
    } else {
      logToConsole('GAGAL: ' + data.message, '#f87171');
      alert('Gagal mengunggah: ' + data.message);
    }
  })
  .catch(err => {
    btn.disabled = false;
    btn.innerHTML = 'Unggah Berkas ke Server';
    alert('Terjadi kesalahan unggah: ' + err.message);
  });
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
