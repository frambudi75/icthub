<?php
/**
 * Authentication, Session & Role-Based Access Control (RBAC)
 * IASS SBU ICT KNO
 * 
 * Rules:
 * - 12-hour session auto-logout (43,200 seconds)
 * - Roles: superadmin, admin, user
 * - Dual environment URL resolution (Docker / & XAMPP /apsd/)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/audit.php';

const SESSION_LIFETIME = 43200; // 12 jam (12 * 3600 detik)

/**
 * Detect if current request is running under HTTPS (including reverse proxies & Cloudflare)
 */
function is_ssl_request(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
        return true;
    }
    if (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false) {
        return true;
    }
    return false;
}

/**
 * Get dynamic application base URL (works in both Docker root and XAMPP subdirectories)
 */
function get_app_base_url(): string {
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = dirname($script);
    if (basename($dir) === 'api' || basename($dir) === 'includes') {
        $dir = dirname($dir);
    }
    $dir = str_replace('\\', '/', $dir);
    return rtrim($dir, '/') . '/';
}

/**
 * Universal safe HTML escaping helper (PHP 8.1 - 8.5+ null safe)
 */
if (!function_exists('h')) {
    function h($str): string {
        return htmlspecialchars((string)($str ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

/**
 * Get dynamic full application base URL with protocol and host
 * Works seamlessly across:
 * - Production domain root (e.g. https://pm.ictkno.my.id/print_shift?shift_id=10)
 * - Localhost XAMPP subdirectories (e.g. http://localhost/apsd/print_shift?shift_id=10)
 * - Docker root (e.g. http://localhost:8080/print_shift?shift_id=10)
 */
function get_full_app_url(string $relativePath = ''): string {
    $customBase = '';
    if (function_exists('get_system_setting')) {
        $customBase = trim(get_system_setting('app_base_url', ''));
    }
    if (!empty($customBase)) {
        $fullBase = rtrim($customBase, '/') . '/';
    } else {
        $protocol = is_ssl_request() ? 'https://' : 'http://';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $baseUrl = get_app_base_url();
        $fullBase = $protocol . $host . $baseUrl;
    }

    if ($relativePath === '') {
        return $fullBase;
    }
    return $fullBase . ltrim($relativePath, '/');
}

/**
 * Start or resume a secure session with 12-hour lifetime
 */
function start_secure_session(): void {
    if (php_sapi_name() === 'cli') {
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        // Enforce strict session hardening & anti-fixation policies
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.use_trans_sid', '0');

        // Enforce cookie lifetime & security settings
        $isSecure = is_ssl_request();
        
        session_set_cookie_params([
            'lifetime' => SESSION_LIFETIME,
            'path' => '/',
            'domain' => '',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        
        session_start();
    }

    // Check 12-hour absolute expiration
    if (isset($_SESSION['user_id'])) {
        $loginTime = (int)($_SESSION['login_time'] ?? 0);
        if ($loginTime > 0 && (time() - $loginTime) > SESSION_LIFETIME) {
            $_SESSION = [];
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $params["path"], $params["domain"],
                    $params["secure"], $params["httponly"]
                );
            }
            @session_destroy();
            $baseUrl = get_app_base_url();
            header('Location: ' . $baseUrl . 'login?expired=1');
            exit;
        }
        // Update last activity
        $_SESSION['last_activity'] = time();
    }
}

/**
 * Check if current visitor is authenticated
 */
function is_logged_in(): bool {
    start_secure_session();
    return !empty($_SESSION['user_id']);
}

/**
 * Get current logged in user information
 */
function current_user(): ?array {
    start_secure_session();
    if (!is_logged_in()) {
        return null;
    }
    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'] ?? '',
        'full_name' => $_SESSION['full_name'] ?? '',
        'role' => $_SESSION['user_role'] ?? 'user',
        'avatar_path' => $_SESSION['avatar_path'] ?? null,
        'login_time' => $_SESSION['login_time'] ?? 0
    ];
}

/**
 * Check if logged in user has specific role(s)
 */
function has_role($roles): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }
    if (is_string($roles)) {
        $roles = [$roles];
    }
    return in_array($user['role'], $roles, true);
}

/**
 * Check if the current user can manage (edit/reset password) a target user with a given role
 * Rule:
 * - superadmin can manage: superadmin, admin, user
 * - admin can only manage: user (role below admin)
 * - user cannot manage anyone
 */
function can_manage_role(string $target_role): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }
    if ($user['role'] === 'superadmin') {
        return true;
    }
    if ($user['role'] === 'admin') {
        return $target_role === 'user';
    }
    return false;
}

/**
 * Check if the current user can assign a role to a new/edited user
 * - superadmin can assign: superadmin, admin, user
 * - admin can only assign: user
 */
function can_assign_role(string $role_to_assign): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }
    if ($user['role'] === 'superadmin') {
        return in_array($role_to_assign, ['superadmin', 'admin', 'user'], true);
    }
    if ($user['role'] === 'admin') {
        return $role_to_assign === 'user';
    }
    return false;
}

/**
 * Enforce login on protected pages
 */
function get_internal_pdf_secret(): string {
    $envSecret = getenv('APP_SECRET');
    if (is_string($envSecret) && strlen($envSecret) >= 16) {
        return $envSecret;
    }
    if (function_exists('get_system_setting')) {
        $stored = get_system_setting('internal_pdf_secret', '');
        if (!empty($stored)) {
            return $stored;
        }
        try {
            $generated = bin2hex(random_bytes(32));
            $pdo = get_db_connection();
            $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('internal_pdf_secret', ?)");
            $stmt->execute([$generated]);
            return $generated;
        } catch (\Throwable $e) {}
    }
    return hash('sha256', __DIR__ . '|' . php_uname('n'));
}

