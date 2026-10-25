<?php
/**
 * Riwayat & Arsip Laporan PM
 * IASS SBU ICT KNO
 */
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/redis.php';
require_once __DIR__ . '/includes/checklist_data.php';
$pdo = get_db_connection();

$page_title = 'Riwayat & Arsip Laporan PM';
include __DIR__ . '/includes/header.php';

// Fetch reports with details to analyze checklist findings
$cachedReports = AppRedis::get('reports:all_v2');
if ($cachedReports !== null && is_array($cachedReports)) {
    $reports = $cachedReports;
} else {
    $stmt = $pdo->query("
        SELECT r.*, s.site_name, s.location_detail, s.region, s.city,
               ind.checklist_json as indoor_checklist,
               outd.grounding_json, outd.tower_json, outd.lighting_fence_other_json, outd.structural_json,
               outd.tenant_ac_json, outd.tenant_electrical_json, outd.pln_function_json
        FROM pm_reports r
        LEFT JOIN sites s ON r.site_id = s.id
        LEFT JOIN pm_indoor_details ind ON ind.report_id = r.id
        LEFT JOIN pm_outdoor_details outd ON outd.report_id = r.id
        ORDER BY r.id DESC
    ");
    $reports = $stmt->fetchAll();
    AppRedis::set('reports:all_v2', $reports, 60);
}

// Compute statistics and prepare filter option sets
$totalReports = count($reports);
$indoorCount = 0;
$outdoorCount = 0;
$anomalyCount = 0;
$uniqueSites = [];
$uniqueMonths = [];

$indoMonths = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

foreach ($reports as &$r) {
    if ($r['report_type'] === 'indoor') $indoorCount++;
    if ($r['report_type'] === 'outdoor') $outdoorCount++;

    $r['findings'] = get_report_findings_summary($r);
    if ($r['findings']['has_nok']) {
        $anomalyCount++;
    }

    $siteName = $r['site_name'] ?: (($r['report_type'] === 'indoor') ? 'IBC Bandara International Kualanamu' : 'Bandara Kualanamu Pole ' . ($r['site_id'] ?: '1'));
    $uniqueSites[$siteName] = $siteName;

    $mKey = date('Y-m', strtotime($r['report_date']));
    $mNum = date('m', strtotime($r['report_date']));
    $yNum = date('Y', strtotime($r['report_date']));
    $uniqueMonths[$mKey] = ($indoMonths[$mNum] ?? date('F', strtotime($r['report_date']))) . ' ' . $yNum;
}
unset($r);
ksort($uniqueMonths);
?>

<main class="container">

  <!-- Breadcrumb and Page Title -->
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
    <div>
      <div style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.85rem; color: var(--text-subtle); margin-bottom: 0.35rem;">
        <a href="./" style="color: var(--primary); text-decoration: none; font-weight: 600;">Dashboard</a>
        <span>/</span>
        <span style="color: var(--text-main); font-weight: 600;">Riwayat Laporan PM</span>
      </div>
      <h2 style="font-size: 1.5rem; font-weight: 800; color: var(--text-main); line-height: 1.2;">
        Riwayat & Arsip Laporan PM
      </h2>
      <p style="font-size: 0.875rem; color: var(--text-subtle); margin-top: 0.25rem;">
        Arsip digital seluruh checklist pemeliharaan berkala indoor dan outdoor IASS SBU ICT KNO.
      </p>
    </div>

    <!-- Quick Action New Reports & Export -->
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
      <button type="button" id="btn_export_excel" class="btn btn-secondary btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; min-height: 40px;">
        <?= app_icon('download', 14) ?> <span>Ekspor Excel (.csv)</span>
      </button>
      <a href="form_indoor" class="btn btn-primary btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; min-height: 40px;">
        <?= app_icon('plus', 14) ?> <span>Buat PM Indoor</span>
      </a>
      <a href="form_outdoor" class="btn btn-primary-soft btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; min-height: 40px;">
        <?= app_icon('plus', 14) ?> <span>Buat PM Outdoor</span>
      </a>
    </div>
  </div>

  <?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
    <?php $delCount = intval($_GET['count'] ?? 1); ?>
    <div class="alert alert-success" style="margin-bottom: 1.25rem;">
      <?= ($delCount > 1) ? "Sebanyak {$delCount} laporan berhasil dihapus dari arsip database." : "Laporan berhasil dihapus dari arsip database." ?>
    </div>
  <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'created'): ?>
    <div class="alert alert-success" style="margin-bottom: 1.25rem;">
      Laporan PM baru berhasil disimpan dan masuk ke arsip riwayat.
    </div>
  <?php endif; ?>

  <!-- Stats & Filter Bar Card -->
  <div class="card" style="margin-bottom: 1.25rem;">
    <div class="card-body" style="padding: 1.25rem;">
      
      <!-- Stats Row -->
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 1.25rem; padding-bottom: 1.25rem; border-bottom: 1px solid var(--border);">
        <div style="display: flex; align-items: center; gap: 0.85rem; padding: 0.65rem 0.85rem; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border);">
          <div style="width: 44px; height: 44px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 12px; display: flex; align-items: center; justify-content: center; color: var(--primary); flex-shrink: 0;">
            <?= app_icon('clipboard-list', 22) ?>
          </div>
          <div>
            <div style="font-size: 0.72rem; color: var(--text-subtle); text-transform: uppercase; font-weight: 700; letter-spacing: 0.03em;">Total Laporan</div>
            <div id="stat_total" style="font-size: 1.45rem; font-weight: 800; color: var(--text-main); line-height: 1.2;"><?= $totalReports ?></div>
          </div>
        </div>

        <div style="display: flex; align-items: center; gap: 0.85rem; padding: 0.65rem 0.85rem; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border);">
          <div style="width: 44px; height: 44px; background: var(--primary-subtle); border-radius: 12px; display: flex; align-items: center; justify-content: center; color: var(--primary); flex-shrink: 0;">
            <?= app_icon('building', 22) ?>
          </div>
          <div>
            <div style="font-size: 0.72rem; color: var(--text-subtle); text-transform: uppercase; font-weight: 700; letter-spacing: 0.03em;">PM Indoor (7 Hal)</div>
            <div id="stat_indoor" style="font-size: 1.45rem; font-weight: 800; color: var(--primary); line-height: 1.2;"><?= $indoorCount ?></div>
          </div>
        </div>

        <div style="display: flex; align-items: center; gap: 0.85rem; padding: 0.65rem 0.85rem; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border);">
          <div style="width: 44px; height: 44px; background: #e0f2fe; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: #0284c7; flex-shrink: 0;">
            <?= app_icon('tower', 22) ?>
          </div>
          <div>
            <div style="font-size: 0.72rem; color: var(--text-subtle); text-transform: uppercase; font-weight: 700; letter-spacing: 0.03em;">PM Outdoor (13 Hal)</div>
            <div id="stat_outdoor" style="font-size: 1.45rem; font-weight: 800; color: #0284c7; line-height: 1.2;"><?= $outdoorCount ?></div>
          </div>
        </div>

        <div style="display: flex; align-items: center; gap: 0.85rem; padding: 0.65rem 0.85rem; border-radius: var(--radius-md); background: var(--bg-alt); border: 1px solid var(--border);">
          <div style="width: 44px; height: 44px; background: <?= $anomalyCount > 0 ? '#fef3c7' : '#dcfce7' ?>; border-radius: 12px; display: flex; align-items: center; justify-content: center; color: <?= $anomalyCount > 0 ? '#d97706' : '#16a34a' ?>; flex-shrink: 0;">
            <?= $anomalyCount > 0 ? app_icon('alert-triangle', 22) : app_icon('check-circle', 22) ?>
          </div>
          <div>
            <div style="font-size: 0.72rem; color: var(--text-subtle); text-transform: uppercase; font-weight: 700; letter-spacing: 0.03em;">Kondisi Temuan</div>
            <div id="stat_anomaly" style="font-size: 1.3rem; font-weight: 800; color: <?= $anomalyCount > 0 ? '#d97706' : '#16a34a' ?>; line-height: 1.2;">
              <?= $anomalyCount > 0 ? $anomalyCount . ' Ada Temuan' : 'Semua Normal' ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Live Search & Category Filter Controls -->
      <div style="display: flex; flex-wrap: wrap; gap: 0.75rem; justify-content: space-between; align-items: center;">
        
        <!-- Live Search Input -->
        <div style="flex: 1; min-width: 260px; position: relative;">
          <input 
            type="text" 
            id="report_search_input" 
            class="form-control" 
            placeholder="Cari nama site, lokasi, petugas PIC, atau leader..." 
            style="padding-left: 2.25rem; font-size: 0.88rem; min-height: 38px;"
          >
          <span style="position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: var(--text-subtle); pointer-events: none;">
            <?= app_icon('search', 15) ?>
          </span>
        </div>

        <!-- Filter Buttons (Type) -->
        <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
          <button type="button" class="btn btn-sm btn-filter-type active" data-type="all" style="min-height: 38px; border-radius: 20px; font-weight: 600; padding: 0.35rem 0.9rem;">
            Semua (<?= $totalReports ?>)
          </button>
          <button type="button" class="btn btn-sm btn-filter-type" data-type="indoor" style="min-height: 38px; border-radius: 20px; font-weight: 600; padding: 0.35rem 0.9rem;">
            Indoor (<?= $indoorCount ?>)
          </button>
          <button type="button" class="btn btn-sm btn-filter-type" data-type="outdoor" style="min-height: 38px; border-radius: 20px; font-weight: 600; padding: 0.35rem 0.9rem;">
            Outdoor (<?= $outdoorCount ?>)
          </button>
        </div>

      </div>

      <!-- Advanced Filter Dropdowns: Site, Periode / Bulan, dan Kondisi Temuan -->
      <div class="filter-dropdown-grid">
        <div>
          <label style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; display: block; margin-bottom: 4px;">Pilihan Site Bandara</label>
          <select id="filter_site_select" class="filter-select">
            <option value="all">Semua Lokasi Site (<?= count($uniqueSites) ?>)</option>
            <?php foreach ($uniqueSites as $sName): ?>
              <option value="<?= htmlspecialchars($sName) ?>"><?= htmlspecialchars($sName) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; display: block; margin-bottom: 4px;">Periode Inspeksi</label>
          <select id="filter_month_select" class="filter-select">
            <option value="all">Semua Periode</option>
            <option value="current_month">Bulan Ini (<?= ($indoMonths[date('m')] ?? '') . ' ' . date('Y') ?>)</option>
            <?php foreach (array_reverse($uniqueMonths, true) as $mKey => $mLabel): ?>
              <option value="<?= $mKey ?>"><?= htmlspecialchars($mLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label style="font-size: 0.72rem; font-weight: 700; color: var(--text-subtle); text-transform: uppercase; display: block; margin-bottom: 4px;">Status Kondisi</label>
          <select id="filter_status_select" class="filter-select">
            <option value="all">Semua Status</option>
            <option value="ok">✓ Normal (OK)</option>
            <option value="nok">⚠️ Ada Temuan (NOK)</option>
          </select>
        </div>
      </div>

    </div>
  </div>

  <!-- Reports Container -->
  <div class="card">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
      <h3 class="card-title" style="margin-bottom: 0;">Daftar Dokumen Laporan</h3>
      <span id="filtered_count_badge" style="font-size: 0.825rem; color: var(--text-subtle); font-weight: 600;">
        Menampilkan <?= $totalReports ?> laporan
      </span>
    </div>

    <div class="card-body" style="padding: 0;">
      <?php if (empty($reports)): ?>
        <div style="text-align: center; padding: 3.5rem 1.5rem; color: var(--text-subtle);">
          <div style="width: 72px; height: 72px; border-radius: 18px; background: rgba(59, 130, 246, 0.08); border: 1px solid rgba(59, 130, 246, 0.2); display: inline-flex; align-items: center; justify-content: center; color: var(--primary); margin-bottom: 1rem;">
            <?= app_icon('clipboard-list', 36) ?>
          </div>
          <h4 style="font-size: 1.15rem; font-weight: 700; color: var(--text-main); margin-bottom: 0.35rem;">Belum Ada Riwayat Laporan</h4>
          <p style="max-width: 460px; margin: 0 auto 1.5rem auto; font-size: 0.9rem; line-height: 1.5;">
            Saat teknisi menyelesaikan inspeksi lapangan melalui form PM Indoor atau PM Outdoor, dokumen laporan akan tersimpan di sini secara otomatis.
          </p>
          <div style="display: flex; gap: 0.75rem; justify-content: center; flex-wrap: wrap;">
            <a href="form_indoor" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px; min-height: 44px; font-weight: 600;">
              <?= app_icon('plus', 16) ?>
              <span>Buat PM Indoor Baru</span>
            </a>
            <a href="form_outdoor" class="btn btn-secondary" style="display: inline-flex; align-items: center; gap: 6px; min-height: 44px; color: var(--secondary); font-weight: 600;">
              <?= app_icon('plus', 16) ?>
              <span>Buat PM Outdoor Baru</span>
            </a>
          </div>
        </div>
      <?php else: ?>

        <!-- No Results Match State (Shown when filter yields 0 matches) -->
        <div id="no_filter_match" style="display: none; text-align: center; padding: 3rem 1.5rem; color: var(--text-subtle);">
          <div style="width: 56px; height: 56px; border-radius: 14px; background: rgba(148, 163, 184, 0.1); border: 1px solid rgba(148, 163, 184, 0.2); display: inline-flex; align-items: center; justify-content: center; color: var(--text-subtle); margin-bottom: 0.75rem;">
            <?= app_icon('search', 28) ?>
          </div>
          <h4 style="font-size: 1.05rem; font-weight: 700; color: var(--text-main); margin-bottom: 0.25rem;">Tidak ada laporan yang cocok</h4>
          <p style="font-size: 0.85rem; margin-top: 0.25rem;">Coba ganti kata kunci pencarian atau ubah filter kategori.</p>
          <button type="button" id="btn_reset_filter" class="btn btn-secondary btn-sm" style="margin-top: 1rem; min-height: 40px; display: inline-flex; align-items: center; gap: 6px;">
            <?= app_icon('refresh', 14) ?>
            <span>Reset Filter</span>
          </button>
        </div>

        <!-- Desktop View Table (Screens >= 768px) -->
        <div class="desktop-table-container">
          <table class="checklist-table" id="reports_table">
            <thead>
              <tr>
                <th style="width: 38px; text-align: center;">
                  <input type="checkbox" id="check_all_reports" title="Pilih Semua Laporan">
                </th>
                <th style="width: 45px;">No</th>
                <th>Tipe PM</th>
                <th>Nama Site & Lokasi</th>
                <th>Tanggal & Waktu</th>
                <th>Petugas PIC & Leader</th>
                <th>Status</th>
                <th style="text-align: right; width: 220px;">Aksi Dokumen</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($reports as $index => $rep): ?>
                <?php 
                  $siteDisplayName = $rep['site_name'];
                  if (empty($siteDisplayName)) {
                      $siteDisplayName = ($rep['report_type'] === 'indoor') 
                          ? 'IBC Bandara International Kualanamu' 
                          : 'Bandara Kualanamu Pole ' . ($rep['site_id'] ?: '1');
                  }
                  $locDisplayName = $rep['location_detail'] ?: $rep['region'] ?: '-';
                  $printUrl = ($rep['report_type'] === 'indoor') 
                    ? 'print_indoor?id=' . $rep['id'] 
                    : 'print_outdoor?id=' . $rep['id'];
                  $searchMeta = strtolower(
                    $siteDisplayName . ' ' . 
                    $locDisplayName . ' ' . 
                    ($rep['operator'] ?? '') . ' ' .
                    ($rep['region'] ?? '') . ' ' . 
                    ($rep['city'] ?? '') . ' ' . 
                    ($rep['inspector_name'] ?? '') . ' ' . 
                    ($rep['team_leader'] ?? '') . ' ' . 
                    ($rep['report_type'] ?? '') . ' ' .
                    ($rep['report_date'] ?? '')
                  );
                  $monthVal = date('Y-m', strtotime($rep['report_date']));
                  $anomalyVal = ($rep['findings']['has_nok'] ?? false) ? 'nok' : 'ok';
                ?>
                <tr class="report-row" 
                    data-type="<?= htmlspecialchars($rep['report_type']) ?>" 
                    data-search="<?= htmlspecialchars($searchMeta) ?>"
                    data-site="<?= htmlspecialchars($siteDisplayName) ?>"
                    data-month="<?= htmlspecialchars($monthVal) ?>"
                    data-anomaly="<?= htmlspecialchars($anomalyVal) ?>">
                  <td style="text-align: center;">
                    <input type="checkbox" class="report-select-chk" value="<?= $rep['id'] ?>" title="Pilih Laporan #<?= $rep['id'] ?>">
                  </td>
                  <td style="font-weight: 700; color: var(--text-subtle);"><?= $index + 1 ?></td>
                  <td>
                    <?php if ($rep['report_type'] === 'indoor'): ?>
                      <span style="background: var(--primary-subtle); color: var(--primary); font-weight: 700; font-size: 0.75rem; padding: 0.25rem 0.6rem; border-radius: var(--radius-sm); display: inline-block;">
                        PM Indoor (7 Hal)
                      </span>
                    <?php else: ?>
                      <span style="background: #e0f2fe; color: var(--secondary); font-weight: 700; font-size: 0.75rem; padding: 0.25rem 0.6rem; border-radius: var(--radius-sm); display: inline-block;">
                        PM Outdoor (13 Hal)
                      </span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <strong style="display: block; color: var(--text-main); font-size: 0.95rem;">
                      <?= htmlspecialchars($siteDisplayName) ?>
                    </strong>
                    <span style="font-size: 0.8rem; color: var(--text-subtle);">
                      <?= htmlspecialchars($locDisplayName) ?>
                      <?php if (!empty($rep['operator'])): ?>
                        &bull; <span style="font-weight: 600; color: var(--primary);"><?= htmlspecialchars($rep['operator']) ?></span>
                      <?php endif; ?>
                    </span>
                  </td>
                  <td>
                    <div style="font-weight: 600; color: var(--text-main); font-size: 0.9rem;">
                      <?= date('d/m/Y', strtotime($rep['report_date'])) ?>
                    </div>
                    <span style="font-size: 0.75rem; color: var(--text-subtle);">
                      <?= htmlspecialchars($rep['inspection_time'] ?: '') ?> <?= htmlspecialchars($rep['timezone'] ?: 'WIB') ?>
                    </span>
                  </td>
                  <td>
                    <strong style="color: var(--text-main);"><?= htmlspecialchars($rep['inspector_name']) ?></strong>
                    <?php if (!empty($rep['team_leader'])): ?>
                      <div style="font-size: 0.75rem; color: var(--text-subtle);">
                        Leader: <?= htmlspecialchars($rep['team_leader']) ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!empty($rep['findings']['has_nok'])): ?>
                      <span class="status-badge status-badge-warning" title="<?= htmlspecialchars($rep['findings']['summary']) ?>">
                        <span class="status-dot status-dot-warning"></span>
                        Ada <?= $rep['findings']['count'] ?> Temuan
                      </span>
                      <?php if (!empty($rep['findings']['summary'])): ?>
                        <div class="status-finding-sub"><?= htmlspecialchars($rep['findings']['summary']) ?></div>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="status-badge status-badge-ok">
                        <span class="status-dot status-dot-ok"></span>
                        Normal (OK)
                      </span>
                    <?php endif; ?>
                  </td>
                  <td style="text-align: right;">
                    <div class="table-action-group">
                      <a href="<?= $printUrl ?>" target="_blank" class="btn-action-view" title="Buka Dokumen PDF Resmi">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        Cetak
                      </a>
                      <a href="download_pdf?id=<?= $rep['id'] ?>" class="btn-action-dl" title="Download File PDF">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Unduh
                      </a>
                      <a href="api/delete_report.php?id=<?= $rep['id'] ?>&return=reports" onclick="return confirm('Apakah Anda yakin ingin menghapus laporan ini? Tindakan ini tidak dapat dibatalkan.');" class="btn-action-del" title="Hapus Laporan">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <!-- Mobile Card View (Screens < 768px) -->
        <div class="mobile-cards-container" id="reports_mobile_cards">
          <?php foreach ($reports as $index => $rep): ?>
            <?php 
              $siteDisplayName = $rep['site_name'];
              if (empty($siteDisplayName)) {
                  $siteDisplayName = ($rep['report_type'] === 'indoor') 
                      ? 'IBC Bandara International Kualanamu' 
                      : 'Bandara Kualanamu Pole ' . ($rep['site_id'] ?: '1');
              }
              $locDisplayName = $rep['location_detail'] ?: $rep['region'] ?: '-';
              $printUrl = ($rep['report_type'] === 'indoor') 
                ? 'print_indoor?id=' . $rep['id'] 
                : 'print_outdoor?id=' . $rep['id'];
              $searchMeta = strtolower(
                $siteDisplayName . ' ' . 
                $locDisplayName . ' ' . 
                ($rep['operator'] ?? '') . ' ' .
                ($rep['region'] ?? '') . ' ' . 
                ($rep['city'] ?? '') . ' ' . 
                ($rep['inspector_name'] ?? '') . ' ' . 
                ($rep['team_leader'] ?? '') . ' ' . 
                ($rep['report_type'] ?? '') . ' ' .
                ($rep['report_date'] ?? '')
              );
              $monthVal = date('Y-m', strtotime($rep['report_date']));
              $anomalyVal = ($rep['findings']['has_nok'] ?? false) ? 'nok' : 'ok';
            ?>
            <div class="mobile-report-card report-card-item" 
                 data-type="<?= htmlspecialchars($rep['report_type']) ?>" 
                 data-search="<?= htmlspecialchars($searchMeta) ?>"
                 data-site="<?= htmlspecialchars($siteDisplayName) ?>"
                 data-month="<?= htmlspecialchars($monthVal) ?>"
                 data-anomaly="<?= htmlspecialchars($anomalyVal) ?>">
              <div class="mobile-card-top">
                <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                  <input type="checkbox" class="report-select-chk" value="<?= $rep['id'] ?>" style="width: 18px; height: 18px; cursor: pointer;" title="Pilih Laporan #<?= $rep['id'] ?>">
                  <?php if ($rep['report_type'] === 'indoor'): ?>
                    <span class="mobile-badge mobile-badge-indoor">PM INDOOR (7 HAL)</span>
                  <?php else: ?>
                    <span class="mobile-badge mobile-badge-outdoor">PM OUTDOOR (13 HAL)</span>
                  <?php endif; ?>
                  <span class="mobile-badge mobile-badge-date"><?= date('d/m/Y', strtotime($rep['report_date'])) ?></span>
                </div>
                <a href="api/delete_report.php?id=<?= $rep['id'] ?>&return=reports" onclick="return confirm('Hapus laporan ini dari riwayat?');" class="mobile-delete-btn" title="Hapus Laporan">&times;</a>
              </div>

              <h4 class="mobile-card-title"><?= htmlspecialchars($siteDisplayName) ?></h4>
              <p class="mobile-card-sub"><?= htmlspecialchars($locDisplayName) ?></p>

              <div class="mobile-card-meta">
                <div class="mobile-meta-item">
                  <span class="mobile-meta-label">Petugas PIC:</span>
                  <strong><?= htmlspecialchars($rep['inspector_name']) ?></strong>
                </div>
                <?php if (!empty($rep['team_leader'])): ?>
                  <div class="mobile-meta-item">
                    <span class="mobile-meta-label">Team Leader:</span>
                    <span><?= htmlspecialchars($rep['team_leader']) ?></span>
                  </div>
                <?php endif; ?>
                <div class="mobile-meta-item">
                  <span class="mobile-meta-label">Kondisi:</span>
                  <?php if (!empty($rep['findings']['has_nok'])): ?>
                    <span class="status-badge status-badge-warning" style="font-size: 0.7rem; padding: 0.2rem 0.5rem;">
                      ⚠️ Ada <?= $rep['findings']['count'] ?> Temuan
                    </span>
                  <?php else: ?>
                    <span class="status-badge status-badge-ok" style="font-size: 0.7rem; padding: 0.2rem 0.5rem;">
                      ✓ Normal (OK)
                    </span>
                  <?php endif; ?>
                </div>
                <div class="mobile-meta-item">
                  <span class="mobile-meta-label">Waktu:</span>
                  <span><?= htmlspecialchars($rep['inspection_time'] ?: '-') ?> <?= htmlspecialchars($rep['timezone'] ?: 'WIB') ?></span>
                </div>
              </div>

              <div class="mobile-card-actions">
                <a href="<?= $printUrl ?>" target="_blank" class="btn btn-secondary mobile-act-btn" title="Pratinjau & Cetak Laporan">
                  <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                  Cetak PDF
                </a>
                <a href="download_pdf?id=<?= $rep['id'] ?>" class="btn btn-primary mobile-act-btn" title="Unduh File PDF Langsung">
                  <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                  Download PDF
                </a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>

      <?php endif; ?>
    </div>
  </div>

    <!-- Floating Batch Actions Bar -->
    <div id="batch_action_bar" class="batch-action-bar no-print" style="display: none;">
      <div style="font-size: 0.85rem; font-weight: 700; color: var(--text-main); display: flex; align-items: center; gap: 6px;">
        <span style="color: var(--primary); display: inline-flex; align-items: center;"><?= app_icon('check-circle', 16) ?></span>
        <span>Terpilih: <strong id="batch_selected_count" style="color: var(--primary); font-weight: 800; font-size: 0.95rem;">0</strong> Laporan</span>
      </div>
      <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
        <button type="button" id="btn_batch_download_zip" class="btn btn-sm btn-primary" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; min-height: 38px;">
          <?= app_icon('archive', 15) ?>
          <span class="btn-text">Unduh Berkas ZIP PDF</span>
        </button>
        <button type="button" id="btn_batch_delete" class="btn btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700; background: #ef4444; color: #ffffff; border: 1px solid #dc2626; min-height: 38px;">
          <?= app_icon('trash', 15) ?>
          <span>Hapus Terpilih</span>
        </button>
        <button type="button" id="btn_batch_cancel" class="btn btn-sm btn-secondary" style="color: var(--text-subtle); min-height: 38px;">
          Batal
        </button>
      </div>
    </div>

  </main>

