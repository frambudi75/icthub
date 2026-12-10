<?php
/**
 * API: Personal Workspace Tasks & Calendar (Private)
 * IASS SBU ICT KNO
 * 
 * Supports:
 * - list: Get all tasks for current user grouped by status
 * - calendar: Get tasks and national holidays for a given month
 * - save: Create or update task
 * - move: Move task across kanban columns / reorder
 * - delete: Delete task (strictly user scoped)
 * - holidays: Get list of national holidays
 * - reminders: Get tasks due today or overdue
 */

ob_start();

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';

/**
 * Output clean JSON response safely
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

if ($userId <= 0) {
    json_exit(['success' => false, 'message' => 'User ID tidak valid.'], 403);
}

$pdo = get_db_connection();
$driver = strtolower($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    require_valid_csrf(true);
}
$action = trim($_POST['action'] ?? $_GET['action'] ?? 'list');

try {
    switch ($action) {
        case 'list':
            $stmt = $pdo->prepare("
                SELECT id, user_id, title, notes, status, priority, due_date, position, created_at, updated_at, completed_at
                FROM personal_tasks
                WHERE user_id = ?
                ORDER BY position ASC, id DESC
            ");
            $stmt->execute([$userId]);
            $allTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $grouped = [
                'todo' => [],
                'in_progress' => [],
                'pending' => [],
                'done' => []
            ];

            $today = date('Y-m-d');
            $stats = [
                'total' => count($allTasks),
                'todo' => 0,
                'in_progress' => 0,
                'pending' => 0,
                'done' => 0,
                'overdue' => 0,
                'due_today' => 0
            ];

            foreach ($allTasks as $t) {
                $st = in_array($t['status'], ['todo', 'in_progress', 'pending', 'done'], true) ? $t['status'] : 'todo';
                $t['is_overdue'] = false;
                $t['is_due_today'] = false;

                if (!empty($t['due_date']) && $st !== 'done') {
                    if ($t['due_date'] < $today) {
                        $t['is_overdue'] = true;
                        $stats['overdue']++;
                    } elseif ($t['due_date'] === $today) {
                        $t['is_due_today'] = true;
                        $stats['due_today']++;
                    }
                }

                $grouped[$st][] = $t;
                $stats[$st]++;
            }

            json_exit([
                'success' => true,
                'tasks' => $grouped,
                'stats' => $stats
            ]);
            break;

        case 'calendar':
            $month = trim($_GET['month'] ?? date('Y-m'));
            if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
                $month = date('Y-m');
            }

            // Ensure holidays table has seed data (self-healing)
            try {
                $hCount = (int)$pdo->query("SELECT COUNT(*) FROM national_holidays")->fetchColumn();
                if ($hCount === 0) {
                    seed_default_national_holidays_if_empty($pdo);
                }
            } catch (Exception $e) {}

            // 1. Fetch holidays for this month
            if ($driver === 'sqlite') {
                $hStmt = $pdo->prepare("
                    SELECT holiday_date, holiday_name, is_joint_leave
                    FROM national_holidays
                    WHERE strftime('%Y-%m', holiday_date) = ?
                    ORDER BY holiday_date ASC
                ");
            } else {
                $hStmt = $pdo->prepare("
                    SELECT holiday_date, holiday_name, is_joint_leave
                    FROM national_holidays
                    WHERE DATE_FORMAT(holiday_date, '%Y-%m') = ?
                    ORDER BY holiday_date ASC
                ");
            }
            $hStmt->execute([$month]);
            $holidays = $hStmt->fetchAll(PDO::FETCH_ASSOC);

            $holidaysByDate = [];
            foreach ($holidays as $h) {
                $holidaysByDate[$h['holiday_date']][] = [
                    'name' => $h['holiday_name'],
                    'is_joint_leave' => (int)$h['is_joint_leave'] === 1
                ];
            }

            // 2. Fetch tasks for this month
            if ($driver === 'sqlite') {
                $tStmt = $pdo->prepare("
                    SELECT id, title, notes, status, priority, due_date
                    FROM personal_tasks
                    WHERE user_id = ? AND strftime('%Y-%m', due_date) = ?
                    ORDER BY priority DESC, id ASC
                ");
            } else {
                $tStmt = $pdo->prepare("
                    SELECT id, title, notes, status, priority, due_date
                    FROM personal_tasks
                    WHERE user_id = ? AND DATE_FORMAT(due_date, '%Y-%m') = ?
                    ORDER BY priority DESC, id ASC
                ");
            }
            $tStmt->execute([$userId, $month]);
            $monthTasks = $tStmt->fetchAll(PDO::FETCH_ASSOC);

            $tasksByDate = [];
            foreach ($monthTasks as $t) {
                $tasksByDate[$t['due_date']][] = $t;
            }

            json_exit([
                'success' => true,
                'month' => $month,
                'holidays' => $holidaysByDate,
                'tasks' => $tasksByDate
            ]);
            break;

        case 'save':
            if ($method !== 'POST') {
                json_exit(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
            }

            $id = (int)($_POST['id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $notes = trim($_POST['notes'] ?? '');
            $status = trim($_POST['status'] ?? 'todo');
            $priority = trim($_POST['priority'] ?? 'medium');
            $dueDate = trim($_POST['due_date'] ?? '');

            if ($title === '') {
                json_exit(['success' => false, 'message' => 'Judul task tidak boleh kosong.'], 422);
            }

            if (!in_array($status, ['todo', 'in_progress', 'pending', 'done'], true)) {
                $status = 'todo';
            }
            if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
                $priority = 'medium';
            }
            if ($dueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
                $dueDate = null;
            } elseif ($dueDate === '') {
                $dueDate = null;
            }

            $completedAt = ($status === 'done') ? date('Y-m-d H:i:s') : null;

            if ($id > 0) {
                // Update existing task (strictly verify owner)
                $checkStmt = $pdo->prepare("SELECT id, status FROM personal_tasks WHERE id = ? AND user_id = ?");
                $checkStmt->execute([$id, $userId]);
                $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$existing) {
                    json_exit(['success' => false, 'message' => 'Task tidak ditemukan atau Anda tidak memiliki izin.'], 404);
                }

                if ($status === 'done' && $existing['status'] !== 'done') {
                    $completedAt = date('Y-m-d H:i:s');
                } elseif ($status !== 'done') {
                    $completedAt = null;
                }

                $upStmt = $pdo->prepare("
                    UPDATE personal_tasks 
                    SET title = ?, notes = ?, status = ?, priority = ?, due_date = ?, completed_at = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE id = ? AND user_id = ?
                ");
                $upStmt->execute([$title, $notes ?: null, $status, $priority, $dueDate, $completedAt, $id, $userId]);

                json_exit([
                    'success' => true,
                    'message' => 'Task berhasil diperbarui.',
                    'task_id' => $id
                ]);
            } else {
                // Insert new task
                // Get next position for status column
                $posStmt = $pdo->prepare("SELECT COALESCE(MAX(position), -1) + 1 FROM personal_tasks WHERE user_id = ? AND status = ?");
                $posStmt->execute([$userId, $status]);
                $nextPos = (int)$posStmt->fetchColumn();

                $inStmt = $pdo->prepare("
                    INSERT INTO personal_tasks (user_id, title, notes, status, priority, due_date, position, completed_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $inStmt->execute([$userId, $title, $notes ?: null, $status, $priority, $dueDate, $nextPos, $completedAt]);
                $newId = (int)$pdo->lastInsertId();

                json_exit([
                    'success' => true,
                    'message' => 'Task baru berhasil ditambahkan.',
                    'task_id' => $newId
                ]);
            }
            break;

        case 'move':
            if ($method !== 'POST') {
                json_exit(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
            }

            $id = (int)($_POST['id'] ?? 0);
            $newStatus = trim($_POST['status'] ?? 'todo');
            $newPosition = (int)($_POST['position'] ?? 0);

            if ($id <= 0 || !in_array($newStatus, ['todo', 'in_progress', 'pending', 'done'], true)) {
                json_exit(['success' => false, 'message' => 'Parameter pindah task tidak valid.'], 422);
            }

            $checkStmt = $pdo->prepare("SELECT id, status FROM personal_tasks WHERE id = ? AND user_id = ?");
            $checkStmt->execute([$id, $userId]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                json_exit(['success' => false, 'message' => 'Task tidak ditemukan.'], 404);
            }

            $completedAt = ($newStatus === 'done' && $existing['status'] !== 'done') 
                ? date('Y-m-d H:i:s') 
                : (($newStatus !== 'done') ? null : null);

            $upStmt = $pdo->prepare("
                UPDATE personal_tasks 
                SET status = ?, position = ?, completed_at = CASE WHEN ? = 'done' THEN CURRENT_TIMESTAMP ELSE NULL END, updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND user_id = ?
            ");
            $upStmt->execute([$newStatus, $newPosition, $newStatus, $id, $userId]);

            json_exit([
                'success' => true,
                'message' => 'Status task berhasil diperbarui.'
            ]);
            break;

        case 'delete':
            if ($method !== 'POST') {
                json_exit(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
            }

            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) {
                json_exit(['success' => false, 'message' => 'ID task tidak valid.'], 422);
            }

            $delStmt = $pdo->prepare("DELETE FROM personal_tasks WHERE id = ? AND user_id = ?");
            $delStmt->execute([$id, $userId]);

            if ($delStmt->rowCount() > 0) {
                json_exit(['success' => true, 'message' => 'Task berhasil dihapus.']);
            } else {
                json_exit(['success' => false, 'message' => 'Task tidak ditemukan atau sudah dihapus.'], 404);
            }
            break;

        case 'holidays':
            try {
                $hCount = (int)$pdo->query("SELECT COUNT(*) FROM national_holidays")->fetchColumn();
                if ($hCount === 0) {
                    seed_default_national_holidays_if_empty($pdo);
                }
            } catch (Exception $e) {}

            $year = trim($_GET['year'] ?? date('Y'));
            if (!preg_match('/^\d{4}$/', $year)) {
                $year = date('Y');
            }

            if ($driver === 'sqlite') {
                $hStmt = $pdo->prepare("
                    SELECT holiday_date, holiday_name, is_joint_leave
                    FROM national_holidays
                    WHERE strftime('%Y', holiday_date) = ?
                    ORDER BY holiday_date ASC
                ");
            } else {
                $hStmt = $pdo->prepare("
                    SELECT holiday_date, holiday_name, is_joint_leave
                    FROM national_holidays
                    WHERE DATE_FORMAT(holiday_date, '%Y') = ?
                    ORDER BY holiday_date ASC
                ");
            }
            $hStmt->execute([$year]);
            $holidaysList = $hStmt->fetchAll(PDO::FETCH_ASSOC);

            json_exit([
                'success' => true,
                'year' => $year,
                'count' => count($holidaysList),
                'holidays' => $holidaysList
            ]);
            break;

        case 'reminders':
            $today = date('Y-m-d');
            $tomorrow = date('Y-m-d', strtotime('+1 day'));

            $rStmt = $pdo->prepare("
                SELECT id, title, priority, due_date
                FROM personal_tasks
                WHERE user_id = ? AND status != 'done' AND due_date IS NOT NULL AND due_date <= ?
                ORDER BY due_date ASC, priority DESC
                LIMIT 5
            ");
            $rStmt->execute([$userId, $tomorrow]);
            $reminders = $rStmt->fetchAll(PDO::FETCH_ASSOC);

            json_exit([
                'success' => true,
                'count' => count($reminders),
                'reminders' => $reminders
            ]);
            break;

        default:
            json_exit(['success' => false, 'message' => 'Aksi tidak dikenali.'], 400);
    }
} catch (Throwable $e) {
    json_exit([
        'success' => false,
        'message' => 'Terjadi kesalahan sistem: ' . $e->getMessage()
    ], 500);
}
