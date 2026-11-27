<?php
/**
 * Login Screen - IASS SBU ICT KNO
 * Secure 12-Hour Session Authentication
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/version.php';

start_secure_session();

// If explicitly logging out via query parameter, force kill session immediately
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        $isSecure = is_ssl_request();
        setcookie(session_name(), '', time() - 42000, '/', '', $isSecure, true);
        if (!empty($params['path']) && $params['path'] !== '/') {
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $isSecure, true);
        }
    }
    @session_destroy();
    $infoMessage = 'Anda telah berhasil keluar dari sistem.';
} elseif (is_logged_in()) {
    $baseUrl = get_app_base_url();
    header('Location: ' . $baseUrl);
    exit;
}

$errorMessage = '';
if (!isset($infoMessage)) {
    $infoMessage = '';
}

$sysAppTitle = get_system_setting('app_title', 'ICT HUB');
$sysCompanyName = get_system_setting('company_name', 'IASS SBU ICT KNO');
$sysUnitName = get_system_setting('unit_name', 'SBU ICT KNO');
$sysAppSubtitle = get_system_setting('app_subtitle', 'Sistem Checklist & Laporan Preventive Maintenance');
$sysAppLogo = get_system_setting('app_logo_path', 'assets/img/logo_ias.png?v=3');

if (isset($_GET['expired'])) {
    $infoMessage = 'Sesi Anda telah berakhir setelah 12 jam. Silakan login kembali untuk melanjutkan.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        $errorMessage = 'Silakan masukkan username dan password.';
    } else {
        $authResult = authenticate_user($username, $password);
        if ($authResult['success']) {
            $redirectUrl = $_GET['redirect'] ?? '';
            $baseUrl = get_app_base_url();
            
            // Validate redirect URL to prevent open redirect
            if (!empty($redirectUrl) && (strpos($redirectUrl, 'http://') === false && strpos($redirectUrl, 'https://') === false && strpos($redirectUrl, '//') === false && strpos($redirectUrl, '\\') === false)) {
                header('Location: ' . $redirectUrl);
            } else {
                header('Location: ' . $baseUrl);
            }
            exit;
        } else {
            $errorMessage = $authResult['message'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>Login - <?= htmlspecialchars($sysAppTitle) ?></title>
  
  <link rel="manifest" href="manifest.json?v=<?= file_exists(__DIR__ . '/manifest.json') ? filemtime(__DIR__ . '/manifest.json') : time() ?>">
  <meta name="theme-color" content="#008080">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="<?= htmlspecialchars($sysAppTitle) ?>">
  <link rel="icon" type="image/png" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="shortcut icon" type="image/png" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="apple-touch-icon" href="<?= htmlspecialchars(get_app_favicon_url()) ?>">
  <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">

  <script>
    (function() {
      try {
        var urlParams = new URLSearchParams(window.location.search);
        var urlTheme = urlParams.get('theme');
        if (urlTheme === 'dark' || urlTheme === 'light') {
          localStorage.setItem('iass_theme', urlTheme);
        }
        var t = localStorage.getItem('iass_theme');
        if (t === 'dark' || (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
          document.documentElement.setAttribute('data-theme', 'dark');
        } else {
          document.documentElement.setAttribute('data-theme', 'light');
        }
<?php if (isset($_GET['logout'])): ?>
        // Invalidate stale PWA caches and session storage upon explicit logout
        if ('caches' in window) {
          caches.keys().then(function(names) {
            names.forEach(function(name) {
              caches.delete(name);
            });
          });
        }
        try { sessionStorage.clear(); } catch(e) {}
<?php endif; ?>
      } catch(e) {}
    })();

    // Anti-Inspect Protection
    (function() {
      document.addEventListener('contextmenu', function(e) {
        if (e.target && e.target.closest('input, textarea, [contenteditable="true"]')) {
          return true;
        }
        e.preventDefault();
        return false;
      }, false);

      document.addEventListener('keydown', function(e) {
        if (e.key === 'F12' || e.keyCode === 123) {
          e.preventDefault();
          return false;
        }
        if ((e.ctrlKey || e.metaKey) && e.shiftKey && ['I', 'i', 'J', 'j', 'C', 'c'].indexOf(e.key) !== -1) {
          e.preventDefault();
          return false;
        }
        if ((e.ctrlKey || e.metaKey) && (e.key === 'U' || e.key === 'u')) {
          e.preventDefault();
          return false;
        }
        if ((e.ctrlKey || e.metaKey) && (e.key === 'S' || e.key === 's') && !e.target.closest('input, textarea')) {
          e.preventDefault();
          return false;
        }
      }, false);
    })();
  </script>

  <style>
    /* Split-Screen Modern Enterprise Layout */
    body {
      margin: 0;
      padding: 0;
      background: var(--bg-main);
      color: var(--text-main);
      font-family: var(--font-family, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif);
      overflow-x: hidden;
    }

    .login-split-wrapper {
      min-height: 100vh;
      display: flex;
      width: 100%;
    }

    /* Left Hero Showcase */
    .login-hero-pane {
      flex: 1.15;
      background: linear-gradient(145deg, #05161f 0%, #0a2d38 50%, #03141d 100%);
      color: #ffffff;
      padding: 3.5rem 3.5rem 2.5rem 3.5rem;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      position: relative;
      overflow: hidden;
    }

    .login-hero-pane::before {
      content: "";
      position: absolute;
      inset: 0;
      background-image: radial-gradient(rgba(255, 255, 255, 0.08) 1px, transparent 1px);
      background-size: 26px 26px;
      pointer-events: none;
      opacity: 0.65;
    }

    .login-hero-pane::after {
      content: "";
      position: absolute;
      top: -150px;
      right: -150px;
      width: 450px;
      height: 450px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(0, 128, 128, 0.38) 0%, transparent 70%);
      pointer-events: none;
      filter: blur(40px);
      animation: floatOrb 12s ease-in-out infinite alternate;
    }

    @keyframes floatOrb {
      0% {
        transform: translate(0, 0) scale(1);
      }
      50% {
        transform: translate(-30px, 40px) scale(1.12);
      }
      100% {
        transform: translate(20px, 20px) scale(0.95);
      }
    }

    .hero-content {
      position: relative;
      z-index: 2;
    }

    .hero-brand-badge {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 0.4rem 0.9rem;
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.16);
      border-radius: 999px;
      font-size: 0.8rem;
      font-weight: 600;
      color: #5eead4;
      backdrop-filter: blur(10px);
      margin-bottom: 1.5rem;
      box-shadow: 0 2px 10px rgba(0, 0, 0, 0.15);
      animation: heroFadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    .hero-status-indicator {
      position: relative;
      width: 8px;
      height: 8px;
      background: #10b981;
      border-radius: 50%;
      display: inline-block;
      flex-shrink: 0;
      box-shadow: 0 0 8px rgba(16, 185, 129, 0.7);
    }

    .hero-status-indicator::after {
      content: "";
      position: absolute;
      inset: -3px;
      border-radius: 50%;
      border: 1.5px solid rgba(16, 185, 129, 0.6);
      animation: pulseRing 2.4s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
    }

    @keyframes pulseRing {
      0% {
        transform: scale(0.85);
        opacity: 0.9;
      }
      60% {
        transform: scale(1.85);
        opacity: 0;
      }
      100% {
        transform: scale(0.85);
        opacity: 0;
      }
    }

    @keyframes heroFadeIn {
      from {
        opacity: 0;
        transform: translateY(14px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .hero-logo-box {
      display: flex;
      align-items: center;
      gap: 14px;
      margin-bottom: 2rem;
      animation: heroFadeIn 0.65s cubic-bezier(0.16, 1, 0.3, 1) 0.08s both;
    }

    .hero-logo-img {
      height: 52px;
      max-width: 170px;
      object-fit: contain;
      filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.4));
    }

    .hero-app-title {
      font-size: 2.1rem;
      font-weight: 800;
      line-height: 1.2;
      letter-spacing: -0.02em;
      margin: 0 0 1rem 0;
      background: linear-gradient(180deg, #ffffff 30%, #99f6e4 100%);
      -webkit-background-clip: text;
      -webkit-text-fill-color: transparent;
    }

    .hero-subtitle {
      font-size: 1rem;
      line-height: 1.6;
      color: #94a3b8;
      max-width: 520px;
      margin: 0 0 2.5rem 0;
    }

    /* 3 Feature Highlight Cards */
    .hero-features-grid {
      display: flex;
      flex-direction: column;
      gap: 1rem;
      max-width: 540px;
    }

    .hero-feature-card {
      display: flex;
      align-items: flex-start;
      gap: 1rem;
      padding: 1rem 1.25rem;
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid rgba(255, 255, 255, 0.08);
      border-radius: var(--radius-md, 12px);
      backdrop-filter: blur(10px);
      transition: transform 0.2s ease, background 0.2s ease, border-color 0.2s ease;
    }

    .hero-features-grid .hero-feature-card:nth-child(1) {
      animation: heroFadeIn 0.65s cubic-bezier(0.16, 1, 0.3, 1) 0.16s both;
    }

    .hero-features-grid .hero-feature-card:nth-child(2) {
      animation: heroFadeIn 0.65s cubic-bezier(0.16, 1, 0.3, 1) 0.26s both;
    }

    .hero-features-grid .hero-feature-card:nth-child(3) {
      animation: heroFadeIn 0.65s cubic-bezier(0.16, 1, 0.3, 1) 0.36s both;
    }

    .hero-feature-card:hover {
      transform: translateX(4px);
      background: rgba(255, 255, 255, 0.07);
      border-color: rgba(20, 184, 166, 0.4);
    }

    .hero-feature-icon {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.2rem;
      flex-shrink: 0;
      background: rgba(20, 184, 166, 0.15);
      border: 1px solid rgba(20, 184, 166, 0.3);
      color: #2dd4bf;
    }

    .hero-feature-title {
      font-size: 0.95rem;
      font-weight: 700;
      color: #f1f5f9;
      margin: 0 0 0.2rem 0;
    }

    .hero-feature-text {
      font-size: 0.825rem;
      color: #94a3b8;
      line-height: 1.45;
      margin: 0;
    }

    .hero-footer-meta {
      position: relative;
      z-index: 2;
      padding-top: 1.75rem;
      border-top: 1px solid rgba(255, 255, 255, 0.1);
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 0.78rem;
      color: #64748b;
      flex-wrap: wrap;
      gap: 0.75rem;
    }

    .hero-footer-meta strong {
      color: #cbd5e1;
    }

    /* Right Auth Pane with Indonesian Melayu Deli Songket Motif Watermark */
    .login-auth-pane {
      flex: 0.95;
      background: var(--bg-alt);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 2.5rem 3.5rem;
      position: relative;
      overflow: hidden;
    }

    /* Cultural Motif Watermark Layer (Clearly Visible & Refined) */
    .login-auth-pane::before {
      content: "";
      position: absolute;
      inset: 0;
      pointer-events: none;
      z-index: 1;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='60' height='60' viewBox='0 0 60 60'%3E%3Cg fill='none' stroke='%23008080' stroke-width='1.35' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M30 0 L60 30 L30 60 L0 30 Z' opacity='0.75'/%3E%3Cpath d='M30 10 L50 30 L30 50 L10 30 Z' opacity='0.85'/%3E%3Cpath d='M30 18 L34 26 L42 30 L34 34 L30 42 L26 34 L18 30 L26 26 Z'/%3E%3Ccircle cx='30' cy='30' r='2.5' fill='%23008080'/%3E%3Cpath d='M0 0 L10 10 M60 0 L50 10 M60 60 L50 50 M0 60 L10 50' opacity='0.6'/%3E%3Cpath d='M30 0 L30 6 M0 30 L6 30 M60 30 L54 30 M30 60 L30 54' opacity='0.8'/%3E%3Ccircle cx='30' cy='14' r='1.5' fill='%23008080'/%3E%3Ccircle cx='30' cy='46' r='1.5' fill='%23008080'/%3E%3Ccircle cx='14' cy='30' r='1.5' fill='%23008080'/%3E%3Ccircle cx='46' cy='30' r='1.5' fill='%23008080'/%3E%3C/g%3E%3C/svg%3E");
      background-size: 58px 58px;
      opacity: 0.18;
      transition: opacity 0.3s ease;
    }

    [data-theme="dark"] .login-auth-pane {
      background: #091319;
    }

    [data-theme="dark"] .login-auth-pane::before {
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='60' height='60' viewBox='0 0 60 60'%3E%3Cg fill='none' stroke='%235eead4' stroke-width='1.35' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M30 0 L60 30 L30 60 L0 30 Z' opacity='0.75'/%3E%3Cpath d='M30 10 L50 30 L30 50 L10 30 Z' opacity='0.85'/%3E%3Cpath d='M30 18 L34 26 L42 30 L34 34 L30 42 L26 34 L18 30 L26 26 Z'/%3E%3Ccircle cx='30' cy='30' r='2.5' fill='%235eead4'/%3E%3Cpath d='M0 0 L10 10 M60 0 L50 10 M60 60 L50 50 M0 60 L10 50' opacity='0.6'/%3E%3Cpath d='M30 0 L30 6 M0 30 L6 30 M60 30 L54 30 M30 60 L30 54' opacity='0.8'/%3E%3Ccircle cx='30' cy='14' r='1.5' fill='%235eead4'/%3E%3Ccircle cx='30' cy='46' r='1.5' fill='%235eead4'/%3E%3Ccircle cx='14' cy='30' r='1.5' fill='%235eead4'/%3E%3Ccircle cx='46' cy='30' r='1.5' fill='%235eead4'/%3E%3C/g%3E%3C/svg%3E");
      opacity: 0.20;
    }

    /* Ambient Corner Accent Glow */
    .login-auth-pane::after {
      content: "";
      position: absolute;
      bottom: -100px;
      right: -100px;
      width: 320px;
      height: 320px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(0, 128, 128, 0.14) 0%, transparent 70%);
      pointer-events: none;
      filter: blur(40px);
      z-index: 1;
    }

    .auth-top-bar,
    .auth-form-wrapper,
    .auth-footer {
      position: relative;
      z-index: 2;
    }

    .auth-top-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 2rem;
    }

    .auth-mobile-brand {
      display: none;
      align-items: center;
      gap: 10px;
    }

    .auth-mobile-logo {
      height: 38px;
      object-fit: contain;
    }

    .auth-theme-btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 0.45rem 0.9rem;
      background: var(--bg-alt);
      border: 1px solid var(--border);
      border-radius: 999px;
      font-size: 0.8rem;
      font-weight: 600;
      color: var(--text-main);
      cursor: pointer;
      transition: background 0.2s ease, border-color 0.2s ease;
    }

    .auth-theme-btn:hover {
      border-color: var(--primary);
    }

    .auth-theme-btn .theme-icon-light,
    .auth-theme-btn .theme-icon-dark {
      align-items: center;
      justify-content: center;
    }

    [data-theme="light"] .auth-theme-btn .theme-icon-light,
    :root:not([data-theme="dark"]) .auth-theme-btn .theme-icon-light {
      display: none !important;
    }

    [data-theme="light"] .auth-theme-btn .theme-icon-dark,
    :root:not([data-theme="dark"]) .auth-theme-btn .theme-icon-dark {
      display: inline-flex !important;
    }

    [data-theme="dark"] .auth-theme-btn .theme-icon-light {
      display: inline-flex !important;
    }

    [data-theme="dark"] .auth-theme-btn .theme-icon-dark {
      display: none !important;
    }

    .auth-form-wrapper {
      max-width: 440px;
      width: 100%;
      margin: auto;
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: var(--radius-lg);
      padding: 2.25rem 2.5rem;
      box-shadow: 0 12px 35px rgba(0, 0, 0, 0.05);
      animation: authCardIn 0.65s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    @keyframes authCardIn {
      from {
        opacity: 0;
        transform: translateY(18px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .auth-form-header {
      margin-bottom: 2rem;
    }

    .auth-form-title {
      font-size: 1.65rem;
      font-weight: 800;
      color: var(--text-main);
      margin: 0 0 0.45rem 0;
      letter-spacing: -0.015em;
    }

    .auth-form-desc {
      font-size: 0.875rem;
      color: var(--text-subtle);
      margin: 0;
      line-height: 1.5;
    }

    /* Refined Input Fields with Inner Icons */
    .input-icon-group {
      position: relative;
      display: flex;
      align-items: center;
    }

    .input-left-icon {
      position: absolute;
      left: 14px;
      color: var(--text-subtle);
      display: flex;
      align-items: center;
      justify-content: center;
      pointer-events: none;
      transition: color 0.2s ease, transform 0.2s ease;
    }

    .input-with-icon {
      width: 100%;
      min-height: 50px;
      padding: 0.65rem 1rem 0.65rem 44px;
      font-size: 1rem;
      background: var(--bg-main);
      border: 1.5px solid var(--border);
      border-radius: var(--radius-md, 10px);
      color: var(--text-main);
      transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease, transform 0.15s ease;
      box-sizing: border-box;
    }

    .input-with-icon:focus {
      outline: none;
      border-color: var(--primary, #008080);
      background: var(--bg-card);
      box-shadow: 0 0 0 4px rgba(0, 128, 128, 0.18);
    }

    .input-icon-group:focus-within .input-left-icon {
      color: var(--primary, #008080);
      transform: scale(1.08);
    }

    .pwd-toggle-btn {
      position: absolute;
      right: 6px;
      background: none;
      border: none;
      color: var(--text-subtle);
      cursor: pointer;
      padding: 8px;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 8px;
      min-width: 42px;
      min-height: 42px;
      transition: color 0.2s ease, background 0.2s ease, transform 0.15s ease;
    }

    .pwd-toggle-btn:hover {
      color: var(--text-main);
      background: var(--bg-alt);
      transform: scale(1.05);
    }

    .pwd-toggle-btn:active {
      transform: scale(0.95);
    }

    .input-clear-btn {
      position: absolute;
      right: 8px;
      background: none;
      border: none;
      color: var(--text-subtle);
      cursor: pointer;
      padding: 6px;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 50%;
      min-width: 32px;
      min-height: 32px;
      transition: color 0.15s ease, background 0.15s ease, opacity 0.15s ease;
    }

    .input-clear-btn:hover {
      color: var(--text-main);
      background: var(--bg-alt);
    }

    .caps-lock-alert {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 0.775rem;
      font-weight: 600;
      color: #d97706;
      background: rgba(245, 158, 11, 0.12);
      border: 1px solid rgba(245, 158, 11, 0.3);
      border-radius: 6px;
      padding: 4px 10px;
      margin-top: 6px;
      animation: authCardIn 0.2s ease both;
    }

    [data-theme="dark"] .caps-lock-alert {
      color: #fbbf24;
      background: rgba(245, 158, 11, 0.18);
      border-color: rgba(245, 158, 11, 0.4);
    }

    .form-options-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 1.25rem;
    }

    .remember-checkbox-label {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 0.825rem;
      color: var(--text-subtle);
      cursor: pointer;
      user-select: none;
      transition: color 0.15s ease;
    }

    .remember-checkbox-label:hover {
      color: var(--text-main);
    }

    .custom-checkbox {
      width: 16px;
      height: 16px;
      accent-color: var(--primary, #008080);
      cursor: pointer;
      border-radius: 4px;
    }

    /* Submit Button with Loading State */
    .btn-login-submit {
      position: relative;
      overflow: hidden;
      width: 100%;
      min-height: 50px;
      padding: 0.75rem 1.5rem;
      background: linear-gradient(135deg, #008080 0%, #0d9488 100%);
      color: #ffffff;
      border: none;
      border-radius: var(--radius-md, 10px);
      font-size: 0.98rem;
      font-weight: 700;
      letter-spacing: 0.01em;
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
      box-shadow: 0 4px 14px rgba(0, 128, 128, 0.35);
      transition: transform 0.15s ease, box-shadow 0.2s ease, filter 0.2s ease;
      touch-action: manipulation;
    }

    .btn-login-submit::before {
      content: "";
      position: absolute;
      top: 0;
      left: -100%;
      width: 100%;
      height: 100%;
      background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.22), transparent);
      transition: left 0.6s ease;
      pointer-events: none;
    }

    .btn-login-submit:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 22px rgba(0, 128, 128, 0.45);
      filter: brightness(1.04);
    }

    .btn-login-submit:hover::before {
      left: 100%;
    }

    .btn-login-submit:active {
      transform: scale(0.985);
      box-shadow: 0 2px 8px rgba(0, 128, 128, 0.28);
    }

    .btn-login-submit.is-submitting {
      filter: brightness(0.96);
      cursor: not-allowed;
      pointer-events: none;
    }

    @keyframes spin {
      from { transform: rotate(0deg); }
      to { transform: rotate(360deg); }
    }

    .login-spinner {
      display: inline-block;
      width: 18px;
      height: 18px;
      border: 2.25px solid rgba(255, 255, 255, 0.35);
      border-radius: 50%;
      border-top-color: #ffffff;
      animation: spin 0.75s linear infinite;
    }

    /* Micro Security Badges */
    .auth-security-badges {
      margin-top: 1.75rem;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-wrap: wrap;
      gap: 1rem;
      font-size: 0.75rem;
      color: var(--text-subtle);
    }

    .security-badge-item {
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }

    /* Bottom Copyright Footer */
    .auth-footer {
      padding-top: 2rem;
      text-align: center;
      font-size: 0.775rem;
      color: var(--text-subtle);
      line-height: 1.5;
    }

    .auth-footer strong {
      color: var(--text-main);
    }

    /* Auth Alerts */
    .auth-alert {
      padding: 0.75rem 1rem;
      border-radius: var(--radius-sm, 8px);
      font-size: 0.85rem;
      font-weight: 600;
      margin-bottom: 1.25rem;
      display: flex;
      align-items: center;
      gap: 10px;
      line-height: 1.4;
      animation: authCardIn 0.3s ease both;
    }

    .auth-alert-info {
      background: rgba(2, 132, 199, 0.08);
      color: #0284c7;
      border: 1px solid rgba(2, 132, 199, 0.22);
    }

    [data-theme="dark"] .auth-alert-info {
      background: rgba(56, 189, 248, 0.12);
      color: #38bdf8;
      border-color: rgba(56, 189, 248, 0.3);
    }

    .auth-alert-error {
      background: var(--status-nok-bg);
      color: var(--status-nok);
      border: 1px solid var(--status-nok-border);
    }

    .auth-mobile-header {
      display: none;
    }

    /* Responsive Reflow for Mobile (< 992px) */
    @media (max-width: 991px) {
      .login-split-wrapper {
        flex-direction: column;
        background: var(--bg-main);
      }

      /* Hide duplicate heavy hero pane on mobile for clean unified mobile screen */
      .login-hero-pane {
        display: none;
      }

      .login-auth-pane {
        flex: 1;
        min-height: 100vh;
        padding: 1.25rem 1rem 1.75rem 1rem;
        justify-content: space-between;
        background: var(--bg-main);
      }

      .auth-form-wrapper {
        max-width: 440px;
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: var(--radius-lg, 16px);
        padding: 2rem 1.5rem 1.75rem 1.5rem;
        box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.06), 0 8px 10px -6px rgba(0, 0, 0, 0.03);
        animation: authCardIn 0.5s cubic-bezier(0.16, 1, 0.3, 1) both;
      }

      .auth-mobile-header {
        display: flex;
        flex-direction: column;
        align-items: center;
        text-align: center;
        margin-bottom: 1.5rem;
      }

      .auth-mobile-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 0.35rem 0.85rem;
        background: var(--bg-alt);
        border: 1px solid var(--border);
        border-radius: 999px;
        font-size: 0.75rem;
        font-weight: 600;
        color: var(--primary);
        margin-bottom: 0.85rem;
      }

      .auth-mobile-logo {
        height: 52px;
        max-width: 160px;
        object-fit: contain;
        margin-bottom: 0.65rem;
        filter: drop-shadow(0 2px 6px rgba(0, 0, 0, 0.08));
      }

      .auth-mobile-title {
        font-size: 1.45rem;
        font-weight: 800;
        letter-spacing: -0.02em;
        color: var(--text-main);
        margin: 0 0 0.25rem 0;
      }

      .auth-mobile-subtitle {
        font-size: 0.825rem;
        color: var(--text-subtle);
        margin: 0;
      }

      .auth-top-bar {
        margin-bottom: 0.75rem;
      }

      .auth-form-header {
        display: none;
      }
    }

    @media (max-width: 480px) {
      .login-auth-pane {
        padding: 0.85rem 0.75rem 1.5rem 0.75rem;
      }

      .auth-form-wrapper {
        padding: 1.5rem 1.15rem 1.35rem 1.15rem;
        border-radius: 14px;
      }

      .auth-mobile-logo {
        height: 46px;
      }

      .auth-mobile-title {
        font-size: 1.3rem;
      }

      .btn-login-submit {
        min-height: 48px;
        font-size: 0.95rem;
      }

      .auth-security-badges {
        gap: 0.65rem;
        font-size: 0.72rem;
      }
    }

    @media (prefers-reduced-motion: reduce) {
      .login-hero-pane::after,
      .hero-status-indicator::after,
      .hero-brand-badge,
      .hero-logo-box,
      .hero-features-grid .hero-feature-card,
      .auth-form-wrapper,
      .btn-login-submit,
      .auth-alert {
        animation: none !important;
        transition: none !important;
      }
    }
  </style>
</head>
<body>

<div class="login-split-wrapper">
  
  <!-- Left Column: Hero Showcase (Desktop & Tablet) -->
  <aside class="login-hero-pane">
    <div class="hero-content">
      <div class="hero-brand-badge">
        <span class="hero-status-indicator"></span>
        <span>Portal Operasional Terpadu</span>
      </div>

      <div class="hero-logo-box">
        <img src="<?= htmlspecialchars($sysAppLogo) ?>" alt="Logo Aplikasi" class="hero-logo-img">
      </div>

      <h1 class="hero-app-title"><?= htmlspecialchars($sysAppTitle) ?></h1>
      <p class="hero-subtitle"><?= htmlspecialchars($sysAppSubtitle) ?></p>

      <div class="hero-features-grid">
        <div class="hero-feature-card">
          <div class="hero-feature-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 22h16"></path>
              <path d="M7 22l5-18 5 18"></path>
              <path d="M9 13h6"></path>
              <path d="M8 17h8"></path>
              <circle cx="12" cy="4" r="1.5" fill="currentColor"></circle>
            </svg>
          </div>
          <div>
            <h4 class="hero-feature-title">Inspeksi Site &amp; Tower Digital</h4>
            <p class="hero-feature-text">Checklist pemeliharaan indoor dan outdoor dengan geotagging GPS akurat serta pratinjau stiker QR tiang.</p>
          </div>
        </div>

        <div class="hero-feature-card">
          <div class="hero-feature-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"></path>
              <rect x="8" y="2" width="8" height="4" rx="1" ry="1"></rect>
              <path d="M9 14l2 2 4-4"></path>
            </svg>
          </div>
          <div>
            <h4 class="hero-feature-title">Logbook &amp; Daily Activity 24/7</h4>
            <p class="hero-feature-text">Pencatatan shift teknisi, serah terima tugas dinas, dan dokumentasi foto ber-watermark otomatis.</p>
          </div>
        </div>

        <div class="hero-feature-card">
          <div class="hero-feature-icon">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
              <polyline points="14 2 14 8 20 8"></polyline>
              <line x1="16" y1="13" x2="8" y2="13"></line>
              <line x1="16" y1="17" x2="8" y2="17"></line>
              <polyline points="10 9 9 9 8 9"></polyline>
            </svg>
          </div>
          <div>
            <h4 class="hero-feature-title">Audit Trail &amp; Laporan Siap Unduh</h4>
            <p class="hero-feature-text">Laporan berkala berstandar ISO, export PDF instan, integrasi Discord NOC, dan proteksi sesi aman.</p>
          </div>
        </div>
      </div>
    </div>

    <div class="hero-footer-meta">
      <div style="display: flex; align-items: center;">
        <span class="hero-status-indicator" style="margin-right: 6px;"></span>
        <span>Sistem Operasional Online &bull; Siaga 24/7</span>
      </div>
    </div>
  </aside>

  <!-- Right Column: Authentication Panel -->
  <main class="login-auth-pane">
    <!-- Top Action Bar -->
    <div class="auth-top-bar">
      <div style="margin-left: auto;">
        <button type="button" class="auth-theme-btn" onclick="toggleIassTheme()" title="Ganti Tema">
          <span class="theme-icon-light" aria-hidden="true">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="12" cy="12" r="5"></circle>
              <line x1="12" y1="1" x2="12" y2="3"></line>
              <line x1="12" y1="21" x2="12" y2="23"></line>
              <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
              <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
              <line x1="1" y1="12" x2="3" y2="12"></line>
              <line x1="21" y1="12" x2="23" y2="12"></line>
              <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
              <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
            </svg>
          </span>
          <span class="theme-icon-dark" aria-hidden="true">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
            </svg>
          </span>
          <span style="font-size: 0.78rem;">Tema</span>
        </button>
      </div>
    </div>

    <!-- Center Login Form Box -->
    <div class="auth-form-wrapper">
      <!-- Dedicated Mobile Brand Header (Visible ONLY on mobile) -->
      <div class="auth-mobile-header">
        <div class="auth-mobile-badge">
          <span class="hero-status-indicator"></span>
          <span>Portal Operasional Terpadu</span>
        </div>
        <img src="<?= htmlspecialchars($sysAppLogo) ?>" alt="Logo Aplikasi" class="auth-mobile-logo">
        <h1 class="auth-mobile-title"><?= htmlspecialchars($sysAppTitle) ?></h1>
        <p class="auth-mobile-subtitle"><?= htmlspecialchars($sysAppSubtitle) ?></p>
      </div>

      <div class="auth-form-header">
        <h2 class="auth-form-title">Masuk ke Portal</h2>
        <p class="auth-form-desc">Silakan masukkan username dan password Anda untuk memulai sesi kerja.</p>
      </div>

      <?php if (!empty($errorMessage)): ?>
        <div class="auth-alert auth-alert-error">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;">
            <circle cx="12" cy="12" r="10"></circle>
            <line x1="12" y1="8" x2="12" y2="12"></line>
            <line x1="12" y1="16" x2="12.01" y2="16"></line>
          </svg>
          <span><?= htmlspecialchars($errorMessage) ?></span>
        </div>
      <?php endif; ?>

      <?php if (!empty($infoMessage)): ?>
        <div class="auth-alert auth-alert-info">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;">
            <circle cx="12" cy="12" r="10"></circle>
            <line x1="12" y1="16" x2="12" y2="12"></line>
            <line x1="12" y1="8" x2="12.01" y2="8"></line>
          </svg>
          <span><?= htmlspecialchars($infoMessage) ?></span>
        </div>
      <?php endif; ?>

      <form method="POST" action="" id="login_form">
        <div class="form-group" style="margin-bottom: 1.25rem;">
          <label class="form-label" for="username" style="font-weight: 600; font-size: 0.875rem;">Username</label>
          <div class="input-icon-group">
            <span class="input-left-icon">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                <circle cx="12" cy="7" r="4"></circle>
              </svg>
            </span>
            <input type="text" id="username" name="username" class="input-with-icon" placeholder="Masukkan username Anda..." required autofocus value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" style="padding-right: 44px;">
            <button type="button" class="input-clear-btn" id="btn_clear_username" title="Bersihkan input" aria-label="Bersihkan Username" style="display: none;">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
              </svg>
            </button>
          </div>
        </div>

        <div class="form-group" style="margin-bottom: 1.15rem;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
            <label class="form-label" for="password" style="font-weight: 600; font-size: 0.875rem; margin-bottom: 0;">Password</label>
          </div>
          <div class="input-icon-group">
            <span class="input-left-icon">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
              </svg>
            </span>
            <input type="password" id="password" name="password" class="input-with-icon" placeholder="Masukkan kata sandi..." required autocomplete="current-password" style="padding-right: 48px;">
            <button type="button" class="pwd-toggle-btn" id="btn_toggle_pwd" title="Lihat / Sembunyikan Password" aria-label="Toggle Password Visibility">
              <svg id="pwd_icon_show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                <circle cx="12" cy="12" r="3"></circle>
              </svg>
              <svg id="pwd_icon_hide" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="display: none;">
                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                <line x1="1" y1="1" x2="23" y2="23"></line>
              </svg>
            </button>
          </div>
          <div id="caps_lock_warning" class="caps-lock-alert" style="display: none;">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M12 3l7 7h-4v7h-6v-7H5l7-7z"></path>
            </svg>
            <span>Caps Lock aktif</span>
          </div>
        </div>

        <div class="form-options-row">
          <label class="remember-checkbox-label" for="remember_username">
            <input type="checkbox" id="remember_username" class="custom-checkbox">
            <span>Ingat Username</span>
          </label>
        </div>

        <button type="submit" id="btn_submit_login" class="btn-login-submit">
          Masuk ke Sistem
        </button>
      </form>

      <!-- Security Micro Badges -->
      <div class="auth-security-badges">
        <span class="security-badge-item">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--primary);">
            <circle cx="12" cy="12" r="10"></circle>
            <polyline points="12 6 12 12 16 14"></polyline>
          </svg>
          <span>Sesi Otomatis 12 Jam</span>
        </span>
        <span style="color: var(--border);">&bull;</span>
        <span class="security-badge-item">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--primary);">
            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
          </svg>
          <span>Proteksi Multi-Peran</span>
        </span>
        <span style="color: var(--border);">&bull;</span>
        <span class="security-badge-item">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--primary);">
            <ellipse cx="12" cy="5" rx="9" ry="3"></ellipse>
            <path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"></path>
            <path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"></path>
          </svg>
          <span>Akselerasi Redis</span>
        </span>
      </div>
    </div>

    <!-- Bottom Synchronized Copyright Footer -->
    <footer class="auth-footer">
      <div>
        &copy; <?= date('Y') ?> <strong><?= htmlspecialchars($sysAppTitle) ?></strong>
      </div>
      <div style="margin-top: 4px; font-size: 0.725rem;">
        Versi <?= APP_VERSION ?> (Build <?= APP_BUILD_DATE ?>) &bull; Hak Cipta Dilindungi
      </div>
    </footer>
  </main>

