<?php
/**
 * API: System Broadcast & Push Notifications
 * IASS SBU ICT KNO
 * 
 * Supports:
 * - poll / list: Get active announcements, unread counts, and undismissed alerts
 * - send: Broadcast announcement to all users (Superadmin ONLY)
 * - dismiss: Dismiss floating popup for the current user
 * - mark_read: Mark single announcement as read
 * - mark_all_read: Mark all active announcements as read
 * - delete: Deactivate/delete an announcement (Superadmin ONLY)
 */

// Buffer any possible PHP notices or warnings to ensure 100% clean JSON response
ob_start();

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/discord.php';
require_once __DIR__ . '/../includes/audit.php';

/**
 * Output pure clean JSON response safely
 */
function json_exit(array $data, int $code = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!is_logged_in()) {
    json_exit(['success' => false, 'message' => 'Sesi Anda telah berakhir, silakan login kembali.'], 401);
}

$currentUser = current_user();
$userId = (int)($currentUser['id'] ?? 0);
$userRole = strtolower($currentUser['role'] ?? 'user');
$isSuperAdmin = ($userRole === 'superadmin');

$pdo = get_db_connection();
$driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    require_valid_csrf(true);
}
$action = trim($_POST['action'] ?? $_GET['action'] ?? 'poll');

// Helper relative time
function get_relative_time(string $datetime): string {
    $time = strtotime($datetime);
    if (!$time) return $datetime;
    $diff = time() - $time;
    if ($diff < 5) return 'Baru saja';
    if ($diff < 60) return $diff . ' detik lalu';
    if ($diff < 3600) return floor($diff / 60) . ' mnt lalu';
    if ($diff < 86400) return floor($diff / 3600) . ' jam lalu';
    if ($diff < 172800) return 'Kemarin ' . date('H:i', $time);
    return date('d/m/Y H:i', $time);
}

