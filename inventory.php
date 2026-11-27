<?php
/**
 * Halaman Inventaris & Manajemen Aset Perangkat (IT, Server & MEP)
 * PT Angkasa Pura Sarana Digital - Sistem PM & NOC KNO
 *
 * Mendukung:
 * - Master Data Aset lengkap (Network, MEP, Server, Cooling, Transmisi, CCTV)
 * - Pembaruan Status & Pelaporan Kerusakan/Perbaikan (Teknisi & Admin)
 * - Timeline Riwayat Kerusakan & Servis Berkala
 * - Barcode & QR Code per perangkat (Cetak Lembaran HVS A4 & Satuan)
 * - Pemindai Kamera QR Terintegrasi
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

<div class="content-container">

  <!-- 1. Header & Actions Bar -->
  <div class="workspace-header">
    <div>
      <h1 class="page-title d-flex align-items-center gap-2">
        <?= app_icon('server', 24, '', 'var(--primary)') ?>
        <span>Inventaris &amp; Manajemen Aset</span>
      </h1>
      <p class="workspace-subheading">Pelacakan perangkat keras, sistem MEP, riwayat kerusakan &amp; perbaikan, serta label QR Code.</p>
    </div>

    <div class="workspace-actions-box">
      <!-- Scan QR Kamera Button (Semua User) -->
      <button type="button" class="btn btn-secondary" onclick="openQrScannerModal()" title="Pindai Stiker QR Perangkat dengan Kamera HP">
        <?= app_icon('camera', 16) ?>
        <span>Scan QR Aset</span>
      </button>

      <!-- Cetak Label HVS A4 Button -->
      <a href="print_asset_labels" target="_blank" class="btn btn-outline-primary" title="Cetak Lembaran Stiker QR Code Format Kertas HVS A4">
        <?= app_icon('printer', 16) ?>
        <span>Cetak Label HVS (A4)</span>
      </a>

      <?php if ($canManageMaster): ?>
      <!-- Kelola Kategori (Admin Only) -->
      <button type="button" class="btn btn-secondary" onclick="openCategoriesModal()" title="Kelola Kategori Kustom Aset">
        <?= app_icon('grid', 16) ?>
        <span>Kelola Kategori</span>
      </button>

      <!-- Tambah Aset Baru (Admin Only) -->
      <button type="button" class="btn btn-primary" onclick="openAssetModal(null)" title="Daftarkan Perangkat Aset Baru">
        <?= app_icon('plus', 16, '', '#ffffff') ?>
        <span>+ Tambah Aset</span>
      </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- 2. KPI Summary Cards -->
  <div class="workspace-summary-grid" id="inventory_kpi_grid">
    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(0, 128, 128, 0.12); color: var(--primary);">
        <?= app_icon('server', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="kpi_total">0</span>
        <span class="summary-mini-lbl">Total Perangkat Aset</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(16, 185, 129, 0.12); color: #10b981;">
        <?= app_icon('check-circle', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="kpi_normal" style="color: #10b981;">0</span>
        <span class="summary-mini-lbl">Beroperasi Normal</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(245, 158, 11, 0.12); color: #f59e0b;">
        <?= app_icon('refresh', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="kpi_maintenance" style="color: #f59e0b;">0</span>
        <span class="summary-mini-lbl">Sedang Servis / Dirawat</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(239, 68, 68, 0.12); color: #ef4444;">
        <?= app_icon('alert-triangle', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="kpi_damaged" style="color: #ef4444;">0</span>
        <span class="summary-mini-lbl">Rusak / Gangguan</span>
      </div>
    </div>
  </div>

  <!-- 3. Filter & Controls Bar -->
  <div class="card p-3 mb-4" style="border-radius: var(--radius-lg);">
    <!-- Realtime Search & Select Filters -->
    <div class="row g-2 align-items-center mb-3">
      <div class="col-md-5">
        <div class="input-icon-wrapper" style="position: relative;">
          <input type="text" id="inventory_search" class="form-control" placeholder="Cari nama perangkat, kode, SN, brand, atau IP..." oninput="debounceSearchAssets()">
          <span style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); color: var(--text-subtle); pointer-events: none;">
            <?= app_icon('search', 16) ?>
          </span>
        </div>
      </div>

      <div class="col-md-3">
        <select id="filter_site" class="form-select" onchange="loadAssets()">
          <option value="">Semua Lokasi Site / Tower</option>
          <?php foreach ($sitesList as $s): ?>
          <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['site_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-md-2">
        <select id="filter_status" class="form-select" onchange="loadAssets()">
          <option value="">Semua Status</option>
          <option value="normal">🟢 Beroperasi Normal</option>
          <option value="maintenance">🟡 Servis / Maintenance</option>
          <option value="damaged">🔴 Rusak / Gangguan</option>
          <option value="standby">🔵 Cadangan / Standby</option>
          <option value="decommissioned">⚫ Afkir / Rusak Permanen</option>
        </select>
      </div>

      <div class="col-md-2 d-flex justify-content-end gap-1">
        <button type="button" class="btn btn-secondary btn-icon-only" id="btn_view_grid" onclick="switchAssetView('grid')" title="Tampilan Kartu Grid">
          <?= app_icon('grid', 16) ?>
        </button>
        <button type="button" class="btn btn-secondary btn-icon-only active" id="btn_view_table" onclick="switchAssetView('table')" title="Tampilan Tabel">
          <?= app_icon('list', 16) ?>
        </button>
        <button type="button" class="btn btn-secondary btn-icon-only" onclick="loadAssets()" title="Segarkan Data">
          <?= app_icon('refresh', 16) ?>
        </button>
      </div>
    </div>

    <!-- Category Chips (Horizontally Scrollable) -->
    <div class="category-chips-scroll" id="category_chips_container">
      <button type="button" class="category-chip active" data-cat-id="" onclick="selectCategoryChip(this, '')">
        Semua Kategori
      </button>
      <?php foreach ($categoriesList as $c): ?>
      <button type="button" class="category-chip" data-cat-id="<?= (int)$c['id'] ?>" onclick="selectCategoryChip(this, '<?= (int)$c['id'] ?>')">
        <span class="chip-color-dot" style="background-color: <?= htmlspecialchars($c['color'] ?: '#008080') ?>;"></span>
        <span><?= htmlspecialchars($c['name']) ?></span>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- 4. Asset List Container (Table & Grid Views) -->
  <div id="assets_loading_spinner" class="text-center py-5" style="display: none;">
    <div class="spinner-border text-primary" role="status"></div>
    <div class="mt-2 text-muted" style="font-size: 0.85rem;">Memuat data inventaris aset...</div>
  </div>

  <div id="assets_empty_state" class="card text-center p-5 mb-4" style="display: none; border-radius: var(--radius-lg);">
    <div style="font-size: 2.5rem; opacity: 0.35;">📦</div>
    <h5 class="fw-bold mt-2">Tidak Ada Data Aset</h5>
    <p class="text-muted" style="font-size: 0.85rem;">Tidak ditemukan perangkat aset yang sesuai dengan kriteria pencarian atau filter.</p>
    <?php if ($canManageMaster): ?>
    <div class="mt-2">
      <button type="button" class="btn btn-primary" onclick="openAssetModal(null)">+ Tambah Aset Pertama</button>
    </div>
    <?php endif; ?>
  </div>

  <!-- Table View -->
  <div id="assets_table_view" class="card mb-4" style="border-radius: var(--radius-lg); overflow: hidden;">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0" id="assets_table">
        <thead class="table-light">
          <tr>
            <th style="width: 140px;">Kode Aset</th>
            <th>Nama Perangkat &amp; Brand</th>
            <th>Kategori</th>
            <th>Lokasi &amp; Posisi</th>
            <th>Nomor Seri (SN)</th>
            <th>Status</th>
            <th style="width: 170px; text-align: center;">Aksi</th>
          </tr>
        </thead>
        <tbody id="assets_table_body">
          <!-- Populated by JS -->
        </tbody>
      </table>
    </div>
  </div>

  <!-- Grid View -->
  <div id="assets_grid_view" class="row g-3 mb-4" style="display: none;">
    <!-- Populated by JS -->
  </div>

</div>

<!-- ========================================================================= -->
<!-- MODAL 1: DETAIL ASET & TIMELINE BUKU RIWAYAT                              -->
<!-- ========================================================================= -->
<div class="workspace-modal-backdrop" id="asset_detail_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 820px;">
    <div class="workspace-modal-header">
      <div class="d-flex align-items-center gap-2">
        <span class="fs-4">📦</span>
        <div>
          <h5 class="modal-title mb-0" id="detail_asset_name">Detail Perangkat Aset</h5>
          <span class="text-muted" style="font-size: 0.76rem;" id="detail_asset_code_badge">AST-KNO-0000</span>
        </div>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeAssetDetailModal()">&times;</button>
    </div>

    <!-- Tabs inside Detail Modal -->
    <div class="border-bottom px-3 pt-2 bg-light d-flex gap-2">
      <button type="button" class="detail-tab-btn active" id="tab_btn_spec" onclick="switchDetailTab('spec')">
        Spesifikasi &amp; QR
      </button>
      <button type="button" class="detail-tab-btn" id="tab_btn_history" onclick="switchDetailTab('history')">
        Buku Riwayat &amp; Servis (<span id="detail_log_count">0</span>)
      </button>
    </div>

    <div class="workspace-modal-body p-3">
      <!-- TAB 1: SPESIFIKASI & QR -->
      <div id="detail_tab_spec">
        <div class="row g-3">
          <div class="col-md-7">
            <table class="table table-sm table-borderless mb-0" style="font-size: 0.85rem;">
              <tbody>
                <tr>
                  <td class="text-muted" style="width: 140px;">Kategori:</td>
                  <td id="dt_category" class="fw-bold">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Brand &amp; Model:</td>
                  <td id="dt_brand_model" class="fw-bold">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Nomor Seri (SN):</td>
                  <td id="dt_serial" class="font-monospace fw-bold">-</td>
                </tr>
                <tr>
                  <td class="text-muted">IP Address:</td>
                  <td id="dt_ip" class="font-monospace">-</td>
                </tr>
                <tr>
                  <td class="text-muted">MAC Address:</td>
                  <td id="dt_mac" class="font-monospace">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Lokasi Site:</td>
                  <td id="dt_site" class="fw-bold">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Posisi Rak/Ruang:</td>
                  <td id="dt_location_detail">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Status Operasional:</td>
                  <td id="dt_status">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Tgl Pembelian:</td>
                  <td id="dt_purchase_date">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Garansi Berakhir:</td>
                  <td id="dt_warranty">-</td>
                </tr>
                <tr>
                  <td class="text-muted">Catatan:</td>
                  <td id="dt_notes" style="white-space: pre-wrap;">-</td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- QR Code Preview & Action Box -->
          <div class="col-md-5 text-center">
            <div class="p-3 border rounded bg-light">
              <div class="fw-bold text-muted mb-2" style="font-size: 0.78rem;">STIKER QR CODE ASET</div>
              <canvas id="detail_qr_canvas" style="max-width: 160px; height: auto; border: 1px solid var(--border); border-radius: 6px; padding: 4px; background: #fff;"></canvas>
              <div class="mt-2 font-monospace fw-bold" id="detail_qr_label" style="font-size: 0.8rem;">AST-KNO-0000</div>
              <div class="d-flex justify-content-center gap-1 mt-2">
                <button type="button" class="btn btn-sm btn-secondary" onclick="downloadQrCode()">Unduh QR</button>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="printSingleSticker()">Cetak Stiker</button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 2: TIMELINE RIWAYAT KERUSAKAN & PERBAIKAN -->
      <div id="detail_tab_history" style="display: none;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <span class="text-muted" style="font-size: 0.8rem;">Rekam jejak kerusakan, perawatan berkala, tindakan perbaikan, dan mutasi.</span>
          <button type="button" class="btn btn-sm btn-primary" onclick="openUpdateStatusModalFromDetail()">
            <?= app_icon('plus', 14, '', '#fff') ?>
            <span>+ Catat Kondisi / Perbaikan</span>
          </button>
        </div>

        <div id="asset_logs_timeline" class="asset-timeline">
          <!-- Populated by JS -->
        </div>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-warning me-auto" onclick="openUpdateStatusModalFromDetail()">
        <?= app_icon('alert-triangle', 14) ?>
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
  <div class="workspace-modal-dialog" style="max-width: 620px;">
    <div class="workspace-modal-header">
      <div class="d-flex align-items-center gap-2">
        <span class="fs-4">🛠️</span>
        <div>
          <h5 class="modal-title mb-0">Update Status &amp; Catat Perbaikan</h5>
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
        <div class="mb-3">
          <label class="form-label fw-bold">Status Kondisi Perangkat <span class="text-danger">*</span></label>
          <div class="status-radio-grid">
            <label class="status-radio-card card-normal">
              <input type="radio" name="new_status" value="normal" checked>
              <div class="status-radio-content">
                <span class="status-indicator-dot dot-normal"></span>
                <strong>Normal</strong>
                <small>Beroperasi baik</small>
              </div>
            </label>

            <label class="status-radio-card card-maintenance">
              <input type="radio" name="new_status" value="maintenance">
              <div class="status-radio-content">
                <span class="status-indicator-dot dot-maintenance"></span>
                <strong>Maintenance</strong>
                <small>Sedang dirawat/servis</small>
              </div>
            </label>

            <label class="status-radio-card card-damaged">
              <input type="radio" name="new_status" value="damaged">
              <div class="status-radio-content">
                <span class="status-indicator-dot dot-damaged"></span>
                <strong>Rusak / Kendala</strong>
                <small>Gangguan operasional</small>
              </div>
            </label>

            <label class="status-radio-card card-standby">
              <input type="radio" name="new_status" value="standby">
              <div class="status-radio-content">
                <span class="status-indicator-dot dot-standby"></span>
                <strong>Cadangan</strong>
                <small>Disimpan di gudang</small>
              </div>
            </label>
          </div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-6">
            <label class="form-label fw-bold">Tipe Aktivitas Log</label>
            <select name="log_type" class="form-select">
              <option value="damage">⚠️ Laporan Kerusakan / Gangguan</option>
              <option value="maintenance">🔧 Pemeliharaan Rutin / Servis</option>
              <option value="repair">✅ Tindakan Perbaikan</option>
              <option value="relocation">🔄 Mutasi / Pindah Lokasi</option>
              <option value="inspection">🔍 Pemeriksaan / Uji Kelayakan</option>
            </select>
          </div>

          <div class="col-md-6">
            <label class="form-label fw-bold">Teknisi / Pelapor</label>
            <input type="text" name="performed_by" class="form-control" value="<?= htmlspecialchars($currentUser['full_name'] ?? $currentUser['username'] ?? '') ?>">
          </div>
        </div>

        <div class="mb-2">
          <label class="form-label fw-bold">Judul Kejadian / Catatan <span class="text-danger">*</span></label>
          <input type="text" name="title" class="form-control" placeholder="Contoh: Port 1-8 hang terkena petir / Ganti SFP FO..." required>
        </div>

        <div class="mb-2">
          <label class="form-label fw-bold">Deskripsi Gejala / Masalah</label>
          <textarea name="description" class="form-control" rows="2" placeholder="Jelaskan detail kendala yang dialami perangkat..."></textarea>
        </div>

        <div class="mb-2">
          <label class="form-label fw-bold">Tindakan Perbaikan yang Dilakukan</label>
          <textarea name="action_taken" class="form-control" rows="2" placeholder="Langkah perbaikan, reset, atau pengujian yang telah selesai..."></textarea>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-7">
            <label class="form-label fw-bold">Sparepart / Komponen yang Diganti</label>
            <input type="text" name="parts_replaced" class="form-control" placeholder="Contoh: SFP Bidi 1.25G 20km / Adaptor 12V 2A">
          </div>
          <div class="col-md-5">
            <label class="form-label fw-bold">Biaya Perbaikan (Rp)</label>
            <input type="number" name="cost" class="form-control" placeholder="0" min="0">
          </div>
        </div>

        <div class="mb-1">
          <label class="form-label fw-bold">Foto Bukti Kerusakan / Hasil Perbaikan</label>
          <input type="file" name="photo_evidence" class="form-control" accept="image/*" capture="environment">
          <small class="text-muted" style="font-size: 0.72rem;">Bisa langsung ambil dari kamera HP atau unggah foto JPG/PNG.</small>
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
  <div class="workspace-modal-dialog" style="max-width: 760px;">
    <div class="workspace-modal-header">
      <div class="d-flex align-items-center gap-2">
        <span class="fs-4">📋</span>
        <h5 class="modal-title mb-0" id="master_modal_title">Tambah Perangkat Aset Baru</h5>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeAssetMasterModal()">&times;</button>
    </div>

    <form id="form_asset_master" onsubmit="submitAssetMaster(event)" enctype="multipart/form-data">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="master_asset_id" value="0">

      <div class="workspace-modal-body p-3">
        <div class="row g-2 mb-2">
          <div class="col-md-5">
            <label class="form-label fw-bold">Kode Aset <span class="text-muted fw-normal">(Otomatis/Kustom)</span></label>
            <div class="input-group">
              <input type="text" name="asset_code" id="inp_asset_code" class="form-control font-monospace" placeholder="AST-KNO-2026-0001">
              <button type="button" class="btn btn-outline-secondary btn-sm" onclick="fetchNextAssetCode()" title="Buat Kode Otomatis">Otomatis</button>
            </div>
          </div>

          <div class="col-md-7">
            <label class="form-label fw-bold">Nama Perangkat <span class="text-danger">*</span></label>
            <input type="text" name="name" id="inp_name" class="form-control" placeholder="Contoh: Cisco Catalyst 2960X / Genset Perkins 50kVA" required>
          </div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-6">
            <label class="form-label fw-bold">Kategori Aset <span class="text-danger">*</span></label>
            <select name="category_id" id="inp_category_id" class="form-select" required>
              <option value="">Pilih Kategori...</option>
              <?php foreach ($categoriesList as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-md-6">
            <label class="form-label fw-bold">Lokasi Site / Tower</label>
            <select name="site_id" id="inp_site_id" class="form-select">
              <option value="">-- Tidak Terpasang / Gudang Cadangan --</option>
              <?php foreach ($sitesList as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['site_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="mb-2">
          <label class="form-label fw-bold">Posisi Rak / Lokasi Detail</label>
          <input type="text" name="location_detail" id="inp_location_detail" class="form-control" placeholder="Contoh: Rack 01 U-14 / Ruang Baterai Lantai 1 / Tower Sektor A">
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-6">
            <label class="form-label fw-bold">Brand / Pabrikan</label>
            <input type="text" name="brand" id="inp_brand" class="form-control" placeholder="Contoh: Cisco / Schneider / Perkins">
          </div>

          <div class="col-md-6">
            <label class="form-label fw-bold">Tipe / Model</label>
            <input type="text" name="model_type" id="inp_model_type" class="form-control" placeholder="Contoh: Catalyst 2960X-48FPS-L">
          </div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-4">
            <label class="form-label fw-bold">Nomor Seri (Serial Number)</label>
            <input type="text" name="serial_number" id="inp_serial_number" class="form-control font-monospace" placeholder="FOC2348V0B1">
          </div>

          <div class="col-md-4">
            <label class="form-label fw-bold">IP Address</label>
            <input type="text" name="ip_address" id="inp_ip_address" class="form-control font-monospace" placeholder="192.168.10.2">
          </div>

          <div class="col-md-4">
            <label class="form-label fw-bold">MAC Address</label>
            <input type="text" name="mac_address" id="inp_mac_address" class="form-control font-monospace" placeholder="70:69:5A:21:44:A0">
          </div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-4">
            <label class="form-label fw-bold">Tanggal Pengadaan</label>
            <input type="date" name="purchase_date" id="inp_purchase_date" class="form-control">
          </div>

          <div class="col-md-4">
            <label class="form-label fw-bold">Garansi Berakhir</label>
            <input type="date" name="warranty_expiry" id="inp_warranty_expiry" class="form-control">
          </div>

          <div class="col-md-4">
            <label class="form-label fw-bold">Harga Perolehan (Rp)</label>
            <input type="number" name="price" id="inp_price" class="form-control" placeholder="0" min="0">
          </div>
        </div>

        <div class="row g-2 mb-2">
          <div class="col-md-4">
            <label class="form-label fw-bold">Status Awal</label>
            <select name="status" id="inp_status" class="form-select">
              <option value="normal">🟢 Beroperasi Normal</option>
              <option value="maintenance">🟡 Dalam Perawatan</option>
              <option value="damaged">🔴 Rusak / Gangguan</option>
              <option value="standby">🔵 Cadangan (Standby)</option>
              <option value="decommissioned">⚫ Afkir (Pensiun)</option>
            </select>
          </div>

          <div class="col-md-8">
            <label class="form-label fw-bold">Foto Fisik Perangkat</label>
            <input type="file" name="photo" id="inp_photo" class="form-control" accept="image/*">
          </div>
        </div>

        <div class="mb-1">
          <label class="form-label fw-bold">Catatan / Deskripsi Tambahan</label>
          <textarea name="notes" id="inp_notes" class="form-control" rows="2" placeholder="Catatan fungsi, kapasitas, atau konfigurasi khusus..."></textarea>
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
  <div class="workspace-modal-dialog" style="max-width: 640px;">
    <div class="workspace-modal-header">
      <div class="d-flex align-items-center gap-2">
        <span class="fs-4">🏷️</span>
        <h5 class="modal-title mb-0">Kelola Kategori Kustom Aset</h5>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeCategoriesModal()">&times;</button>
    </div>

    <div class="workspace-modal-body p-3">
      <!-- List Existing Categories -->
      <div class="table-responsive mb-3 border rounded">
        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.85rem;">
          <thead class="table-light">
            <tr>
              <th>Warna</th>
              <th>Nama Kategori</th>
              <th>Kode</th>
              <th>Aset Terkait</th>
              <th style="width: 80px; text-align: center;">Aksi</th>
            </tr>
          </thead>
          <tbody id="category_manage_table_body">
            <!-- Populated by JS -->
          </tbody>
        </table>
      </div>

      <!-- Add/Edit Category Form -->
      <div class="p-3 bg-light rounded border">
        <h6 class="fw-bold mb-2" id="cat_form_title">+ Tambah Kategori Baru</h6>
        <form id="form_category" onsubmit="submitCategory(event)">
          <input type="hidden" name="action" value="save_category">
          <input type="hidden" name="id" id="cat_id" value="0">

          <div class="row g-2 mb-2">
            <div class="col-md-7">
              <label class="form-label fw-bold">Nama Kategori <span class="text-danger">*</span></label>
              <input type="text" name="name" id="cat_name" class="form-control form-control-sm" placeholder="Contoh: Fiber Optik / Baterai Solar Cell" required>
            </div>
            <div class="col-md-3">
              <label class="form-label fw-bold">Warna Aksen</label>
              <input type="color" name="color" id="cat_color" class="form-control form-control-sm form-control-color w-100" value="#008080">
            </div>
            <div class="col-md-2 d-flex align-items-end">
              <button type="submit" class="btn btn-sm btn-primary w-100" id="btn_save_cat">Simpan</button>
            </div>
          </div>
          <div>
            <input type="text" name="description" id="cat_desc" class="form-control form-control-sm" placeholder="Deskripsi singkat jenis perangkat kategori ini...">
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
  <div class="workspace-modal-dialog" style="max-width: 480px;">
    <div class="workspace-modal-header">
      <div class="d-flex align-items-center gap-2">
        <span class="fs-4">📷</span>
        <h5 class="modal-title mb-0">Pindai QR Code Perangkat</h5>
      </div>
      <button type="button" class="btn-close-modal" onclick="closeQrScannerModal()">&times;</button>
    </div>

    <div class="workspace-modal-body p-3 text-center">
      <div class="qr-camera-viewfinder-box">
        <video id="qr_camera_video" autoplay playsinline muted></video>
        <div class="qr-scan-crosshair"></div>
      </div>
      <div class="mt-2 text-muted" id="qr_scanner_status_text" style="font-size: 0.8rem;">
        Arahkan kamera ke stiker QR Code pada perangkat...
      </div>

      <!-- Fallback Input text manual -->
      <div class="mt-3 pt-3 border-top">
        <div class="input-group">
          <input type="text" id="manual_qr_input" class="form-control form-control-sm font-monospace" placeholder="Ketik kode aset (AST-KNO-...)">
          <button type="button" class="btn btn-sm btn-primary" onclick="lookupManualAssetCode()">Cari</button>
        </div>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeQrScannerModal()">Tutup Kamera</button>
    </div>
  </div>
</div>

<!-- ========================================================================= -->
<!-- CSS STYLES FOR INVENTORY MODULE (Anti-Slop Crafting)                      -->
<!-- ========================================================================= -->
<style>
/* Category Chips Scrollbar */
.category-chips-scroll {
  display: flex;
  align-items: center;
  gap: 8px;
  overflow-x: auto;
  padding-bottom: 4px;
  -webkit-overflow-scrolling: touch;
}
.category-chips-scroll::-webkit-scrollbar {
  height: 4px;
}
.category-chips-scroll::-webkit-scrollbar-thumb {
  background: var(--border);
  border-radius: 999px;
}

