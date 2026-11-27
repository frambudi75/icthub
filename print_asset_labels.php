<?php
/**
 * Halaman Cetak Lembaran Label Barcode / QR Code Aset (Format HVS A4 & Satuan)
 * PT Angkasa Pura Sarana Digital - Sistem PM & NOC KNO
 *
 * Dioptimalkan untuk kertas A4 Portrait (18 stiker per lembar: 3 kolom x 6 baris)
 * Dilengkapi garis potong putus-putus, logo resmi, QR code tajam, dan metadata perangkat.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/icons.php';

require_login();

$pdo = get_db_connection();

$assetId = isset($_GET['asset_id']) ? (int)$_GET['asset_id'] : 0;
$siteId = isset($_GET['site_id']) && $_GET['site_id'] !== '' ? (int)$_GET['site_id'] : null;
$categoryId = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? (int)$_GET['category_id'] : null;

// Query assets
$where = [];
$params = [];

if ($assetId > 0) {
    $where[] = "a.id = ?";
    $params[] = $assetId;
} else {
    if ($siteId !== null) {
        $where[] = "a.site_id = ?";
        $params[] = $siteId;
    }
    if ($categoryId !== null) {
        $where[] = "a.category_id = ?";
        $params[] = $categoryId;
    }
}

$sql = "
    SELECT a.*, 
           s.site_name, s.site_id_str, s.region,
           c.name AS cat_name
    FROM assets a
    LEFT JOIN sites s ON a.site_id = s.id
    LEFT JOIN asset_categories c ON a.category_id = c.id
";

if (!empty($where)) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " ORDER BY a.site_id ASC, a.asset_code ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get Sites for filter dropdown
$sites = $pdo->query("SELECT id, site_name FROM sites ORDER BY site_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Get Categories for filter dropdown
$categories = $pdo->query("SELECT id, name FROM asset_categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

$logoPath = get_report_kop_logo();
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Cetak Label Stiker Aset - <?= htmlspecialchars(get_system_setting('app_title', 'APSD PM NOC')) ?></title>
  <link rel="icon" type="image/png" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="stylesheet" href="assets/css/app.css">
  <script src="assets/js/qrious.min.js"></script>

  <style>
    /* Screen Styles */
    body {
      background: #f1f5f9;
      color: #0f172a;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      margin: 0;
      padding: 0;
    }

    .print-toolbar {
      background: #ffffff;
      border-bottom: 1px solid #cbd5e1;
      padding: 0.75rem 1.5rem;
      position: sticky;
      top: 0;
      z-index: 100;
      box-shadow: 0 2px 8px rgba(0,0,0,0.06);
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 12px;
    }

    .sheet-wrapper {
      max-width: 210mm;
      margin: 20px auto;
      background: #ffffff;
      padding: 6mm;
      box-shadow: 0 4px 16px rgba(0,0,0,0.08);
      border-radius: 4px;
      box-sizing: border-box;
    }

    /* Grid of 18 Stickers per Sheet: 3 columns x 6 rows */
    .stickers-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 3.5mm;
      box-sizing: border-box;
    }

    .sticker-card {
      position: relative;
      border: 1px dashed #94a3b8;
      border-radius: 4px;
      padding: 3mm 3.5mm;
      background: #ffffff;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      box-sizing: border-box;
      height: 42.5mm; /* Fits approx 6 rows on 297mm A4 */
      position: relative;
      overflow: hidden;
      page-break-inside: avoid;
      break-inside: avoid;
    }

    .sticker-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      border-bottom: 0.75px solid #cbd5e1;
      padding-bottom: 1.5mm;
      margin-bottom: 1.5mm;
    }

    .sticker-logo-box {
      display: flex;
      align-items: center;
      gap: 4px;
    }

    .sticker-logo-img {
      max-height: 14px;
      width: auto;
      object-fit: contain;
    }

    .sticker-org-title {
      font-size: 6.8pt;
      font-weight: 800;
      color: #0f172a;
      letter-spacing: -0.2px;
      line-height: 1;
    }

    .sticker-cat-badge {
      font-size: 5.5pt;
      font-weight: 700;
      background: #f1f5f9;
      color: #334155;
      padding: 1px 4px;
      border-radius: 2px;
      border: 0.5px solid #cbd5e1;
      text-transform: uppercase;
    }

    .sticker-body {
      display: flex;
      align-items: center;
      gap: 3mm;
      flex: 1;
    }

    .sticker-qr-box {
      flex-shrink: 0;
      display: flex;
      flex-direction: column;
      align-items: center;
    }

    .sticker-qr-canvas {
      width: 23mm !important;
      height: 23mm !important;
      display: block;
    }

    .sticker-details {
      flex: 1;
      min-width: 0;
      display: flex;
      flex-direction: column;
      justify-content: center;
      gap: 1.2px;
    }

    .stk-code {
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-size: 7.2pt;
      font-weight: 900;
      color: #000000;
      letter-spacing: -0.2px;
      line-height: 1.1;
    }

    .stk-name {
      font-size: 6.5pt;
      font-weight: 800;
      color: #0f172a;
      line-height: 1.2;
      overflow: hidden;
      text-overflow: ellipsis;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
    }

    .stk-model {
      font-size: 5.6pt;
      color: #475569;
      line-height: 1.1;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .stk-sn {
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-size: 5.6pt;
      color: #334155;
      font-weight: 700;
      line-height: 1.1;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .stk-loc {
      font-size: 5.5pt;
      color: #0284c7;
      font-weight: 700;
      line-height: 1.1;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      margin-top: 1px;
    }

    .sticker-footer-bar {
      border-top: 0.5px solid #e2e8f0;
      padding-top: 1px;
      margin-top: 1px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 5pt;
      color: #64748b;
    }

    /* Print Media Queries */
    @media print {
      body {
        background: #ffffff !important;
        margin: 0 !important;
        padding: 0 !important;
      }

      .print-toolbar {
        display: none !important;
      }

      .sheet-wrapper {
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        box-shadow: none !important;
        border-radius: 0 !important;
      }

      .stickers-grid {
        gap: 3mm !important;
      }

      .sticker-card {
      position: relative;
        border: 0.75px dashed #94a3b8 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
      }

      @page {
        size: A4 portrait;
        margin: 6mm 6mm;
      }
    }
  </style>
</head>
<body>

  <!-- Screen Action Toolbar -->
  <div class="print-toolbar">
    <div style="display: flex; align-items: center; gap: 12px;">
      <a href="inventory" class="btn btn-sm btn-secondary" style="text-decoration: none;">
        &larr; Kembali ke Inventaris
      </a>
      <div>
        <strong style="font-size: 0.95rem;">Cetak Stiker Barcode / QR Aset</strong>
        <span style="font-size: 0.78rem; color: #64748b; margin-left: 8px;">(Total <?= count($assets) ?> perangkat siap cetak)</span>
      </div>
    </div>

    <!-- Filter Form -->
    <form method="GET" action="print_asset_labels" style="display: flex; align-items: center; gap: 8px;">
      <select name="site_id" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">-- Semua Site / Lokasi --</option>
        <?php foreach ($sites as $s): ?>
        <option value="<?= (int)$s['id'] ?>" <?= ($siteId === (int)$s['id']) ? 'selected' : '' ?>>
          <?= htmlspecialchars($s['site_name']) ?>
        </option>
        <?php endforeach; ?>
      </select>

      <select name="category_id" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">-- Semua Kategori --</option>
        <?php foreach ($categories as $c): ?>
        <option value="<?= (int)$c['id'] ?>" <?= ($categoryId === (int)$c['id']) ? 'selected' : '' ?>>
          <?= htmlspecialchars($c['name']) ?>
        </option>
        <?php endforeach; ?>
      </select>

      <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllStickers(true)" style="white-space: nowrap;">
        Pilih Semua
      </button>
      <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllStickers(false)" style="white-space: nowrap;">
        Batal Pilih
      </button>
      <span id="selected_sticker_count" style="font-size: 0.78rem; font-weight: 700; color: #0f766e; background: #ccfbf1; padding: 4px 10px; border-radius: 999px; white-space: nowrap;">
        Terpilih: <?= count($assets) ?>
      </span>

      <button type="button" class="btn btn-sm btn-primary" onclick="printSelectedStickers()" style="white-space: nowrap; font-weight: 700;">
        <?= app_icon('printer', 14, '', '#fff') ?>
        <span>Cetak Lembaran HVS (A4)</span>
      </button>
    </form>
  </div>

  <!-- A4 Printable Sheet -->
  <div class="sheet-wrapper">
    <?php if (empty($assets)): ?>
      <div style="text-align: center; padding: 50px; color: #64748b;">
        <div style="font-size: 2rem;">📭</div>
        <p style="margin-top: 10px; font-weight: bold;">Tidak ada data aset untuk dicetak pada filter yang dipilih.</p>
        <a href="print_asset_labels" class="btn btn-sm btn-primary">Lihat Semua Aset</a>
      </div>
    <?php else: ?>
      <div class="stickers-grid">
        <?php foreach ($assets as $idx => $a): 
          $canvasId = 'qr_stk_' . $a['id'] . '_' . $idx;
          $code = htmlspecialchars($a['asset_code']);
          $name = htmlspecialchars($a['name']);
          $brandModel = trim(($a['brand'] ?? '') . ' ' . ($a['model_type'] ?? ''));
          $sn = !empty($a['serial_number']) ? 'SN: ' . htmlspecialchars($a['serial_number']) : 'SN: -';
          $loc = htmlspecialchars($a['site_name'] ?: 'Gudang Cadangan');
          if (!empty($a['location_detail'])) {
              $loc .= ' • ' . htmlspecialchars($a['location_detail']);
          }
          $cat = htmlspecialchars($a['cat_name'] ?: 'ASET');
        ?>
        <div class="sticker-card">
          <label class="sticker-select-check" title="Centang untuk ikut dicetak" style="position: absolute; top: 4px; right: 4px; z-index: 5; background: rgba(255,255,255,0.92); border: 1px solid #cbd5e1; border-radius: 4px; padding: 1px 4px; cursor: pointer; display: inline-flex; align-items: center; gap: 3px; font-size: 10px; font-weight: 700; color: #0f766e;">
            <input type="checkbox" class="sticker-chk" checked onchange="onStickerCheckChange(this)" style="margin: 0; cursor: pointer;">
            <span>Cetak</span>
          </label>
          <div class="sticker-header">
            <div class="sticker-logo-box">
              <img src="<?= htmlspecialchars($logoPath) ?>" alt="APSD" class="sticker-logo-img">
              <span class="sticker-org-title">APSD • ICT ASSET</span>
            </div>
            <span class="sticker-cat-badge"><?= $cat ?></span>
          </div>

          <div class="sticker-body">
            <div class="sticker-qr-box">
              <canvas id="<?= $canvasId ?>" class="sticker-qr-canvas" data-code="<?= $code ?>"></canvas>
            </div>

            <div class="sticker-details">
              <div class="stk-code"><?= $code ?></div>
              <div class="stk-name" title="<?= $name ?>"><?= $name ?></div>
              <?php if (!empty($brandModel)): ?>
              <div class="stk-model"><?= htmlspecialchars($brandModel) ?></div>
              <?php endif; ?>
              <div class="stk-sn"><?= $sn ?></div>
              <div class="stk-loc" title="<?= $loc ?>"><?= $loc ?></div>
            </div>
          </div>

          <div class="sticker-footer-bar">
            <span>SISTEM PM &amp; NOC KNO</span>
            <span>PROPERTY OF PT APSD</span>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Generate All QR Codes via QRious in batch -->
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      const basePath = window.location.pathname.replace(/\/[^\/]*$/, '');
      const canvases = document.querySelectorAll('.sticker-qr-canvas');
      canvases.forEach(function(canvas) {
        const code = canvas.getAttribute('data-code');
        if (code) {
          const qrUrl = window.location.origin + basePath + '/inventory?code=' + encodeURIComponent(code);
          new QRious({
            element: canvas,
            value: qrUrl,
            size: 140,
            level: 'H'
          });
        }
      });
    });

    function updateSelectedCount() {
      const chks = document.querySelectorAll('.sticker-chk');
      let count = 0;
      chks.forEach(c => {
        const card = c.closest('.sticker-card');
        if (c.checked) {
          count++;
          if (card) {
            card.classList.remove('unselected-for-print');
            card.style.opacity = '1';
          }
        } else {
          if (card) {
            card.classList.add('unselected-for-print');
            card.style.opacity = '0.4';
          }
        }
      });
      const badge = document.getElementById('selected_sticker_count');
      if (badge) badge.textContent = 'Terpilih: ' + count;
    }

    function onStickerCheckChange() {
      updateSelectedCount();
    }

    function toggleAllStickers(checked) {
      document.querySelectorAll('.sticker-chk').forEach(c => {
        c.checked = checked;
      });
      updateSelectedCount();
    }

    function printSelectedStickers() {
      const checkedCount = document.querySelectorAll('.sticker-chk:checked').length;
      if (checkedCount === 0) {
        alert('Pilih minimal 1 stiker aset yang ingin dicetak.');
        return;
      }
      window.print();
    }
  </script>
</body>
</html>
