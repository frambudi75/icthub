<?php
/**
 * Dashboard & Pusat Kendali Operasional
 * IASS SBU ICT KNO
 *
 * Pemisahan Antarmuka:
 * - Teknisi Lapangan (User): Fokus operasional hari ini, shift aktif, logbook, dan personal stats.
 * - Administrator & Superadmin: Fokus pengawasan tim, live monitoring lapangan, rekapitulasi, dan analitik PM/SLA.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/redis.php';
require_once __DIR__ . '/includes/auth.php';

if (!is_logged_in()) {
    require __DIR__ . '/login.php';
    exit;
}

$pdo = get_db_connection();
$currentUser = current_user();
$userId = (int)($currentUser['id'] ?? 0);
$isAdmin = has_role(['superadmin', 'admin']);
$isSuperadmin = has_role('superadmin');
$page_title = $isAdmin ? 'Dashboard Eksekutif & Tim' : 'Dashboard Operasional Teknisi';

$curMonth = date('Y-m');
$monthParam = $curMonth . '%';
$todayDate = date('Y-m-d');

// 1. Data Umum: Laporan PM (dengan Redis Cache)
$cachedReports = AppRedis::get('dashboard:reports');
if ($cachedReports !== null && is_array($cachedReports)) {
    $reports = $cachedReports;
} else {
    $stmt = $pdo->query("
        SELECT r.*, s.site_name, s.location_detail, s.region
        FROM pm_reports r
        LEFT JOIN sites s ON r.site_id = s.id
        ORDER BY r.id DESC
    ");
    $reports = $stmt->fetchAll();
    AppRedis::set('dashboard:reports', $reports, 60);
}

// Hitung total PM Indoor & Outdoor
$totalReports = count($reports);
$indoorCount = 0;
$outdoorCount = 0;
foreach ($reports as $r) {
    if ($r['report_type'] === 'indoor') $indoorCount++;
    if ($r['report_type'] === 'outdoor') $outdoorCount++;
}
$siteCount = (int)$pdo->query("SELECT COUNT(*) FROM sites")->fetchColumn();

// 2. Data Khusus Teknisi Lapangan (Non-Admin)
$userActiveShift = null;
$myStats = ['total_my_shifts' => 0, 'total_my_activities' => 0, 'total_my_photos' => 0, 'total_my_pms' => 0];
$myRecentShifts = [];

if (!$isAdmin) {
    // A. Cek apakah teknisi memiliki sesi shift aktif hari ini
    $stmtUserActive = $pdo->prepare("
        SELECT s.*, 
               (SELECT COUNT(*) FROM daily_activities a WHERE a.shift_id = s.id) AS total_activities,
               (SELECT COUNT(*) FROM daily_activity_photos p INNER JOIN daily_activities a ON p.activity_id = a.id WHERE a.shift_id = s.id) AS total_photos
        FROM daily_shifts s
        WHERE s.user_id = ? AND s.shift_date = ? AND s.status = 'active'
        ORDER BY s.id DESC LIMIT 1
    ");
    $stmtUserActive->execute([$userId, $todayDate]);
    $userActiveShift = $stmtUserActive->fetch();

    // B. Statistik personal teknisi bulan ini
    $userNameMatch = '%' . ($currentUser['full_name'] ?: $currentUser['username']) . '%';
    $stmtMyStats = $pdo->prepare("
        SELECT 
            COUNT(DISTINCT s.id) AS total_my_shifts,
            (SELECT COUNT(*) FROM daily_activities a INNER JOIN daily_shifts ds ON a.shift_id = ds.id WHERE ds.user_id = ? AND ds.shift_date LIKE ?) AS total_my_activities,
            (SELECT COUNT(*) FROM daily_activity_photos p INNER JOIN daily_activities a ON p.activity_id = a.id INNER JOIN daily_shifts ds ON a.shift_id = ds.id WHERE ds.user_id = ? AND ds.shift_date LIKE ?) AS total_my_photos,
            (SELECT COUNT(*) FROM pm_reports r WHERE (r.inspector_name LIKE ? OR r.inspector_name = ?) AND r.report_date LIKE ?) AS total_my_pms
        FROM daily_shifts s
        WHERE s.user_id = ? AND s.shift_date LIKE ?
    ");
    $stmtMyStats->execute([
        $userId, $monthParam,
        $userId, $monthParam,
        $userNameMatch, $currentUser['username'] ?? '', $monthParam,
        $userId, $monthParam
    ]);
    $myStats = $stmtMyStats->fetch() ?: [
        'total_my_shifts' => 0, 'total_my_activities' => 0, 'total_my_photos' => 0, 'total_my_pms' => 0
    ];

    // C. Riwayat 5 sesi shift terakhir teknisi ini
    $stmtMyRecent = $pdo->prepare("
        SELECT s.*,
               (SELECT COUNT(*) FROM daily_activities a WHERE a.shift_id = s.id) AS total_activities,
               (SELECT COUNT(*) FROM daily_activity_photos p INNER JOIN daily_activities a ON p.activity_id = a.id WHERE a.shift_id = s.id) AS total_photos
        FROM daily_shifts s
        WHERE s.user_id = ?
        ORDER BY s.shift_date DESC, s.id DESC
        LIMIT 5
    ");
    $stmtMyRecent->execute([$userId]);
    $myRecentShifts = $stmtMyRecent->fetchAll();
}

// 3. Data Khusus Administrator & Superadmin
$liveTeamShifts = [];
$nocStats = ['total_shifts' => 0, 'active_shifts' => 0, 'completed_shifts' => 0, 'total_activities' => 0, 'total_photos' => 0];
$topTechs = [];
$monthlyTrend = [];
$operatorShare = [];
$siteHealth = ['normal' => [], 'warning' => [], 'overdue' => []];

if ($isAdmin) {
    // A. Sesi shift tim yang sedang aktif bertugas di lapangan hari ini
    $stmtLiveShifts = $pdo->prepare("
        SELECT s.*, u.full_name AS user_full_name, u.username,
               (SELECT COUNT(*) FROM daily_activities a WHERE a.shift_id = s.id) AS total_activities,
               (SELECT COUNT(*) FROM daily_activity_photos p INNER JOIN daily_activities a ON p.activity_id = a.id WHERE a.shift_id = s.id) AS total_photos
        FROM daily_shifts s
        LEFT JOIN users u ON s.user_id = u.id
        WHERE s.shift_date = ? AND s.status = 'active'
        ORDER BY s.id DESC
    ");
    $stmtLiveShifts->execute([$todayDate]);
    $liveTeamShifts = $stmtLiveShifts->fetchAll();

    // B. Statistik operasional seluruh tim bulan ini
    $stmtNocMonth = $pdo->prepare("
        SELECT 
            COUNT(DISTINCT s.id) AS total_shifts,
            SUM(CASE WHEN s.status = 'active' THEN 1 ELSE 0 END) AS active_shifts,
            SUM(CASE WHEN s.status = 'completed' THEN 1 ELSE 0 END) AS completed_shifts,
            (SELECT COUNT(*) FROM daily_activities a INNER JOIN daily_shifts ds ON a.shift_id = ds.id WHERE ds.shift_date LIKE ?) AS total_activities,
            (SELECT COUNT(*) FROM daily_activity_photos p INNER JOIN daily_activities a ON p.activity_id = a.id INNER JOIN daily_shifts ds ON a.shift_id = ds.id WHERE ds.shift_date LIKE ?) AS total_photos
        FROM daily_shifts s
        WHERE s.shift_date LIKE ?
    ");
    $stmtNocMonth->execute([$monthParam, $monthParam, $monthParam]);
    $nocStats = $stmtNocMonth->fetch() ?: [
        'total_shifts' => 0, 'active_shifts' => 0, 'completed_shifts' => 0, 'total_activities' => 0, 'total_photos' => 0
    ];

    // C. Leaderboard teknisi aktif bulan ini
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmtLeader = $pdo->prepare("
                SELECT u.id, u.full_name, u.username, u.role,
                       COUNT(DISTINCT s.id) AS shift_count,
                       COUNT(DISTINCT a.id) AS activity_count,
                       COUNT(p.id) AS photo_count
                FROM users u
                LEFT JOIN daily_shifts s ON s.user_id = u.id AND strftime('%Y-%m', s.shift_date) = ?
                LEFT JOIN daily_activities a ON a.shift_id = s.id
                LEFT JOIN daily_activity_photos p ON p.activity_id = a.id
                GROUP BY u.id
                ORDER BY activity_count DESC, shift_count DESC, u.full_name ASC
                LIMIT 5
            ");
        } else {
            $stmtLeader = $pdo->prepare("
                SELECT u.id, u.full_name, u.username, u.role,
                       COUNT(DISTINCT s.id) AS shift_count,
                       COUNT(DISTINCT a.id) AS activity_count,
                       COUNT(p.id) AS photo_count
                FROM users u
                LEFT JOIN daily_shifts s ON s.user_id = u.id AND DATE_FORMAT(s.shift_date, '%Y-%m') = ?
                LEFT JOIN daily_activities a ON a.shift_id = s.id
                LEFT JOIN daily_activity_photos p ON p.activity_id = a.id
                GROUP BY u.id
                ORDER BY activity_count DESC, shift_count DESC, u.full_name ASC
                LIMIT 5
            ");
        }
        $stmtLeader->execute([$curMonth]);
        $topTechs = $stmtLeader->fetchAll();
    } catch (Exception $e) {}

    // D. Tren Pemeliharaan 6 Bulan Terakhir & Porsi Operator
    $indoMonths = ['01'=>'Jan','02'=>'Feb','03'=>'Mar','04'=>'Apr','05'=>'Mei','06'=>'Jun','07'=>'Jul','08'=>'Agu','09'=>'Sep','10'=>'Okt','11'=>'Nov','12'=>'Des'];
    $now = new DateTime();
    for ($i = 5; $i >= 0; $i--) {
        $dt = (clone $now)->modify("-{$i} month");
        $k = $dt->format('Y-m');
        $mNum = $dt->format('m');
        $monthlyTrend[$k] = [
            'key' => $k,
            'label' => ($indoMonths[$mNum] ?? $dt->format('M')) . ' ' . $dt->format('y'),
            'total' => 0, 'indoor' => 0, 'outdoor' => 0
        ];
    }
    foreach ($reports as $r) {
        $rKey = date('Y-m', strtotime($r['report_date']));
        if (isset($monthlyTrend[$rKey])) {
            $monthlyTrend[$rKey]['total']++;
            if ($r['report_type'] === 'indoor') $monthlyTrend[$rKey]['indoor']++;
            if ($r['report_type'] === 'outdoor') $monthlyTrend[$rKey]['outdoor']++;
        }
        $op = !empty($r['operator']) ? strtoupper($r['operator']) : (!empty($r['operator_name']) ? strtoupper($r['operator_name']) : 'TELKOMSEL');
        if ($op === '-') $op = 'UMUM';
        $operatorShare[$op] = ($operatorShare[$op] ?? 0) + 1;
    }
    arsort($operatorShare);
    $maxTrend = 1;
    foreach ($monthlyTrend as $t) {
        if ($t['total'] > $maxTrend) $maxTrend = $t['total'];
    }

    // E. Kepatuhan SLA Site (Days since last PM)
    $allSites = $pdo->query("SELECT id, site_name, location_detail FROM sites ORDER BY site_name ASC")->fetchAll();
    $latestReportPerSite = [];
    $latestReportByName = [];
    foreach ($reports as $r) {
        $sid = intval($r['site_id'] ?? 0);
        if ($sid > 0 && !isset($latestReportPerSite[$sid])) {
            $latestReportPerSite[$sid] = $r['report_date'];
        }
        if (!empty($r['site_name'])) {
            $norm = strtolower(trim($r['site_name']));
            if (!isset($latestReportByName[$norm])) {
                $latestReportByName[$norm] = $r['report_date'];
            }
        }
    }

    $todayTime = time();
    foreach ($allSites as $s) {
        $sid = intval($s['id']);
        $norm = strtolower(trim($s['site_name']));
        $lastDate = $latestReportPerSite[$sid] ?? ($latestReportByName[$norm] ?? null);
        if ($lastDate) {
            $diffDays = max(0, floor(($todayTime - strtotime($lastDate)) / 86400));
            $s['days_ago'] = $diffDays;
            $s['last_date'] = $lastDate;
            if ($diffDays <= 30) {
                $siteHealth['normal'][] = $s;
            } elseif ($diffDays <= 60) {
                $siteHealth['warning'][] = $s;
            } else {
                $siteHealth['overdue'][] = $s;
            }
        } else {
            $s['days_ago'] = 999;
            $s['last_date'] = null;
            $siteHealth['overdue'][] = $s;
        }
    }
}

// 4. Data Intelijen Terpadu (KPI, Vault, Status PM, & Waktu Operasional)
$currentHour = (int)date('H');
$currentShiftTimeSlot = ($currentHour >= 8 && $currentHour < 20) ? 'Shift Pagi (08:00 - 20:00 WIB)' : 'Shift Malam (20:00 - 08:00 WIB)';

// A. KPI Query
$myKpi = null;
$teamKpi = null;
try {
    if (!$isAdmin) {
        $stmtMyKpi = $pdo->prepare("SELECT total_score, grade, status FROM kpi_evaluations WHERE user_id = ? AND period = ? AND status = 'published' LIMIT 1");
        $stmtMyKpi->execute([$userId, (string)date('Y')]);
        $myKpi = $stmtMyKpi->fetch();
    } else {
        $stmtTeamKpi = $pdo->prepare("SELECT AVG(total_score) as avg_score, COUNT(id) as evaluated_count FROM kpi_evaluations WHERE period = ? AND status = 'published'");
        $stmtTeamKpi->execute([(string)date('Y')]);
        $teamKpi = $stmtTeamKpi->fetch();
    }
} catch (\Throwable $eKpi) {}

// B. Brankas Dokumen (Vault) Metrics
$vaultStats = ['doc_count' => 0, 'saved_bytes' => 0, 'saved_pct' => 0];
try {
    $stmtVault = $pdo->query("SELECT COUNT(*) as c, SUM(file_size_raw) as raw_sz, SUM(file_size_compressed) as comp_sz FROM user_documents");
    $vRow = $stmtVault->fetch();
    if ($vRow) {
        $raw = (int)($vRow['raw_sz'] ?? 0);
        $comp = (int)($vRow['comp_sz'] ?? 0);
        $saved = ($raw > $comp) ? ($raw - $comp) : 0;
        $vaultStats['doc_count'] = (int)($vRow['c'] ?? 0);
        $vaultStats['saved_bytes'] = $saved;
        $vaultStats['saved_pct'] = ($raw > 0) ? round(($saved / $raw) * 100, 1) : 0;
    }
} catch (\Throwable $eVault) {}

// C. PM Findings Health Ratio (Normal OK vs Anomali NOK)
$pmOkCount = 0;
$pmNokCount = 0;
require_once __DIR__ . '/includes/checklist_data.php';
foreach ($reports as $r) {
    $findings = get_report_findings_summary($r);
    if (!empty($findings['has_nok'])) {
        $pmNokCount++;
    } else {
        $pmOkCount++;
    }
}
$pmTotalChecked = $pmOkCount + $pmNokCount;
$pmOkPercent = ($pmTotalChecked > 0) ? round(($pmOkCount / $pmTotalChecked) * 100, 1) : 100;

// D. Kapasitas Database
$dbDriver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$dbSizeFormatted = '-';
try {
    if ($dbDriver === 'sqlite') {
        $dbPath = __DIR__ . '/database/apsd.sqlite';
        if (file_exists($dbPath)) {
            $dbSizeFormatted = round(filesize($dbPath) / (1024 * 1024), 2) . ' MB';
        }
    } else {
        $dbSizeBytes = (int)$pdo->query("SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE()")->fetchColumn();
        $dbSizeFormatted = round($dbSizeBytes / (1024 * 1024), 2) . ' MB';
    }
} catch (\Throwable $eDb) {}

// Cek status aset bermasalah / sedang servis untuk alert dashboard
$assetAlertSummary = ['damaged' => 0, 'maintenance' => 0];
try {
    $stmtAssetAlert = $pdo->query("SELECT status, COUNT(*) AS cnt FROM assets WHERE status IN ('damaged', 'maintenance') GROUP BY status");
    if ($stmtAssetAlert) {
        while ($ar = $stmtAssetAlert->fetch(PDO::FETCH_ASSOC)) {
            $assetAlertSummary[$ar['status']] = (int)$ar['cnt'];
        }
    }
} catch (\Throwable $eAssetAlert) {}

include __DIR__ . '/includes/header.php';
?>

<main class="container py-4">

  <?php if (isset($_GET['msg']) && $_GET['msg'] === 'created'): ?>
    <div class="alert alert-success" style="background: var(--status-ok-bg); color: var(--status-ok); border: 1px solid var(--status-ok-border); border-radius: var(--radius-md); padding: 0.85rem 1.15rem; margin-bottom: 1.5rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
      <?= app_icon('check-circle', 18) ?>
      <span>Laporan baru berhasil disimpan! Silakan klik tombol <strong>Cetak / Lihat PDF</strong> untuk mengecek hasil cetak.</span>
    </div>
  <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
    <div class="alert alert-success" style="background: var(--status-ok-bg); color: var(--status-ok); border: 1px solid var(--status-ok-border); border-radius: var(--radius-md); padding: 0.85rem 1.15rem; margin-bottom: 1.5rem; font-weight: 600; display: flex; align-items: center; gap: 8px;">
      <?= app_icon('check-circle', 18) ?>
      <span>Laporan berhasil dihapus.</span>
    </div>
  <?php endif; ?>

  <!-- Live Operational Command Bar (Semua Role) -->
  <div class="live-ops-bar dash-animate-item dash-delay-1">
    <div class="live-ops-left">
      <span class="pulse-radar-dot" title="Sistem Operasional NOC Aktif"></span>
      <span class="live-ops-clock-text" id="live_clock_wib">Memuat Waktu...</span>
      <span class="live-ops-badge badge-shift"><?= htmlspecialchars($currentShiftTimeSlot) ?></span>
      <span class="live-ops-badge badge-db" title="Ukuran database aktif"><?= app_icon('database', 12) ?> DB: <?= htmlspecialchars($dbSizeFormatted) ?></span>
    </div>
    <div class="live-ops-right">
      <?php if ($vaultStats['saved_pct'] > 0): ?>
        <span class="live-ops-stat" title="Efisiensi kompresi gambar brankas"><?= app_icon('zap', 12) ?> Brankas: Hemat <strong><?= $vaultStats['saved_pct'] ?>%</strong></span>
      <?php endif; ?>
      <span class="live-ops-stat"><?= app_icon('shield', 12) ?> SBU ICT KNO Bandara</span>
    </div>
  </div>

  <?php if ($assetAlertSummary['damaged'] > 0 || $assetAlertSummary['maintenance'] > 0): ?>
  <?php
    $hasDamaged = $assetAlertSummary['damaged'] > 0;
    $alertBg = $hasDamaged ? 'rgba(239, 68, 68, 0.08)' : 'rgba(245, 158, 11, 0.08)';
    $alertBorder = $hasDamaged ? 'rgba(239, 68, 68, 0.3)' : 'rgba(245, 158, 11, 0.35)';
    $alertColor = $hasDamaged ? '#dc2626' : '#b45309';
    $alertTarget = $hasDamaged ? 'inventory?status=damaged' : 'inventory?status=maintenance';
  ?>
  <div class="dash-animate-item dash-delay-1" style="background: <?= $alertBg ?>; border: 1px solid <?= $alertBorder ?>; border-radius: var(--radius-md); padding: 0.75rem 1.1rem; margin-bottom: 1.25rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
    <div style="display: flex; align-items: center; gap: 10px; color: <?= $alertColor ?>; font-size: 0.85rem; font-weight: 700;">
      <?= app_icon('alert-triangle', 18, '', $alertColor) ?>
      <span>
        Status Inventaris Aset:
        <?php if ($assetAlertSummary['damaged'] > 0): ?>
          <strong><?= $assetAlertSummary['damaged'] ?> perangkat Rusak / Gangguan</strong>
        <?php endif; ?>
        <?php if ($assetAlertSummary['damaged'] > 0 && $assetAlertSummary['maintenance'] > 0): ?>
          &bull;
        <?php endif; ?>
        <?php if ($assetAlertSummary['maintenance'] > 0): ?>
          <strong><?= $assetAlertSummary['maintenance'] ?> perangkat Sedang Servis</strong>
        <?php endif; ?>
      </span>
    </div>
    <a href="<?= $alertTarget ?>" class="btn btn-sm" style="background: #ffffff; color: <?= $alertColor ?>; border: 1px solid <?= $alertBorder ?>; font-weight: 700; font-size: 0.78rem; padding: 5px 12px; border-radius: 6px; text-decoration: none; white-space: nowrap;">
      Tinjau di Inventaris &rarr;
    </a>
  </div>
  <?php endif; ?>

  <?php if (!$isAdmin): ?>
    <!-- ==================================================================== -->
    <!-- DASHBOARD TEKNISI LAPANGAN (USER BIASA)                              -->
    <!-- ==================================================================== -->

    <!-- Hero Header Teknisi -->
    <div class="hero-header dash-animate-item dash-delay-1" style="background: linear-gradient(135deg, var(--primary) 0%, #005f73 100%); border-radius: var(--radius-lg); padding: 1.5rem 1.75rem; color: #ffffff; margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; box-shadow: var(--shadow-sm);">
      <div>
        <div class="hero-badge" style="display: inline-flex; align-items: center; gap: 6px; background: rgba(255,255,255,0.18); padding: 3px 10px; border-radius: 9999px; font-size: 0.76rem; font-weight: 700; margin-bottom: 0.5rem; letter-spacing: 0.02em;">
          <?= app_icon('user', 13) ?> Teknisi Lapangan NOC KNO &bull; <?= APP_VERSION ?>
        </div>
        <h2 style="font-size: 1.45rem; font-weight: 800; margin: 0 0 0.35rem 0; letter-spacing: -0.02em;">
          Halo, <?= htmlspecialchars($currentUser['full_name'] ?: $currentUser['username']) ?>!
        </h2>
        <p style="font-size: 0.84rem; opacity: 0.92; max-width: 650px; line-height: 1.5; margin: 0;">
          Selamat bertugas. Pantau sesi shift Anda hari ini, catat logbook kegiatan harian, lengkapi checklist Preventive Maintenance, serta kelola dokumen resmi Anda.
        </p>
      </div>
      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="profile" class="btn btn-sm" style="background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.35); color: #ffffff; font-weight: 600; padding: 0.5rem 1rem; display: inline-flex; align-items: center; gap: 6px;">
          <?= app_icon('user', 14) ?>
          <span>Profil Saya</span>
        </a>
      </div>
    </div>

    <!-- Live Shift Card Status Hari Ini -->
    <?php if ($userActiveShift): 
      $sInfo = get_shift_info($userActiveShift['shift_type']);
    ?>
      <div class="dash-shift-card dash-shift-card-active dash-animate-item dash-delay-2">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
          <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 0.4rem;">
              <span class="sla-status-pill sla-normal" style="font-size: 0.75rem; padding: 3px 10px; display: inline-flex; align-items: center; gap: 5px;">
                <?= app_icon('clock', 12) ?> Shift Anda Sedang Berjalan
              </span>
              <span style="font-size: 0.78rem; color: var(--text-subtle);">Dimulai pukul <?= date('H:i', strtotime($userActiveShift['created_at'])) ?> WIB</span>
            </div>
            <h3 style="font-size: 1.25rem; font-weight: 800; color: var(--text-main); margin: 0 0 0.4rem 0; display: flex; align-items: center; gap: 8px;">
              <?= render_shift_badge($userActiveShift['shift_type'], true, $sInfo['time']) ?>
            </h3>
            <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0;">
              Tercatat <strong><?= (int)$userActiveShift['total_activities'] ?> kegiatan</strong> dan <strong><?= (int)$userActiveShift['total_photos'] ?> foto dokumentasi</strong> pada sesi shift ini.
            </p>
          </div>

          <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <a href="daily_activity?shift_id=<?= (int)$userActiveShift['id'] ?>" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; padding: 0.55rem 1.25rem;">
              <?= app_icon('plus', 14) ?>
              <span>+ Catat Kegiatan Sekarang</span>
            </a>
            <a href="print_shift?shift_id=<?= (int)$userActiveShift['id'] ?>" target="_blank" class="btn btn-secondary" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; padding: 0.55rem 1rem;">
              <?= app_icon('file-text', 14) ?>
              <span>Format Cetak PDF</span>
            </a>
          </div>
        </div>
      </div>
    <?php else: ?>
      <div class="dash-shift-card dash-shift-card-empty dash-animate-item dash-delay-2">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
          <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 0.4rem;">
              <span class="sla-status-pill sla-warning" style="font-size: 0.75rem; padding: 3px 10px; display: inline-flex; align-items: center; gap: 5px;">
                <?= app_icon('alert-triangle', 12) ?> Belum Ada Sesi Shift Aktif Hari Ini
              </span>
              <span style="font-size: 0.78rem; color: var(--text-subtle);"><?= date('d F Y') ?></span>
            </div>
            <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0 0 0.35rem 0;">
              Siap Memulai Pekerjaan Shift Anda Hari Ini?
            </h3>
            <p style="font-size: 0.82rem; color: var(--text-subtle); margin: 0;">
              Buka sesi shift kerja baru untuk mulai mencatat logbook operasional NOC dan mengunggah dokumentasi visual lapangan.
            </p>
          </div>

          <div>
            <a href="daily_activity" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 8px; font-weight: 700; padding: 0.6rem 1.4rem; box-shadow: 0 4px 12px rgba(0, 128, 128, 0.25);">
              <?= app_icon('clock', 16) ?>
              <span>Buka Sesi Shift Hari Ini &rarr;</span>
            </a>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <!-- Pusat Modul Cepat Teknisi (6 Cards Command Hub) -->
    <div class="dash-hub-grid dash-animate-item dash-delay-2">
      <!-- 1. Daily Activity -->
      <a href="daily_activity" class="dash-hub-card" style="--hub-accent: var(--primary); --hub-accent-rgb: 0, 128, 128; --hub-icon-bg: var(--primary-subtle);">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('clock', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Daily Activity NOC</h3>
            <span class="dash-hub-subtitle">Logbook Shift Kerja</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pencatatan kegiatan rutin, serah terima shift (handover), dan dokumentasi visual foto lapangan multi-upload.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">LOGBOOK SHIFT</span>
          <span class="dash-hub-action">Buka Logbook &rarr;</span>
        </div>
      </a>

      <!-- 2. Checklist PM Indoor -->
      <a href="form_indoor" class="dash-hub-card" style="--hub-accent: #0284c7; --hub-accent-rgb: 2, 132, 199; --hub-icon-bg: #e0f2fe;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('building', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Checklist PM Indoor</h3>
            <span class="dash-hub-subtitle">Shelter IBC Telkomsel</span>
          </div>
        </div>
        <p class="dash-hub-desc">Inspeksi komprehensif 7 Halaman standar shelter: tegangan AC/DC, suhu, catu daya, dan baterai cadangan.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">7 HALAMAN</span>
          <span class="dash-hub-action">Mulai PM &rarr;</span>
        </div>
      </a>

      <!-- 3. Checklist PM Outdoor -->
      <a href="form_outdoor" class="dash-hub-card" style="--hub-accent: #16a34a; --hub-accent-rgb: 22, 163, 74; --hub-icon-bg: #dcfce7;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('tower', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Checklist PM Outdoor</h3>
            <span class="dash-hub-subtitle">Pole PJU &amp; Tower Site</span>
          </div>
        </div>
        <p class="dash-hub-desc">Inspeksi 13 Halaman tiang PJU & shelter outdoor: struktur fisik, grounding, KWH PLN, dan 6 foto per halaman.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">13 HALAMAN</span>
          <span class="dash-hub-action">Mulai PM &rarr;</span>
        </div>
      </a>

      <!-- 4. Rapor Kinerja & KPI Saya -->
      <a href="kpi" class="dash-hub-card" style="--hub-accent: #7c3aed; --hub-accent-rgb: 124, 58, 237; --hub-icon-bg: #ede9fe;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('award', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Rapor Kinerja &amp; KPI</h3>
            <span class="dash-hub-subtitle">Evaluasi Performa</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pantau capaian skor KPI tahunan Anda, transparansi bobot penilaian, riwayat evaluasi, dan rekomendasi supervisor.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge"><?= !empty($myKpi) ? 'SKOR: ' . $myKpi['total_score'] . ' (' . $myKpi['grade'] . ')' : 'KPI ' . date('Y') ?></span>
          <span class="dash-hub-action">Lihat Rapor &rarr;</span>
        </div>
      </a>

      <!-- 5. Brankas Dokumen (Vault) -->
      <a href="documents" class="dash-hub-card" style="--hub-accent: #d97706; --hub-accent-rgb: 217, 119, 6; --hub-icon-bg: #fef3c7;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('folder', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Brankas Dokumen</h3>
            <span class="dash-hub-subtitle">Vault &amp; Berkas Resmi</span>
          </div>
        </div>
        <p class="dash-hub-desc">Arsip aman sertifikat kompetensi, surat tugas, SOP, berkas resmi terkompresi otomatis dan bebas batas penyimpanan.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge"><?= (int)$vaultStats['doc_count'] ?> DOKUMEN</span>
          <span class="dash-hub-action">Buka Brankas &rarr;</span>
        </div>
      </a>

      <!-- 6. Arsip & Riwayat PM -->
      <a href="reports" class="dash-hub-card" style="--hub-accent: #0f766e; --hub-accent-rgb: 15, 118, 110; --hub-icon-bg: #ccfbf1;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('clipboard-list', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Riwayat Checklist PM</h3>
            <span class="dash-hub-subtitle">Arsip Laporan Saya</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pencarian dan peninjauan riwayat formulir checklist PM yang telah diselesaikan beserta unduh cetak format PDF resmi.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">ARSIP PM</span>
          <span class="dash-hub-action">Lihat Arsip &rarr;</span>
        </div>
      </a>
    </div>

    <!-- Statistik Kontribusi Pribadi Teknisi Bulan Ini -->
    <div class="dash-animate-item dash-delay-3" style="margin-bottom: 1.5rem;">
      <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem;">
        <h4 style="font-size: 0.95rem; font-weight: 800; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 6px;">
          <?= app_icon('activity', 16, 'text-primary') ?>
          <span>Capaian Kinerja Saya Bulan Ini (<?= date('F Y') ?>)</span>
        </h4>
        <span style="font-size: 0.75rem; color: var(--text-subtle);">Data terverifikasi otomatis sistem</span>
      </div>

      <div class="form-grid" style="margin-bottom: 0;">
        <div class="card stat-filter-card" style="margin-bottom: 0;">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Sesi Shift Saya</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: var(--primary); margin-top: 0.2rem;"><?= (int)$myStats['total_my_shifts'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: var(--primary-subtle); color: var(--primary);">
              <?= app_icon('clock', 22) ?>
            </div>
          </div>
        </div>

        <div class="card stat-filter-card" style="margin-bottom: 0;">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Kegiatan Tercatat</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #0284c7; margin-top: 0.2rem;"><?= (int)$myStats['total_my_activities'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #e0f2fe; color: #0284c7;">
              <?= app_icon('file-text', 22) ?>
            </div>
          </div>
        </div>

        <div class="card stat-filter-card" style="margin-bottom: 0;">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Foto Dokumentasi</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #16a34a; margin-top: 0.2rem;"><?= (int)$myStats['total_my_photos'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #dcfce7; color: #16a34a;">
              <?= app_icon('camera', 22) ?>
            </div>
          </div>
        </div>

        <div class="card stat-filter-card" style="margin-bottom: 0;">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Inspeksi PM Saya</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #6b21a8; margin-top: 0.2rem;"><?= (int)$myStats['total_my_pms'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #f3e8ff; color: #6b21a8;">
              <?= app_icon('clipboard-list', 22) ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Riwayat Sesi Shift Terakhir Saya -->
    <div class="card mb-4 dash-animate-item dash-delay-4" style="background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); overflow: hidden;">
      <div class="card-header" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 1rem 1.25rem; background: var(--bg-alt); border-bottom: 1px solid var(--border);">
        <div>
          <h4 style="font-size: 1.05rem; font-weight: 800; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 6px;">
            <?= app_icon('clock', 16, 'text-primary') ?>
            <span>Riwayat Sesi Shift Terakhir Saya</span>
          </h4>
          <span style="font-size: 0.75rem; color: var(--text-subtle);">Catatan 5 sesi shift terakhir yang Anda ikuti</span>
        </div>
        <a href="daily_activity" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 4px;">
          <?= app_icon('plus', 12) ?>
          <span>Buka Daily Activity</span>
        </a>
      </div>

      <?php if (empty($myRecentShifts)): ?>
        <div style="text-align: center; padding: 2.5rem 1rem; color: var(--text-subtle);">
          <div style="margin-bottom: 0.5rem;"><?= app_icon('document', 36) ?></div>
          <p style="margin: 0; font-size: 0.85rem;">Anda belum memiliki riwayat sesi shift. Silakan buka sesi shift pertama Anda!</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table mb-0" style="width: 100%; border-collapse: collapse;">
            <thead>
              <tr style="background: var(--bg-alt); font-size: 0.78rem; font-weight: 800; color: var(--text-subtle); text-transform: uppercase;">
                <th style="padding: 0.75rem 1rem; width: 40px; text-align: center;">No</th>
                <th style="padding: 0.75rem 1rem;">Tanggal &amp; Waktu</th>
                <th style="padding: 0.75rem 1rem;">Jenis Shift</th>
                <th style="padding: 0.75rem 1rem; text-align: center;">Kegiatan</th>
                <th style="padding: 0.75rem 1rem; text-align: center;">Foto</th>
                <th style="padding: 0.75rem 1rem; text-align: center;">Status</th>
                <th style="padding: 0.75rem 1rem; text-align: right; width: 170px;">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <?php $no = 1; foreach ($myRecentShifts as $ms): 
                $sInfo = get_shift_info($ms['shift_type']);
              ?>
                <tr style="border-top: 1px solid var(--border); font-size: 0.84rem;">
                  <td style="padding: 0.85rem 1rem; text-align: center; color: var(--text-subtle); font-weight: 700;">
                    <?= $no++ ?>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <div style="font-weight: 700; color: var(--text-main);">
                      <?= date('d M Y', strtotime($ms['shift_date'])) ?>
                    </div>
                    <div style="font-size: 0.72rem; color: var(--text-subtle); margin-top: 2px;">
                      Dibuat: <?= date('H:i', strtotime($ms['created_at'])) ?> WIB
                    </div>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <?= render_shift_badge($ms['shift_type'], true, $sInfo['time']) ?>
                  </td>
                  <td style="padding: 0.85rem 1rem; text-align: center;">
                    <span style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 9999px; background: var(--primary-subtle); color: var(--primary); font-weight: 700; font-size: 0.78rem;">
                      <?= app_icon('activity', 12) ?> <?= (int)$ms['total_activities'] ?>
                    </span>
                  </td>
                  <td style="padding: 0.85rem 1rem; text-align: center;">
                    <span style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 9999px; background: #e0f2fe; color: #0284c7; font-weight: 700; font-size: 0.78rem;">
                      <?= app_icon('camera', 12) ?> <?= (int)$ms['total_photos'] ?>
                    </span>
                  </td>
                  <td style="padding: 0.85rem 1rem; text-align: center;">
                    <?php if ($ms['status'] === 'completed'): ?>
                      <span class="sla-status-pill sla-normal" style="font-size: 0.72rem; display: inline-flex; align-items: center; gap: 4px;">
                        <?= app_icon('check', 11) ?> Selesai
                      </span>
                    <?php else: ?>
                      <span class="sla-status-pill sla-warning" style="font-size: 0.72rem; display: inline-flex; align-items: center; gap: 4px;">
                        <?= app_icon('clock', 11) ?> Aktif
                      </span>
                    <?php endif; ?>
                  </td>
                  <td style="padding: 0.85rem 1rem; text-align: right;">
                    <div style="display: inline-flex; align-items: center; gap: 5px; justify-content: flex-end;">
                      <a href="daily_activity?shift_id=<?= (int)$ms['id'] ?>" class="btn btn-sm btn-primary-soft" style="padding: 0.3rem 0.65rem; font-size: 0.76rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">
                        <?= app_icon('eye', 13) ?>
                        <span>Buka</span>
                      </a>
                      <a href="print_shift?shift_id=<?= (int)$ms['id'] ?>" target="_blank" class="btn btn-sm btn-secondary" style="padding: 0.3rem 0.65rem; font-size: 0.76rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">
                        <?= app_icon('file-text', 13) ?>
                        <span>PDF</span>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

  <?php else: ?>
    <!-- ==================================================================== -->
    <!-- DASHBOARD EKSEKUTIF UNTUK SUPERADMIN & ADMIN                         -->
    <!-- ==================================================================== -->

    <!-- Hero Header Eksekutif -->
    <div class="hero-header dash-animate-item dash-delay-1" style="background: linear-gradient(135deg, var(--primary) 0%, #005f73 100%); border-radius: var(--radius-lg); padding: 1.5rem 1.75rem; color: #ffffff; margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; box-shadow: var(--shadow-sm);">
      <div>
        <div class="hero-badge" style="display: inline-flex; align-items: center; gap: 6px; background: rgba(255,255,255,0.18); padding: 3px 10px; border-radius: 9999px; font-size: 0.76rem; font-weight: 700; margin-bottom: 0.5rem; letter-spacing: 0.02em;">
          <?= app_icon('shield', 13) ?> Pusat Kendali Eksekutif NOC &bull; <?= APP_VERSION ?>
        </div>
        <h2 style="font-size: 1.45rem; font-weight: 800; margin: 0 0 0.35rem 0; letter-spacing: -0.02em;">
          Monitoring Operasional &amp; Preventive Maintenance
        </h2>
        <p style="font-size: 0.84rem; opacity: 0.92; max-width: 650px; line-height: 1.5; margin: 0;">
          Pengawasan terpusat aktivitas seluruh shift teknisi, kepatuhan jadwal pemeliharaan berkala, rekapitulasi dokumen resmi, dan audit sistem SBU ICT KNO.
        </p>
      </div>
      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="daily_reports" class="btn btn-sm" style="background: #ffffff; color: var(--primary); font-weight: 700; padding: 0.5rem 1rem; display: inline-flex; align-items: center; gap: 6px;">
          <?= app_icon('document', 14) ?>
          <span>Pusat Rekapitulasi NOC</span>
        </a>
        <a href="reports" class="btn btn-sm" style="background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.35); color: #ffffff; font-weight: 600; padding: 0.5rem 1rem; display: inline-flex; align-items: center; gap: 6px;">
          <?= app_icon('clipboard-list', 14) ?>
          <span>Arsip Lengkap PM</span>
        </a>
      </div>
    </div>

    <!-- Live Shifts Monitoring: Teknisi Yang Sedang Bertugas Hari Ini -->
    <div class="card mb-4 dash-animate-item dash-delay-2" style="background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); overflow: hidden;">
      <div class="card-header" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 0.9rem 1.25rem; background: var(--bg-alt); border-bottom: 1px solid var(--border);">
        <div style="display: flex; align-items: center; gap: 8px;">
          <span style="width: 8px; height: 8px; border-radius: 50%; background: #16a34a; display: inline-block;"></span>
          <h4 style="font-size: 0.95rem; font-weight: 800; color: var(--text-main); margin: 0;">
            Live Monitoring: Sesi Shift Aktif di Lapangan Hari Ini (<?= count($liveTeamShifts) ?> Shift)
          </h4>
        </div>
        <span style="font-size: 0.74rem; color: var(--text-subtle);"><?= date('d F Y') ?></span>
      </div>

      <?php if (empty($liveTeamShifts)): ?>
        <div style="padding: 1.25rem; text-align: center; color: var(--text-subtle); font-size: 0.82rem;">
          <?= app_icon('info', 16) ?> Saat ini belum ada sesi shift yang tercatat sedang berjalan untuk hari ini (<?= date('d M Y') ?>).
        </div>
      <?php else: ?>
        <div>
          <?php foreach ($liveTeamShifts as $ls): 
            $sInfo = get_shift_info($ls['shift_type']);
            $techName = $ls['technician_name'] ?: ($ls['user_full_name'] ?: $ls['username']);
          ?>
            <div class="dash-live-shift-row">
              <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                <div style="width: 38px; height: 38px; border-radius: 50%; background: var(--primary-subtle); color: var(--primary); font-weight: 700; font-size: 0.82rem; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                  <?= strtoupper(substr($techName, 0, 2)) ?>
                </div>
                <div>
                  <div style="font-weight: 800; color: var(--text-main); font-size: 0.88rem;">
                    <?= htmlspecialchars($techName) ?>
                  </div>
                  <div style="display: flex; align-items: center; gap: 6px; margin-top: 2px;">
                    <?= render_shift_badge($ls['shift_type']) ?>
                    <span style="font-size: 0.72rem; color: var(--text-subtle);">Mulai: <?= date('H:i', strtotime($ls['created_at'])) ?> WIB</span>
                  </div>
                </div>
              </div>

              <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
                <div style="display: flex; gap: 8px;">
                  <span style="font-size: 0.76rem; font-weight: 700; background: var(--primary-subtle); color: var(--primary); padding: 3px 8px; border-radius: 9999px;">
                    <?= (int)$ls['total_activities'] ?> Kegiatan
                  </span>
                  <span style="font-size: 0.76rem; font-weight: 700; background: #e0f2fe; color: #0284c7; padding: 3px 8px; border-radius: 9999px;">
                    <?= (int)$ls['total_photos'] ?> Foto
                  </span>
                </div>
                <a href="daily_activity?shift_id=<?= (int)$ls['id'] ?>" class="btn btn-sm btn-primary-soft" style="display: inline-flex; align-items: center; gap: 5px; font-weight: 700; font-size: 0.76rem; padding: 0.35rem 0.85rem;">
                  <?= app_icon('eye', 13) ?>
                  <span>Pantau Logbook Live</span>
                </a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Pusat Modul Terpadu Eksekutif (Command Hub - 8 Modul) -->
    <div class="dash-hub-grid dash-animate-item dash-delay-3" style="margin-bottom: 1.5rem;">
      <!-- Modul 1: Rekap & Laporan NOC -->
      <a href="daily_reports" class="dash-hub-card" style="--hub-accent: #0284c7; --hub-accent-rgb: 2, 132, 199; --hub-icon-bg: #e0f2fe;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('document', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Rekap &amp; Laporan NOC</h3>
            <span class="dash-hub-subtitle">Laporan Operasional Tim</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pusat monitoring seluruh laporan harian shift, serah terima kerja, dan rekapitulasi logbook bulanan gabungan seluruh teknisi.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">REKAP TIM</span>
          <span class="dash-hub-action">Buka Laporan &rarr;</span>
        </div>
      </a>

      <!-- Modul 2: Penilaian Kinerja & KPI Tim -->
      <a href="kpi" class="dash-hub-card" style="--hub-accent: #7c3aed; --hub-accent-rgb: 124, 58, 237; --hub-icon-bg: #ede9fe;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('award', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Penilaian Kinerja KPI</h3>
            <span class="dash-hub-subtitle">Rapor &amp; Evaluasi Kinerja</span>
          </div>
        </div>
        <p class="dash-hub-desc">Evaluasi performa berkala teknisi lapangan, formula bobot standar KPI, input skor, dan cetak rapor prestasi tahunan.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge"><?= !empty($teamKpi['avg_score']) ? 'SKOR: ' . round($teamKpi['avg_score'], 1) : 'KPI ' . date('Y') ?></span>
          <span class="dash-hub-action">Kelola KPI &rarr;</span>
        </div>
      </a>

      <!-- Modul 3: Statistik & Analitik PM -->
      <a href="statistics" class="dash-hub-card" style="--hub-accent: #0d9488; --hub-accent-rgb: 13, 148, 136; --hub-icon-bg: #ccfbf1;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('activity', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Statistik &amp; Analitik PM</h3>
            <span class="dash-hub-subtitle">Grafik &amp; Analisis Siklus</span>
          </div>
        </div>
        <p class="dash-hub-desc">Visualisasi grafik tren inspeksi bulanan, pangsa pasar operator seluler (Telkomsel/Indosat/XL), dan kepatuhan siklus SLA site.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">ANALITIK</span>
          <span class="dash-hub-action">Lihat Analitik &rarr;</span>
        </div>
      </a>

      <!-- Modul 4: Brankas Dokumen (Vault) -->
      <a href="documents" class="dash-hub-card" style="--hub-accent: #d97706; --hub-accent-rgb: 217, 119, 6; --hub-icon-bg: #fef3c7;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('folder', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Brankas Dokumen</h3>
            <span class="dash-hub-subtitle">Vault &amp; Berkas Resmi</span>
          </div>
        </div>
        <p class="dash-hub-desc">Penyimpanan cloud dokumen, sertifikat, berkas resmi terkompresi otomatis lossless/WebP dengan efisiensi storage terukur.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge"><?= (int)$vaultStats['doc_count'] ?> DOKUMEN</span>
          <span class="dash-hub-action">Buka Brankas &rarr;</span>
        </div>
      </a>

      <!-- Modul 5: Checklist PM Lapangan -->
      <a href="reports" class="dash-hub-card" style="--hub-accent: #059669; --hub-accent-rgb: 5, 150, 105; --hub-icon-bg: #d1fae5;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('clipboard-list', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Checklist PM Lapangan</h3>
            <span class="dash-hub-subtitle">Indoor &amp; Outdoor Inspection</span>
          </div>
        </div>
        <p class="dash-hub-desc">Akses formulir inspeksi shelter Indoor (7 Hal) dan tower Outdoor (13 Hal), validasi multi-foto, serta manajemen arsip.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">CHECKLIST PM</span>
          <span class="dash-hub-action">Buka Arsip &rarr;</span>
        </div>
      </a>

      <!-- Modul 6: Auto-Optimise Sistem -->
      <a href="system_optimize" class="dash-hub-card" style="--hub-accent: #2563eb; --hub-accent-rgb: 37, 99, 235; --hub-icon-bg: #dbeafe;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('zap', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Auto-Optimise Sistem</h3>
            <span class="dash-hub-subtitle">Perawatan &amp; Resource Saver</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pembersihan berkas temporary, optimasi tabel database, serta auto-kompresi media dokumentasi demi performa maksimal server.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">OPTIMASI</span>
          <span class="dash-hub-action">Jalankan &rarr;</span>
        </div>
      </a>

      <!-- Modul 7: Cadangan Sistem & Backup -->
      <a href="backup" class="dash-hub-card" style="--hub-accent: #4f46e5; --hub-accent-rgb: 79, 70, 229; --hub-icon-bg: #e0e7ff;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('database', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Cadangan &amp; Backup</h3>
            <span class="dash-hub-subtitle">Database &amp; Snapshot Data</span>
          </div>
        </div>
        <p class="dash-hub-desc">Pencadangan database terenkripsi, unduh cadangan ZIP berkala, serta utilitas pemulihan darurat untuk Disaster Recovery Plan.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">BACKUP SISTEM</span>
          <span class="dash-hub-action">Kelola Backup &rarr;</span>
        </div>
      </a>

      <!-- Modul 8: Audit Log Keamanan -->
      <a href="audit_log" class="dash-hub-card" style="--hub-accent: #dc2626; --hub-accent-rgb: 220, 38, 38; --hub-icon-bg: #fee2e2;">
        <div class="dash-hub-header">
          <div class="dash-hub-icon-wrapper">
            <?= app_icon('shield', 22) ?>
          </div>
          <div>
            <h3 class="dash-hub-title">Audit Log Keamanan</h3>
            <span class="dash-hub-subtitle">Security &amp; Activity Tracking</span>
          </div>
        </div>
        <p class="dash-hub-desc">Rekam jejak setiap perubahan data penting, otentikasi login pengguna, pencetakan berkas resmi, dan log keamanan terpusat.</p>
        <div class="dash-hub-footer">
          <span class="dash-hub-badge">AUDIT LOG</span>
          <span class="dash-hub-action">Lihat Log &rarr;</span>
        </div>
      </a>
    </div>

    <!-- PM Health Ratio & Operational Summary -->
    <div class="dash-animate-item dash-delay-4" style="margin-bottom: 1.5rem;">
      <!-- Health Ratio Card -->
      <div class="health-ratio-card">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 0.75rem;">
          <div>
            <h4 style="font-size: 0.95rem; font-weight: 800; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 6px;">
              <?= app_icon('shield', 16, 'text-primary') ?>
              <span>Kesehatan Operasional Preventive Maintenance (PM Health Ratio)</span>
            </h4>
            <span style="font-size: 0.74rem; color: var(--text-subtle);">Tingkat kepatuhan temuan anomali seluruh formulir checklist yang tercatat</span>
          </div>
          <div style="font-size: 0.82rem; font-weight: 800; color: var(--primary);">
            <?= $pmOkPercent ?>% Normal (Bebas Anomali)
          </div>
        </div>
        <div class="health-ratio-track" title="<?= $pmOkCount ?> Normal, <?= $pmNokCount ?> Ada Temuan Anomali">
          <div class="health-ratio-fill" style="width: <?= $pmOkPercent ?>%; background: #16a34a;"></div>
          <div class="health-ratio-fill" style="width: <?= 100 - $pmOkPercent ?>%; background: #dc2626;"></div>
        </div>
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 0.6rem; font-size: 0.74rem; color: var(--text-subtle);">
          <div style="display: flex; gap: 14px;">
            <span style="display: inline-flex; align-items: center; gap: 5px;">
              <span style="width: 8px; height: 8px; border-radius: 50%; background: #16a34a; display: inline-block;"></span>
              <strong><?= $pmOkCount ?></strong> Normal / OK
            </span>
            <span style="display: inline-flex; align-items: center; gap: 5px;">
              <span style="width: 8px; height: 8px; border-radius: 50%; background: #dc2626; display: inline-block;"></span>
              <strong><?= $pmNokCount ?></strong> Temuan Anomali (NOK)
            </span>
          </div>
          <span>Total Diperiksa: <strong><?= $pmTotalChecked ?></strong> checklist laporan</span>
        </div>
      </div>

      <!-- Summary Stats Grid (4 Cards) -->
      <div class="form-grid" style="margin-bottom: 0;">
        <a href="daily_reports?tab=shifts" class="card stat-filter-card" style="margin-bottom: 0; text-decoration: none; color: inherit;" title="Total sesi shift seluruh tim bulan ini">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Sesi Shift Tim (Bln Ini)</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: var(--primary); margin-top: 0.2rem;"><?= (int)$nocStats['total_shifts'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: var(--primary-subtle); color: var(--primary);">
              <?= app_icon('clock', 22) ?>
            </div>
          </div>
        </a>

        <a href="daily_reports?tab=monthly" class="card stat-filter-card" style="margin-bottom: 0; text-decoration: none; color: inherit;" title="Total kegiatan logbook dicatat seluruh tim bulan ini">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Kegiatan NOC Tim</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #0284c7; margin-top: 0.2rem;"><?= (int)$nocStats['total_activities'] ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #e0f2fe; color: #0284c7;">
              <?= app_icon('file-text', 22) ?>
            </div>
          </div>
        </a>

        <a href="reports" class="card stat-filter-card" style="margin-bottom: 0; text-decoration: none; color: inherit;" title="Total laporan preventive maintenance tersimpan">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Total Laporan PM</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #16a34a; margin-top: 0.2rem;"><?= $totalReports ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #dcfce7; color: #16a34a;">
              <?= app_icon('clipboard-list', 22) ?>
            </div>
          </div>
        </a>

        <a href="sites" class="card stat-filter-card" style="margin-bottom: 0; text-decoration: none; color: inherit;" title="Buka Master Data Site Bandara">
          <div class="card-body" style="display: flex; align-items: center; justify-content: space-between;">
            <div>
              <span style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase;">Master Site Bandara</span>
              <p style="font-size: 1.6rem; font-weight: 800; color: #6b21a8; margin-top: 0.2rem;"><?= $siteCount ?></p>
            </div>
            <div class="stat-icon-wrapper" style="background: #f3e8ff; color: #6b21a8;">
              <?= app_icon('map-pin', 22) ?>
            </div>
          </div>
        </a>
      </div>
    </div>

    <!-- Executive Dashboard Analytics & Site PM SLA Section -->
    <div class="analytics-grid dash-animate-item dash-delay-5">
      <!-- Card 1: Monthly PM Trend & Operator Breakdown -->
      <div class="card" style="margin-bottom: 0;">
        <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
          <div>
            <h4 style="font-size: 0.95rem; font-weight: 700; margin: 0; color: var(--text-main);">Tren Pemeliharaan (6 Bulan Terakhir)</h4>
            <span style="font-size: 0.72rem; color: var(--text-subtle);">Distribusi penyelesaian inspeksi per bulan</span>
          </div>
          <span style="font-size: 0.75rem; font-weight: 700; color: var(--primary);">Total: <?= $totalReports ?></span>
        </div>
        <div class="card-body">
          <div class="chart-bar-container">
            <?php foreach ($monthlyTrend as $t): ?>
              <?php 
                $heightPct = $maxTrend > 0 ? max(8, round(($t['total'] / $maxTrend) * 95)) : 8;
              ?>
              <div class="chart-bar-col" title="<?= htmlspecialchars($t['label']) ?>: <?= $t['total'] ?> laporan (<?= $t['indoor'] ?> indoor, <?= $t['outdoor'] ?> outdoor)">
                <span class="chart-bar-count"><?= $t['total'] ?></span>
                <div class="chart-bar-pill" style="height: <?= $heightPct ?>px;"></div>
                <span class="chart-bar-label"><?= htmlspecialchars($t['label']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>

          <div style="border-top: 1px solid var(--border); padding-top: 0.75rem; margin-top: 0.5rem;">
            <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; margin-bottom: 0.4rem;">Porsi Operator Seluler / Tenant</div>
            <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
              <?php if (!empty($operatorShare)): ?>
                <?php foreach (array_slice($operatorShare, 0, 5, true) as $opName => $opCnt): ?>
                  <div class="operator-share-badge">
                    <span><?= app_icon('building', 12) ?></span>
                    <span><?= htmlspecialchars($opName) ?>:</span>
                    <strong style="color: var(--primary);"><?= $opCnt ?></strong>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <span style="font-size: 0.75rem; color: var(--text-subtle);">Belum ada data operator.</span>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Card 2: Site PM Health & SLA Status -->
      <div class="card" style="margin-bottom: 0;">
        <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
          <div>
            <h4 style="font-size: 0.95rem; font-weight: 700; margin: 0; color: var(--text-main);">Kepatuhan Siklus PM Site (SLA)</h4>
            <span style="font-size: 0.72rem; color: var(--text-subtle);">Status jadwal pemeriksaan rutin tiang &amp; shelter</span>
          </div>
          <?php if (has_role('superadmin')): ?>
          <a href="sites" class="btn btn-sm btn-secondary" style="font-size: 0.72rem; padding: 0.2rem 0.5rem;">Lihat Semua Site</a>
          <?php endif; ?>
        </div>
        <div class="card-body">
          <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.85rem;">
            <div class="sla-status-pill sla-normal" title="Site telah diperiksa dalam 30 hari terakhir">
              <span>✓</span> <?= count($siteHealth['normal']) ?> Site Aman (&lt;30 hr)
            </div>
            <div class="sla-status-pill sla-warning" title="Site perlu dijadwalkan inspeksi baru">
              <span>⚠️</span> <?= count($siteHealth['warning']) ?> Perlu Jadwal (30-60 hr)
            </div>
            <div class="sla-status-pill sla-overdue" title="Site telah lewat batas waktu rutin inspeksi">
              <span>🔴</span> <?= count($siteHealth['overdue']) ?> Jatuh Tempo (&gt;60 hr)
            </div>
          </div>

          <div>
            <div style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; margin-bottom: 0.4rem;">Site Perlu Perhatian / Kunjungan Segera</div>
            <div style="display: flex; flex-direction: column; gap: 0.4rem;">
              <?php 
                $prioritySites = array_merge($siteHealth['overdue'], $siteHealth['warning']);
                $prioritySites = array_slice($prioritySites, 0, 3);
              ?>
              <?php if (!empty($prioritySites)): ?>
                <?php foreach ($prioritySites as $ps): ?>
                  <div style="display: flex; justify-content: space-between; align-items: center; padding: 0.45rem 0.65rem; background: var(--bg-alt); border-radius: var(--radius-sm); border: 1px solid var(--border);">
                    <div style="min-width: 0; flex: 1;">
                      <div style="font-size: 0.82rem; font-weight: 700; color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($ps['site_name']) ?></div>
                      <div style="font-size: 0.7rem; color: var(--text-subtle);">
                        <?= $ps['last_date'] ? ('PM Terakhir: ' . date('d M Y', strtotime($ps['last_date'])) . ' (' . $ps['days_ago'] . ' hari lalu)') : 'Belum pernah diinspeksi' ?>
                      </div>
                    </div>
                    <div style="display: flex; gap: 4px; margin-left: 8px;">
                      <a href="form_outdoor" class="btn btn-sm btn-primary" style="font-size: 0.7rem; padding: 0.25rem 0.5rem; text-decoration: none;">+ PM</a>
                    </div>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div style="text-align: center; padding: 1rem; color: var(--text-subtle); font-size: 0.8rem;">
                  ✓ Semua site dalam status aman dan telah dipelihara berkala.
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Leaderboard Partisipasi Anggota Tim Bulan Ini -->
    <div class="card mb-4 dash-animate-item dash-delay-6" style="background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); overflow: hidden;">
      <div class="card-header" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 1rem 1.25rem; background: var(--bg-alt); border-bottom: 1px solid var(--border);">
        <div>
          <h4 style="font-size: 1.05rem; font-weight: 800; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 6px;">
            <?= app_icon('users', 16, 'text-primary') ?>
            <span>Partisipasi Anggota Tim NOC Teraktif (<?= date('F Y') ?>)</span>
          </h4>
          <span style="font-size: 0.75rem; color: var(--text-subtle);">Distribusi kegiatan logbook dan kehadiran shift per teknisi</span>
        </div>
        <a href="daily_reports?tab=monthly" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 4px;">
          <?= app_icon('eye', 12) ?>
          <span>Buka Rekapitulasi Tim Lengkap</span>
        </a>
      </div>

      <div class="table-responsive">
        <table class="table mb-0" style="width: 100%; border-collapse: collapse;">
          <thead>
            <tr style="background: var(--bg-alt); font-size: 0.78rem; font-weight: 800; color: var(--text-subtle); text-transform: uppercase;">
              <th style="padding: 0.75rem 1rem; width: 40px; text-align: center;">No</th>
              <th style="padding: 0.75rem 1rem;">Nama Teknisi</th>
              <th style="padding: 0.75rem 1rem;">Role Akses</th>
              <th style="padding: 0.75rem 1rem; text-align: center;">Sesi Shift</th>
              <th style="padding: 0.75rem 1rem; text-align: center;">Total Kegiatan</th>
              <th style="padding: 0.75rem 1rem; text-align: center;">Foto Terlampir</th>
            </tr>
          </thead>
          <tbody>
            <?php $noL = 1; foreach ($topTechs as $tt): 
              $tName = $tt['full_name'] ?: $tt['username'];
              $tInitials = strtoupper(substr($tName, 0, 2));
            ?>
              <tr style="border-top: 1px solid var(--border); font-size: 0.84rem;">
                <td style="padding: 0.75rem 1rem; text-align: center; color: var(--text-subtle); font-weight: 700;">
                  <?= $noL++ ?>
                </td>
                <td style="padding: 0.75rem 1rem;">
                  <div style="display: flex; align-items: center; gap: 8px;">
                    <div style="width: 32px; height: 32px; border-radius: 50%; background: var(--primary-subtle); color: var(--primary); font-size: 0.75rem; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                      <?= $tInitials ?>
                    </div>
                    <div>
                      <div style="font-weight: 700; color: var(--text-main);"><?= htmlspecialchars($tName) ?></div>
                      <div style="font-size: 0.72rem; color: var(--text-subtle);">@<?= htmlspecialchars($tt['username']) ?></div>
                    </div>
                  </div>
                </td>
                <td style="padding: 0.75rem 1rem;">
                  <span style="display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 0.72rem; font-weight: 700; background: var(--bg-alt); color: var(--text-subtle); text-transform: uppercase;">
                    <?= htmlspecialchars($tt['role']) ?>
                  </span>
                </td>
                <td style="padding: 0.75rem 1rem; text-align: center; font-weight: 700;">
                  <span style="display: inline-flex; align-items: center; gap: 4px;">
                    <?= app_icon('clock', 12, 'text-primary') ?>
                    <span><?= (int)$tt['shift_count'] ?> sesi</span>
                  </span>
                </td>
                <td style="padding: 0.75rem 1rem; text-align: center;">
                  <span style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 9999px; background: var(--primary-subtle); color: var(--primary); font-weight: 700; font-size: 0.78rem;">
                    <?= app_icon('file-text', 12) ?>
                    <span><?= (int)$tt['activity_count'] ?></span>
                  </span>
                </td>
                <td style="padding: 0.75rem 1rem; text-align: center;">
                  <span style="display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 9999px; background: #e0f2fe; color: #0284c7; font-weight: 700; font-size: 0.78rem;">
                    <?= app_icon('camera', 12) ?>
                    <span><?= (int)$tt['photo_count'] ?></span>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php endif; ?>

  <!-- Reports Section with Live Filter & Search Toolbar (Shared PM Archive) -->
  <div class="card dash-animate-item dash-delay-6" style="background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); overflow: hidden;">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; padding: 1rem 1.25rem; background: var(--bg-alt); border-bottom: 1px solid var(--border);">
      <div>
        <h3 class="card-title" style="margin: 0 0 0.15rem 0; font-size: 1.05rem; font-weight: 800; display: flex; align-items: center; gap: 6px;">
          <?= app_icon('clipboard-list', 16, 'text-primary') ?>
          <span>Daftar Arsip Laporan Pemeliharaan (PM)</span>
        </h3>
        <span style="font-size: 0.8rem; color: var(--text-subtle);">Menampilkan <strong id="reports_count_display"><?= $totalReports ?></strong> dokumen tercatat</span>
      </div>
      <a href="reports" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600;">
        <?= app_icon('clipboard-list', 13) ?>
        <span>Buka Riwayat Lengkap &rarr;</span>
      </a>
    </div>

    <!-- Live Search & Filter Bar -->
    <div class="table-toolbar">
      <div class="search-input-wrapper">
        <?= app_icon('search', 14) ?>
        <input type="text" id="report_live_search" class="table-search-input" placeholder="Cari site, lokasi, PIC, atau tanggal...">
      </div>
      <div class="filter-tab-group">
        <button type="button" class="filter-tab-btn active" data-filter="all">Semua (<?= $totalReports ?>)</button>
        <button type="button" class="filter-tab-btn" data-filter="indoor">Indoor (<?= $indoorCount ?>)</button>
        <button type="button" class="filter-tab-btn" data-filter="outdoor">Outdoor (<?= $outdoorCount ?>)</button>
      </div>
    </div>

    <div class="card-body" style="padding: 0;">
      <?php if (empty($reports)): ?>
        <div style="text-align: center; padding: 3rem 1.5rem; color: var(--text-subtle);">
          <div style="font-size: 2.5rem; margin-bottom: 0.75rem;"><?= app_icon('document', 42) ?></div>
          <h4 style="color: var(--text-main); margin-bottom: 0.25rem;">Belum Ada Laporan PM</h4>
          <p style="font-size: 0.875rem; max-width: 420px; margin: 0 auto 1.25rem auto;">
            Belum ada formulir checklist PM yang tersimpan di sistem. Mulai buat laporan inspeksi baru sekarang.
          </p>
          <div style="display: flex; gap: 0.5rem; justify-content: center; flex-wrap: wrap;">
            <a href="form_indoor" class="btn btn-primary btn-sm">+ Buat PM Indoor</a>
            <a href="form_outdoor" class="btn btn-primary btn-sm">+ Buat PM Outdoor</a>
          </div>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table mb-0" id="reports_table" style="width: 100%; border-collapse: collapse;">
            <thead>
              <tr style="background: var(--bg-alt); font-size: 0.78rem; font-weight: 800; color: var(--text-subtle); text-transform: uppercase;">
                <th style="padding: 0.75rem 1rem; width: 45px; text-align: center;">No</th>
                <th style="padding: 0.75rem 1rem;">Tipe</th>
                <th style="padding: 0.75rem 1rem;">Site / Lokasi</th>
                <th style="padding: 0.75rem 1rem;">Tanggal &amp; Waktu</th>
                <th style="padding: 0.75rem 1rem;">Operator</th>
                <th style="padding: 0.75rem 1rem;">Teknisi / PIC</th>
                <th style="padding: 0.75rem 1rem; text-align: right; width: 220px;">Aksi Dokumen</th>
              </tr>
            </thead>
            <tbody>
              <?php $i = 1; foreach ($reports as $r): ?>
                <?php
                  $isIndoor = ($r['report_type'] === 'indoor');
                  $printPage = $isIndoor ? 'print_indoor' : 'print_outdoor';
                  $editPage = $isIndoor ? 'form_indoor' : 'form_outdoor';
                  $badgeCls = $isIndoor ? 'badge-indoor' : 'badge-outdoor';
                  $badgeTxt = $isIndoor ? 'INDOOR' : 'OUTDOOR';
                  $rawOp = !empty($r['operator']) ? $r['operator'] : (!empty($r['operator_name']) ? $r['operator_name'] : 'Telkomsel');
                  $opCode = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $rawOp));
                  $siteNameDisplay = $r['site_name'] ?: 'Site #' . $r['site_id'];
                  $searchable = strtolower($siteNameDisplay . ' ' . ($r['location_detail'] ?? '') . ' ' . ($r['inspector_name'] ?? '') . ' ' . $rawOp . ' ' . $r['report_date']);
                ?>
                <tr class="report-row" data-type="<?= $r['report_type'] ?>" data-search="<?= htmlspecialchars($searchable) ?>" style="border-top: 1px solid var(--border); font-size: 0.84rem;">
                  <td style="padding: 0.85rem 1rem; text-align: center; color: var(--text-subtle); font-weight: 700;"><?= $i++ ?></td>
                  <td style="padding: 0.85rem 1rem;">
                    <span class="badge <?= $badgeCls ?>" style="font-size: 0.72rem; padding: 3px 8px; font-weight: 700;">
                      <?= $badgeTxt ?>
                    </span>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <div style="font-weight: 700; color: var(--text-main);"><?= htmlspecialchars($siteNameDisplay) ?></div>
                    <?php if (!empty($r['location_detail'])): ?>
                      <div style="font-size: 0.74rem; color: var(--text-subtle); margin-top: 2px;">
                        <?= htmlspecialchars($r['location_detail']) ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <div style="font-weight: 600; color: var(--text-main);"><?= date('d M Y', strtotime($r['report_date'])) ?></div>
                    <div style="font-size: 0.72rem; color: var(--text-subtle); margin-top: 2px;">
                      <?= htmlspecialchars($r['inspection_time'] ?? '-') ?> <?= htmlspecialchars($r['timezone'] ?? 'WIB') ?>
                    </div>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <span class="operator-badge op-<?= $opCode ?>" style="font-size: 0.74rem; padding: 2px 8px; font-weight: 700;">
                      <?= htmlspecialchars($rawOp) ?>
                    </span>
                  </td>
                  <td style="padding: 0.85rem 1rem;">
                    <div style="font-weight: 600; color: var(--text-main);"><?= htmlspecialchars($r['inspector_name']) ?></div>
                    <?php if (!empty($r['inspector_phone'])): ?>
                      <div style="font-size: 0.72rem; color: var(--text-subtle); margin-top: 2px;"><?= htmlspecialchars($r['inspector_phone']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td style="padding: 0.85rem 1rem; text-align: right;">
                    <div class="table-action-group">
                      <a href="<?= $printPage ?>?id=<?= $r['id'] ?>" target="_blank" class="btn btn-sm btn-primary-soft" style="padding: 0.3rem 0.65rem; font-size: 0.76rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;" title="Lihat dan Cetak Format PDF Resmi">
                        <?= app_icon('file-text', 13) ?>
                        <span>Cetak</span>
                      </a>
                      <a href="<?= $editPage ?>?edit=<?= $r['id'] ?>" class="btn btn-sm btn-secondary" style="padding: 0.3rem 0.65rem; font-size: 0.76rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;" title="Edit data laporan">
                        <?= app_icon('edit', 13) ?>
                        <span>Edit</span>
                      </a>
                      <a href="reports?delete=<?= $r['id'] ?>" class="btn btn-sm btn-danger-soft" style="padding: 0.3rem 0.55rem; font-size: 0.76rem; color: var(--status-nok); border: 1px solid var(--status-nok-border); background: var(--status-nok-bg); display: inline-flex; align-items: center;" onclick="return confirm('Apakah Anda yakin ingin menghapus laporan ini? Seluruh data foto terkait juga akan dihapus permanen.')" title="Hapus laporan ini">
                        <?= app_icon('trash', 13) ?>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>

</main>

<script>
// Filter & Live Search Logic for Reports Table
document.addEventListener('DOMContentLoaded', function() {
  var searchInput = document.getElementById('report_live_search');
  var filterButtons = document.querySelectorAll('.filter-tab-btn');
  var statFilterCards = document.querySelectorAll('.stat-filter-card[data-filter]');
  var rows = document.querySelectorAll('.report-row');
  var countDisplay = document.getElementById('reports_count_display');

  var currentFilter = 'all';
  var currentSearch = '';

  function applyFilters() {
    var visibleCount = 0;
    rows.forEach(function(row) {
      var rowType = row.getAttribute('data-type');
      var rowSearch = row.getAttribute('data-search') || '';

      var typeMatch = (currentFilter === 'all' || rowType === currentFilter);
      var searchMatch = (!currentSearch || rowSearch.indexOf(currentSearch) !== -1);

      if (typeMatch && searchMatch) {
        row.style.display = '';
        visibleCount++;
      } else {
        row.style.display = 'none';
      }
    });

    if (countDisplay) countDisplay.textContent = visibleCount;
  }

  filterButtons.forEach(function(btn) {
    btn.addEventListener('click', function() {
      filterButtons.forEach(function(b) { b.classList.remove('active'); });
      this.classList.add('active');
      currentFilter = this.getAttribute('data-filter');
      applyFilters();
    });
  });

  statFilterCards.forEach(function(card) {
    card.addEventListener('click', function() {
      var target = this.getAttribute('data-filter');
      var matchingBtn = document.querySelector('.filter-tab-btn[data-filter="' + target + '"]');
      if (matchingBtn) matchingBtn.click();
      var tbl = document.getElementById('reports_table');
      if (tbl) tbl.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });

  if (searchInput) {
    searchInput.addEventListener('input', function() {
      currentSearch = this.value.toLowerCase().trim();
      applyFilters();
    });
  }

  // Live Real-Time Clock WIB
  function updateLiveClock() {
    var clockEl = document.getElementById('live_clock_wib');
    if (!clockEl) return;
    var now = new Date();
    var timeStr = now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
    var dateStr = now.toLocaleDateString('id-ID', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
    clockEl.textContent = dateStr + ' \u2022 ' + timeStr + ' WIB';
  }
  updateLiveClock();
  setInterval(updateLiveClock, 1000);
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