function csrf_token(): string {
    start_secure_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool {
    start_secure_session();
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], (string)$token);
}

function require_valid_csrf(bool $jsonResponse = false): void {
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!verify_csrf_token($token)) {
        if ($jsonResponse) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Token keamanan (CSRF) tidak valid atau kedaluwarsa. Muat ulang halaman.']);
            exit;
        }
        http_response_code(403);
        die('Token keamanan (CSRF) tidak valid atau kedaluwarsa. Silakan kembali dan muat ulang halaman.');
    }
}

function require_login(): void {
    // Allow internal CLI / headless browser PDF generator with signed token
    if (!empty($_GET['pdf_token'])) {
        $targetId = (string)($_GET['id'] ?? $_GET['shift_id'] ?? $_GET['month'] ?? '');
        if ($targetId !== '') {
            $expectedToken = hash_hmac('sha256', $targetId, get_internal_pdf_secret());
            if (hash_equals($expectedToken, (string)$_GET['pdf_token'])) {
                return;
            }
        }
    }

    start_secure_session();
    if (!is_logged_in()) {
        $baseUrl = get_app_base_url();
        $currentUri = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: ' . $baseUrl . 'login?redirect=' . urlencode($currentUri));
        exit;
    }
}

/**
 * Enforce role on restricted pages (e.g. User Management)
 */
function require_role($roles): void {
    require_login();
    if (!has_role($roles)) {
        http_response_code(403);
        include __DIR__ . '/../includes/header.php';
        echo '<div class="container" style="max-width: 600px; margin: 4rem auto; text-align: center;">';
        echo '  <div class="card" style="padding: 2.5rem 1.5rem;">';
        echo '    <div style="font-size: 3rem; margin-bottom: 1rem;">🚫</div>';
        echo '    <h2 style="color: var(--status-nok); margin-bottom: 0.5rem;">403 Akses Ditolak</h2>';
        echo '    <p style="color: var(--text-subtle); margin-bottom: 1.5rem;">Halaman ini hanya dapat diakses oleh level wewenang tertentu.</p>';
        echo '    <a href="./" class="btn btn-primary" style="display: inline-block;">Kembali ke Dashboard</a>';
        echo '  </div>';
        echo '</div>';
        include __DIR__ . '/../includes/footer.php';
        exit;
    }
}

/**
 * Perform login authentication
 */
function authenticate_user(string $username, string $password): array {
    $pdo = get_db_connection();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([trim($username)]);
    $user = $stmt->fetch();

    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    if (!$user) {
        log_audit_event('AUTH', 'LOGIN_FAILED', 'Gagal login: username tidak ditemukan (' . $username . ')', 'user', null, null, $username, 'guest');
        try {
            require_once __DIR__ . '/discord.php';
            discord_notify_security_alert('Percobaan Login Gagal (Username Tidak Terdaftar)', $username, $clientIp, 'Upaya masuk menggunakan username yang tidak terdaftar di sistem.');
        } catch (Throwable $eDisc) {}
        return ['success' => false, 'message' => 'Username atau password salah.'];
    }

    if (empty($user['is_active'])) {
        log_audit_event('AUTH', 'LOGIN_FAILED', 'Gagal login: akun dinonaktifkan (' . $username . ')', 'user', $user['id'], $user['id'], $user['username'], $user['role']);
        try {
            require_once __DIR__ . '/discord.php';
            discord_notify_security_alert('Percobaan Login Akun Dinonaktifkan', $username, $clientIp, 'Upaya masuk menggunakan akun yang telah dinonaktifkan oleh administrator.');
        } catch (Throwable $eDisc) {}
        return ['success' => false, 'message' => 'Akun Anda dinonaktifkan. Silakan hubungi Administrator.'];
    }

    if (empty($password) || strpos($password, "\0") !== false || !password_verify($password, $user['password_hash'])) {
        log_audit_event('AUTH', 'LOGIN_FAILED', 'Gagal login: password salah untuk user ' . $username, 'user', $user['id'], $user['id'], $user['username'], $user['role']);
        try {
            require_once __DIR__ . '/discord.php';
            discord_notify_security_alert('Percobaan Login Gagal (Kata Sandi Salah)', $username, $clientIp, 'Upaya masuk gagal karena kombinasi kata sandi tidak cocok.');
        } catch (Throwable $eDisc) {}
        return ['success' => false, 'message' => 'Username atau password salah.'];
    }

    // Password OK: Start session & regenerate ID
    start_secure_session();
    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['avatar_path'] = $user['avatar_path'] ?? null;
    $_SESSION['login_time'] = time();
    $_SESSION['last_activity'] = time();

    // Log successful authentication
    log_audit_event('AUTH', 'LOGIN_SUCCESS', 'Pengguna berhasil masuk ke sistem (' . $user['username'] . ')', 'user', $user['id'], $user['id'], $user['username'], $user['role']);

    // Update last_login in DB
    try {
        $upd = $pdo->prepare("UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?");
        $upd->execute([$user['id']]);
    } catch (Exception $e) {}

    return ['success' => true, 'user' => $user];
}

/**
 * Logout user and redirect to login page
 */
function logout_user(string $reason = ''): void {
    start_secure_session();
    $curr = current_user();
    if ($curr) {
        log_audit_event('AUTH', 'LOGOUT', 'Pengguna keluar dari sistem' . ($reason ? ' (alasan: ' . $reason . ')' : ''));
    }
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

    $baseUrl = get_app_base_url();
    $query = $reason ? ('?' . urlencode($reason) . '=1') : '';
    header('Location: ' . $baseUrl . 'login' . $query);
    exit;
}
