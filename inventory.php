<?php
/**
 * Halaman Inventaris & Manajemen Aset Perangkat (IT, Server & MEP)
 * PT Angkasa Pura Sarana Digital - Sistem PM & NOC KNO
 *
 * Desain Khusus Anti-Slop:
 * - Menggunakan arsitektur CSS native murni (bebas ketergantungan class Bootstrap yang hilang)
 * - Tampilan rapi, profesional, berkarakter dengan palet resmi ICT Hub (Teal #008080)
 * - Dukungan penuh tampilan Tabel & Grid Kartu
 * - Hak akses granular: Teknisi dapat update status & catat perbaikan, Admin kelola master & kategori
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/icons.php';

require_login();

$pdo = get_db_connection();
$currentUser = current_user();
$canManageMaster = has_role(['superadmin', 'admin']);
$pageTitle = 'Inventaris & Manajemen Aset';

// Get Sites for dropdown
$sitesStmt = $pdo->query("SELECT id, site_name, site_id_str, city FROM sites ORDER BY site_name ASC");
$sitesList = $sitesStmt ? $sitesStmt->fetchAll(PDO::FETCH_ASSOC) : [];

// Get Categories for initial load
$catStmt = $pdo->query("SELECT * FROM asset_categories ORDER BY name ASC");
$categoriesList = $catStmt ? $catStmt->fetchAll(PDO::FETCH_ASSOC) : [];

require_once __DIR__ . '/includes/header.php';
?>

<div class="inv-page-container">

  <!-- 1. Page Header & Actions Toolbar -->
  <div class="inventory-header-bar">
    <div class="inventory-title-group">
      <h1 class="inventory-main-title">
        <?= app_icon('server', 26, '', 'var(--primary)') ?>
        <span>Inventaris &amp; Manajemen Aset</span>
      </h1>
      <p class="inventory-subtitle">Manajemen perangkat keras, infrastruktur MEP, riwayat kerusakan &amp; perbaikan, serta pelacakan QR Code.</p>
    </div>

    <div class="inventory-header-actions">
      <!-- Scan QR Kamera (Semua User / Teknisi) -->
      <button type="button" class="btn btn-secondary btn-inventory-header" onclick="openQrScannerModal()" title="Pindai Stiker QR Perangkat dengan Kamera">
        <?= app_icon('camera', 16) ?>
        <span>Scan QR Aset</span>
      </button>

      <!-- Cetak Label HVS A4 (Semua User) -->
      <a href="print_asset_labels" target="_blank" class="btn btn-secondary btn-inventory-header" title="Cetak Lembaran Stiker QR Code Format Kertas HVS A4">
        <?= app_icon('printer', 16) ?>
        <span>Cetak Label HVS (A4)</span>
      </a>

      <!-- Export CSV / Excel (Semua User) -->
      <button type="button" class="btn btn-secondary btn-inventory-header" onclick="exportAssetsCsv()" title="Unduh Daftar Aset dalam Format CSV / Excel">
        <?= app_icon('download', 16) ?>
        <span>Export CSV</span>
      </button>

      <!-- Kesehatan Aset per Site (Semua User) -->
      <button type="button" class="btn btn-secondary btn-inventory-header" onclick="openSiteHealthModal()" title="Rekap Kesehatan Perangkat per Site">
        <?= app_icon('activity', 16) ?>
        <span>Kesehatan Site</span>
      </button>

      <?php if ($canManageMaster): ?>
      <!-- Kelola Kategori (Admin Only) -->
      <button type="button" class="btn btn-secondary btn-inventory-header" onclick="openCategoriesModal()" title="Kelola Kategori Kustom Aset">
        <?= app_icon('grid', 16) ?>
        <span>Kelola Kategori</span>
      </button>

      <!-- Tambah Aset Baru (Admin Only) -->
      <button type="button" class="btn btn-primary btn-inventory-header" onclick="openAssetModal(null)" title="Daftarkan Perangkat Aset Baru">
        <?= app_icon('plus', 16, '', '#ffffff') ?>
        <span>Tambah Aset</span>
      </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- 2. KPI Summary Cards Grid (Klik untuk Filter Cepat) -->
  <div class="inventory-kpi-grid">
    <div class="inv-kpi-card" data-kpi-status="" onclick="filterByKpiStatus('')" title="Tampilkan Semua Aset">
      <div class="inv-kpi-icon" style="background: rgba(0, 128, 128, 0.12); color: var(--primary);">
        <?= app_icon('server', 20) ?>
      </div>
      <div class="inv-kpi-info">
        <span class="inv-kpi-num" id="kpi_total">0</span>
        <span class="inv-kpi-label">Total Perangkat Aset</span>
      </div>
    </div>

    <div class="inv-kpi-card" data-kpi-status="normal" onclick="filterByKpiStatus('normal')" title="Filter Perangkat Beroperasi Normal">
      <div class="inv-kpi-icon" style="background: rgba(16, 185, 129, 0.12); color: #10b981;">
        <?= app_icon('check-circle', 20) ?>
      </div>
      <div class="inv-kpi-info">
        <span class="inv-kpi-num" id="kpi_normal" style="color: #10b981;">0</span>
        <span class="inv-kpi-label">Beroperasi Normal</span>
      </div>
    </div>

    <div class="inv-kpi-card" data-kpi-status="maintenance" onclick="filterByKpiStatus('maintenance')" title="Filter Perangkat Sedang Servis / Dirawat">
      <div class="inv-kpi-icon" style="background: rgba(245, 158, 11, 0.12); color: #f59e0b;">
        <?= app_icon('refresh', 20) ?>
      </div>
      <div class="inv-kpi-info">
        <span class="inv-kpi-num" id="kpi_maintenance" style="color: #f59e0b;">0</span>
        <span class="inv-kpi-label">Sedang Servis / Dirawat</span>
      </div>
    </div>

    <div class="inv-kpi-card" data-kpi-status="damaged" onclick="filterByKpiStatus('damaged')" title="Filter Perangkat Rusak / Gangguan">
      <div class="inv-kpi-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
        <?= app_icon('alert-triangle', 20) ?>
      </div>
      <div class="inv-kpi-info">
        <span class="inv-kpi-num" id="kpi_damaged" style="color: #ef4444;">0</span>
        <span class="inv-kpi-label">Rusak / Gangguan</span>
      </div>
    </div>
  </div>

  <!-- Toast Notification Container -->
  <div id="inv_toast_container" class="inv-toast-container" aria-live="polite"></div>

  <!-- 3. Filter & Controls Card -->
  <div class="inventory-controls-card">
    <!-- Top Filter Controls Bar: Search, Site Dropdown, Status Dropdown, View Toggles -->
    <div class="inv-controls-row">
      <!-- Search Input with Icon -->
      <div class="inv-search-wrapper">
        <span class="inv-search-icon">
          <?= app_icon('search', 16) ?>
        </span>
        <input type="text" id="inventory_search" class="inv-search-input" placeholder="Cari nama perangkat, kode aset, SN, brand, atau IP..." oninput="debounceSearchAssets()">
      </div>

      <!-- Site Select Dropdown -->
      <div class="inv-select-wrapper">
        <select id="filter_site" class="inv-select-control" onchange="loadAssets()">
          <option value="">Semua Lokasi Site / Tower</option>
          <?php foreach ($sitesList as $s): ?>
          <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['site_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Status Select Dropdown -->
      <div class="inv-select-wrapper">
        <select id="filter_status" class="inv-select-control" onchange="loadAssets()">
          <option value="">Semua Status Kondisi</option>
          <option value="normal">🟢 Beroperasi Normal</option>
          <option value="maintenance">🟡 Servis / Maintenance</option>
          <option value="damaged">🔴 Rusak / Gangguan</option>
          <option value="standby">🔵 Cadangan / Standby</option>
          <option value="decommissioned">⚫ Afkir / Rusak Permanen</option>
          <option value="warranty_alert">⏳ Garansi Habis / &lt; 90 Hari</option>
        </select>
      </div>

      <!-- View Switcher & Refresh Buttons -->
      <div class="inv-view-toggle-box">
        <button type="button" class="inv-toggle-btn active" id="btn_view_table" onclick="switchAssetView('table')" title="Tampilan Tabel">
          <?= app_icon('list', 15) ?>
          <span>Tabel</span>
        </button>
        <button type="button" class="inv-toggle-btn" id="btn_view_grid" onclick="switchAssetView('grid')" title="Tampilan Kartu Grid">
          <?= app_icon('grid', 15) ?>
          <span>Kartu</span>
        </button>
        <button type="button" class="inv-toggle-btn" onclick="loadAssets()" title="Segarkan Data Aset">
          <?= app_icon('refresh', 15) ?>
        </button>
      </div>
    </div>

    <!-- Category Chips Strip (Horizontal Scroll on Mobile) -->
    <div class="inv-chips-bar" id="category_chips_container">
      <button type="button" class="inv-chip-item active" data-cat-id="" onclick="selectCategoryChip(this, '')">
        Semua Kategori
      </button>
      <?php foreach ($categoriesList as $c): ?>
      <button type="button" class="inv-chip-item" data-cat-id="<?= (int)$c['id'] ?>" onclick="selectCategoryChip(this, '<?= (int)$c['id'] ?>')">
        <span class="inv-chip-dot" style="background-color: <?= htmlspecialchars($c['color'] ?: '#008080') ?>;"></span>
        <span><?= htmlspecialchars($c['name']) ?></span>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- 4. Loading State -->
  <div id="assets_loading_spinner" class="inv-loading-state" style="display: none;">
    <div class="spinner-border text-primary" role="status"></div>
    <div class="mt-2 text-muted" style="font-size: 0.85rem;">Memuat data inventaris aset...</div>
  </div>

  <!-- 5. Empty State -->
  <div id="assets_empty_state" class="inv-empty-card" style="display: none;">
    <div class="inv-empty-icon">📦</div>
    <h4 class="inv-empty-title">Tidak Ditemukan Perangkat Aset</h4>
    <p class="inv-empty-desc">Tidak ada data aset yang cocok dengan filter atau kata kunci pencarian Anda saat ini.</p>
    <?php if ($canManageMaster): ?>
    <div class="mt-3">
      <button type="button" class="btn btn-primary" onclick="openAssetModal(null)">+ Tambah Aset Pertama</button>
    </div>
    <?php endif; ?>
  </div>

  <!-- 6. TABLE VIEW -->
  <div id="assets_table_view" class="inv-table-card">
    <div class="table-responsive">
      <table class="inv-data-table" id="assets_table">
        <thead>
          <tr>
            <th style="width: 145px;">Kode Aset</th>
            <th>Nama Perangkat &amp; Brand</th>
            <th style="width: 170px;">Kategori</th>
            <th>Lokasi &amp; Posisi</th>
            <th style="width: 150px;">Nomor Seri (SN)</th>
            <th style="width: 130px; text-align: center;">Status</th>
            <th style="width: 180px; text-align: center;">Aksi</th>
          </tr>
        </thead>
        <tbody id="assets_table_body">
          <!-- Populated by JS -->
        </tbody>
      </table>
    </div>
  </div>

  <!-- 7. GRID CARDS VIEW -->
  <div id="assets_grid_view" class="inv-cards-grid" style="display: none;">
    <!-- Populated by JS -->
  </div>

</div>

<!-- ========================================================================= -->
<!-- MODAL 1: DETAIL ASET & BUKU RIWAYAT (TIMELINE KERUSAKAN & PERBAIKAN)      -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="asset_detail_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 840px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.6rem;">📦</span>
        <div>
          <h3 class="modal-title mb-0" id="detail_asset_name" style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0;">Detail Perangkat Aset</h3>
          <span class="inv-code-badge" id="detail_asset_code_badge" style="margin-top: 2px;">AST-KNO-0000</span>
        </div>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeAssetDetailModal()">&times;</button>
    </div>

    <!-- Tabs inside Detail Modal -->
    <div class="inv-modal-tabs-strip">
      <button type="button" class="inv-modal-tab-btn active" id="tab_btn_spec" onclick="switchDetailTab('spec')">
        Spesifikasi &amp; QR
      </button>
      <button type="button" class="inv-modal-tab-btn" id="tab_btn_history" onclick="switchDetailTab('history')">
        Buku Riwayat &amp; Servis (<span id="detail_log_count">0</span>)
      </button>
    </div>

    <div class="workspace-modal-body p-3">
      <!-- TAB 1: SPESIFIKASI & QR CODE -->
      <div id="detail_tab_spec">
        <div class="inv-detail-split">
          <!-- Left: Spec Table -->
          <div class="inv-detail-spec-col">
            <table class="inv-spec-table">
              <tbody>
                <tr>
                  <td class="inv-spec-label">Kategori</td>
                  <td id="dt_category" class="inv-spec-val fw-bold">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Brand &amp; Model</td>
                  <td id="dt_brand_model" class="inv-spec-val fw-bold">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Nomor Seri (SN)</td>
                  <td id="dt_serial" class="inv-spec-val font-monospace fw-bold">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">IP Address</td>
                  <td id="dt_ip" class="inv-spec-val font-monospace">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">MAC Address</td>
                  <td id="dt_mac" class="inv-spec-val font-monospace">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Lokasi Site</td>
                  <td id="dt_site" class="inv-spec-val fw-bold">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Posisi Rak / Detail</td>
                  <td id="dt_location_detail" class="inv-spec-val">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Status Kondisi</td>
                  <td id="dt_status" class="inv-spec-val">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Tgl Pengadaan</td>
                  <td id="dt_purchase_date" class="inv-spec-val">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Garansi Berakhir</td>
                  <td id="dt_warranty" class="inv-spec-val">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Jadwal Servis Berikutnya</td>
                  <td id="dt_next_maintenance" class="inv-spec-val">-</td>
                </tr>
                <tr>
                  <td class="inv-spec-label">Catatan Khusus</td>
                  <td id="dt_notes" class="inv-spec-val" style="white-space: pre-wrap;">-</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Right: Sharp QR Code Generator & Label Preview -->
          <div class="inv-detail-qr-col">
            <div class="inv-qr-preview-card">
              <div class="inv-qr-card-title">STIKER QR CODE PERANGKAT</div>
              <div class="inv-qr-canvas-box">
                <canvas id="detail_qr_canvas"></canvas>
              </div>
              <div class="inv-qr-code-text" id="detail_qr_label">AST-KNO-0000</div>
              <div class="inv-qr-actions-box">
                <button type="button" class="btn btn-sm btn-secondary" onclick="downloadQrCode()">Unduh QR</button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="printSingleSticker()">Cetak Stiker</button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 2: TIMELINE RIWAYAT KERUSAKAN & PERBAIKAN -->
      <div id="detail_tab_history" style="display: none;">
        <div class="inv-history-header-row">
          <span class="text-muted" style="font-size: 0.8rem;">Buku rekam jejak kerusakan, perawatan berkala, perbaikan, dan mutasi perangkat.</span>
          <button type="button" class="btn btn-sm btn-primary" onclick="openUpdateStatusModalFromDetail()">
            <?= app_icon('plus', 14, '', '#fff') ?>
            <span>+ Catat Kondisi / Perbaikan</span>
          </button>
        </div>

        <div id="asset_logs_timeline" class="inv-timeline-container">
          <!-- Populated by JS -->
        </div>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-warning me-auto" onclick="openUpdateStatusModalFromDetail()" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 700;">
        <?= app_icon('alert-triangle', 15) ?>
        <span>Update Status / Lapor Rusak</span>
      </button>

      <?php if ($canManageMaster): ?>
      <button type="button" class="btn btn-secondary" onclick="editCurrentAssetFromDetail()">
        <?= app_icon('edit', 14) ?>
        <span>Edit Master Aset</span>
      </button>
      <?php endif; ?>

      <button type="button" class="btn btn-secondary" onclick="closeAssetDetailModal()">Tutup</button>
    </div>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 2: UPDATE STATUS & LAPOR KERUSAKAN / PERBAIKAN (Semua User/Teknisi) -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="update_status_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 640px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.5rem;">🛠️</span>
        <div>
          <h3 class="modal-title mb-0" style="font-size: 1.1rem; font-weight: 800; color: var(--text-main); margin: 0;">Update Status &amp; Catat Perbaikan</h3>
          <span class="text-muted" style="font-size: 0.76rem;" id="status_modal_asset_title">Nama Perangkat</span>
        </div>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeUpdateStatusModal()">&times;</button>
    </div>

    <form id="form_update_status" onsubmit="submitUpdateStatus(event)">
      <input type="hidden" name="action" value="update_status">
      <input type="hidden" name="asset_id" id="status_asset_id">

      <div class="workspace-modal-body p-3">
        <!-- Pilihan Status Baru -->
        <div style="margin-bottom: 1rem;">
          <label class="form-label" style="font-weight: 700; margin-bottom: 6px;">Status Baru Perangkat <span style="color: #ef4444;">*</span></label>
          <div class="inv-status-pick-grid">
            <label class="inv-status-pick-item pick-normal">
              <input type="radio" name="new_status" value="normal" checked>
              <div class="inv-status-pick-body">
                <span class="inv-status-indicator dot-normal"></span>
                <strong>Normal</strong>
                <small>Beroperasi baik</small>
              </div>
            </label>

            <label class="inv-status-pick-item pick-maintenance">
              <input type="radio" name="new_status" value="maintenance">
              <div class="inv-status-pick-body">
                <span class="inv-status-indicator dot-maintenance"></span>
                <strong>Maintenance</strong>
                <small>Sedang dirawat/servis</small>
              </div>
            </label>

            <label class="inv-status-pick-item pick-damaged">
              <input type="radio" name="new_status" value="damaged">
              <div class="inv-status-pick-body">
                <span class="inv-status-indicator dot-damaged"></span>
                <strong>Rusak / Kendala</strong>
                <small>Gangguan operasional</small>
              </div>
            </label>

            <label class="inv-status-pick-item pick-standby">
              <input type="radio" name="new_status" value="standby">
              <div class="inv-status-pick-body">
                <span class="inv-status-indicator dot-standby"></span>
                <strong>Cadangan</strong>
                <small>Disimpan di gudang</small>
              </div>
            </label>
          </div>
        </div>

        <div class="inv-form-grid-2">
          <div>
            <label class="form-label fw-bold">Tipe Aktivitas Log</label>
            <select name="log_type" class="form-control">
              <option value="damage">⚠️ Laporan Kerusakan / Gangguan</option>
              <option value="maintenance">🔧 Pemeliharaan Rutin / Servis</option>
              <option value="repair">✅ Tindakan Perbaikan</option>
              <option value="relocation">🔄 Mutasi / Pindah Lokasi</option>
              <option value="inspection">🔍 Pemeriksaan / Uji Kelayakan</option>
            </select>
          </div>

          <div>
            <label class="form-label fw-bold">Teknisi / Pelapor</label>
            <input type="text" name="performed_by" class="form-control" value="<?= htmlspecialchars($currentUser['full_name'] ?? $currentUser['username'] ?? '') ?>">
          </div>
        </div>

        <div style="margin-bottom: 0.75rem;">
          <label class="form-label fw-bold">Judul Masalah / Catatan Kejadian <span style="color: #ef4444;">*</span></label>
          <input type="text" name="title" class="form-control" placeholder="Contoh: Modul SFP mati terkena petir / Reset konfigurasi port..." required>
        </div>

        <div style="margin-bottom: 0.75rem;">
          <label class="form-label fw-bold">Deskripsi Gejala / Kendala</label>
          <textarea name="description" class="form-control" rows="2" placeholder="Jelaskan detail kendala yang dialami perangkat..."></textarea>
        </div>

        <div style="margin-bottom: 0.75rem;">
          <label class="form-label fw-bold">Tindakan Perbaikan yang Dilakukan</label>
          <textarea name="action_taken" class="form-control" rows="2" placeholder="Langkah perbaikan, penggantian, atau pengujian yang telah selesai..."></textarea>
        </div>

        <div class="inv-form-grid-parts">
          <div>
            <label class="form-label fw-bold">Komponen / Suku Cadang yang Diganti</label>
            <input type="text" name="parts_replaced" class="form-control" placeholder="Contoh: SFP Bidi 1.25G 20km / Adaptor 12V 2A">
          </div>
          <div>
            <label class="form-label fw-bold">Biaya Perbaikan (Rp)</label>
            <input type="number" name="cost" class="form-control" placeholder="0" min="0">
          </div>
        </div>

        <div style="margin-bottom: 0.5rem;">
          <label class="form-label fw-bold">Foto Bukti Kerusakan / Hasil Perbaikan</label>
          <input type="file" name="photo_evidence" class="form-control" accept="image/*" capture="environment">
          <small class="text-muted" style="font-size: 0.72rem; display: block; margin-top: 3px;">Bisa langsung ambil foto dari kamera HP atau unggah file JPG/PNG.</small>
        </div>
      </div>

      <div class="workspace-modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeUpdateStatusModal()">Batal</button>
        <button type="submit" class="btn btn-primary" id="btn_submit_status">
          Simpan &amp; Perbarui Status
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 3: TAMBAH / EDIT MASTER ASET (Khusus Admin & Superadmin)            -->
<!-- ========================================================================= -->
<?php if ($canManageMaster): ?>
<div class="workspace-modal-backdrop" id="asset_master_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 680px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.5rem;">📋</span>
        <h3 class="modal-title mb-0" id="master_modal_title" style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0;">Tambah Perangkat Aset Baru</h3>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeAssetMasterModal()">&times;</button>
    </div>

    <form id="form_asset_master" onsubmit="submitAssetMaster(event)" enctype="multipart/form-data">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="master_asset_id" value="0">

      <div class="workspace-modal-body p-3">
        <div class="inv-form-grid-code">
          <div>
            <label class="form-label fw-bold">Kode Aset</label>
            <div style="display: flex; gap: 4px;">
              <input type="text" name="asset_code" id="inp_asset_code" class="form-control font-monospace" placeholder="AST-KNO-2026-0001">
              <button type="button" class="btn btn-secondary btn-sm" onclick="fetchNextAssetCode()" title="Buat Kode Otomatis">Auto</button>
            </div>
          </div>

          <div>
            <label class="form-label fw-bold">Nama Perangkat <span style="color: #ef4444;">*</span></label>
            <input type="text" name="name" id="inp_name" class="form-control" placeholder="Contoh: Cisco Catalyst 2960X / Genset Perkins 50kVA" required>
          </div>
        </div>

        <div class="inv-form-grid-2">
          <div>
            <label class="form-label fw-bold">Kategori Aset <span style="color: #ef4444;">*</span></label>
            <select name="category_id" id="inp_category_id" class="form-control" required>
              <option value="">Pilih Kategori...</option>
              <?php foreach ($categoriesList as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div>
            <label class="form-label fw-bold">Lokasi Site / Tower</label>
            <select name="site_id" id="inp_site_id" class="form-control">
              <option value="">-- Tidak Terpasang / Gudang Cadangan --</option>
              <?php foreach ($sitesList as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['site_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div style="margin-bottom: 0.75rem;">
          <label class="form-label fw-bold">Posisi Rak / Lokasi Detail</label>
          <input type="text" name="location_detail" id="inp_location_detail" class="form-control" placeholder="Contoh: Rack Server 01 U-14 / Ruang Baterai Lantai 1 / Tower Sektor A">
        </div>

        <div class="inv-form-grid-2">
          <div>
            <label class="form-label fw-bold">Brand / Pabrikan</label>
            <input type="text" name="brand" id="inp_brand" class="form-control" placeholder="Contoh: Cisco Systems / Schneider / Perkins">
          </div>

          <div>
            <label class="form-label fw-bold">Tipe / Model</label>
            <input type="text" name="model_type" id="inp_model_type" class="form-control" placeholder="Contoh: Catalyst 2960X-48FPS-L">
          </div>
        </div>

        <div class="inv-form-grid-3">
          <div>
            <label class="form-label fw-bold">Nomor Seri (SN)</label>
            <input type="text" name="serial_number" id="inp_serial_number" class="form-control font-monospace" placeholder="FOC2348V0B1">
          </div>

          <div>
            <label class="form-label fw-bold">IP Address</label>
            <input type="text" name="ip_address" id="inp_ip_address" class="form-control font-monospace" placeholder="192.168.10.2">
          </div>

          <div>
            <label class="form-label fw-bold">MAC Address</label>
            <input type="text" name="mac_address" id="inp_mac_address" class="form-control font-monospace" placeholder="70:69:5A:21:44:A0">
          </div>
        </div>

        <div class="inv-form-grid-2">
          <div>
            <label class="form-label fw-bold">Tgl Pengadaan</label>
            <input type="date" name="purchase_date" id="inp_purchase_date" class="form-control">
          </div>

          <div>
            <label class="form-label fw-bold">Garansi Berakhir</label>
            <input type="date" name="warranty_expiry" id="inp_warranty_expiry" class="form-control">
          </div>
        </div>

        <div class="inv-form-grid-2">
          <div>
            <label class="form-label fw-bold">Jadwal Servis Berikutnya</label>
            <input type="date" name="next_maintenance_date" id="inp_next_maintenance_date" class="form-control">
          </div>

          <div>
            <label class="form-label fw-bold">Harga Perolehan (Rp)</label>
            <input type="number" name="price" id="inp_price" class="form-control" placeholder="0" min="0">
          </div>
        </div>

        <div class="inv-form-grid-code">
          <div>
            <label class="form-label fw-bold">Status Awal</label>
            <select name="status" id="inp_status" class="form-control">
              <option value="normal">🟢 Beroperasi Normal</option>
              <option value="maintenance">🟡 Dalam Perawatan</option>
              <option value="damaged">🔴 Rusak / Gangguan</option>
              <option value="standby">🔵 Cadangan (Standby)</option>
              <option value="decommissioned">⚫ Afkir (Pensiun)</option>
            </select>
          </div>

          <div>
            <label class="form-label fw-bold">Foto Fisik Perangkat</label>
            <input type="file" name="photo" id="inp_photo" class="form-control" accept="image/*">
          </div>
        </div>

        <div style="margin-bottom: 0.5rem;">
          <label class="form-label fw-bold">Catatan / Keterangan Tambahan</label>
          <textarea name="notes" id="inp_notes" class="form-control" rows="2" placeholder="Catatan kapasitas, konfigurasi khusus, atau peruntukan perangkat..."></textarea>
        </div>
      </div>

      <div class="workspace-modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeAssetMasterModal()">Batal</button>
        <button type="submit" class="btn btn-primary" id="btn_submit_master">Simpan Master Aset</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 4: KELOLA KATEGORI KUSTOM (Khusus Admin & Superadmin)              -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="categories_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 660px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.5rem;">🏷️</span>
        <h3 class="modal-title mb-0" style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0;">Kelola Kategori Kustom Aset</h3>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeCategoriesModal()">&times;</button>
    </div>

    <div class="workspace-modal-body p-3">
      <!-- List Existing Categories -->
      <div class="table-responsive" style="margin-bottom: 1rem; border: 1px solid var(--border); border-radius: var(--radius-md);">
        <table class="inv-data-table" style="font-size: 0.85rem;">
          <thead>
            <tr>
              <th style="width: 50px;">Warna</th>
              <th>Nama Kategori</th>
              <th>Kode</th>
              <th>Total Aset</th>
              <th style="width: 70px; text-align: center;">Aksi</th>
            </tr>
          </thead>
          <tbody id="category_manage_table_body">
            <!-- Populated by JS -->
          </tbody>
        </table>
      </div>

      <!-- Add/Edit Category Form -->
      <div class="inv-cat-form-card">
        <h4 style="font-size: 0.9rem; font-weight: 700; margin-bottom: 8px;" id="cat_form_title">+ Tambah Kategori Baru</h4>
        <form id="form_category" onsubmit="submitCategory(event)">
          <input type="hidden" name="action" value="save_category">
          <input type="hidden" name="id" id="cat_id" value="0">

          <div class="inv-cat-form-grid">
            <div>
              <label class="form-label" style="font-size: 0.78rem; font-weight: 700;">Nama Kategori *</label>
              <input type="text" name="name" id="cat_name" class="form-control" style="height: 36px; font-size: 0.82rem;" placeholder="Contoh: Fiber Optik / Solar Cell" required>
            </div>
            <div>
              <label class="form-label" style="font-size: 0.78rem; font-weight: 700;">Warna Aksen</label>
              <input type="color" name="color" id="cat_color" class="form-control" style="height: 36px; padding: 2px;" value="#008080">
            </div>
            <div style="display: flex; align-items: flex-end;">
              <button type="submit" class="btn btn-primary" style="height: 36px; width: 100%; font-size: 0.82rem;" id="btn_save_cat">Simpan</button>
            </div>
          </div>
          <div>
            <input type="text" name="description" id="cat_desc" class="form-control" style="height: 34px; font-size: 0.8rem;" placeholder="Deskripsi singkat jenis perangkat kategori ini...">
          </div>
        </form>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeCategoriesModal()">Selesai</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ========================================================================= -->
<!-- MODAL 5: PEMINDAI KAMERA QR CODE (Native BarcodeDetector / WebCam)       -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="qr_scanner_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 460px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.5rem;">📷</span>
        <h3 class="modal-title mb-0" style="font-size: 1.15rem; font-weight: 800; color: var(--text-main); margin: 0;">Pindai QR Code Perangkat</h3>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeQrScannerModal()">&times;</button>
    </div>

    <div class="workspace-modal-body p-3 text-center">
      <div class="inv-camera-box">
        <video id="qr_camera_video" autoplay playsinline muted></video>
        <div class="inv-scan-crosshair"></div>
      </div>
      <div class="mt-2 text-muted" id="qr_scanner_status_text" style="font-size: 0.8rem;">
        Arahkan kamera ke stiker QR Code pada perangkat...
      </div>

      <!-- Fallback Input text manual -->
      <div style="margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--border);">
        <div style="display: flex; gap: 6px;">
          <input type="text" id="manual_qr_input" class="form-control font-monospace" style="font-size: 0.85rem;" placeholder="Ketik kode aset (AST-KNO-...)">
          <button type="button" class="btn btn-primary" onclick="lookupManualAssetCode()">Cari</button>
        </div>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeQrScannerModal()">Tutup Kamera</button>
    </div>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 6: REKAP KESEHATAN ASET PER SITE                                    -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="site_health_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 760px;">
    <div class="workspace-modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-size: 1.4rem;">📊</span>
        <div>
          <h3 class="modal-title mb-0" style="font-size: 1.1rem; font-weight: 800; color: var(--text-main); margin: 0;">Rekap Kesehatan Aset per Site</h3>
          <small style="color: var(--text-muted); font-size: 0.78rem;">Klik nama site untuk langsung memfilter daftar aset</small>
        </div>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeSiteHealthModal()">&times;</button>
    </div>

    <div class="workspace-modal-body p-3">
      <div class="table-responsive">
        <table class="inv-data-table" style="font-size: 0.84rem;">
          <thead>
            <tr>
              <th>Lokasi Site</th>
              <th style="text-align: center;">Total</th>
              <th style="text-align: center;">Normal</th>
              <th style="text-align: center;">Servis</th>
              <th style="text-align: center;">Rusak</th>
              <th style="text-align: center;">Kesiapan</th>
            </tr>
          </thead>
          <tbody id="site_health_tbody">
            <tr><td colspan="6" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">Memuat data...</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeSiteHealthModal()">Tutup</button>
    </div>
  </div>
</div>

<!-- ========================================================================= -->
<!-- CSS STYLES FOR INVENTORY MODULE (Native Anti-Slop System)                 -->
<!-- ========================================================================= -->
<style>
/* 0. Outer Page Container */
.inv-page-container {
  max-width: 1440px;
  margin: 0 auto;
  padding: 1.5rem 1.75rem 2.5rem 1.75rem;
}
@media (max-width: 768px) {
  .inv-page-container {
    padding: 1rem 1rem 5.5rem 1rem;
  }
}

