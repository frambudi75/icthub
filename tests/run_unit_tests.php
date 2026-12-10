<?php
/**
 * Automated Unit & Integration Test Suite for ICT HUB
 * Runs in CLI using an isolated temporary SQLite database.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $name, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail ? " -> {$detail}" : "") . "\n";
    }
}

function assert_equals($expected, $actual, string $name): void {
    assert_true($expected === $actual, $name, "expected " . var_export($expected, true) . ", got " . var_export($actual, true));
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/backup_helper.php';
require_once __DIR__ . '/../includes/optimize_helper.php';

echo "=== ICT HUB PHP Unit & Integration Tests ===\n";

// 1. Database Connection & Schema Integrity
$pdo = get_db_connection();
$repair = auto_repair_database($pdo, true);
assert_true($repair['is_healthy'] === true, 'DB auto_repair_database reports healthy');
assert_true($repair['existing_count'] >= 23, 'DB has all 23+ required tables', 'count=' . $repair['existing_count']);

$driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
if ($driver === 'sqlite') {
    $userCols = $pdo->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_COLUMN, 1);
    $assetCols = $pdo->query("PRAGMA table_info(assets)")->fetchAll(PDO::FETCH_COLUMN, 1);
} else {
    $userCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN, 0);
    $assetCols = $pdo->query("SHOW COLUMNS FROM assets")->fetchAll(PDO::FETCH_COLUMN, 0);
}
assert_true(in_array('avatar_path', $userCols, true), 'users.avatar_path column exists');
assert_true(in_array('next_maintenance_date', $assetCols, true), 'assets.next_maintenance_date column exists');

// 2. Auth & RBAC Hierarchy
$_SESSION = [];
$_SESSION['user_id'] = 999;
$_SESSION['username'] = 'test_admin';
$_SESSION['full_name'] = 'Test Admin';
$_SESSION['user_role'] = 'admin';
$_SESSION['login_time'] = time();
$_SESSION['last_activity'] = time();

assert_true(is_logged_in() === true, 'is_logged_in returns true for active session');
assert_true(has_role('admin') === true, 'has_role matches admin');
assert_true(has_role('superadmin') === false, 'has_role rejects superadmin for admin session');
assert_true(can_manage_role('user') === true, 'admin can manage user role');
assert_true(can_manage_role('superadmin') === false, 'admin cannot manage superadmin role');

$_SESSION['user_role'] = 'superadmin';
assert_true(can_manage_role('admin') === true, 'superadmin can manage admin role');
assert_true(can_manage_role('superadmin') === true, 'superadmin can manage superadmin role');

// 3. Open-Redirect Validation Helper Logic (matches login.php)
$isSafeRedirect = static function (string $url): bool {
    return !empty($url)
        && strpos($url, 'http://') === false
        && strpos($url, 'https://') === false
        && strpos($url, '//') === false
        && strpos($url, '\\') === false;
};
assert_true($isSafeRedirect('/inventory?code=AST-KNO-2026-0001') === true, 'Allows relative internal QR redirect URL');
assert_true($isSafeRedirect('https://evil.com/phish') === false, 'Blocks external https:// redirect');
assert_true($isSafeRedirect('//evil.com') === false, 'Blocks protocol-relative // redirect');
assert_true($isSafeRedirect('\\\\evil.com') === false, 'Blocks backslash redirect');

// 4. Backup Byte Formatting
assert_equals('0 B', format_backup_bytes(0), 'format_backup_bytes handles 0 bytes');
assert_equals('1.5 KB', format_backup_bytes(1536), 'format_backup_bytes handles KB');
assert_equals('2 MB', format_backup_bytes(2097152), 'format_backup_bytes handles MB');

// 5. Orphan File Cleanup Safety (isolated temp folder)
$tmpUploadRoot = sys_get_temp_dir() . '/icthub_test_uploads_' . uniqid();
@mkdir($tmpUploadRoot . '/assets', 0777, true);
$freshOrphan = $tmpUploadRoot . '/assets/fresh.jpg';
$oldOrphan = $tmpUploadRoot . '/assets/old_orphan.jpg';
file_put_contents($freshOrphan, 'dummy');
file_put_contents($oldOrphan, 'dummy');
touch($oldOrphan, time() - 90000); // > 24 hours ago

$cleanRes = cleanup_orphan_uploads($pdo, $tmpUploadRoot);
assert_true(file_exists($freshOrphan) === true, 'cleanup_orphan_uploads preserves files < 24h old');
assert_true(file_exists($oldOrphan) === false, 'cleanup_orphan_uploads removes unreferenced files > 24h old');
assert_equals(1, $cleanRes['deleted_count'], 'cleanup_orphan_uploads reports exact deleted count');
@unlink($freshOrphan);
@rmdir($tmpUploadRoot . '/assets');
@rmdir($tmpUploadRoot);

// 6. Inventory Asset Insert, Status Update & Cleanup in DB Transaction (rolled back)
$pdo->beginTransaction();
$testCode = 'AST-UNIT-' . uniqid();
$ins = $pdo->prepare("INSERT INTO assets (asset_code, name, status) VALUES (?, ?, 'normal')");
$ins->execute([$testCode, 'Unit Test Switch']);
$assetId = (int)$pdo->lastInsertId();
assert_true($assetId > 0, 'Can insert test asset into assets table');

$logIns = $pdo->prepare("INSERT INTO asset_logs (asset_id, log_type, title, resulting_status) VALUES (?, 'damage', 'Test Breakdown', 'damaged')");
$logIns->execute([$assetId]);
$cntLogs = (int)$pdo->query("SELECT COUNT(*) FROM asset_logs WHERE asset_id = {$assetId}")->fetchColumn();
assert_equals(1, $cntLogs, 'Asset breakdown log linked correctly to asset_id');
$pdo->rollBack();

$afterRollback = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE asset_code = ?");
$afterRollback->execute([$testCode]);
assert_equals(0, (int)$afterRollback->fetchColumn(), 'Transaction rollback leaves zero test artifacts in DB');

// 7. CSRF Token Generation & Verification
$tok = csrf_token();
assert_true(strlen($tok) === 64, 'csrf_token generates 64-char hex token');
assert_true(verify_csrf_token($tok) === true, 'verify_csrf_token accepts valid session token');
assert_true(verify_csrf_token('invalid_token') === false, 'verify_csrf_token rejects tampered token');
assert_true(verify_csrf_token(null) === false, 'verify_csrf_token rejects null token');

// 8. Internal PDF Secret (No Hardcoded Static Secret)
$pdfSecret = get_internal_pdf_secret();
assert_true(strlen($pdfSecret) >= 32, 'get_internal_pdf_secret returns >= 32 char secret');
assert_true($pdfSecret !== 'apsd_internal_secret_2026', 'get_internal_pdf_secret does not use old hardcoded secret');

// 9. Cached auto_repair_database fast-path
$fastRepair = auto_repair_database($pdo, false);
assert_true($fastRepair['is_healthy'] === true, 'Cached auto_repair_database fast-path returns healthy');

echo "\n=== Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