</div>

<script>
  function toggleIassTheme() {
    var html = document.documentElement;
    var cur = html.getAttribute('data-theme') || 'light';
    var next = (cur === 'dark') ? 'light' : 'dark';
    html.setAttribute('data-theme', next);
    try {
      localStorage.setItem('iass_theme', next);
    } catch(e) {}
  }

  // Toggle Password Visibility
  const toggleBtn = document.getElementById('btn_toggle_pwd');
  const pwdInput = document.getElementById('password');
  const iconShow = document.getElementById('pwd_icon_show');
  const iconHide = document.getElementById('pwd_icon_hide');

  if (toggleBtn && pwdInput) {
    toggleBtn.addEventListener('click', function() {
      const isPwd = pwdInput.type === 'password';
      pwdInput.type = isPwd ? 'text' : 'password';
      if (iconShow && iconHide) {
        iconShow.style.display = isPwd ? 'none' : 'block';
        iconHide.style.display = isPwd ? 'block' : 'none';
      }
    });
  }

  // Clear Username Button Logic
  const usernameInput = document.getElementById('username');
  const btnClearUsername = document.getElementById('btn_clear_username');
  function updateClearBtn() {
    if (btnClearUsername && usernameInput) {
      btnClearUsername.style.display = usernameInput.value.length > 0 ? 'flex' : 'none';
    }
  }
  if (usernameInput && btnClearUsername) {
    usernameInput.addEventListener('input', updateClearBtn);
    usernameInput.addEventListener('focus', updateClearBtn);
    btnClearUsername.addEventListener('click', function() {
      usernameInput.value = '';
      usernameInput.focus();
      updateClearBtn();
    });
  }

  // Caps Lock Warning Logic
  const capsLockWarning = document.getElementById('caps_lock_warning');
  if (pwdInput && capsLockWarning) {
    function checkCapsLock(e) {
      if (e.getModifierState && e.getModifierState('CapsLock')) {
        capsLockWarning.style.display = 'inline-flex';
      } else {
        capsLockWarning.style.display = 'none';
      }
    }
    pwdInput.addEventListener('keydown', checkCapsLock);
    pwdInput.addEventListener('keyup', checkCapsLock);
    pwdInput.addEventListener('blur', function() {
      capsLockWarning.style.display = 'none';
    });
  }

  // Remember Username Logic
  const chkRemember = document.getElementById('remember_username');
  const REMEMBER_KEY = 'icthub_remembered_username';
  if (usernameInput && chkRemember) {
    try {
      const savedUser = localStorage.getItem(REMEMBER_KEY);
      if (savedUser) {
        if (!usernameInput.value) {
          usernameInput.value = savedUser;
          if (pwdInput) {
            pwdInput.focus();
          }
        }
        chkRemember.checked = true;
        updateClearBtn();
      }
    } catch(e) {}
  }

  // Visual Submit Feedback Animation & Remember Username Save
  const loginForm = document.getElementById('login_form');
  const btnSubmit = document.getElementById('btn_submit_login');
  if (loginForm && btnSubmit) {
    loginForm.addEventListener('submit', function() {
      if (chkRemember && usernameInput) {
        try {
          if (chkRemember.checked && usernameInput.value.trim().length > 0) {
            localStorage.setItem(REMEMBER_KEY, usernameInput.value.trim());
          } else {
            localStorage.removeItem(REMEMBER_KEY);
          }
        } catch(e) {}
      }
      btnSubmit.classList.add('is-submitting');
      btnSubmit.innerHTML = '<span class="login-spinner" aria-hidden="true"></span><span>Memverifikasi...</span>';
    });
  }

  // Register Service Worker for PWA installation on login screen
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js?v=17')
        .then(function (reg) {
          console.log('PWA ServiceWorker registered with scope:', reg.scope);
        })
        .catch(function (err) {
          console.log('PWA ServiceWorker registration failed:', err);
        });
    });
  }
</script>

</body>
</html>