/* 1. Header Toolbar */
.inventory-header-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 16px;
  margin-bottom: 1.75rem;
}
.inventory-title-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.inventory-main-title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 1.5rem;
  font-weight: 800;
  color: var(--text-main);
  letter-spacing: -0.015em;
  margin: 0;
}
.inventory-subtitle {
  font-size: 0.86rem;
  color: var(--text-muted);
  margin: 0;
  line-height: 1.45;
}
.inventory-header-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.btn-inventory-header {
  height: 40px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  font-size: 0.84rem;
  font-weight: 700;
  padding: 0 16px;
  border-radius: var(--radius-md);
  text-decoration: none;
  white-space: nowrap;
}

/* 2. KPI Summary Cards Grid */
.inventory-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 16px;
  margin-bottom: 1.75rem;
}
@media (max-width: 992px) {
  .inventory-kpi-grid {
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
  }
}
@media (max-width: 768px) {
  .inventory-header-bar {
    flex-direction: column;
    align-items: stretch;
    gap: 12px;
    margin-bottom: 1.25rem;
  }
  .inventory-main-title {
    font-size: 1.25rem;
  }
  .inventory-header-actions {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 8px;
  }
  .btn-inventory-header {
    width: 100%;
    height: 40px;
    padding: 0 10px;
    font-size: 0.8rem;
  }
}
@media (max-width: 480px) {
  .inventory-kpi-grid {
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
    margin-bottom: 1.25rem;
  }
  .inv-kpi-card {
    padding: 0.8rem 0.85rem !important;
    gap: 10px !important;
  }
  .inv-kpi-icon {
    width: 34px !important;
    height: 34px !important;
  }
  .inv-kpi-num {
    font-size: 1.15rem !important;
  }
}
.inv-kpi-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 1.1rem 1.25rem;
  display: flex;
  align-items: center;
  gap: 14px;
  box-shadow: 0 1px 3px rgba(0,0,0,0.03);
  transition: transform 0.18s ease, box-shadow 0.18s ease;
}
.inv-kpi-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(0,0,0,0.06);
}
.inv-kpi-icon {
  width: 40px;
  height: 40px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.inv-kpi-info {
  display: flex;
  flex-direction: column;
}
.inv-kpi-num {
  font-size: 1.35rem;
  font-weight: 900;
  color: var(--text-main);
  line-height: 1.15;
}
.inv-kpi-label {
  font-size: 0.72rem;
  color: var(--text-subtle);
  font-weight: 600;
}

/* 3. Filter Controls Card */
.inventory-controls-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 1.25rem 1.4rem;
  margin-bottom: 1.5rem;
  box-shadow: 0 1px 4px rgba(0,0,0,0.03);
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.inv-controls-row {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}
.inv-search-wrapper {
  position: relative;
  flex: 2;
  min-width: 240px;
}
@media (max-width: 768px) {
  .inventory-controls-card {
    padding: 1rem;
    gap: 12px;
    margin-bottom: 1.25rem;
  }
  .inv-controls-row {
    gap: 10px;
  }
  .inv-search-wrapper {
    flex: 1 1 100%;
    min-width: 100%;
  }
  .inv-select-wrapper {
    flex: 1 1 calc(50% - 5px);
    min-width: 140px;
  }
  .inv-view-toggle-box {
    width: 100%;
    justify-content: space-between;
    margin-left: 0;
  }
  .inv-toggle-btn {
    flex: 1;
    justify-content: center;
    padding: 7px 10px;
  }
}
@media (max-width: 480px) {
  .inv-select-wrapper {
    flex: 1 1 100%;
  }
}
.inv-search-icon {
  position: absolute;
  left: 11px;
  top: 50%;
  transform: translateY(-50%);
  color: var(--text-subtle);
  pointer-events: none;
  display: flex;
  align-items: center;
}
.inv-search-input {
  width: 100%;
  height: 38px;
  padding: 0 12px 0 34px;
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--bg-alt);
  color: var(--text-main);
  font-size: 0.85rem;
  outline: none;
  transition: all 0.15s ease;
  box-sizing: border-box;
}
.inv-search-input:focus {
  border-color: var(--primary);
  background: var(--bg-card);
  box-shadow: 0 0 0 2px var(--primary-subtle);
}
.inv-select-wrapper {
  flex: 1;
  min-width: 170px;
}
.inv-select-control {
  width: 100%;
  height: 38px;
  padding: 0 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--bg-alt);
  color: var(--text-main);
  font-size: 0.82rem;
  font-weight: 600;
  outline: none;
  cursor: pointer;
  box-sizing: border-box;
}
.inv-select-control:focus {
  border-color: var(--primary);
  background: var(--bg-card);
  box-shadow: 0 0 0 2px var(--primary-subtle);
}
.inv-view-toggle-box {
  display: inline-flex;
  align-items: center;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  padding: 3px;
  gap: 3px;
  margin-left: auto;
}
.inv-toggle-btn {
  background: transparent;
  border: none;
  border-radius: calc(var(--radius-sm) - 2px);
  padding: 5px 10px;
  font-size: 0.78rem;
  font-weight: 700;
  color: var(--text-muted);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  transition: all 0.15s ease;
}
.inv-toggle-btn:hover {
  color: var(--text-main);
}
.inv-toggle-btn.active {
  background: var(--primary);
  color: #ffffff;
  box-shadow: 0 2px 4px rgba(0, 128, 128, 0.25);
}