.category-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: 999px;
  padding: 4px 12px;
  font-size: 0.76rem;
  font-weight: 600;
  color: var(--text-muted);
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}
.category-chip:hover {
  background: var(--bg-card);
  color: var(--primary);
  border-color: var(--primary);
}
.category-chip.active {
  background: var(--primary);
  color: #ffffff;
  border-color: var(--primary);
}
.chip-color-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}

/* Status Radio Select Grid */
.status-radio-grid {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 8px;
}
@media (min-width: 576px) {
  .status-radio-grid {
    grid-template-columns: repeat(4, 1fr);
  }
}
.status-radio-card {
  position: relative;
  display: flex;
  align-items: center;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  background: var(--bg-alt);
  cursor: pointer;
  transition: all 0.18s ease;
}
.status-radio-card input {
  position: absolute;
  opacity: 0;
}
.status-radio-card:hover {
  border-color: var(--primary);
}
.status-radio-card input:checked + .status-radio-content {
  color: var(--text-main);
}
.status-radio-card:has(input:checked) {
  border-color: var(--primary);
  background: rgba(0, 128, 128, 0.08);
  box-shadow: 0 0 0 2px var(--primary-subtle);
}
.status-radio-content {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.status-radio-content strong {
  font-size: 0.8rem;
}
.status-radio-content small {
  font-size: 0.68rem;
  color: var(--text-muted);
}
.status-indicator-dot {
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

/* Status Badges */
.asset-status-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.72rem;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 4px;
  text-transform: uppercase;
  letter-spacing: 0.3px;
}
.status-badge-normal { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
.status-badge-maintenance { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
.status-badge-damaged { background: #fee2e2; color: #dc2626; border: 1px solid #fca5a5; }
.status-badge-standby { background: #e0f2fe; color: #0369a1; border: 1px solid #7dd3fc; }
.status-badge-decommissioned { background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; }

/* Asset Grid Cards */
.asset-grid-card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 1rem;
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition: transform 0.18s ease, box-shadow 0.18s ease;
  height: 100%;
}
.asset-grid-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(0,0,0,0.06);
  border-color: var(--primary-border);
}
.asset-card-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
}
.asset-card-title {
  font-size: 0.95rem;
  font-weight: 800;
  color: var(--text-main);
  line-height: 1.35;
  cursor: pointer;
}
.asset-card-title:hover {
  color: var(--primary);
}
.asset-card-footer {
  margin-top: auto;
  border-top: 1px solid var(--border);
  padding-top: 8px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

/* Timeline in Detail Modal */
.asset-timeline {
  display: flex;
  flex-direction: column;
  gap: 12px;
  position: relative;
  padding-left: 20px;
}
.asset-timeline::before {
  content: '';
  position: absolute;
  left: 7px;
  top: 6px;
  bottom: 6px;
  width: 2px;
  background: var(--border);
}
.timeline-item {
  position: relative;
  background: var(--bg-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.timeline-dot {
  position: absolute;
  left: -20px;
  top: 12px;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: var(--primary);
  border: 2px solid var(--bg-card);
}
.timeline-dot.dot-damage { background: #ef4444; }
.timeline-dot.dot-repair { background: #10b981; }
.timeline-dot.dot-maintenance { background: #f59e0b; }

/* Detail Modal Tab Switcher */
.detail-tab-btn {
  background: transparent;
  border: none;
  border-bottom: 2px solid transparent;
  padding: 8px 12px;
  font-size: 0.82rem;
  font-weight: 700;
  color: var(--text-muted);
  cursor: pointer;
  transition: all 0.15s ease;
}
.detail-tab-btn.active {
  color: var(--primary);
  border-bottom-color: var(--primary);
}

/* QR Camera Viewfinder */
.qr-camera-viewfinder-box {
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
.qr-camera-viewfinder-box video {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.qr-scan-crosshair {
  position: absolute;
  width: 180px;
  height: 180px;
  border: 2px solid #10b981;
  border-radius: 12px;
  box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.45);
  pointer-events: none;
  animation: qrPulse 2s infinite ease-in-out;
}
@keyframes qrPulse {
  0% { border-color: #10b981; }
  50% { border-color: #38bdf8; }
  100% { border-color: #10b981; }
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
  loadAssets();
});

// 1. FETCH & RENDER ASSETS
function loadAssets() {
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
        alert(res.message || 'Gagal memuat data aset.');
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
          gridView.style.display = 'flex';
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
  }, 350);
}

function selectCategoryChip(el, catId) {
  selectedCategoryFilter = catId;
  document.querySelectorAll('.category-chip').forEach(c => c.classList.remove('active'));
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
      document.getElementById('assets_grid_view').style.display = 'flex';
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
    label = 'Rusak / Gangguan';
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

// 2. RENDER TABLE VIEW
function renderTableView(assets) {
  const tbody = document.getElementById('assets_table_body');
  let html = '';

  assets.forEach(a => {
    const catColor = a.cat_color || '#008080';
    const catName = a.cat_name || a.category_name || 'Umum';
    const siteText = a.site_name ? escapeHtml(a.site_name) : '<span class="text-muted">Gudang Cadangan</span>';
    const locText = a.location_detail ? `<small class="text-muted d-block">${escapeHtml(a.location_detail)}</small>` : '';

    html += `
      <tr>
        <td>
          <span class="badge bg-light text-dark font-monospace border" style="font-size: 0.78rem;">${escapeHtml(a.asset_code)}</span>
        </td>
        <td>
          <a href="javascript:void(0)" onclick="openAssetDetailModal(${a.id})" class="fw-bold text-decoration-none text-dark d-block">
            ${escapeHtml(a.name)}
          </a>
          <small class="text-muted">${escapeHtml(a.brand || '')} ${escapeHtml(a.model_type || '')}</small>
        </td>
        <td>
          <span class="badge" style="background-color: ${catColor}18; color: ${catColor}; border: 1px solid ${catColor}40;">
            ${escapeHtml(catName)}
          </span>
        </td>
        <td>
          <div>${siteText}</div>
          ${locText}
        </td>
        <td>
          <span class="font-monospace text-muted" style="font-size: 0.8rem;">${escapeHtml(a.serial_number || '-')}</span>
        </td>
        <td>
          ${getStatusBadgeHtml(a.status)}
        </td>
        <td style="text-align: center;">
          <div class="d-flex justify-content-center gap-1">
            <button type="button" class="btn btn-sm btn-secondary" onclick="openAssetDetailModal(${a.id})" title="Detail & Riwayat">
              👁️
            </button>
            <button type="button" class="btn btn-sm btn-warning" onclick="openUpdateStatusModalDirect(${a.id})" title="Update Status / Lapor Rusak">
              🛠️
            </button>
            ${canManageMaster ? `
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="openAssetModal(${a.id})" title="Edit Master Aset">
                ✏️
              </button>
              <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteAsset(${a.id}, '${escapeHtml(a.name)}')" title="Hapus Aset">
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
    const snText = a.serial_number ? `SN: ${escapeHtml(a.serial_number)}` : '';

    html += `
      <div class="col-md-6 col-lg-4">
        <div class="asset-grid-card">
          <div class="asset-card-top">
            <span class="badge" style="background-color: ${catColor}18; color: ${catColor}; border: 1px solid ${catColor}40; font-size: 0.72rem;">
              ${escapeHtml(catName)}
            </span>
            ${getStatusBadgeHtml(a.status)}
          </div>

          <div>
            <span class="font-monospace text-muted d-block" style="font-size: 0.75rem;">${escapeHtml(a.asset_code)}</span>
            <div class="asset-card-title mt-1" onclick="openAssetDetailModal(${a.id})">${escapeHtml(a.name)}</div>
            <div class="text-muted" style="font-size: 0.8rem;">${escapeHtml(a.brand || '')} ${escapeHtml(a.model_type || '')}</div>
          </div>

          <div style="font-size: 0.78rem; color: var(--text-muted);">
            <div>📍 <strong>${siteText}</strong> ${a.location_detail ? `(${escapeHtml(a.location_detail)})` : ''}</div>
            ${snText ? `<div class="font-monospace text-muted mt-1">${snText}</div>` : ''}
          </div>

          <div class="asset-card-footer">
            <button type="button" class="btn btn-sm btn-secondary" onclick="openAssetDetailModal(${a.id})">
              Detail &amp; Riwayat
            </button>
            <button type="button" class="btn btn-sm btn-warning" onclick="openUpdateStatusModalDirect(${a.id})" title="Update Kondisi / Lapor Rusak">
              🛠️ Update
            </button>
            ${canManageMaster ? `
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="openAssetModal(${a.id})" title="Edit Aset">
                ✏️
              </button>
            ` : ''}
          </div>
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
        alert(res.message || 'Gagal mengambil detail aset.');
        return;
      }

      activeDetailAsset = res.asset;
      const a = res.asset;
      const logs = res.logs || [];

      document.getElementById('detail_asset_name').textContent = a.name;
      document.getElementById('detail_asset_code_badge').textContent = a.asset_code;
      document.getElementById('detail_log_count').textContent = logs.length;

      document.getElementById('dt_category').textContent = a.cat_name || a.category_name || '-';
      document.getElementById('dt_brand_model').textContent = (a.brand || '') + ' ' + (a.model_type || '');
      document.getElementById('dt_serial').textContent = a.serial_number || '-';
      document.getElementById('dt_ip').textContent = a.ip_address || '-';
      document.getElementById('dt_mac').textContent = a.mac_address || '-';
      document.getElementById('dt_site').textContent = a.site_name || 'Gudang Cadangan';
      document.getElementById('dt_location_detail').textContent = a.location_detail || '-';
      document.getElementById('dt_status').innerHTML = getStatusBadgeHtml(a.status);
      document.getElementById('dt_purchase_date').textContent = a.purchase_date || '-';
      document.getElementById('dt_warranty').textContent = a.warranty_expiry || '-';
      document.getElementById('dt_notes').textContent = a.notes || '-';

      // Generate Sharp QR Code via QRious
      document.getElementById('detail_qr_label').textContent = a.asset_code;
      const canvas = document.getElementById('detail_qr_canvas');
      new QRious({
        element: canvas,
        value: a.asset_code,
        size: 160,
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
    container.innerHTML = '<div class="text-center py-4 text-muted" style="font-size: 0.85rem;">Belum ada riwayat kerusakan atau servis untuk perangkat ini.</div>';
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
        <div class="mt-2">
          <a href="${l.photo_evidence}" target="_blank">
            <img src="${l.photo_evidence}" alt="Foto Bukti" style="max-height: 80px; border-radius: 4px; border: 1px solid var(--border);">
          </a>
        </div>
      `;
    }

    let partsHtml = '';
    if (l.parts_replaced) {
      partsHtml = `<div class="mt-1" style="font-size: 0.76rem; color: #b45309;">🔩 <strong>Komponen Diganti:</strong> ${escapeHtml(l.parts_replaced)}</div>`;
    }

    let actionHtml = '';
    if (l.action_taken) {
      actionHtml = `<div class="mt-1" style="font-size: 0.78rem;"><strong>Tindakan:</strong> ${escapeHtml(l.action_taken)}</div>`;
    }

    html += `
      <div class="timeline-item">
        <span class="timeline-dot ${dotClass}"></span>
        <div class="d-flex justify-content-between align-items-center">
          <strong style="font-size: 0.86rem; color: var(--text-main);">${escapeHtml(l.title)}</strong>
          <small class="text-muted" style="font-size: 0.72rem;">${escapeHtml(l.log_date)}</small>
        </div>
        <div class="text-muted" style="font-size: 0.8rem; white-space: pre-wrap;">${escapeHtml(l.description || '')}</div>
        ${actionHtml}
        ${partsHtml}
        ${evidenceHtml}
        <div class="mt-1 d-flex justify-content-between align-items-center" style="font-size: 0.72rem; color: var(--text-subtle);">
          <span>Oleh: <strong>${escapeHtml(l.performed_by || 'Teknisi')}</strong></span>
          ${canManageMaster ? `
            <a href="javascript:void(0)" onclick="deleteLogRecord(${l.id})" class="text-danger text-decoration-none">Hapus Catatan</a>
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
  closeAssetDetailModal();
  openUpdateStatusModalWithAsset(activeDetailAsset);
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
      alert(res.message);
      closeUpdateStatusModal();
      loadAssets();
    } else {
      alert(res.message || 'Gagal memperbarui status.');
    }
  })
  .catch(err => {
    btn.disabled = false;
    btn.textContent = 'Simpan & Perbarui Status';
    console.error(err);
    alert('Terjadi kesalahan jaringan.');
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
      alert(res.message);
      closeAssetMasterModal();
      loadAssets();
    } else {
      alert(res.message || 'Gagal menyimpan data aset.');
    }
  })
  .catch(err => {
    btn.disabled = false;
    btn.textContent = 'Simpan Master Aset';
    console.error(err);
    alert('Terjadi kesalahan jaringan.');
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
              <span class="chip-color-dot" style="background-color: ${escapeHtml(c.color || '#008080')}; width: 12px; height: 12px;"></span>
            </td>
            <td><strong>${escapeHtml(c.name)}</strong></td>
            <td><code>${escapeHtml(c.code)}</code></td>
            <td>${c.total_assets || 0} unit</td>
            <td style="text-align: center;">
              <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteCategory(${c.id})" title="Hapus Kategori">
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
      setTimeout(() => location.reload(), 800); // Reload to update chips and dropdown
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
      alert(res.message);
      loadCategoriesTable();
      setTimeout(() => location.reload(), 800);
    } else {
      alert(res.message);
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
      statusText.innerHTML = 'Arahkan kamera ke QR stiker. <small class="d-block text-muted">Ketik kode aset di bawah jika scan otomatis tidak aktif.</small>';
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

function handleScannedQrResult(codeVal) {
  if (!codeVal) return;
  closeQrScannerModal();

  // Search by code
  fetch('api/inventory.php?action=detail&code=' + encodeURIComponent(codeVal) + '&t=' + Date.now())
    .then(r => r.json())
    .then(res => {
      if (res.success && res.asset) {
        openAssetDetailModal(res.asset.id);
      } else {
        alert('Perangkat aset dengan kode "' + codeVal + '" tidak ditemukan.');
      }
    })
    .catch(err => {
      alert('Gagal mencari aset: ' + codeVal);
    });
}

function lookupManualAssetCode() {
  const inp = document.getElementById('manual_qr_input');
  const code = inp.value.trim();
  if (!code) {
    alert('Masukkan kode aset terlebih dahulu.');
    return;
  }
  handleScannedQrResult(code);
}

// Utility helper to escape HTML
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
