<?php
/**
 * Shared Application Header
 * IASS SBU ICT KNO
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/version.php';
require_login();

$currentUser = current_user();

if (!isset($page_title)) {
    $page_title = 'Sistem Preventive Maintenance';
}
$curPage = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$sysAppTitle = get_system_setting('app_title', 'ICT HUB');
$sysAppSubtitle = get_system_setting('app_subtitle', 'Sistem PM & NOC');
$sysAppLogo = get_system_setting('app_logo_path', 'assets/img/logo_ias.png?v=3');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
  <title><?= htmlspecialchars($page_title) ?> - <?= htmlspecialchars($sysAppTitle) ?></title>
  <script>
  (function () {
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
    if (!csrfToken) return;

    function attachCsrfToForm(form) {
      if (!form || (form.method || '').toUpperCase() !== 'POST') return;
      var existing = form.querySelector('input[name="csrf_token"]');
      if (!existing) {
        existing = document.createElement('input');
        existing.type = 'hidden';
        existing.name = 'csrf_token';
        form.appendChild(existing);
      }
      existing.value = csrfToken;
    }

    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(attachCsrfToForm);
    });
    document.addEventListener('submit', function (e) {
      if (e.target && e.target.tagName === 'FORM') attachCsrfToForm(e.target);
    }, true);

    if (window.fetch) {
      var origFetch = window.fetch;
      window.fetch = function (input, init) {
        init = init || {};
        var method = (init.method || (input && input.method) || 'GET').toUpperCase();
        var urlStr = typeof input === 'string' ? input : (input && input.url ? input.url : '');
        var isSameOrigin = !urlStr.startsWith('http') || urlStr.startsWith(window.location.origin);
        if (isSameOrigin && (method === 'POST' || method === 'PUT' || method === 'DELETE')) {
          if (init.headers instanceof Headers) {
            if (!init.headers.has('X-CSRF-Token')) init.headers.set('X-CSRF-Token', csrfToken);
          } else {
            init.headers = Object.assign({}, init.headers || {}, { 'X-CSRF-Token': csrfToken });
          }
        }
        return origFetch.call(this, input, init);
      };
    }
  })();
  </script>
  
  <!-- PWA Meta Tags -->
  <link rel="manifest" href="manifest.json?v=<?= file_exists(__DIR__ . '/../manifest.json') ? filemtime(__DIR__ . '/../manifest.json') : time() ?>">
  <meta name="theme-color" content="#008080">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="<?= htmlspecialchars($sysAppTitle) ?>">
  <link rel="icon" type="image/png" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="shortcut icon" type="image/png" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="apple-touch-icon" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  
  <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/../assets/css/app.css') ?>">

  <script>
    (function() {
      try {
        var t = localStorage.getItem('iass_theme');
        if (t === 'dark' || (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
          document.documentElement.setAttribute('data-theme', 'dark');
        } else {
          document.documentElement.setAttribute('data-theme', 'light');
        }
        var c = localStorage.getItem('iass_sidebar_collapsed');
        if (c === '1' && window.innerWidth >= 992) {
          document.documentElement.classList.add('sidebar-collapsed');
        }
      } catch(e) {}
    })();

    // Smart Anti-Inspect & DevTools Protection
    (function() {
      // 1. Disable Right Click except on form inputs/textareas
      document.addEventListener('contextmenu', function(e) {
        if (e.target && e.target.closest('input, textarea, [contenteditable="true"]')) {
          return true;
        }
        e.preventDefault();
        return false;
      }, false);

      // 2. Disable DevTools and Source Shortcuts
      document.addEventListener('keydown', function(e) {
        // F12
        if (e.key === 'F12' || e.keyCode === 123) {
          e.preventDefault();
          return false;
        }
        // Ctrl+Shift+I (Inspect), Ctrl+Shift+J (Console), Ctrl+Shift+C (Element selector)
        if ((e.ctrlKey || e.metaKey) && e.shiftKey && ['I', 'i', 'J', 'j', 'C', 'c'].indexOf(e.key) !== -1) {
          e.preventDefault();
          return false;
        }
        // Ctrl+U (View Source)
        if ((e.ctrlKey || e.metaKey) && (e.key === 'U' || e.key === 'u')) {
          e.preventDefault();
          return false;
        }
        // Ctrl+S (Save webpage outside form)
        if ((e.ctrlKey || e.metaKey) && (e.key === 'S' || e.key === 's') && !e.target.closest('input, textarea')) {
          e.preventDefault();
          return false;
        }
      }, false);

      // Security Console Notice
      try {
        console.log('%c[KEAMANAN SISTEM]', 'color: #e11424; font-size: 16px; font-weight: bold;');
        console.log('%cAplikasi Sistem PM IASS SBU ICT KNO dilindungi oleh sistem keamanan client-server.', 'font-size: 12px; color: #64748b;');
      } catch(e) {}
    })();
  </script>
</head>
<body>

<!-- Offline Notification Banner (Shown automatically via JS if connection drops) -->
<div id="offline_notice" class="offline-banner" style="display: none;">
  <span>Mode Offline Aktif. Form dan data tetap dapat diakses via cache lokal.</span>
</div>

<!-- PWA Install Prompt Banner (Visible on mobile/desktop browsers when app is installable) -->
<div id="pwa_install_banner" class="pwa-install-banner" style="display: none;">
  <div class="pwa-install-info">
    <img src="<?= htmlspecialchars($sysAppLogo) ?>" alt="Logo Aplikasi" height="34" style="max-width: 85px; object-fit: contain;">
    <div>
      <div style="font-weight: 700; font-size: 0.85rem; color: #ffffff;">Instal Aplikasi <?= htmlspecialchars($sysAppTitle) ?></div>
      <div style="font-size: 0.72rem; opacity: 0.9; color: #e0f2fe;">Akses cepat di lapangan tanpa browser bar</div>
    </div>
  </div>
  <div style="display: flex; gap: 6px;">
    <button id="btn_install_pwa" class="btn btn-sm" style="background: #ffffff; color: #008080; font-weight: 700; border: none; padding: 0.35rem 0.75rem;">Pasang</button>
    <button id="btn_dismiss_pwa" class="btn btn-sm" style="background: transparent; color: #ffffff; border: 1px solid rgba(255,255,255,0.4); padding: 0.35rem 0.5rem;" title="Tutup">&times;</button>
  </div>
</div>

<div class="sidebar-backdrop no-print" id="sidebar_backdrop"></div>

<div class="app-layout">
  <!-- Modern Left Sidebar Navigation -->
  <aside class="app-sidebar no-print" id="app_sidebar">
    <div class="sidebar-header">
      <a href="./" class="sidebar-brand" title="<?= htmlspecialchars($sysAppTitle) ?> - <?= htmlspecialchars($sysAppSubtitle) ?>">
        <img src="<?= htmlspecialchars($sysAppLogo) ?>" alt="Logo Aplikasi" class="sidebar-brand-logo">
        <div class="sidebar-brand-info">
          <span class="sidebar-brand-title"><?= htmlspecialchars($sysAppTitle) ?></span>
          <span class="sidebar-brand-sub">
            <span><?= htmlspecialchars($sysAppSubtitle) ?></span>
            <span class="app-version-badge-sm"><?= APP_VERSION ?></span>
          </span>
        </div>
      </a>
      <button type="button" class="sidebar-close-btn" id="btn_close_sidebar" aria-label="Tutup Menu">&times;</button>
    </div>

    <div class="sidebar-scroll-area">
      <!-- Section 1: Utama & NOC -->
      <div>
        <div class="sidebar-group-title">Utama &amp; NOC</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="./" class="sidebar-nav-item <?= ($curPage === 'index.php') ? 'active' : '' ?>" title="Dashboard Operasional &amp; Monitoring">
              <span class="sidebar-nav-icon"><?= app_icon('dashboard', 18) ?></span>
              <span>Dashboard</span>
            </a>
          </li>
          <li>
            <a href="inventory" class="sidebar-nav-item <?= ($curPage === 'inventory.php') ? 'active' : '' ?>" title="Inventaris &amp; Manajemen Aset Perangkat (IT, Server &amp; MEP)">
              <span class="sidebar-nav-icon"><?= app_icon('server', 18) ?></span>
              <span>Inventaris Aset</span>
              <span class="sidebar-nav-badge" style="background: rgba(0, 128, 128, 0.15); color: var(--primary); border: 1px solid rgba(0, 128, 128, 0.3); white-space: nowrap;">QR</span>
            </a>
          </li>
          <li>
            <a href="daily_activity" class="sidebar-nav-item <?= ($curPage === 'daily_activity.php') ? 'active' : '' ?>" title="Daily Activity Logbook NOC">
              <span class="sidebar-nav-icon"><?= app_icon('clock', 18) ?></span>
              <span>Daily Activity</span>
              <span class="sidebar-nav-badge">NOC</span>
            </a>
          </li>
          <?php if (has_role(['superadmin', 'admin'])): ?>
          <li>
            <a href="statistics" class="sidebar-nav-item <?= ($curPage === 'statistics.php') ? 'active' : '' ?>" title="Statistik &amp; Analisis Laporan Terpadu (PM &amp; Daily)">
              <span class="sidebar-nav-icon"><?= app_icon('trending-up', 18) ?></span>
              <span>Statistik Laporan</span>
              <span class="sidebar-nav-badge" style="background: rgba(16, 185, 129, 0.15); color: #059669; border: 1px solid rgba(16, 185, 129, 0.3);">Analitik</span>
            </a>
          </li>
          <li>
            <a href="daily_reports" class="sidebar-nav-item <?= ($curPage === 'daily_reports.php') ? 'active' : '' ?>" title="Rekap &amp; Laporan Harian NOC Tim">
              <span class="sidebar-nav-icon"><?= app_icon('document', 18) ?></span>
              <span>Rekap &amp; Laporan NOC</span>
              <span class="sidebar-nav-badge" style="background: rgba(14, 165, 233, 0.15); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.3);">Tim</span>
            </a>
          </li>
          <li>
            <a href="kpi" class="sidebar-nav-item <?= ($curPage === 'kpi.php') ? 'active' : '' ?>" title="Penilaian Kinerja &amp; KPI Tim NOC">
              <span class="sidebar-nav-icon"><?= app_icon('award', 18) ?></span>
              <span>Penilaian KPI Tim</span>
              <span class="sidebar-nav-badge" style="background: rgba(245, 158, 11, 0.15); color: #d97706; border: 1px solid rgba(245, 158, 11, 0.3);">KPI</span>
            </a>
          </li>
          <?php else: ?>
          <li>
            <a href="kpi" class="sidebar-nav-item <?= ($curPage === 'kpi.php') ? 'active' : '' ?>" title="Rapor Evaluasi Kinerja &amp; KPI Saya">
              <span class="sidebar-nav-icon"><?= app_icon('award', 18) ?></span>
              <span>Rapor Kinerja KPI</span>
              <span class="sidebar-nav-badge" style="background: rgba(245, 158, 11, 0.15); color: #d97706; border: 1px solid rgba(245, 158, 11, 0.3);">Kinerjaku</span>
            </a>
          </li>
          <?php endif; ?>
        </ul>
      </div>

      <!-- Section 2: PM Bulanan -->
      <div>
        <div class="sidebar-group-title">PM Bulanan</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="reports" class="sidebar-nav-item <?= ($curPage === 'reports.php') ? 'active' : '' ?>" title="Riwayat Arsip Dokumen PM">
              <span class="sidebar-nav-icon"><?= app_icon('clipboard-list', 18) ?></span>
              <span>Riwayat PM</span>
            </a>
          </li>
          <li>
            <a href="form_indoor" class="sidebar-nav-item <?= ($curPage === 'form_indoor.php') ? 'active' : '' ?>" title="Input Laporan PM Indoor IBC">
              <span class="sidebar-nav-icon"><?= app_icon('building', 18) ?></span>
              <span>+ PM Indoor</span>
            </a>
          </li>
          <li>
            <a href="form_outdoor" class="sidebar-nav-item <?= ($curPage === 'form_outdoor.php') ? 'active' : '' ?>" title="Input Laporan PM Outdoor Pole &amp; Tower">
              <span class="sidebar-nav-icon"><?= app_icon('tower', 18) ?></span>
              <span>+ PM Outdoor</span>
            </a>
          </li>
        </ul>
      </div>

      <!-- Section 3: Produktivitas & Berkas -->
      <div>
        <div class="sidebar-group-title">Produktivitas</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="workspace" class="sidebar-nav-item <?= ($curPage === 'workspace.php') ? 'active' : '' ?>" title="Ruang Kerja: Papan Kanban &amp; Kalender Agenda Pribadi">
              <span class="sidebar-nav-icon"><?= app_icon('kanban', 18) ?></span>
              <span>Ruang Kerja</span>
              <span class="sidebar-nav-badge" style="background: rgba(139, 92, 246, 0.15); color: #7c3aed; border: 1px solid rgba(139, 92, 246, 0.3);">Private</span>
            </a>
          </li>
          <li>
            <a href="documents" class="sidebar-nav-item <?= ($curPage === 'documents.php') ? 'active' : '' ?>" title="Brankas Dokumen Pribadi &amp; Berbagi">
              <span class="sidebar-nav-icon"><?= app_icon('folder', 18) ?></span>
              <span>Brankas Dokumen</span>
              <span class="sidebar-nav-badge" style="background: rgba(16, 185, 129, 0.15); color: #059669; border: 1px solid rgba(16, 185, 129, 0.3);">Vault</span>
            </a>
          </li>
        </ul>
      </div>

      <!-- Section 4: Master Data (Khusus Super Admin) -->
      <?php if (has_role('superadmin')): ?>
      <div>
        <div class="sidebar-group-title">Master Data</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="audit_log" class="sidebar-nav-item <?= ($curPage === 'audit_log.php') ? 'active' : '' ?>" title="Audit Log &amp; Rekam Jejak Keamanan">
              <span class="sidebar-nav-icon"><?= app_icon('shield', 18) ?></span>
              <span>Audit Log</span>
              <span class="sidebar-nav-badge" style="background: rgba(220, 38, 38, 0.15); color: #dc2626; border: 1px solid rgba(220, 38, 38, 0.3);">Security</span>
            </a>
          </li>
          <li>
            <a href="system_optimize" class="sidebar-nav-item <?= ($curPage === 'system_optimize.php') ? 'active' : '' ?>" title="Auto-Optimise &amp; Pemeliharaan Basis Data">
              <span class="sidebar-nav-icon"><?= app_icon('refresh', 18) ?></span>
              <span>Auto-Optimise</span>
              <span class="sidebar-nav-badge" style="background: rgba(16, 185, 129, 0.15); color: #059669; border: 1px solid rgba(16, 185, 129, 0.3);">Tune</span>
            </a>
          </li>
          <li>
            <a href="backup" class="sidebar-nav-item <?= ($curPage === 'backup.php') ? 'active' : '' ?>" title="Pusat Cadangan Basis Data &amp; Berkas Sistem">
              <span class="sidebar-nav-icon"><?= app_icon('package', 18) ?></span>
              <span>Cadangan Sistem</span>
              <span class="sidebar-nav-badge" style="background: rgba(14, 165, 233, 0.15); color: #0284c7; border: 1px solid rgba(14, 165, 233, 0.3);">Vault</span>
            </a>
          </li>
          <li>
            <a href="sites" class="sidebar-nav-item <?= ($curPage === 'sites.php') ? 'active' : '' ?>" title="Data Master Site &amp; Tower">
              <span class="sidebar-nav-icon"><?= app_icon('map-pin', 18) ?></span>
              <span>Data Master Site</span>
            </a>
          </li>
          <li>
            <a href="users" class="sidebar-nav-item <?= ($curPage === 'users.php') ? 'active' : '' ?>" title="Manajemen Pengguna &amp; Akun">
              <span class="sidebar-nav-icon"><?= app_icon('users', 18) ?></span>
              <span>Kelola Pengguna</span>
            </a>
          </li>
          <li>
            <a href="operators" class="sidebar-nav-item <?= ($curPage === 'operators.php') ? 'active' : '' ?>" title="Data Master Operator Seluler">
              <span class="sidebar-nav-icon"><?= app_icon('wifi', 18) ?></span>
              <span>Master Operator</span>
            </a>
          </li>
          <li>
            <a href="settings" class="sidebar-nav-item <?= ($curPage === 'settings.php') ? 'active' : '' ?>" title="Pengaturan Sistem &amp; Preferensi">
              <span class="sidebar-nav-icon"><?= app_icon('settings', 18) ?></span>
              <span>Pengaturan Sistem</span>
            </a>
          </li>
        </ul>
      </div>
      <?php elseif (has_role('admin')): ?>
      <div>
        <div class="sidebar-group-title">Administrasi</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="users" class="sidebar-nav-item <?= ($curPage === 'users.php') ? 'active' : '' ?>" title="Manajemen Pengguna &amp; Akun">
              <span class="sidebar-nav-icon"><?= app_icon('users', 18) ?></span>
              <span>Kelola Pengguna</span>
            </a>
          </li>
        </ul>
      </div>
      <?php endif; ?>

      <!-- Section 5: Informasi Sistem -->
      <div>
        <div class="sidebar-group-title">Informasi</div>
        <ul class="sidebar-nav-list">
          <li>
            <a href="about" class="sidebar-nav-item <?= ($curPage === 'about.php') ? 'active' : '' ?>" title="Tentang Aplikasi &amp; Catatan Rilis">
              <span class="sidebar-nav-icon"><?= app_icon('info', 18) ?></span>
              <span>Tentang Aplikasi</span>
              <span class="sidebar-nav-badge" style="background: rgba(0, 128, 128, 0.12); color: var(--primary); font-weight: 700;"><?= APP_VERSION ?></span>
            </a>
          </li>
        </ul>
      </div>

      <!-- PWA Quick Install Sidebar Button -->
      <div id="sidebar_pwa_item" class="sidebar-pwa-item">
        <button type="button" class="btn-sidebar-pwa" id="btn_sidebar_install_pwa" onclick="triggerPwaInstall()" title="Pasang aplikasi PWA ke layar utama / desktop">
          <span class="pwa-icon-box"><?= app_icon('smartphone', 16) ?></span>
          <span class="pwa-text-box">
            <span class="pwa-title">Pasang Aplikasi</span>
            <span class="pwa-subtitle">PWA Desktop &amp; HP</span>
          </span>
        </button>
      </div>
    </div>

    <!-- Sidebar Bottom User Profile & Preferences -->
    <div class="sidebar-footer">
      <?php
        $hdrAvatarPath = $currentUser['avatar_path'] ?? '';
        $hdrHasAvatar = !empty($hdrAvatarPath) && file_exists(__DIR__ . '/../' . $hdrAvatarPath);
        $hdrAvatarUrl = $hdrHasAvatar ? (get_app_base_url() . htmlspecialchars($hdrAvatarPath) . '?v=' . @filemtime(__DIR__ . '/../' . $hdrAvatarPath)) : '';
      ?>
      <a href="profile" class="sidebar-user-card" title="Buka Profil Saya & Ganti Password" style="text-decoration: none; display: flex; align-items: center; gap: 10px; cursor: pointer; transition: background 0.2s ease;">
        <div class="sidebar-user-avatar" style="overflow: hidden;">
          <?php if ($hdrHasAvatar): ?>
            <img src="<?= $hdrAvatarUrl ?>" alt="Avatar" style="width: 100%; height: 100%; object-fit: cover; border-radius: 50%; display: block;">
          <?php else: ?>
            <?= strtoupper(substr($currentUser['username'] ?? 'U', 0, 2)) ?>
          <?php endif; ?>
        </div>
        <div class="sidebar-user-info" style="flex: 1; min-width: 0;">
          <span class="sidebar-user-name" style="display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?= htmlspecialchars($currentUser['full_name'] ?? $currentUser['username'] ?? 'User') ?></span>
          <span class="user-role-badge role-<?= htmlspecialchars($currentUser['role'] ?? 'user') ?>" style="align-self: flex-start; margin-top: 2px;">
            <?= ($currentUser['role'] === 'superadmin') ? 'Super Admin' : (($currentUser['role'] === 'admin') ? 'Admin' : 'Teknisi') ?>
          </span>
        </div>
        <div style="color: var(--text-subtle); padding-right: 4px;" title="Kelola Profil">
          <?= app_icon('settings', 14) ?>
        </div>
      </a>

      <div class="sidebar-actions-row">
        <a href="profile" class="sidebar-action-btn btn-action-profile <?= ($curPage === 'profile.php') ? 'active' : '' ?>" title="Pengaturan Akun &amp; Profil">
          <span><?= app_icon('user', 15) ?></span>
          <span>Profil</span>
        </a>
        <button type="button" class="sidebar-action-btn" onclick="toggleIassTheme()" title="Beralih tema terang/gelap" id="btn_sidebar_theme">
          <span id="sidebar_theme_icon"><?= app_icon('moon', 15) ?></span>
          <span id="sidebar_theme_text">Tema</span>
        </button>
        <a href="<?= get_app_base_url() ?>logout" class="sidebar-action-btn sidebar-action-danger" title="Keluar dari sistem" id="btn_sidebar_logout">
          <span><?= app_icon('log-out', 15) ?></span>
          <span>Keluar</span>
        </a>
      </div>
    </div>
  </aside>

  <!-- Main Viewport -->
  <div class="app-main-viewport">
    <header class="app-topbar no-print">
      <div class="topbar-left">
        <!-- Tombol Buka Menu di Layar HP & Tablet (< 992px) -->
        <button type="button" class="topbar-toggle-sidebar" id="btn_open_sidebar" aria-label="Buka Menu Sidebar">
          <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <!-- Tombol Minimize / Collapse Sidebar di Desktop (>= 992px) -->
        <button type="button" class="topbar-desktop-collapse" id="btn_toggle_sidebar_collapse" aria-label="Minimize atau Perluas Sidebar" title="Minimize / Perluas Sidebar">
          <svg class="icon-expand-sidebar" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><line x1="9" y1="3" x2="9" y2="21"/><path d="M14 9l-3 3 3 3"/></svg>
        </button>
        <span class="topbar-page-title"><?= htmlspecialchars($page_title) ?></span>
      </div>
      <div class="topbar-right">
        <button type="button" class="topbar-install-btn" id="btn_topbar_install_pwa" onclick="triggerPwaInstall()" title="Pasang aplikasi ke layar utama / desktop">
          <?= app_icon('smartphone', 15) ?>
          <span class="topbar-install-text">Pasang App</span>
        </button>

        <!-- Notification Bell & Dropdown -->
        <div class="topbar-notif-wrapper">
          <button type="button" class="topbar-notif-btn" id="btn_topbar_notif_bell" aria-label="Notifikasi & Pengumuman Sistem" title="Pengumuman & Notifikasi Sistem">
            <?= app_icon('bell', 17) ?>
            <span class="topbar-notif-badge" id="topbar_notif_badge" style="display: none;">0</span>
          </button>
          
          <div class="topbar-notif-dropdown" id="topbar_notif_dropdown">
            <div class="notif-dropdown-header">
              <div class="notif-dropdown-title">
                <span class="notif-bell-icon-badge"><?= app_icon('bell', 15, '', 'var(--primary)') ?></span>
                <span style="font-weight: 800; font-size: 0.9rem; letter-spacing: -0.01em; color: var(--text-main);">Pemberitahuan</span>
              </div>
              <div class="notif-dropdown-actions">
                <?php if (has_role('superadmin')): ?>
                  <button type="button" class="btn-notif-action-create" onclick="openBroadcastModal()" title="Kirim Pengumuman Baru ke Semua Akun">
                    <?= app_icon('send', 12, '', '#ffffff') ?>
                    <span>+ Pengumuman</span>
                  </button>
                <?php endif; ?>
                <button type="button" class="btn-notif-action-mark" onclick="markAllBroadcastsRead()" title="Tandai semua sebagai sudah dibaca">
                  <?= app_icon('check', 12) ?>
                  <span>Baca Semua</span>
                </button>
              </div>
            </div>
            
            <div class="notif-dropdown-body" id="topbar_notif_list">
              <!-- Diisi secara otomatis melalui system_notifications.js -->
            </div>
            <div id="topbar_notif_empty" class="notif-dropdown-empty" style="display: none;">
              <div style="font-size: 1.5rem; margin-bottom: 6px; opacity: 0.5;">🔔</div>
              <div>Belum ada pengumuman sistem baru.</div>
            </div>
          </div>
        </div>

        <a href="<?= get_app_base_url() ?>profile" class="topbar-user-badge" title="Profil Saya (<?= htmlspecialchars($currentUser['full_name'] ?? $currentUser['username'] ?? 'User') ?>)">
          <span class="topbar-user-avatar" style="overflow: hidden;">
            <?php if ($hdrHasAvatar): ?>
              <img src="<?= $hdrAvatarUrl ?>" alt="Avatar" style="width: 100%; height: 100%; object-fit: cover; border-radius: 50%; display: block;">
            <?php else: ?>
              <?= strtoupper(substr($currentUser['username'] ?? 'U', 0, 2)) ?>
            <?php endif; ?>
          </span>
          <span class="topbar-user-name" style="max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
            <?= htmlspecialchars($currentUser['username'] ?? 'User') ?>
          </span>
        </a>

        <a href="<?= get_app_base_url() ?>logout" class="topbar-logout-btn" id="btn_topbar_logout" title="Keluar dari sistem">
          <?= app_icon('log-out', 14) ?>
          <span class="topbar-logout-text">Keluar</span>
        </a>
      </div>
    </header>
    <div class="app-content-body">

    <script>
      function updateThemeUi(curTheme) {
        var icon = document.getElementById('sidebar_theme_icon');
        var text = document.getElementById('sidebar_theme_text');
        if (curTheme === 'dark') {
          if (icon) icon.innerHTML = '<svg class="app-svg-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>';
          if (text) text.textContent = 'Terang';
        } else {
          if (icon) icon.innerHTML = '<svg class="app-svg-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"></path></svg>';
          if (text) text.textContent = 'Gelap';
        }
      }

      function toggleIassTheme() {
        var html = document.documentElement;
        var cur = html.getAttribute('data-theme') || 'light';
        var next = (cur === 'dark') ? 'light' : 'dark';
        html.setAttribute('data-theme', next);
        if (document.body) {
          document.body.setAttribute('data-theme', next);
        }
        try {
          localStorage.setItem('iass_theme', next);
        } catch(e) {}
        updateThemeUi(next);
      }

      function toggleSidebarCollapse() {
        var html = document.documentElement;
        var isCollapsed = html.classList.toggle('sidebar-collapsed');
        try {
          localStorage.setItem('iass_sidebar_collapsed', isCollapsed ? '1' : '0');
        } catch(e) {}
      }

      document.addEventListener('DOMContentLoaded', function() {
        var curTheme = document.documentElement.getAttribute('data-theme') || 'light';
        updateThemeUi(curTheme);

        var sidebar = document.getElementById('app_sidebar');
        var backdrop = document.getElementById('sidebar_backdrop');
        var btnOpen = document.getElementById('btn_open_sidebar');
        var btnClose = document.getElementById('btn_close_sidebar');
        var btnCollapse = document.getElementById('btn_toggle_sidebar_collapse');

        function openSidebar() {
          if (sidebar) sidebar.classList.add('show');
          if (backdrop) backdrop.classList.add('show');
        }
        function closeSidebar() {
          if (sidebar) sidebar.classList.remove('show');
          if (backdrop) backdrop.classList.remove('show');
        }

        if (btnOpen) btnOpen.addEventListener('click', openSidebar);
        if (btnClose) btnClose.addEventListener('click', closeSidebar);
        if (backdrop) backdrop.addEventListener('click', closeSidebar);
        if (btnCollapse) btnCollapse.addEventListener('click', toggleSidebarCollapse);
      });
    </script>

    <?php if (has_role('superadmin')): ?>
    <!-- Superadmin Push Notification Broadcast Modal -->
    <div id="broadcast_send_modal" class="broadcast-modal-backdrop no-print" style="display: none;">
      <div class="broadcast-modal-dialog">
        <div class="broadcast-modal-header">
          <div class="broadcast-modal-title">
            <?= app_icon('megaphone', 18, '', 'var(--primary)') ?>
            <span>Kirim Push Notifikasi ke Seluruh Akun</span>
          </div>
          <button type="button" class="sidebar-close-btn" onclick="closeBroadcastModal()" style="background:none; border:none; font-size:1.4rem; cursor:pointer;" aria-label="Tutup">&times;</button>
        </div>
        
        <form id="form_broadcast_send" onsubmit="submitBroadcastForm(event)">
          <div class="broadcast-modal-body">
            
            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 6px;">Pilih Kategori Pemberitahuan:</label>
              <div class="broadcast-type-selector">
                <label class="broadcast-type-option">
                  <input type="radio" name="broadcast_type" value="info" checked onchange="updateBroadcastPreview()">
                  <span class="broadcast-type-label">
                    <span style="font-size: 1.1rem; margin-bottom: 2px;">ℹ️</span>
                    <span>Info Biasa</span>
                  </span>
                </label>
                <label class="broadcast-type-option">
                  <input type="radio" name="broadcast_type" value="maintenance" onchange="updateBroadcastPreview()">
                  <span class="broadcast-type-label">
                    <span style="font-size: 1.1rem; margin-bottom: 2px;">🛠️</span>
                    <span>Maintenance</span>
                  </span>
                </label>
                <label class="broadcast-type-option">
                  <input type="radio" name="broadcast_type" value="warning" onchange="updateBroadcastPreview()">
                  <span class="broadcast-type-label">
                    <span style="font-size: 1.1rem; margin-bottom: 2px;">⚠️</span>
                    <span>Peringatan</span>
                  </span>
                </label>
                <label class="broadcast-type-option">
                  <input type="radio" name="broadcast_type" value="urgent" onchange="updateBroadcastPreview()">
                  <span class="broadcast-type-label">
                    <span style="font-size: 1.1rem; margin-bottom: 2px;">🚨</span>
                    <span>Mendesak</span>
                  </span>
                </label>
              </div>
            </div>

            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px;">Target Penerima:</label>
              <select name="target_role" class="form-control" style="font-size: 0.85rem; padding: 0.5rem 0.75rem;">
                <option value="all">🌐 Seluruh Pengguna Sistem (Semua Akun)</option>
                <option value="user">👷 Khusus Teknisi Lapangan / User Biasa</option>
                <option value="admin">🛡️ Khusus Admin & Super Admin</option>
              </select>
            </div>

            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px;">Judul Notifikasi <span style="color: #dc2626;">*</span>:</label>
              <input type="text" name="title" id="broadcast_input_title" class="form-control" placeholder="Contoh: Pemeliharaan Server Jam 23:00 WIB" maxlength="255" required oninput="updateBroadcastPreview()" style="font-size: 0.85rem; font-weight: 600;">
            </div>

            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px;">Isi Pesan Pengumuman <span style="color: #dc2626;">*</span>:</label>
              <textarea name="message" id="broadcast_input_message" class="form-control" rows="3" placeholder="Tuliskan informasi penting atau instruksi untuk seluruh teknisi..." required oninput="updateBroadcastPreview()" style="font-size: 0.82rem; resize: vertical;"></textarea>
            </div>

            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px;">Tautan Tombol Aksi (Opsional):</label>
              <input type="text" name="action_url" class="form-control" placeholder="Misal: daily_activity atau https://..." style="font-size: 0.82rem;">
            </div>

            <div>
              <label style="font-size: 0.78rem; font-weight: 700; color: var(--text-muted); display: block; margin-bottom: 4px;">
                Masa Aktif / Hapus Otomatis (Timer):
              </label>
              <select name="expires_in" id="broadcast_input_expires" class="form-control" onchange="updateBroadcastPreview()" style="font-size: 0.82rem; padding: 0.5rem 0.75rem;">
                <option value="24h" selected>⏱️ 24 Jam (Otomatis terhapus setelah 1 hari)</option>
                <option value="1h">⏱️ 1 Jam (Sangat Mendesak / Cepat)</option>
                <option value="6h">⏱️ 6 Jam (Satu Shift Kerja)</option>
                <option value="12h">⏱️ 12 Jam (Dua Shift Kerja)</option>
                <option value="3d">⏱️ 3 Hari (Periode Akhir Pekan)</option>
                <option value="7d">⏱️ 7 Hari (1 Minggu)</option>
                <option value="never">♾️ Tanpa Batas Waktu (Permanen sampai dihapus manual)</option>
              </select>
            </div>

            <!-- Live Preview Box -->
            <div>
              <label style="font-size: 0.74rem; font-weight: 700; color: var(--text-subtle); display: block; margin-bottom: 4px;">Pratinjau Tampilan di Layar Pengguna:</label>
              <div class="broadcast-live-preview">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 4px;">
                  <span id="broadcast_preview_badge"><span class="broadcast-type-pill pill-info">ℹ️ Info Biasa</span></span>
                  <span style="font-size: 0.68rem; color: var(--text-subtle);">Baru saja</span>
                </div>
                <div id="broadcast_preview_title" style="font-weight: 700; font-size: 0.85rem; color: var(--text-main); margin-bottom: 3px;">Judul Pengumuman</div>
                <div id="broadcast_preview_message" style="font-size: 0.76rem; color: var(--text-muted); line-height: 1.4;">Isi pesan pengumuman akan ditampilkan di sini kepada seluruh pengguna sistem...</div>
                <div style="margin-top: 6px; font-size: 0.7rem; color: var(--text-subtle);">Oleh: <strong><?= htmlspecialchars($currentUser['full_name'] ?? $currentUser['username'] ?? 'Super Admin') ?></strong></div>
              </div>
            </div>

          </div>

          <div class="broadcast-modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeBroadcastModal()" style="font-size: 0.82rem; padding: 0.45rem 1rem;">Batal</button>
            <button type="submit" id="btn_submit_broadcast" class="btn btn-primary" style="font-size: 0.82rem; font-weight: 700; padding: 0.45rem 1.25rem; display: inline-flex; align-items: center; gap: 6px;">
              <?= app_icon('send', 14, '', '#ffffff') ?>
              <span>Kirim ke Semua Akun</span>
            </button>
          </div>
        </form>
      </div>
    </div>
    <?php endif; ?>