/* Category Chips Strip */
.inv-chips-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  overflow-x: auto;
  padding-bottom: 4px;
  -webkit-overflow-scrolling: touch;
}
.inv-chips-bar::-webkit-scrollbar {
  height: 4px;
}
.inv-chips-bar::-webkit-scrollbar-thumb {
  background: var(--border);
  border-radius: 999px;
}
.inv-chip-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: 999px;
  padding: 4px 12px;
  font-size: 0.76rem;
  font-weight: 700;
  color: var(--text-muted);
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}
.inv-chip-item:hover {
  background: var(--bg-card);
  color: var(--primary);
  border-color: var(--primary);
}
.inv-chip-item.active {
  background: var(--primary);
  color: #ffffff;
  border-color: var(--primary);
}
.inv-chip-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}

/* 4. Table Card & Data Table */
.inv-table-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  overflow: hidden;
  box-shadow: 0 1px 4px rgba(0,0,0,0.03);
  margin-bottom: 1.5rem;
}
.inv-data-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
}
.inv-data-table thead {
  background: var(--bg-alt);
  border-bottom: 1px solid var(--border);
}
.inv-data-table th {
  padding: 0.9rem 1.15rem;
  font-size: 0.74rem;
  font-weight: 800;
  color: var(--text-muted);
  text-transform: uppercase;
  letter-spacing: 0.5px;
  text-align: left;
  white-space: nowrap;
}
.inv-data-table td {
  padding: 1.05rem 1.15rem;
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
}
.inv-data-table tbody tr:hover {
  background: rgba(0, 128, 128, 0.03);
}