try {
    switch ($action) {
        case 'poll':
        case 'list':
            // Ambil notifikasi aktif yang ditargetkan untuk user ini (all atau role spesifik)
            $query = "
                SELECT 
                    bn.id,
                    bn.sender_id,
                    bn.title,
                    bn.message,
                    bn.type,
                    bn.target_role,
                    bn.action_url,
                    bn.created_at,
                    bn.expires_at,
                    u.full_name AS sender_name,
                    u.username AS sender_username,
                    u.role AS sender_role,
                    CASE WHEN bur.read_at IS NOT NULL THEN 1 ELSE 0 END AS is_read,
                    CASE WHEN bur.dismissed_at IS NOT NULL THEN 1 ELSE 0 END AS is_dismissed
                FROM broadcast_notifications bn
                LEFT JOIN users u ON bn.sender_id = u.id
                LEFT JOIN broadcast_user_reads bur ON bn.id = bur.broadcast_id AND bur.user_id = ?
                WHERE bn.is_active = 1
                  AND (bn.expires_at IS NULL OR bn.expires_at > CURRENT_TIMESTAMP)
                  AND (bn.target_role = 'all' OR bn.target_role = ?)
                ORDER BY bn.id DESC
                LIMIT 20
            ";
            $stmt = $pdo->prepare($query);
            $stmt->execute([$userId, $userRole]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $broadcasts = [];
            $undismissed = [];
            $unreadCount = 0;

            foreach ($rows as $r) {
                $isRead = (int)$r['is_read'] === 1;
                $isDismissed = (int)$r['is_dismissed'] === 1;

                if (!$isRead) {
                    $unreadCount++;
                }

                $expiresText = null;
                if (!empty($r['expires_at'])) {
                    $expTime = strtotime($r['expires_at']);
                    $secLeft = $expTime - time();
                    if ($secLeft > 86400) {
                        $expiresText = '⏳ ' . ceil($secLeft / 86400) . ' hari lagi';
                    } elseif ($secLeft > 3600) {
                        $expiresText = '⏳ ' . ceil($secLeft / 3600) . ' jam lagi';
                    } elseif ($secLeft > 60) {
                        $expiresText = '⏳ ' . ceil($secLeft / 60) . ' mnt lagi';
                    } else {
                        $expiresText = '⏳ Segera berakhir';
                    }
                }

                $item = [
                    'id' => (int)$r['id'],
                    'title' => (string)$r['title'],
                    'message' => (string)$r['message'],
                    'type' => (string)$r['type'],
                    'target_role' => (string)$r['target_role'],
                    'action_url' => $r['action_url'] ? (string)$r['action_url'] : null,
                    'created_at' => (string)$r['created_at'],
                    'expires_at' => $r['expires_at'] ? (string)$r['expires_at'] : null,
                    'expires_text' => $expiresText,
                    'time_ago' => get_relative_time($r['created_at']),
                    'sender_name' => $r['sender_name'] ?: ($r['sender_username'] ?: 'Super Admin'),
                    'sender_role' => $r['sender_role'] ?: 'superadmin',
                    'is_read' => $isRead,
                    'is_dismissed' => $isDismissed
                ];

                $broadcasts[] = $item;

                // Hanya sertakan di undismissed jika belum pernah di-dismiss dan dibuat dalam 7 hari terakhir
                if (!$isDismissed && (time() - strtotime($r['created_at'])) < (7 * 86400)) {
                    $undismissed[] = $item;
                }
            }

            // Check personal task reminders (due today or overdue)
            $taskReminders = [];
            $taskRemindersCount = 0;
            try {
                $tomorrow = date('Y-m-d', strtotime('+1 day'));
                $trStmt = $pdo->prepare("
                    SELECT id, title, priority, due_date
                    FROM personal_tasks
                    WHERE user_id = ? AND status != 'done' AND due_date IS NOT NULL AND due_date <= ?
                    ORDER BY due_date ASC, priority DESC
                    LIMIT 5
                ");
                $trStmt->execute([$userId, $tomorrow]);
                $taskReminders = $trStmt->fetchAll(PDO::FETCH_ASSOC);
                $taskRemindersCount = count($taskReminders);
            } catch (Exception $eTr) {}

            $totalBadge = $unreadCount + ($taskRemindersCount > 0 ? 1 : 0);

            json_exit([
                'success' => true,
                'unread_count' => $totalBadge,
                'broadcast_unread_count' => $unreadCount,
                'task_reminders_count' => $taskRemindersCount,
                'task_reminders' => $taskReminders,
                'broadcasts' => $broadcasts,
                'undismissed' => $undismissed,
                'can_broadcast' => $isSuperAdmin
            ]);
            break;

        case 'send':
            // HANYA SUPER ADMIN YANG BERHAK MENYIARKAN NOTIFIKASI
            if (!$isSuperAdmin) {
                json_exit([
                    'success' => false,
                    'message' => 'Akses ditolak: Hanya Super Admin yang memiliki wewenang mengirim push notifikasi sistem.'
                ], 403);
            }

            if ($method !== 'POST') {
                json_exit(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
            }

            $title = trim($_POST['title'] ?? '');
            $message = trim($_POST['message'] ?? '');
            $type = trim($_POST['broadcast_type'] ?? $_POST['type'] ?? 'info');
            $targetRole = trim($_POST['target_role'] ?? 'all');
            $actionUrl = trim($_POST['action_url'] ?? '');
            $expiresIn = trim($_POST['expires_in'] ?? '24h');

            $expiresAt = null;
            switch ($expiresIn) {
                case '1h':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour'));
                    break;
                case '6h':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+6 hours'));
                    break;
                case '12h':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+12 hours'));
                    break;
                case '24h':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));
                    break;
                case '3d':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+3 days'));
                    break;
                case '7d':
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+7 days'));
                    break;
                case 'never':
                default:
                    $expiresAt = null;
                    break;
            }

            if (empty($title)) {
                json_exit(['success' => false, 'message' => 'Judul pengumuman wajib diisi.']);
            }

            if (empty($message)) {
                json_exit(['success' => false, 'message' => 'Isi pesan pengumuman wajib diisi.']);
            }

            $allowedTypes = ['info', 'warning', 'urgent', 'maintenance'];
            if (!in_array($type, $allowedTypes, true)) {
                $type = 'info';
            }

            $allowedRoles = ['all', 'superadmin', 'admin', 'user'];
            if (!in_array($targetRole, $allowedRoles, true)) {
                $targetRole = 'all';
            }

            // Simpan broadcast
            $stmtInsert = $pdo->prepare("
                INSERT INTO broadcast_notifications (sender_id, title, message, type, target_role, action_url, is_active, created_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP, ?)
            ");
            $stmtInsert->execute([
                $userId,
                $title,
                $message,
                $type,
                $targetRole,
                !empty($actionUrl) ? $actionUrl : null,
                $expiresAt
            ]);
            $broadcastId = (int)$pdo->lastInsertId();

            // Otomatis tandai dibaca & dismissed untuk si pengirim superadmin
            try {
                if ($driver === 'sqlite') {
                    $stmtRead = $pdo->prepare("
                        INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at, dismissed_at)
                        VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                        ON CONFLICT(user_id, broadcast_id) DO UPDATE SET read_at = CURRENT_TIMESTAMP, dismissed_at = CURRENT_TIMESTAMP
                    ");
                } else {
                    $stmtRead = $pdo->prepare("
                        INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at, dismissed_at)
                        VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                        ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP, dismissed_at = CURRENT_TIMESTAMP
                    ");
                }
                $stmtRead->execute([$broadcastId, $userId]);
            } catch (Exception $eRead) {}

            // Catat audit log
            if (function_exists('log_audit_event')) {
                log_audit_event(
                    'system',
                    'BROADCAST_NOTIFICATION_CREATED',
                    "Kirim push notifikasi: '{$title}' (Tipe: {$type}, Target: {$targetRole})",
                    'broadcast_notification',
                    $broadcastId
                );
            }

            // Kirim notifikasi Discord bila webhook dikonfigurasi
            if (function_exists('notify_discord_broadcast')) {
                try {
                    $senderName = $currentUser['full_name'] ?: ($currentUser['username'] ?: 'Super Admin');
                    notify_discord_broadcast($title, $message, $type, $senderName, $targetRole);
                } catch (Throwable $eDisc) {
                    error_log('Discord broadcast notification error: ' . $eDisc->getMessage());
                }
            }

            json_exit([
                'success' => true,
                'message' => 'Push notifikasi sistem berhasil disiarkan ke seluruh akun!',
                'broadcast_id' => $broadcastId
            ]);
            break;

        case 'dismiss':
            $broadcastId = (int)($_POST['broadcast_id'] ?? 0);
            if ($broadcastId <= 0) {
                json_exit(['success' => false, 'message' => 'ID Notifikasi tidak valid.']);
            }

            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("
                    INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at, dismissed_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                    ON CONFLICT(user_id, broadcast_id) DO UPDATE SET dismissed_at = CURRENT_TIMESTAMP, read_at = CURRENT_TIMESTAMP
                ");
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at, dismissed_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                    ON DUPLICATE KEY UPDATE dismissed_at = CURRENT_TIMESTAMP, read_at = CURRENT_TIMESTAMP
                ");
            }
            $stmt->execute([$broadcastId, $userId]);

            json_exit(['success' => true]);
            break;

        case 'mark_read':
            $broadcastId = (int)($_POST['broadcast_id'] ?? 0);
            if ($broadcastId <= 0) {
                json_exit(['success' => false, 'message' => 'ID Notifikasi tidak valid.']);
            }

            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare("
                    INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP)
                    ON CONFLICT(user_id, broadcast_id) DO UPDATE SET read_at = CURRENT_TIMESTAMP
                ");
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at)
                    VALUES (?, ?, CURRENT_TIMESTAMP)
                    ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP
                ");
            }
            $stmt->execute([$broadcastId, $userId]);

            json_exit(['success' => true]);
            break;

        case 'mark_all_read':
            // Ambil semua ID aktif yang ditargetkan untuk user ini
            $stmtGet = $pdo->prepare("
                SELECT id FROM broadcast_notifications 
                WHERE is_active = 1 AND (target_role = 'all' OR target_role = ?)
            ");
            $stmtGet->execute([$userRole]);
            $activeIds = $stmtGet->fetchAll(PDO::FETCH_COLUMN);

            foreach ($activeIds as $bId) {
                try {
                    if ($driver === 'sqlite') {
                        $stmt = $pdo->prepare("
                            INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at)
                            VALUES (?, ?, CURRENT_TIMESTAMP)
                            ON CONFLICT(user_id, broadcast_id) DO UPDATE SET read_at = CURRENT_TIMESTAMP
                        ");
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO broadcast_user_reads (broadcast_id, user_id, read_at)
                            VALUES (?, ?, CURRENT_TIMESTAMP)
                            ON DUPLICATE KEY UPDATE read_at = CURRENT_TIMESTAMP
                        ");
                    }
                    $stmt->execute([(int)$bId, $userId]);
                } catch (Exception $e) {}
            }

            json_exit(['success' => true, 'message' => 'Semua notifikasi telah ditandai dibaca.']);
            break;

        case 'delete':
            // HANYA SUPER ADMIN YANG BERHAK MENGHAPUS / MENONAKTIFKAN PENGUMUMAN
            if (!$isSuperAdmin) {
                json_exit(['success' => false, 'message' => 'Akses ditolak: Hanya Super Admin yang berhak menghapus pengumuman.'], 403);
            }

            $broadcastId = (int)($_POST['broadcast_id'] ?? 0);
            if ($broadcastId <= 0) {
                json_exit(['success' => false, 'message' => 'ID Pengumuman tidak valid.']);
            }

            $stmtDel = $pdo->prepare("UPDATE broadcast_notifications SET is_active = 0 WHERE id = ?");
            $stmtDel->execute([$broadcastId]);

            if (function_exists('log_audit_event')) {
                log_audit_event(
                    'system',
                    'BROADCAST_NOTIFICATION_DELETED',
                    "Menonaktifkan pengumuman ID #{$broadcastId}",
                    'broadcast_notification',
                    $broadcastId
                );
            }

            json_exit(['success' => true, 'message' => 'Pengumuman berhasil dinonaktifkan.']);
            break;

        default:
            json_exit(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
            break;
    }
} catch (Throwable $e) {
    json_exit([
        'success' => false,
        'message' => 'Terjadi kesalahan sistem saat memproses notifikasi: ' . $e->getMessage()
    ], 500);
}
