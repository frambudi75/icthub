<?php
/**
 * Shared Optimization Helpers (Orphan Upload Cleanup)
 * PT Angkasa Pura Sarana Digital - Sistem PM
 */

/**
 * Hapus berkas gambar yatim (orphan) di folder uploads/ yang sudah tidak tercatat di database
 * dan berumur lebih dari 24 jam.
 */
function cleanup_orphan_uploads(PDO $pdo, string $uploadsRoot): array {
    $deletedCount = 0;
    $freedBytes = 0;

    if (!is_dir($uploadsRoot)) {
        return ['deleted_count' => 0, 'freed_bytes' => 0];
    }

    // Kumpulkan seluruh path relatif yang masih aktif direferensikan di database
    $referenced = [];
    $queries = [
        "SELECT photo_path AS p FROM pm_photos WHERE photo_path IS NOT NULL AND photo_path != ''",
        "SELECT photo_path AS p FROM daily_activity_photos WHERE photo_path IS NOT NULL AND photo_path != ''",
        "SELECT photo_path AS p FROM assets WHERE photo_path IS NOT NULL AND photo_path != ''",
        "SELECT photo_evidence AS p FROM asset_logs WHERE photo_evidence IS NOT NULL AND photo_evidence != ''",
        "SELECT avatar_path AS p FROM users WHERE avatar_path IS NOT NULL AND avatar_path != ''"
    ];

    foreach ($queries as $sql) {
        try {
            $stmt = $pdo->query($sql);
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $rel = ltrim(str_replace('\\', '/', trim((string)($row['p'] ?? ''))), '/');
                    if ($rel !== '') {
                        $referenced[$rel] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Jika salah satu tabel belum ada/gagal query, batalkan pembersihan agar aman
            return ['deleted_count' => 0, 'freed_bytes' => 0];
        }
    }

    $cutoff = time() - 86400; // Hanya bersihkan file > 24 jam
    $targetSubdirs = ['reports', 'daily', 'assets', 'avatars'];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    $scanDir = static function (string $absDir, string $relPrefix) use (&$scanDir, &$referenced, $cutoff, $allowedExts, &$deletedCount, &$freedBytes): void {
        if (!is_dir($absDir)) return;
        $items = @scandir($absDir);
        if (!$items) return;

        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '.htaccess' || $item === '.gitignore' || $item === '.gitkeep') {
                continue;
            }
            $absPath = $absDir . '/' . $item;
            $relPath = $relPrefix . '/' . $item;

            if (is_dir($absPath)) {
                $scanDir($absPath, $relPath);
            } elseif (is_file($absPath)) {
                $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                if (!in_array($ext, $allowedExts, true)) {
                    continue;
                }
                if (!isset($referenced[$relPath]) && @filemtime($absPath) < $cutoff) {
                    $sz = (int)@filesize($absPath);
                    if (@unlink($absPath)) {
                        $deletedCount++;
                        $freedBytes += $sz;
                    }
                }
            }
        }
    };

    foreach ($targetSubdirs as $sub) {
        $scanDir($uploadsRoot . '/' . $sub, 'uploads/' . $sub);
    }

    return [
        'deleted_count' => $deletedCount,
        'freed_bytes' => $freedBytes
    ];
}