/* Table Column Details */
.inv-code-badge {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.76rem;
  font-weight: 700;
  background: var(--bg-alt);
  color: var(--text-main);
  border: 1px solid var(--border);
  padding: 3px 7px;
  border-radius: 4px;
  display: inline-block;
  white-space: nowrap;
}
.asset-table-name {
  font-size: 0.88rem;
  font-weight: 800;
  color: var(--text-main);
  line-height: 1.35;
  cursor: pointer;
  text-decoration: none;
  display: block;
  transition: color 0.15s ease;
}
.asset-table-name:hover {
  color: var(--primary);
}
.asset-table-sub {
  font-size: 0.76rem;
  color: var(--text-muted);
  margin-top: 2px;
  display: block;
}
.asset-sn-badge {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.78rem;
  color: var(--text-subtle);
  background: var(--bg-alt);
  padding: 2px 6px;
  border-radius: 4px;
  border: 1px solid var(--border);
  display: inline-block;
}

/* Category Badge in Table */
.inv-cat-pill {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 4px;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  white-space: nowrap;
}

/* Status Badges */
.asset-status-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 3px 8px;
  border-radius: 4px;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  white-space: nowrap;
}
.status-badge-normal { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
.status-badge-maintenance { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
.status-badge-damaged { background: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; }
.status-badge-standby { background: #e0f2fe; color: #0369a1; border: 1px solid #7dd3fc; }
.status-badge-decommissioned { background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; }

/* Dark Mode Contrast Adjustments */
[data-theme="dark"] .status-badge-normal { background: rgba(34, 197, 94, 0.16); color: #4ade80; border-color: rgba(34, 197, 94, 0.35); }
[data-theme="dark"] .status-badge-maintenance { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border-color: rgba(245, 158, 11, 0.35); }
[data-theme="dark"] .status-badge-damaged { background: rgba(239, 68, 68, 0.18); color: #f87171; border-color: rgba(239, 68, 68, 0.4); }
[data-theme="dark"] .status-badge-standby { background: rgba(56, 189, 248, 0.16); color: #38bdf8; border-color: rgba(56, 189, 248, 0.35); }
[data-theme="dark"] .status-badge-decommissioned { background: rgba(148, 163, 184, 0.16); color: #cbd5e1; border-color: rgba(148, 163, 184, 0.35); }
[data-theme="dark"] .inv-warranty-badge.warranty-expired { background: rgba(239, 68, 68, 0.18); color: #f87171; border-color: rgba(239, 68, 68, 0.4); }
[data-theme="dark"] .inv-warranty-badge.warranty-soon { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border-color: rgba(245, 158, 11, 0.35); }
[data-theme="dark"] .inv-btn-act.btn-status { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border-color: rgba(245, 158, 11, 0.35); }
[data-theme="dark"] .inv-btn-act.btn-status:hover { background: rgba(245, 158, 11, 0.28); }

/* Interactive KPI Card Active State */
.inv-kpi-card {
  cursor: pointer;
}
.inv-kpi-card.kpi-active {
  border-color: var(--primary);
  box-shadow: 0 0 0 2px var(--primary-subtle);
}

/* Floating Toast Notifications */
.inv-toast-container {
  position: fixed;
  bottom: 20px;
  right: 20px;
  z-index: 9999;
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-width: 360px;
  pointer-events: none;
}
@media (max-width: 640px) {
  .inv-toast-container {
    bottom: auto;
    top: 68px;
    right: 12px;
    left: 12px;
    max-width: none;
  }
}
.inv-toast {
  pointer-events: auto;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0.8rem 1rem;
  border-radius: 10px;
  font-size: 0.84rem;
  font-weight: 600;
  color: #ffffff;
  background: #0f766e;
  box-shadow: 0 10px 25px rgba(0, 0, 0, 0.2);
  animation: invToastIn 0.22s ease;
}
.inv-toast.toast-error { background: #dc2626; }
.inv-toast.toast-warning { background: #d97706; }
@keyframes invToastIn {
  from { opacity: 0; transform: translateY(8px) scale(0.97); }
  to { opacity: 1; transform: translateY(0) scale(1); }
}

/* Tactile Micro-Interactions & Smooth Entrance Animations */
@keyframes invFadeSlideUp {
  from { opacity: 0; transform: translateY(8px); }
  to { opacity: 1; transform: translateY(0); }
}

.inv-kpi-card,
.inv-grid-card,
.inv-timeline-card {
  animation: invFadeSlideUp 0.28s cubic-bezier(0.16, 1, 0.3, 1) both;
}

.inv-data-table tbody tr {
  transition: background-color 0.15s ease, transform 0.15s ease;
  animation: invFadeSlideUp 0.22s cubic-bezier(0.16, 1, 0.3, 1) both;
}

.btn-inventory-header,
.inv-kpi-card,
.inv-chip-item,
.inv-toggle-btn,
.inv-btn-act,
.inv-modal-tab-btn {
  transition: transform 0.14s cubic-bezier(0.16, 1, 0.3, 1), background-color 0.15s ease, border-color 0.15s ease, box-shadow 0.15s ease, color 0.15s ease;
}

.btn-inventory-header:hover {
  transform: translateY(-1px);
  box-shadow: 0 4px 10px rgba(0, 0, 0, 0.08);
}

.btn-inventory-header:active,
.inv-kpi-card:active,
.inv-chip-item:active,
.inv-toggle-btn:active,
.inv-btn-act:active {
  transform: scale(0.97);
}

.inv-btn-act:hover {
  transform: translateY(-1px);
}

#detail_tab_spec,
#detail_tab_history {
  animation: invFadeSlideUp 0.2s cubic-bezier(0.16, 1, 0.3, 1);
}

@media (prefers-reduced-motion: reduce) {
  .inv-kpi-card,
  .inv-grid-card,
  .inv-timeline-card,
  .inv-data-table tbody tr,
  .inv-toast,
  #detail_tab_spec,
  #detail_tab_history {
    animation: none !important;
    transition: none !important;
  }
}

/* Table Action Buttons Group */
.inv-table-actions {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  white-space: nowrap;
}
.inv-btn-act {
  height: 32px;
  padding: 0 10px;
  border-radius: 6px;
  font-size: 0.76rem;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  cursor: pointer;
  border: 1px solid transparent;
  text-decoration: none;
  transition: all 0.15s ease;
  line-height: 1;
}
.inv-btn-act.btn-view {
  background: var(--bg-alt);
  color: var(--text-main);
  border-color: var(--border);
}
.inv-btn-act.btn-view:hover {
  background: var(--primary-subtle);
  color: var(--primary);
  border-color: var(--primary-border);
}
.inv-btn-act.btn-status {
  background: #fef3c7;
  color: #b45309;
  border-color: #fde68a;
}
.inv-btn-act.btn-status:hover {
  background: #fde68a;
}
.inv-btn-act.btn-edit {
  background: var(--bg-alt);
  color: var(--text-muted);
  border-color: var(--border);
}
.inv-btn-act.btn-edit:hover {
  background: #e0f2fe;
  color: #0284c7;
  border-color: #bae6fd;
}
.inv-btn-act.btn-del {
  background: var(--bg-alt);
  color: var(--text-subtle);
  border-color: var(--border);
}
.inv-btn-act.btn-del:hover {
  background: #fee2e2;
  color: #dc2626;
  border-color: #fca5a5;
}

/* 5. Cards Grid View */
.inv-cards-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 16px;
  margin-bottom: 1.75rem;
}
@media (max-width: 640px) {
  .inv-cards-grid {
    grid-template-columns: 1fr;
    gap: 12px;
  }
  .inv-grid-card {
    padding: 1rem;
  }
  .inv-card-footer {
    flex-wrap: wrap;
    gap: 8px;
  }
  .inv-card-footer .inv-btn-act {
    flex: 1 1 auto;
    height: 36px;
  }
}
.inv-grid-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 1.15rem;
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
  overflow-wrap: anywhere;
  box-shadow: 0 1px 3px rgba(0,0,0,0.03);
  transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
}
.inv-grid-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(0,0,0,0.06);
  border-color: var(--primary-border);
}
.inv-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}
.inv-card-body {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.inv-card-meta {
  font-size: 0.78rem;
  color: var(--text-muted);
  display: flex;
  flex-direction: column;
  gap: 3px;
  background: var(--bg-alt);
  padding: 8px 10px;
  border-radius: var(--radius-sm);
  border: 1px solid var(--border);
}
.inv-card-footer {
  margin-top: auto;
  border-top: 1px solid var(--border);
  padding-top: 10px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

/* 6. Modal Specific Layouts */
.inv-modal-tabs-strip {
  display: flex;
  gap: 4px;
  background: var(--bg-alt);
  padding: 6px 14px 0 14px;
  border-bottom: 1px solid var(--border);
}
.inv-modal-tab-btn {
  background: transparent;
  border: none;
  border-bottom: 2px solid transparent;
  padding: 8px 14px;
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--text-muted);
  cursor: pointer;
  transition: all 0.15s ease;
}
.inv-modal-tab-btn.active {
  color: var(--primary);
  border-bottom-color: var(--primary);
}

.inv-detail-split {
  display: grid;
  grid-template-columns: 1.4fr 1fr;
  gap: 16px;
}
@media (max-width: 680px) {
  .inv-detail-split {
    grid-template-columns: 1fr;
  }
}
.inv-spec-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
}
.inv-spec-table td {
  padding: 6px 4px;
  vertical-align: top;
  border-bottom: 1px solid var(--border);
}
.inv-spec-label {
  width: 130px;
  color: var(--text-muted);
  font-size: 0.8rem;
}
.inv-spec-val {
  color: var(--text-main);
}

/* Warranty Alert Badges */
.inv-warranty-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 0.7rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
  margin-top: 4px;
  white-space: nowrap;
}
.warranty-expired {
  background: #fee2e2;
  color: #dc2626;
  border: 1px solid #fca5a5;
}
.warranty-soon {
  background: #fef3c7;
  color: #b45309;
  border: 1px solid #fde68a;
}

/* Mobile Modal & Detail Layout Polish */
.inv-form-grid-2 {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  margin-bottom: 0.75rem;
}
.inv-form-grid-3 {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
  gap: 10px;
  margin-bottom: 0.75rem;
}
.inv-form-grid-code {
  display: grid;
  grid-template-columns: 1fr 1.6fr;
  gap: 10px;
  margin-bottom: 0.75rem;
}
.inv-form-grid-parts {
  display: grid;
  grid-template-columns: 1.4fr 1fr;
  gap: 10px;
  margin-bottom: 0.75rem;
}
.inv-cat-form-grid {
  display: grid;
  grid-template-columns: 1fr 90px 100px;
  gap: 8px;
  margin-bottom: 8px;
}
.workspace-modal-dialog {
  max-height: 92vh;
  max-height: 92dvh;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.workspace-modal-dialog > form {
  display: flex;
  flex-direction: column;
  flex: 1;
  min-height: 0;
  overflow: hidden;
}
.workspace-modal-body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
}
.workspace-modal-footer {
  flex-shrink: 0;
}
.workspace-modal-dialog .btn-close-modal {
  width: 34px;
  height: 34px;
  border-radius: 8px;
  border: 1px solid var(--border);
  background: var(--bg-alt);
  color: var(--text-main);
  font-size: 1.25rem;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}
@media (max-width: 680px) {
  .inv-form-grid-2,
  .inv-form-grid-3,
  .inv-form-grid-code,
  .inv-form-grid-parts,
  .inv-cat-form-grid {
    grid-template-columns: 1fr !important;
    gap: 10px;
  }
  .workspace-modal-dialog {
    width: calc(100vw - 18px) !important;
    max-width: calc(100vw - 18px) !important;
    max-height: 92dvh !important;
    margin: 9px !important;
    border-radius: 14px !important;
  }
  .workspace-modal-header {
    padding: 0.9rem 1rem !important;
  }
  .workspace-modal-body {
    padding: 1rem !important;
  }
  .inv-modal-tabs-strip {
    padding: 4px 10px 0 10px;
    overflow-x: auto;
  }
  .inv-modal-tab-btn {
    padding: 10px 12px;
    white-space: nowrap;
  }
  .inv-spec-table tbody,
  .inv-spec-table tr {
    display: block;
    width: 100%;
  }
  .inv-spec-table tr {
    padding: 9px 0;
    border-bottom: 1px solid var(--border);
  }
  .inv-spec-table td {
    display: block;
    width: 100% !important;
    padding: 0 !important;
    border-bottom: none !important;
  }
  .inv-spec-label {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    margin-bottom: 2px;
  }
  .inv-spec-val {
    font-size: 0.88rem;
  }
  .inv-qr-preview-card {
    padding: 1rem;
  }
  .workspace-modal-footer {
    flex-direction: column-reverse !important;
    align-items: stretch !important;
    gap: 8px !important;
    padding: 0.9rem 1rem !important;
  }
  .workspace-modal-footer .btn {
    width: 100%;
    min-height: 40px;
    justify-content: center;
  }
}

.inv-qr-preview-card {
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 1.25rem;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}
.inv-qr-card-title {
  font-size: 0.72rem;
  font-weight: 800;
  color: var(--text-muted);
  letter-spacing: 0.5px;
  margin-bottom: 8px;
}
.inv-qr-canvas-box {
  background: #ffffff;
  padding: 6px;
  border: 1px solid var(--border);
  border-radius: 6px;
  box-shadow: 0 2px 6px rgba(0,0,0,0.05);
}
.inv-qr-canvas-box canvas {
  width: 150px !important;
  height: 150px !important;
  display: block;
}
.inv-qr-code-text {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.82rem;
  font-weight: 800;
  color: var(--text-main);
  margin-top: 8px;
}
.inv-qr-actions-box {
  display: flex;
  gap: 6px;
  margin-top: 10px;
}

/* Timeline Layout */
.inv-history-header-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 1rem;
}
.inv-timeline-container {
  display: flex;
  flex-direction: column;
  gap: 12px;
  position: relative;
  padding-left: 20px;
}
.inv-timeline-container::before {
  content: '';
  position: absolute;
  left: 7px;
  top: 6px;
  bottom: 6px;
  width: 2px;
  background: var(--border);
}
.inv-timeline-card {
  position: relative;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.inv-timeline-dot {
  position: absolute;
  left: -20px;
  top: 14px;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: var(--primary);
  border: 2px solid var(--bg-card);
}
.inv-timeline-dot.dot-damage { background: #ef4444; }
.inv-timeline-dot.dot-repair { background: #10b981; }
.inv-timeline-dot.dot-maintenance { background: #f59e0b; }

/* Status Pick Grid in Modal */
.inv-status-pick-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 8px;
}
@media (max-width: 576px) {
  .inv-status-pick-grid {
    grid-template-columns: repeat(2, 1fr);
  }
}
.inv-status-pick-item {
  position: relative;
  display: flex;
  align-items: center;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  background: var(--bg-alt);
  cursor: pointer;
  transition: all 0.15s ease;
}
.inv-status-pick-item input {
  position: absolute;
  opacity: 0;
}
.inv-status-pick-item:hover {
  border-color: var(--primary);
}
.inv-status-pick-item:has(input:checked) {
  border-color: var(--primary);
  background: rgba(0, 128, 128, 0.08);
  box-shadow: 0 0 0 2px var(--primary-subtle);
}
.inv-status-pick-body {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.inv-status-pick-body strong {
  font-size: 0.8rem;
  color: var(--text-main);
}
.inv-status-pick-body small {
  font-size: 0.68rem;
  color: var(--text-muted);
}
.inv-status-indicator {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
  margin-bottom: 2px;
}
.dot-normal { background: #10b981; }
.dot-maintenance { background: #f59e0b; }
.dot-damaged { background: #ef4444; }
.dot-standby { background: #0284c7; }

/* Camera Scanner */
.inv-camera-box {
  width: 100%;
  height: 260px;
  background: #000;
  border-radius: var(--radius-md);
  overflow: hidden;
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
}
.inv-camera-box video {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.inv-scan-crosshair {
  position: absolute;
  width: 180px;
  height: 180px;
  border: 2px solid #10b981;
  border-radius: 12px;
  box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.45);
  pointer-events: none;
}

/* Category Form Card in Modal */
.inv-cat-form-card {
  padding: 12px 14px;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
}

/* Empty & Loading States */
.inv-loading-state {
  text-align: center;
  padding: 3rem 1rem;
}
.inv-empty-card {
  text-align: center;
  padding: 3rem 1.5rem;
  background: var(--bg-card);
  border: 1px dashed var(--border);
  border-radius: var(--radius-lg);
  margin-bottom: 1.5rem;
}
.inv-empty-icon {
  font-size: 2.5rem;
  opacity: 0.4;
}
.inv-empty-title {
  font-size: 1.1rem;
  font-weight: 800;
  color: var(--text-main);
  margin-top: 6px;
  margin-bottom: 4px;
}
.inv-empty-desc {
  font-size: 0.82rem;
  color: var(--text-muted);
  margin: 0;
}
</style>

<!-- Load QRious Library for instant offline QR generation -->
<script src="assets/js/qrious.min.js"></script>

<!-- ========================================================================= -->
<!-- JAVASCRIPT CONTROLLER FOR INVENTORY MODULE                                -->
<!-- ========================================================================= -->
<script>
let currentAssets = [];
let currentAssetView = 'table';
let selectedCategoryFilter = '';
let activeDetailAsset = null;
let searchDebounceTimer = null;
let qrCameraStream = null;
let qrScanInterval = null;

const canManageMaster = <?= $canManageMaster ? 'true' : 'false' ?>;

document.addEventListener('DOMContentLoaded', function() {
  if (window.innerWidth <= 768) {
    currentAssetView = 'grid';
    document.getElementById('btn_view_table').classList.remove('active');
    document.getElementById('btn_view_grid').classList.add('active');
  }

  const urlParams = new URLSearchParams(window.location.search);
  const statusParam = urlParams.get('status');
  if (statusParam) {
    const statusSel = document.getElementById('filter_status');
    if (statusSel) statusSel.value = statusParam;
  }

  loadAssets();

  // Auto-open asset detail if opened via QR link (?code=... or ?scan=...)
  const qrCodeParam = urlParams.get('code') || urlParams.get('scan');
  if (qrCodeParam && qrCodeParam.trim() !== '') {
    handleScannedQrResult(qrCodeParam.trim());
  }

  // Close any open modal on Escape key
  document.addEventListener('keydown', function(ev) {
    if (ev.key === 'Escape') {
      closeAllInventoryModals();
    }
  });

  // Close modal when clicking directly on backdrop
  document.querySelectorAll('.workspace-modal-backdrop').forEach(function(backdrop) {
    backdrop.addEventListener('click', function(ev) {
      if (ev.target === backdrop) {
        if (backdrop.id === 'qr_scanner_modal') {
          closeQrScannerModal();
        } else {
          backdrop.style.display = 'none';
          if (backdrop.id === 'asset_detail_modal') activeDetailAsset = null;
        }
      }
    });
  });
});

function closeAllInventoryModals() {
  closeAssetDetailModal();
  closeUpdateStatusModal();
  if (typeof closeAssetMasterModal === 'function') closeAssetMasterModal();
  if (typeof closeCategoriesModal === 'function') closeCategoriesModal();
  closeQrScannerModal();
  closeSiteHealthModal();
}

function showInvToast(message, type) {
  const container = document.getElementById('inv_toast_container');
  if (!container) return;
  const toast = document.createElement('div');
  const t = type || 'success';
  const icon = t === 'error' ? '❌' : (t === 'warning' ? '⚠️' : '✅');
  toast.className = 'inv-toast' + (t === 'error' ? ' toast-error' : (t === 'warning' ? ' toast-warning' : ''));
  toast.innerHTML = `<span>${icon}</span><span>${escapeHtml(message)}</span>`;
  container.appendChild(toast);
  setTimeout(function() {
    toast.style.opacity = '0';
    toast.style.transition = 'opacity 0.25s ease';
    setTimeout(function() { toast.remove(); }, 260);
  }, 3200);
}

function filterByKpiStatus(statusVal) {
  const sel = document.getElementById('filter_status');
  if (sel) {
    sel.value = statusVal;
    loadAssets();
  }
}

function syncKpiActiveCards() {
  const curStatus = document.getElementById('filter_status')?.value || '';
  document.querySelectorAll('.inv-kpi-card[data-kpi-status]').forEach(function(card) {
    const kpiSt = card.getAttribute('data-kpi-status');
    card.classList.toggle('kpi-active', kpiSt === curStatus);
  });
}

// 1. FETCH & RENDER ASSETS
function loadAssets() {
  syncKpiActiveCards();
  const search = document.getElementById('inventory_search').value.trim();
  const siteId = document.getElementById('filter_site').value;
  const status = document.getElementById('filter_status').value;

  const spinner = document.getElementById('assets_loading_spinner');
  const emptyState = document.getElementById('assets_empty_state');
  const tableView = document.getElementById('assets_table_view');
  const gridView = document.getElementById('assets_grid_view');

  spinner.style.display = 'block';

  let url = 'api/inventory.php?action=list';
  if (search) url += '&search=' + encodeURIComponent(search);
  if (selectedCategoryFilter) url += '&category_id=' + encodeURIComponent(selectedCategoryFilter);
  if (siteId) url += '&site_id=' + encodeURIComponent(siteId);
  if (status) url += '&status=' + encodeURIComponent(status);
  url += '&t=' + Date.now();

  fetch(url)
    .then(r => r.json())
    .then(res => {
      spinner.style.display = 'none';
      if (!res.success) {
        showInvToast(res.message || 'Gagal memuat data aset.', 'error');
        return;
      }

      currentAssets = res.assets || [];

      // Update KPI
      if (res.summary) {
        document.getElementById('kpi_total').textContent = res.summary.total || 0;
        document.getElementById('kpi_normal').textContent = res.summary.normal || 0;
        document.getElementById('kpi_maintenance').textContent = res.summary.maintenance || 0;
        document.getElementById('kpi_damaged').textContent = res.summary.damaged || 0;
      }

      if (currentAssets.length === 0) {
        emptyState.style.display = 'block';
        tableView.style.display = 'none';
        gridView.style.display = 'none';
      } else {
        emptyState.style.display = 'none';
        if (currentAssetView === 'table') {
          tableView.style.display = 'block';
          gridView.style.display = 'none';
          renderTableView(currentAssets);
        } else {
          tableView.style.display = 'none';
          gridView.style.display = 'grid';
          renderGridView(currentAssets);
        }
      }
    })
    .catch(err => {
      spinner.style.display = 'none';
      console.error(err);
      alert('Terjadi kesalahan jaringan saat memuat inventaris aset.');
    });
}

function debounceSearchAssets() {
  clearTimeout(searchDebounceTimer);
  searchDebounceTimer = setTimeout(() => {
    loadAssets();
  }, 300);
}

function selectCategoryChip(el, catId) {
  selectedCategoryFilter = catId;
  document.querySelectorAll('.inv-chip-item').forEach(c => c.classList.remove('active'));
  el.classList.add('active');
  loadAssets();
}

function switchAssetView(view) {
  currentAssetView = view;
  document.getElementById('btn_view_table').classList.toggle('active', view === 'table');
  document.getElementById('btn_view_grid').classList.toggle('active', view === 'grid');

  if (currentAssets.length > 0) {
    if (view === 'table') {
      document.getElementById('assets_table_view').style.display = 'block';
      document.getElementById('assets_grid_view').style.display = 'none';
      renderTableView(currentAssets);
    } else {
      document.getElementById('assets_table_view').style.display = 'none';
      document.getElementById('assets_grid_view').style.display = 'grid';
      renderGridView(currentAssets);
    }
  }
}

function getStatusBadgeHtml(status) {
  const st = (status || 'normal').toLowerCase();
  let label = 'Normal';
  let cls = 'status-badge-normal';

  if (st === 'maintenance') {
    label = 'Maintenance';
    cls = 'status-badge-maintenance';
  } else if (st === 'damaged') {
    label = 'Rusak';
    cls = 'status-badge-damaged';
  } else if (st === 'standby') {
    label = 'Cadangan';
    cls = 'status-badge-standby';
  } else if (st === 'decommissioned') {
    label = 'Afkir';
    cls = 'status-badge-decommissioned';
  }

  return `<span class="asset-status-badge ${cls}">${label}</span>`;
}

function getWarrantyBadgeHtml(warrantyDate) {
  if (!warrantyDate) return '';
  const parts = String(warrantyDate).split('-');
  if (parts.length !== 3) return '';
  const target = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const diffDays = Math.floor((target - today) / 86400000);
  if (diffDays < 0) {
    return `<span class="inv-warranty-badge warranty-expired" title="Garansi berakhir ${escapeHtml(warrantyDate)}">⚠️ Garansi Habis</span>`;
  }
  if (diffDays <= 90) {
    return `<span class="inv-warranty-badge warranty-soon" title="Garansi berakhir ${escapeHtml(warrantyDate)}">⏳ Garansi ${diffDays} hr lagi</span>`;
  }
  return '';
}

function getMaintBadgeHtml(nextMaintDate) {
  if (!nextMaintDate) return '';
  const parts = String(nextMaintDate).split('-');
  if (parts.length !== 3) return '';
  const target = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const diffDays = Math.floor((target - today) / 86400000);
  if (diffDays < 0) {
    return `<span class="inv-warranty-badge warranty-expired" title="Jadwal servis lewat (${escapeHtml(nextMaintDate)})">🔧 Servis Terlewat</span>`;
  }
  if (diffDays <= 14) {
    const label = diffDays === 0 ? 'Servis Hari Ini' : `Servis ${diffDays} hr lagi`;
    return `<span class="inv-warranty-badge warranty-soon" title="Jadwal servis berikutnya ${escapeHtml(nextMaintDate)}">🔧 ${label}</span>`;
  }
  return '';
}

function exportAssetsCsv() {
  const search = document.getElementById('inventory_search').value.trim();
  const siteId = document.getElementById('filter_site').value;
  const status = document.getElementById('filter_status').value;

  let url = 'api/inventory.php?action=export_csv';
  if (search) url += '&search=' + encodeURIComponent(search);
  if (selectedCategoryFilter) url += '&category_id=' + encodeURIComponent(selectedCategoryFilter);
  if (siteId) url += '&site_id=' + encodeURIComponent(siteId);
  if (status) url += '&status=' + encodeURIComponent(status);
  window.location.href = url;
}

// 2. RENDER TABLE VIEW
function renderTableView(assets) {
  const tbody = document.getElementById('assets_table_body');
  let html = '';

  assets.forEach(a => {
    const catColor = a.cat_color || '#008080';
    const catName = a.cat_name || a.category_name || 'Umum';
    const siteText = a.site_name ? escapeHtml(a.site_name) : 'Gudang Cadangan';
    const locText = a.location_detail ? `<span class="asset-table-sub">📍 ${escapeHtml(a.location_detail)}</span>` : '';
    const brandModel = trimStr((a.brand || '') + ' ' + (a.model_type || ''));

    html += `
      <tr>
        <td>
          <span class="inv-code-badge">${escapeHtml(a.asset_code)}</span>
        </td>
        <td>
          <a href="javascript:void(0)" onclick="openAssetDetailModal(${a.id})" class="asset-table-name">
            ${escapeHtml(a.name)}
          </a>
          ${brandModel ? `<span class="asset-table-sub">${escapeHtml(brandModel)}</span>` : ''}
          ${getWarrantyBadgeHtml(a.warranty_expiry)}
          ${getMaintBadgeHtml(a.next_maintenance_date)}
        </td>
        <td>
          <span class="inv-cat-pill" style="background-color: ${catColor}15; color: ${catColor}; border: 1px solid ${catColor}35;">
            <span class="inv-chip-dot" style="background-color: ${catColor};"></span>
            <span>${escapeHtml(catName)}</span>
          </span>
        </td>
        <td>
          <div style="font-weight: 600; color: var(--text-main);">${siteText}</div>
          ${locText}
        </td>
        <td>
          <span class="asset-sn-badge">${escapeHtml(a.serial_number || '-')}</span>
        </td>
        <td style="text-align: center;">
          ${getStatusBadgeHtml(a.status)}
        </td>
        <td style="text-align: center;">
          <div class="inv-table-actions">
            <button type="button" class="inv-btn-act btn-view" onclick="openAssetDetailModal(${a.id})" title="Lihat Detail & Riwayat Perbaikan">
              👁️ Detail
            </button>
            <button type="button" class="inv-btn-act btn-status" onclick="openUpdateStatusModalDirect(${a.id})" title="Update Status / Lapor Rusak / Catat Servis">
              🛠️ Status
            </button>
            ${canManageMaster ? `
              <button type="button" class="inv-btn-act btn-edit" onclick="openAssetModal(${a.id})" title="Edit Master Aset">
                ✏️
              </button>
              <button type="button" class="inv-btn-act btn-del" onclick="deleteAsset(${a.id}, '${escapeHtml(a.name)}')" title="Hapus Aset">
                🗑️
              </button>
            ` : ''}
          </div>
        </td>
      </tr>
    `;
  });

  tbody.innerHTML = html;
}

// 3. RENDER GRID VIEW
function renderGridView(assets) {
  const container = document.getElementById('assets_grid_view');
  let html = '';

  assets.forEach(a => {
    const catColor = a.cat_color || '#008080';
    const catName = a.cat_name || a.category_name || 'Umum';
    const siteText = a.site_name ? escapeHtml(a.site_name) : 'Gudang Cadangan';
    const brandModel = trimStr((a.brand || '') + ' ' + (a.model_type || ''));

    html += `
      <div class="inv-grid-card">
        <div class="inv-card-head">
          <span class="inv-cat-pill" style="background-color: ${catColor}15; color: ${catColor}; border: 1px solid ${catColor}35;">
            <span class="inv-chip-dot" style="background-color: ${catColor};"></span>
            <span>${escapeHtml(catName)}</span>
          </span>
          ${getStatusBadgeHtml(a.status)}
        </div>

        <div class="inv-card-body">
          <span class="inv-code-badge" style="align-self: flex-start;">${escapeHtml(a.asset_code)}</span>
          <div class="asset-table-name" onclick="openAssetDetailModal(${a.id})" style="font-size: 0.95rem; margin-top: 2px;">
            ${escapeHtml(a.name)}
          </div>
          ${brandModel ? `<div class="asset-table-sub">${escapeHtml(brandModel)}</div>` : ''}
        </div>

        <div class="inv-card-meta">
          <div>📍 <strong>${siteText}</strong> ${a.location_detail ? `(${escapeHtml(a.location_detail)})` : ''}</div>
          <div style="font-family: monospace; margin-top: 2px;">SN: ${escapeHtml(a.serial_number || '-')}</div>
          ${getWarrantyBadgeHtml(a.warranty_expiry) ? `<div>${getWarrantyBadgeHtml(a.warranty_expiry)}</div>` : ''}
          ${getMaintBadgeHtml(a.next_maintenance_date) ? `<div>${getMaintBadgeHtml(a.next_maintenance_date)}</div>` : ''}
        </div>

        <div class="inv-card-footer">
          <button type="button" class="btn btn-sm btn-secondary" onclick="openAssetDetailModal(${a.id})">
            Detail &amp; Riwayat
          </button>
          <button type="button" class="btn btn-sm btn-warning" onclick="openUpdateStatusModalDirect(${a.id})" title="Update Status / Lapor Rusak">
            🛠️ Status
          </button>
          ${canManageMaster ? `
            <button type="button" class="inv-btn-act btn-edit" onclick="openAssetModal(${a.id})" title="Edit Master Aset">
              ✏️
            </button>
            <button type="button" class="inv-btn-act btn-del" onclick="deleteAsset(${a.id}, '${escapeHtml(a.name)}')" title="Hapus Aset">
              🗑️
            </button>
          ` : ''}
        </div>
      </div>
    `;
  });

  container.innerHTML = html;
}

// 4. DETAIL MODAL & TIMELINE
function openAssetDetailModal(assetId) {
  fetch('api/inventory.php?action=detail&id=' + assetId + '&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (!res.success) {
        showInvToast(res.message || 'Gagal mengambil detail aset.', 'error');
        return;
      }

      activeDetailAsset = res.asset;
      const a = res.asset;
      const logs = res.logs || [];

      document.getElementById('detail_asset_name').textContent = a.name;
      document.getElementById('detail_asset_code_badge').textContent = a.asset_code;
      document.getElementById('detail_log_count').textContent = logs.length;

      document.getElementById('dt_category').textContent = a.cat_name || a.category_name || '-';
      document.getElementById('dt_brand_model').textContent = trimStr((a.brand || '') + ' ' + (a.model_type || '')) || '-';
      document.getElementById('dt_serial').textContent = a.serial_number || '-';
      document.getElementById('dt_ip').textContent = a.ip_address || '-';
      document.getElementById('dt_mac').textContent = a.mac_address || '-';
      document.getElementById('dt_site').textContent = a.site_name || 'Gudang Cadangan';
      document.getElementById('dt_location_detail').textContent = a.location_detail || '-';
      document.getElementById('dt_status').innerHTML = getStatusBadgeHtml(a.status);
      document.getElementById('dt_purchase_date').textContent = a.purchase_date || '-';
      const warrantyBadge = getWarrantyBadgeHtml(a.warranty_expiry);
      document.getElementById('dt_warranty').innerHTML = escapeHtml(a.warranty_expiry || '-') + (warrantyBadge ? ' &nbsp;' + warrantyBadge : '');
      const maintBadge = getMaintBadgeHtml(a.next_maintenance_date);
      document.getElementById('dt_next_maintenance').innerHTML = escapeHtml(a.next_maintenance_date || '-') + (maintBadge ? ' &nbsp;' + maintBadge : '');
      document.getElementById('dt_notes').textContent = a.notes || '-';

      // Generate Sharp QR Code via QRious (encodes direct URL to this asset)
      const basePath = window.location.pathname.replace(/\/[^\/]*$/, '');
      const qrUrl = window.location.origin + basePath + '/inventory?code=' + encodeURIComponent(a.asset_code);
      document.getElementById('detail_qr_label').textContent = a.asset_code;
      const canvas = document.getElementById('detail_qr_canvas');
      new QRious({
        element: canvas,
        value: qrUrl,
        size: 150,
        level: 'H'
      });

      // Render Timeline
      renderTimelineLogs(logs);

      // Default to spec tab
      switchDetailTab('spec');

      document.getElementById('asset_detail_modal').style.display = 'flex';
    })
    .catch(err => {
      console.error(err);
      alert('Gagal mengambil data detail aset.');
    });
}

function closeAssetDetailModal() {
  document.getElementById('asset_detail_modal').style.display = 'none';
  activeDetailAsset = null;
}

function switchDetailTab(tab) {
  document.getElementById('tab_btn_spec').classList.toggle('active', tab === 'spec');
  document.getElementById('tab_btn_history').classList.toggle('active', tab === 'history');
  document.getElementById('detail_tab_spec').style.display = (tab === 'spec' ? 'block' : 'none');
  document.getElementById('detail_tab_history').style.display = (tab === 'history' ? 'block' : 'none');
}

function renderTimelineLogs(logs) {
  const container = document.getElementById('asset_logs_timeline');
  if (logs.length === 0) {
    container.innerHTML = '<div style="text-align: center; padding: 2.5rem 1rem; color: var(--text-muted); font-size: 0.85rem;">Belum ada riwayat kerusakan atau servis untuk perangkat ini.</div>';
    return;
  }

  let html = '';
  logs.forEach(l => {
    let dotClass = 'dot-maintenance';
    if (l.log_type === 'damage') dotClass = 'dot-damage';
    else if (l.log_type === 'repair') dotClass = 'dot-repair';

    let evidenceHtml = '';
    if (l.photo_evidence) {
      evidenceHtml = `
        <div style="margin-top: 6px;">
          <a href="${l.photo_evidence}" target="_blank">
            <img src="${l.photo_evidence}" alt="Foto Bukti" style="max-height: 80px; border-radius: 4px; border: 1px solid var(--border);">
          </a>
        </div>
      `;
    }

    let partsHtml = '';
    if (l.parts_replaced) {
      partsHtml = `<div style="margin-top: 3px; font-size: 0.76rem; color: #b45309;">🔩 <strong>Komponen Diganti:</strong> ${escapeHtml(l.parts_replaced)}</div>`;
    }

    let actionHtml = '';
    if (l.action_taken) {
      actionHtml = `<div style="margin-top: 3px; font-size: 0.78rem;"><strong>Tindakan:</strong> ${escapeHtml(l.action_taken)}</div>`;
    }

    html += `
      <div class="inv-timeline-card">
        <span class="inv-timeline-dot ${dotClass}"></span>
        <div style="display: flex; justify-content: space-between; align-items: center;">
          <strong style="font-size: 0.86rem; color: var(--text-main);">${escapeHtml(l.title)}</strong>
          <small class="text-muted" style="font-size: 0.72rem;">${escapeHtml(l.log_date)}</small>
        </div>
        <div class="text-muted" style="font-size: 0.8rem; white-space: pre-wrap; margin-top: 2px;">${escapeHtml(l.description || '')}</div>
        ${actionHtml}
        ${partsHtml}
        ${evidenceHtml}
        <div style="margin-top: 4px; display: flex; justify-content: space-between; align-items: center; font-size: 0.72rem; color: var(--text-subtle);">
          <span>Oleh: <strong>${escapeHtml(l.performed_by || 'Teknisi')}</strong></span>
          ${canManageMaster ? `
            <a href="javascript:void(0)" onclick="deleteLogRecord(${l.id})" style="color: #ef4444; text-decoration: none;">Hapus Catatan</a>
          ` : ''}
        </div>
      </div>
    `;
  });

  container.innerHTML = html;
}

function downloadQrCode() {
  const canvas = document.getElementById('detail_qr_canvas');
  if (!canvas || !activeDetailAsset) return;
  const link = document.createElement('a');
  link.download = 'QR_' + activeDetailAsset.asset_code + '.png';
  link.href = canvas.toDataURL('image/png');
  link.click();
}

function printSingleSticker() {
  if (!activeDetailAsset) return;
  window.open('print_asset_labels?asset_id=' + activeDetailAsset.id, '_blank');
}

// 5. UPDATE STATUS & LAPOR KERUSAKAN
function openUpdateStatusModalDirect(assetId) {
  const a = currentAssets.find(x => x.id == assetId);
  if (!a) {
    openAssetDetailModal(assetId);
    return;
  }
  openUpdateStatusModalWithAsset(a);
}

function openUpdateStatusModalFromDetail() {
  if (!activeDetailAsset) return;
  const targetAsset = activeDetailAsset;
  closeAssetDetailModal();
  openUpdateStatusModalWithAsset(targetAsset);
}

function openUpdateStatusModalWithAsset(a) {
  document.getElementById('status_asset_id').value = a.id;
  document.getElementById('status_modal_asset_title').textContent = a.name + ' [' + a.asset_code + ']';

  // Set radio to current status
  const currentSt = a.status || 'normal';
  const radio = document.querySelector(`input[name="new_status"][value="${currentSt}"]`);
  if (radio) radio.checked = true;

  document.getElementById('form_update_status').reset();
  document.getElementById('status_asset_id').value = a.id;
  if (radio) radio.checked = true;

  document.getElementById('update_status_modal').style.display = 'flex';
}

function closeUpdateStatusModal() {
  document.getElementById('update_status_modal').style.display = 'none';
}

function submitUpdateStatus(e) {
  e.preventDefault();
  const form = document.getElementById('form_update_status');
  const btn = document.getElementById('btn_submit_status');
  const formData = new FormData(form);

  btn.disabled = true;
  btn.textContent = 'Menyimpan...';

  fetch('api/inventory.php', {
    method: 'POST',
    body: formData
  })
  .then(r => r.json())
  .then(res => {
    btn.disabled = false;
    btn.textContent = 'Simpan & Perbarui Status';

    if (res.success) {
      showInvToast(res.message, 'success');
      closeUpdateStatusModal();
      loadAssets();
    } else {
      showInvToast(res.message || 'Gagal memperbarui status.', 'error');
    }
  })
  .catch(err => {
    btn.disabled = false;
    btn.textContent = 'Simpan & Perbarui Status';
    console.error(err);
    showInvToast('Terjadi kesalahan jaringan.', 'error');
  });
}

// 6. MASTER ASSET CRUD (Admin Only)
<?php if ($canManageMaster): ?>
function openAssetModal(assetId) {
  const form = document.getElementById('form_asset_master');
  form.reset();
  document.getElementById('master_asset_id').value = '0';
  document.getElementById('master_modal_title').textContent = 'Tambah Perangkat Aset Baru';

  if (assetId) {
    document.getElementById('master_modal_title').textContent = 'Edit Data Master Aset';
    fetch('api/inventory.php?action=detail&id=' + assetId + '&t=' + Date.now())
      .then(r => r.json())
      .then(res => {
        if (!res.success) {
          alert(res.message);
          return;
        }
        const a = res.asset;
        document.getElementById('master_asset_id').value = a.id;
        document.getElementById('inp_asset_code').value = a.asset_code;
        document.getElementById('inp_name').value = a.name;
        document.getElementById('inp_category_id').value = a.category_id || '';
        document.getElementById('inp_site_id').value = a.site_id || '';
        document.getElementById('inp_location_detail').value = a.location_detail || '';
        document.getElementById('inp_brand').value = a.brand || '';
        document.getElementById('inp_model_type').value = a.model_type || '';
        document.getElementById('inp_serial_number').value = a.serial_number || '';
        document.getElementById('inp_ip_address').value = a.ip_address || '';
        document.getElementById('inp_mac_address').value = a.mac_address || '';
        document.getElementById('inp_purchase_date').value = a.purchase_date || '';
        document.getElementById('inp_warranty_expiry').value = a.warranty_expiry || '';
        document.getElementById('inp_next_maintenance_date').value = a.next_maintenance_date || '';
        document.getElementById('inp_price').value = a.price || '';
        document.getElementById('inp_status').value = a.status || 'normal';
        document.getElementById('inp_notes').value = a.notes || '';

        document.getElementById('asset_master_modal').style.display = 'flex';
      });
  } else {
    fetchNextAssetCode();
    document.getElementById('asset_master_modal').style.display = 'flex';
  }
}

function fetchNextAssetCode() {
  fetch('api/inventory.php?action=next_code&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (res.success && res.next_code) {
        document.getElementById('inp_asset_code').value = res.next_code;
      }
    });
}

function closeAssetMasterModal() {
  document.getElementById('asset_master_modal').style.display = 'none';
}

function submitAssetMaster(e) {
  e.preventDefault();
  const form = document.getElementById('form_asset_master');
  const btn = document.getElementById('btn_submit_master');
  const formData = new FormData(form);

  btn.disabled = true;
  btn.textContent = 'Menyimpan...';

  fetch('api/inventory.php', {
    method: 'POST',
    body: formData
  })
  .then(r => r.json())
  .then(res => {
    btn.disabled = false;
    btn.textContent = 'Simpan Master Aset';

    if (res.success) {
      showInvToast(res.message, 'success');
      closeAssetMasterModal();
      loadAssets();
    } else {
      showInvToast(res.message || 'Gagal menyimpan data aset.', 'error');
    }
  })
  .catch(err => {
    btn.disabled = false;
    btn.textContent = 'Simpan Master Aset';
    console.error(err);
    showInvToast('Terjadi kesalahan jaringan.', 'error');
  });
}

function editCurrentAssetFromDetail() {
  if (!activeDetailAsset) return;
  const id = activeDetailAsset.id;
  closeAssetDetailModal();
  openAssetModal(id);
}

function deleteAsset(id, name) {
  if (!confirm(`Hapus perangkat aset '${name}' secara permanen dari basis data?`)) return;

  const fd = new FormData();
  fd.append('action', 'delete');
  fd.append('id', id);

  fetch('api/inventory.php', {
    method: 'POST',
    body: fd
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      alert(res.message);
      loadAssets();
    } else {
      alert(res.message);
    }
  });
}

function deleteLogRecord(logId) {
  if (!confirm('Hapus catatan riwayat perbaikan ini?')) return;

  const fd = new FormData();
  fd.append('action', 'delete_log');
  fd.append('log_id', logId);

  fetch('api/inventory.php', {
    method: 'POST',
    body: fd
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      if (activeDetailAsset) {
        openAssetDetailModal(activeDetailAsset.id);
      }
    } else {
      alert(res.message);
    }
  });
}

// 7. CATEGORIES MANAGEMENT (Admin Only)
function openCategoriesModal() {
  loadCategoriesTable();
  document.getElementById('categories_modal').style.display = 'flex';
}

function closeCategoriesModal() {
  document.getElementById('categories_modal').style.display = 'none';
}

function loadCategoriesTable() {
  fetch('api/inventory.php?action=categories&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (!res.success) return;
      const tbody = document.getElementById('category_manage_table_body');
      let html = '';
      res.categories.forEach(c => {
        html += `
          <tr>
            <td>
              <span class="inv-chip-dot" style="background-color: ${escapeHtml(c.color || '#008080')}; width: 12px; height: 12px;"></span>
            </td>
            <td><strong>${escapeHtml(c.name)}</strong></td>
            <td><code style="font-size: 0.76rem;">${escapeHtml(c.code)}</code></td>
            <td>${c.total_assets || 0} unit</td>
            <td style="text-align: center;">
              <button type="button" class="inv-btn-act btn-del" onclick="deleteCategory(${c.id})" title="Hapus Kategori">
                🗑️
              </button>
            </td>
          </tr>
        `;
      });
      tbody.innerHTML = html;
    });
}

function submitCategory(e) {
  e.preventDefault();
  const form = document.getElementById('form_category');
  const fd = new FormData(form);

  fetch('api/inventory.php', {
    method: 'POST',
    body: fd
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      alert(res.message);
      form.reset();
      document.getElementById('cat_id').value = '0';
      loadCategoriesTable();
      setTimeout(() => location.reload(), 600);
    } else {
      alert(res.message);
    }
  });
}

function deleteCategory(catId) {
  if (!confirm('Hapus kategori ini?')) return;
  const fd = new FormData();
  fd.append('action', 'delete_category');
  fd.append('id', catId);

  fetch('api/inventory.php', {
    method: 'POST',
    body: fd
  })
  .then(r => r.json())
  .then(res => {
    if (res.success) {
      showInvToast(res.message, 'success');
      loadCategoriesTable();
      setTimeout(() => location.reload(), 600);
    } else {
      showInvToast(res.message, 'error');
    }
  });
}
<?php endif; ?>

// 8. CAMERA QR SCANNER (Native BarcodeDetector / MediaDevices)
function openQrScannerModal() {
  const modal = document.getElementById('qr_scanner_modal');
  const video = document.getElementById('qr_camera_video');
  const statusText = document.getElementById('qr_scanner_status_text');
  modal.style.display = 'flex';

  statusText.textContent = 'Mengaktifkan kamera...';

  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    statusText.textContent = 'Kamera tidak didukung di browser ini. Gunakan kolom pencarian kode manual di bawah.';
    return;
  }

  navigator.mediaDevices.getUserMedia({
    video: { facingMode: 'environment' }
  })
  .then(stream => {
    qrCameraStream = stream;
    video.srcObject = stream;
    statusText.textContent = 'Arahkan kamera ke stiker QR Code pada casing perangkat...';

    // Start BarcodeDetector if supported
    if ('BarcodeDetector' in window) {
      const barcodeDetector = new BarcodeDetector({ formats: ['qr_code'] });
      qrScanInterval = setInterval(() => {
        barcodeDetector.detect(video)
          .then(barcodes => {
            if (barcodes.length > 0) {
              const codeVal = barcodes[0].rawValue;
              handleScannedQrResult(codeVal);
            }
          })
          .catch(e => {});
      }, 500);
    } else {
      statusText.innerHTML = 'Arahkan kamera ke QR stiker. <small style="display: block; color: var(--text-muted); margin-top: 3px;">Ketik kode aset di bawah jika scan otomatis tidak aktif.</small>';
    }
  })
  .catch(err => {
    console.error(err);
    statusText.textContent = 'Izin kamera ditolak atau kamera tidak tersedia. Silakan masukkan kode aset secara manual.';
  });
}

function closeQrScannerModal() {
  if (qrScanInterval) {
    clearInterval(qrScanInterval);
    qrScanInterval = null;
  }
  if (qrCameraStream) {
    qrCameraStream.getTracks().forEach(t => t.stop());
    qrCameraStream = null;
  }
  document.getElementById('qr_scanner_modal').style.display = 'none';
}

function handleScannedQrResult(rawVal) {
  if (!rawVal) return;
  closeQrScannerModal();

  let codeVal = rawVal.trim();
  // Extract ?code=... or ?scan=... if QR contains a URL
  if (codeVal.startsWith('http://') || codeVal.startsWith('https://')) {
    try {
      const parsed = new URL(codeVal);
      const paramCode = parsed.searchParams.get('code') || parsed.searchParams.get('scan');
      if (paramCode) codeVal = paramCode.trim();
    } catch (e) {}
  }

  fetch('api/inventory.php?action=detail&code=' + encodeURIComponent(codeVal) + '&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (res.success && res.asset) {
        openAssetDetailModal(res.asset.id);
      } else {
        showInvToast('Perangkat aset dengan kode "' + codeVal + '" tidak ditemukan.', 'warning');
      }
    })
    .catch(err => {
      showInvToast('Gagal mencari aset: ' + codeVal, 'error');
    });
}

