<?php
/**
 * CLI Background Cron Script: Cadangan Otomatis Sistem
 * PT Angkasa Pura Sarana Digital - Sistem PM
 *
 * Cara Penggunaan di Windows Task Scheduler / Linux Cron:
 * Windows: php.exe c:\xampp\htdocs\icthub\cron_backup.php --type=full --discord=1
 * Linux:   docker compose exec -T web php cron_backup.php --type=full --discord=1
 */

if (php_sapi_name() !== 'cli' && empty($_GET['cron_key'])) {
    http_response_code(403);
    die("Script ini hanya dapat dijalankan melalui CLI / Task Scheduler background.\n");
}

@ini_set('memory_limit', '512M');
@set_time_limit(600);

require_once __DIR__ . '/includes/backup_helper.php';

// Parse arguments
$type = 'full';
$sendDiscord = true;
$jobId = '';
$jobAction = 'create';
$jobFilename = '';

foreach ($argv as $arg) {
    if (strpos($arg, '--type=') === 0) {
        $type = substr($arg, 7);
    } elseif ($arg === '--no-discord' || $arg === '--discord=0') {
        $sendDiscord = false;
    } elseif (strpos($arg, '--job-id=') === 0) {
        $jobId = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr($arg, 9));
    } elseif (strpos($arg, '--job-action=') === 0) {
        $jobAction = substr($arg, 13);
    } elseif (strpos($arg, '--filename=') === 0) {
        $jobFilename = basename(substr($arg, 11));
    }
}

$jobFile = $jobId !== '' ? (__DIR__ . '/uploads/temp/backup_job_' . $jobId . '.json') : '';
$writeJobStatus = static function (array $payload) use ($jobFile): void {
    if ($jobFile === '') return;
    $dir = dirname($jobFile);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    @file_put_contents($jobFile, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
};

echo "[" . date('Y-m-d H:i:s') . "] Memulai proses pencadangan otomatis APSD (Tipe: {$type})...\n";

$startTime = microtime(true);

try {
    if ($jobAction === 'send_discord') {
        $writeJobStatus(['status' => 'running', 'step' => 'Mengirim arsip cadangan ke Discord...', 'updated_at' => date('c')]);
        $discRes = send_backup_to_discord($jobFilename);
        if (!empty($discRes['success'])) {
            $writeJobStatus(['status' => 'done', 'success' => true, 'data' => $discRes, 'message' => $discRes['message'] ?? 'Terkirim ke Discord.', 'updated_at' => date('c')]);
        } else {
            $writeJobStatus(['status' => 'error', 'success' => false, 'message' => $discRes['message'] ?? 'Gagal mengirim ke Discord.', 'updated_at' => date('c')]);
        }
        exit(0);
    }

    // 1. Buat Berkas Cadangan
    $writeJobStatus(['status' => 'running', 'step' => 'Mengemas database & berkas cadangan...', 'updated_at' => date('c')]);
    $res = create_system_backup($type);
    echo "- Berkas cadangan berhasil dibuat: {$res['filename']} ({$res['size_formatted']})\n";
    echo "- Hash SHA-256: {$res['sha256']}\n";
    if (!empty($res['pruned_count'])) {
        echo "- Rotasi otomatis: {$res['pruned_count']} berkas cadangan lama (>30 hari) telah dibersihkan.\n";
    }

    // 2. Kirim ke Saluran Discord jika diaktifkan
    if ($sendDiscord) {
        $writeJobStatus(['status' => 'running', 'step' => 'Mengirim cadangan ke saluran Discord...', 'data' => $res, 'updated_at' => date('c')]);
        echo "- Mengirim cadangan ke saluran Discord...\n";
        $discRes = send_backup_to_discord($res['filename']);
        if ($discRes['success']) {
            echo "- Berhasil dikirim ke Discord dalam {$discRes['total_parts']} batch.\n";
        } else {
            echo "- Peringatan Discord: {$discRes['message']}\n";
        }
    }

    $writeJobStatus(['status' => 'done', 'success' => true, 'data' => $res, 'message' => "Cadangan sistem berhasil dibuat ({$res['size_formatted']})!", 'updated_at' => date('c')]);

    $elapsed = round((microtime(true) - $startTime) * 1000, 2);
    echo "[" . date('Y-m-d H:i:s') . "] Sukses! Waktu eksekusi: {$elapsed} ms. Selesai.\n";
    exit(0);

} catch (Exception $e) {
    $writeJobStatus(['status' => 'error', 'success' => false, 'message' => $e->getMessage(), 'updated_at' => date('c')]);
    echo "[" . date('Y-m-d H:i:s') . "] Error: " . $e->getMessage() . "\n";
    exit(1);
}