<script>
  // Realtime Client-Side Multi-Filter: Search, Type, Site, Month, & Anomaly Status
  document.addEventListener('DOMContentLoaded', function () {
    const searchInput = document.getElementById('report_search_input');
    const filterButtons = document.querySelectorAll('.btn-filter-type');
    const selectSite = document.getElementById('filter_site_select');
    const selectMonth = document.getElementById('filter_month_select');
    const selectStatus = document.getElementById('filter_status_select');
    const tableRows = document.querySelectorAll('.report-row');
    const mobileCards = document.querySelectorAll('.report-card-item');
    const noMatchBox = document.getElementById('no_filter_match');
    const countBadge = document.getElementById('filtered_count_badge');
    const resetBtn = document.getElementById('btn_reset_filter');

    let currentType = 'all';
    let currentSite = 'all';
    let currentMonth = 'all';
    let currentStatus = 'all';
    let searchQuery = '';

    const curMonthKey = '<?= date("Y-m") ?>';

    function applyFilter() {
      let visibleCount = 0;

      function matchElement(el) {
        const rowType = el.getAttribute('data-type') || '';
        const rowSearch = el.getAttribute('data-search') || '';
        const rowSite = el.getAttribute('data-site') || '';
        const rowMonth = el.getAttribute('data-month') || '';
        const rowAnomaly = el.getAttribute('data-anomaly') || '';

        const typeMatch = (currentType === 'all' || rowType === currentType);
        const searchMatch = !searchQuery || rowSearch.includes(searchQuery);
        const siteMatch = (currentSite === 'all' || rowSite === currentSite);
        const monthMatch = (currentMonth === 'all') || 
                           (currentMonth === 'current_month' && rowMonth === curMonthKey) || 
                           (rowMonth === currentMonth);
        const statusMatch = (currentStatus === 'all' || rowAnomaly === currentStatus);

        return typeMatch && searchMatch && siteMatch && monthMatch && statusMatch;
      }

      // Filter Desktop Rows
      tableRows.forEach(function (row) {
        if (matchElement(row)) {
          row.style.display = '';
          visibleCount++;
        } else {
          row.style.display = 'none';
        }
      });

      // Filter Mobile Cards
      let mobileVisibleCount = 0;
      mobileCards.forEach(function (card) {
        if (matchElement(card)) {
          card.style.display = '';
          mobileVisibleCount++;
        } else {
          card.style.display = 'none';
        }
      });

      const totalVisible = Math.max(visibleCount, mobileVisibleCount);
      if (countBadge) {
        countBadge.textContent = 'Menampilkan ' + totalVisible + ' dari <?= $totalReports ?> laporan';
      }

      if (noMatchBox) {
        if (totalVisible === 0 && (tableRows.length > 0 || mobileCards.length > 0)) {
          noMatchBox.style.display = 'block';
        } else {
          noMatchBox.style.display = 'none';
        }
      }
      updateBatchBar();
    }

    if (searchInput) {
      searchInput.addEventListener('input', function (e) {
        searchQuery = (e.target.value || '').trim().toLowerCase();
        applyFilter();
      });
    }

    if (selectSite) {
      selectSite.addEventListener('change', function () {
        currentSite = this.value;
        applyFilter();
      });
    }

    if (selectMonth) {
      selectMonth.addEventListener('change', function () {
        currentMonth = this.value;
        applyFilter();
      });
    }

    if (selectStatus) {
      selectStatus.addEventListener('change', function () {
        currentStatus = this.value;
        applyFilter();
      });
    }

    filterButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        filterButtons.forEach(function (b) {
          b.classList.remove('active');
          b.style.backgroundColor = 'var(--bg-alt)';
          b.style.color = 'var(--text-subtle)';
        });
        btn.classList.add('active');
        btn.style.backgroundColor = 'var(--primary)';
        btn.style.color = '#ffffff';

        currentType = btn.getAttribute('data-type');
        applyFilter();
      });
    });

    if (resetBtn) {
      resetBtn.addEventListener('click', function () {
        if (searchInput) searchInput.value = '';
        if (selectSite) selectSite.value = 'all';
        if (selectMonth) selectMonth.value = 'all';
        if (selectStatus) selectStatus.value = 'all';

        searchQuery = '';
        currentType = 'all';
        currentSite = 'all';
        currentMonth = 'all';
        currentStatus = 'all';

        filterButtons.forEach(function (b) {
          if (b.getAttribute('data-type') === 'all') {
            b.classList.add('active');
            b.style.backgroundColor = 'var(--primary)';
            b.style.color = '#ffffff';
          } else {
            b.classList.remove('active');
            b.style.backgroundColor = 'var(--bg-alt)';
            b.style.color = 'var(--text-subtle)';
          }
        });
        applyFilter();
      });
    }

    // Set initial active button style
    filterButtons.forEach(function (btn) {
      if (btn.classList.contains('active')) {
        btn.style.backgroundColor = 'var(--primary)';
        btn.style.color = '#ffffff';
      } else {
        btn.style.backgroundColor = 'var(--bg-alt)';
        btn.style.color = 'var(--text-subtle)';
      }
    });

    // Excel CSV Export Trigger
    const exportBtn = document.getElementById('btn_export_excel');
    if (exportBtn) {
      exportBtn.addEventListener('click', function () {
        const url = 'export_reports?type=' + encodeURIComponent(currentType) +
                    '&site=' + encodeURIComponent(currentSite) +
                    '&month=' + encodeURIComponent(currentMonth) +
                    '&status=' + encodeURIComponent(currentStatus);
        window.location.href = url;
      });
    }

    // Batch Selection Logic
    const checkAll = document.getElementById('check_all_reports');
    const batchBar = document.getElementById('batch_action_bar');
    const batchCount = document.getElementById('batch_selected_count');
    const btnBatchZip = document.getElementById('btn_batch_download_zip');
    const btnBatchDelete = document.getElementById('btn_batch_delete');
    const btnBatchCancel = document.getElementById('btn_batch_cancel');

    function updateBatchBar() {
      const checkedBoxes = document.querySelectorAll('.report-select-chk:checked');
      const checkedIds = new Set();
      checkedBoxes.forEach(c => checkedIds.add(c.value));
      const count = checkedIds.size;

      if (batchCount) batchCount.textContent = count;
      if (batchBar) {
        batchBar.style.display = count > 0 ? 'flex' : 'none';
      }
      if (checkAll) {
        const visibleTableBoxes = document.querySelectorAll('.desktop-table-container .report-row:not([style*="display: none"]) .report-select-chk');
        checkAll.checked = visibleTableBoxes.length > 0 && Array.from(visibleTableBoxes).every(c => c.checked);
      }
    }

    if (checkAll) {
      checkAll.addEventListener('change', function () {
        const isChecked = this.checked;
        const visibleRows = document.querySelectorAll('.report-row:not([style*="display: none"])');
        visibleRows.forEach(row => {
          const chk = row.querySelector('.report-select-chk');
          if (chk) chk.checked = isChecked;
        });

        // Also check visible mobile cards
        const visibleCards = document.querySelectorAll('.mobile-cards-container .report-card-item:not([style*="display: none"])');
        visibleCards.forEach(card => {
          const chk = card.querySelector('.report-select-chk');
          if (chk) chk.checked = isChecked;
        });

        updateBatchBar();
      });
    }

    document.addEventListener('change', function (e) {
      if (e.target && e.target.classList.contains('report-select-chk')) {
        // Sync checkboxes between desktop table and mobile cards if same ID
        const targetVal = e.target.value;
        const targetChecked = e.target.checked;
        document.querySelectorAll('.report-select-chk[value="' + targetVal + '"]').forEach(c => {
          c.checked = targetChecked;
        });
        updateBatchBar();
      }
    });

    if (btnBatchCancel) {
      btnBatchCancel.addEventListener('click', function () {
        document.querySelectorAll('.report-select-chk').forEach(c => c.checked = false);
        if (checkAll) checkAll.checked = false;
        updateBatchBar();
      });
    }

    if (btnBatchZip) {
      btnBatchZip.addEventListener('click', function () {
        const checkedBoxes = document.querySelectorAll('.report-select-chk:checked');
        const ids = Array.from(new Set(Array.from(checkedBoxes).map(c => c.value)));
        if (ids.length === 0) {
          alert('Pilih setidaknya satu laporan terlebih dahulu.');
          return;
        }

        const origHtml = btnBatchZip.innerHTML;
        btnBatchZip.disabled = true;
        btnBatchZip.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px;"><span class="app-spinner" style="display:inline-block;width:14px;height:14px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:spin 0.75s linear infinite;"></span> Menyiapkan ZIP...</span>';

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'batch_download_pdf';
        ids.forEach(id => {
          const input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'ids[]';
          input.value = id;
          form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
        form.remove();

        setTimeout(() => {
          btnBatchZip.disabled = false;
          btnBatchZip.innerHTML = origHtml;
        }, 3000);
      });
    }

    if (btnBatchDelete) {
      btnBatchDelete.addEventListener('click', function () {
        const checkedBoxes = document.querySelectorAll('.report-select-chk:checked');
        const ids = Array.from(new Set(Array.from(checkedBoxes).map(c => c.value)));
        if (ids.length === 0) {
          alert('Pilih setidaknya satu laporan terlebih dahulu.');
          return;
        }

        const confirmMsg = 'Apakah Anda yakin ingin menghapus ' + ids.length + ' laporan terpilih dari arsip database? Tindakan ini tidak dapat dibatalkan.';
        if (!confirm(confirmMsg)) {
          return;
        }

        btnBatchDelete.disabled = true;
        btnBatchDelete.innerHTML = '<span>⏳ Menghapus...</span>';

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'api/delete_report.php';

        const returnInput = document.createElement('input');
        returnInput.type = 'hidden';
        returnInput.name = 'return';
        returnInput.value = 'reports';
        form.appendChild(returnInput);

        ids.forEach(id => {
          const input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'ids[]';
          input.value = id;
          form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
      });
    }
  });
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