function lookupManualAssetCode() {
  const inp = document.getElementById('manual_qr_input');
  const code = inp.value.trim();
  if (!code) {
    showInvToast('Masukkan kode aset terlebih dahulu.', 'warning');
    return;
  }
  handleScannedQrResult(code);
}

// 9. SITE HEALTH SUMMARY MODAL
function openSiteHealthModal() {
  const modal = document.getElementById('site_health_modal');
  const tbody = document.getElementById('site_health_tbody');
  modal.style.display = 'flex';
  tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">Memuat data kesehatan site...</td></tr>';

  fetch('api/inventory.php?action=site_health&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (!res.success || !res.sites || res.sites.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">Belum ada data aset terdaftar.</td></tr>';
        return;
      }
      let html = '';
      res.sites.forEach(s => {
        const total = Number(s.total_assets || 0);
        const normal = Number(s.normal_cnt || 0);
        const maint = Number(s.maintenance_cnt || 0);
        const damaged = Number(s.damaged_cnt || 0);
        const healthyPct = total > 0 ? Math.round(((normal + Number(s.standby_cnt || 0)) / total) * 100) : 100;
        const pctColor = damaged > 0 ? '#dc2626' : (maint > 0 ? '#d97706' : '#15803d');
        const siteIdVal = Number(s.site_id || 0);

        html += `
          <tr>
            <td>
              <a href="javascript:void(0)" onclick="filterBySiteFromHealth(${siteIdVal})" style="font-weight: 700; color: var(--primary); text-decoration: none;">
                📍 ${escapeHtml(s.site_name)}
              </a>
            </td>
            <td style="text-align: center; font-weight: 800;">${total}</td>
            <td style="text-align: center; color: #15803d; font-weight: 700;">${normal}</td>
            <td style="text-align: center; color: #b45309; font-weight: 700;">${maint}</td>
            <td style="text-align: center; color: #dc2626; font-weight: 700;">${damaged}</td>
            <td style="text-align: center; font-weight: 800; color: ${pctColor};">${healthyPct}%</td>
          </tr>
        `;
      });
      tbody.innerHTML = html;
    })
    .catch(() => {
      tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 1.5rem; color: #ef4444;">Gagal memuat data kesehatan site.</td></tr>';
    });
}

function closeSiteHealthModal() {
  document.getElementById('site_health_modal').style.display = 'none';
}

function filterBySiteFromHealth(siteId) {
  closeSiteHealthModal();
  const sel = document.getElementById('filter_site');
  if (sel) {
    sel.value = siteId > 0 ? String(siteId) : '';
    loadAssets();
  }
}

// Helpers
function trimStr(str) {
  return (str || '').replace(/\s+/g, ' ').trim();
}

function escapeHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
