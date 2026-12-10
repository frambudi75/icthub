<?php
/**
 * User Management & Role-Based Access Control (RBAC)
 * IASS SBU ICT KNO
 * 
 * Rules:
 * - Only superadmin & admin can access this page
 * - superadmin can add any user and reset password for any user
 * - admin can add 'user' and reset password for 'user' (roles below admin)
 * - Users are automatically logged out after 12 hours of session
 */

require_once __DIR__ . '/includes/auth.php';
require_role(['superadmin', 'admin']);

$pdo = get_db_connection();
$currentUser = current_user();
$page_title = 'Manajemen Pengguna';

$successMsg = '';
$errorMsg = '';

// Handle POST actions
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_valid_csrf(false);
    $action = $_POST['action'] ?? '';

    // 1. TAMBAH PENGGUNA BARU
    if ($action === 'add') {
        $username = strtolower(trim($_POST['username'] ?? ''));
        $fullName = trim($_POST['full_name'] ?? '');
        $jabatan = trim($_POST['jabatan'] ?? 'Teknisi Jaga NOC');
        if (empty($jabatan)) $jabatan = 'Teknisi Jaga NOC';
        $password = $_POST['password'] ?? '';
        $role = $_POST['role'] ?? 'user';
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if (empty($username) || empty($fullName) || empty($password)) {
            $errorMsg = 'Semua field wajib diisi.';
        } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $username)) {
            $errorMsg = 'Username harus 3-30 karakter alfanumerik (huruf, angka, titik, strip).';
        } elseif (strlen($password) < 6) {
            $errorMsg = 'Password minimal terdiri dari 6 karakter.';
        } elseif (!can_assign_role($role)) {
            $errorMsg = 'Anda tidak memiliki wewenang untuk membuat pengguna dengan role ' . htmlspecialchars($role) . '.';
        } else {
            // Check username uniqueness
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
            $chk->execute([$username]);
            if ($chk->fetchColumn() > 0) {
                $errorMsg = 'Username "' . htmlspecialchars($username) . '" sudah digunakan. Silakan pilih username lain.';
            } else {
                $pwdHash = password_hash($password, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare("
                    INSERT INTO users (username, password_hash, full_name, jabatan, role, is_active)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$username, $pwdHash, $fullName, $jabatan, $role, $isActive]);
                $newUserId = (int)$pdo->lastInsertId();
                log_audit_event('AUTH', 'USER_CREATE', 'Tambah pengguna baru: ' . $fullName . ' (' . $jabatan . ', @' . $username . ', role: ' . $role . ')', 'user', $newUserId);
                $successMsg = 'Pengguna baru "' . htmlspecialchars($fullName) . '" (' . htmlspecialchars($role) . ') berhasil ditambahkan.';
            }
        }
    }

    // 2. RESET PASSWORD
    elseif ($action === 'reset_password') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        $newPassword = $_POST['new_password'] ?? '';

        if (empty($newPassword) || strlen($newPassword) < 6) {
            $errorMsg = 'Password baru minimal 6 karakter.';
        } else {
            $target = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $target->execute([$targetId]);
            $targetUser = $target->fetch();

            if (!$targetUser) {
                $errorMsg = 'Pengguna tidak ditemukan.';
            } elseif (!can_manage_role($targetUser['role'])) {
                $errorMsg = 'Anda tidak memiliki wewenang untuk mereset password role ' . htmlspecialchars($targetUser['role']) . '.';
            } else {
                $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                $upd = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
                $upd->execute([$newHash, $targetId]);
                log_audit_event('AUTH', 'USER_RESET_PASSWORD', 'Reset password akun pengguna: @' . $targetUser['username'], 'user', $targetId);
                $successMsg = 'Password untuk pengguna "' . htmlspecialchars($targetUser['full_name']) . '" berhasil direset!';
            }
        }
    }

    // 3. EDIT PENGGUNA
    elseif ($action === 'edit') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        $fullName = trim($_POST['full_name'] ?? '');
        $jabatan = trim($_POST['jabatan'] ?? 'Teknisi Jaga NOC');
        if (empty($jabatan)) $jabatan = 'Teknisi Jaga NOC';
        $role = $_POST['role'] ?? 'user';
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        $target = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $target->execute([$targetId]);
        $targetUser = $target->fetch();

        if (!$targetUser) {
            $errorMsg = 'Pengguna tidak ditemukan.';
        } elseif (!can_manage_role($targetUser['role'])) {
            $errorMsg = 'Anda tidak memiliki wewenang untuk mengubah akun ini.';
        } elseif (empty($fullName)) {
            $errorMsg = 'Nama lengkap tidak boleh kosong.';
        } else {
            // If admin is editing, role stays as-is unless superadmin
            if ($currentUser['role'] !== 'superadmin') {
                $role = $targetUser['role'];
            }

            // Cannot deactivate oneself
            if ($targetId === (int)$currentUser['id']) {
                $isActive = 1;
            }

            $upd = $pdo->prepare("UPDATE users SET full_name = ?, jabatan = ?, role = ?, is_active = ? WHERE id = ?");
            $upd->execute([$fullName, $jabatan, $role, $isActive, $targetId]);
            log_audit_event('AUTH', 'USER_UPDATE', 'Ubah data pengguna: ' . $fullName . ' (' . $jabatan . ', @' . $targetUser['username'] . ', role: ' . $role . ', aktif: ' . $isActive . ')', 'user', $targetId);
            $successMsg = 'Data pengguna "' . htmlspecialchars($fullName) . '" berhasil diperbarui.';
        }
    }

    // 4. HAPUS PENGGUNA
    elseif ($action === 'delete') {
        $targetId = (int)($_POST['user_id'] ?? 0);

        if ($targetId === (int)$currentUser['id']) {
            $errorMsg = 'Anda tidak dapat menghapus akun Anda sendiri.';
        } else {
            $target = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $target->execute([$targetId]);
            $targetUser = $target->fetch();

            if (!$targetUser) {
                $errorMsg = 'Pengguna tidak ditemukan.';
            } elseif (!can_manage_role($targetUser['role'])) {
                $errorMsg = 'Anda tidak memiliki wewenang untuk menghapus pengguna dengan role ' . htmlspecialchars($targetUser['role']) . '.';
            } else {
                $del = $pdo->prepare("DELETE FROM users WHERE id = ?");
                $del->execute([$targetId]);
                log_audit_event('AUTH', 'USER_DELETE', 'Hapus pengguna: ' . $targetUser['full_name'] . ' (@' . $targetUser['username'] . ')', 'user', $targetId);
                $successMsg = 'Pengguna "' . htmlspecialchars($targetUser['full_name']) . '" berhasil dihapus.';
            }
        }
    }
}

// Fetch list of all users
$stmt = $pdo->query("SELECT * FROM users ORDER BY CASE role WHEN 'superadmin' THEN 1 WHEN 'admin' THEN 2 ELSE 3 END, id ASC");
$users = $stmt->fetchAll();

// Calculate counts
$totalUsers = count($users);
$totalSuperadmin = 0;
$totalAdmin = 0;
$totalRegular = 0;

foreach ($users as $u) {
    if ($u['role'] === 'superadmin') $totalSuperadmin++;
    elseif ($u['role'] === 'admin') $totalAdmin++;
    else $totalRegular++;
}

include __DIR__ . '/includes/header.php';
?>

<style>
  .user-table-avatar {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    font-size: 0.825rem;
    letter-spacing: 0.02em;
    flex-shrink: 0;
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);
  }

  .user-table-avatar.role-superadmin {
    background: linear-gradient(135deg, #ede9fe 0%, #ddd6fe 100%);
    color: #6d28d9;
    border: 1px solid #c4b5fd;
  }
  [data-theme="dark"] .user-table-avatar.role-superadmin {
    background: linear-gradient(135deg, rgba(109, 40, 217, 0.3) 0%, rgba(109, 40, 217, 0.15) 100%);
    color: #c4b5fd;
    border-color: rgba(109, 40, 217, 0.5);
  }

  .user-table-avatar.role-admin {
    background: linear-gradient(135deg, rgba(20, 184, 166, 0.18) 0%, rgba(13, 148, 136, 0.12) 100%);
    color: var(--primary);
    border: 1px solid var(--primary-border);
  }

  .user-table-avatar.role-user {
    background: linear-gradient(135deg, #e0f2fe 0%, #bae6fd 100%);
    color: #0284c7;
    border: 1px solid #7dd3fc;
  }
  [data-theme="dark"] .user-table-avatar.role-user {
    background: linear-gradient(135deg, rgba(2, 132, 199, 0.25) 0%, rgba(2, 132, 199, 0.12) 100%);
    color: #7dd3fc;
    border-color: rgba(2, 132, 199, 0.45);
  }

  .user-status-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 0.75rem;
    font-weight: 700;
    padding: 3px 10px;
    border-radius: 999px;
    letter-spacing: 0.01em;
  }

  .status-active {
    background: var(--status-ok-bg);
    color: var(--status-ok);
    border: 1px solid var(--status-ok-border);
  }

  .status-inactive {
    background: var(--status-nok-bg);
    color: var(--status-nok);
    border: 1px solid var(--status-nok-border);
  }

  .status-dot-pulse {
    position: relative;
    width: 7px;
    height: 7px;
    background: var(--status-ok);
    border-radius: 50%;
    flex-shrink: 0;
  }

  .status-dot-pulse::after {
    content: "";
    position: absolute;
    inset: -2.5px;
    border-radius: 50%;
    border: 1.5px solid var(--status-ok);
    animation: userPulse 2.2s cubic-bezier(0.25, 0.1, 0.25, 1) infinite;
  }

  @keyframes userPulse {
    0% { transform: scale(0.85); opacity: 0.9; }
    60% { transform: scale(1.85); opacity: 0; }
    100% { transform: scale(0.85); opacity: 0; }
  }

  .status-dot-off {
    width: 7px;
    height: 7px;
    background: var(--status-nok);
    border-radius: 50%;
    flex-shrink: 0;
  }

  .stat-card-elevated {
    padding: 1.25rem 1.35rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    border-radius: var(--radius-lg, 14px);
    transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
  }

  .stat-card-elevated:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.06);
    border-color: rgba(0, 128, 128, 0.35);
  }

  .stat-icon-wrapper {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }

  .table-action-group .btn-action-view,
  .table-action-group .btn-action-dl,
  .table-action-group .btn-action-del {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    min-height: 32px;
    padding: 0.3rem 0.65rem;
    font-size: 0.76rem;
    font-weight: 700;
    border-radius: 6px;
    transition: all 0.15s ease;
  }

  .btn-action-del {
    min-width: 32px;
  }
</style>

<main class="container" style="max-width: 1200px; margin: 1.5rem auto; padding: 0 1rem;">

  <!-- Header Banner -->
  <div class="card" style="margin-bottom: 1.5rem; background: linear-gradient(135deg, rgba(20, 184, 166, 0.08) 0%, rgba(56, 189, 248, 0.08) 100%), var(--bg-card); border-radius: var(--radius-lg, 14px);">
    <div class="card-body" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; padding: 1.5rem 1.75rem;">
      <div>
        <div style="font-size: 0.78rem; font-weight: 700; color: var(--primary); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 4px; display: flex; align-items: center; gap: 6px;">
          <?= app_icon('shield', 14) ?>
          <span>Sistem Hak Akses &amp; Keamanan</span>
        </div>
        <h2 class="page-header-title" style="font-weight: 800; color: var(--text-main); margin: 0; letter-spacing: -0.02em;">
          Manajemen Pengguna (User Management)
        </h2>
        <p style="color: var(--text-subtle); font-size: 0.88rem; margin: 4px 0 0 0;">
          Kelola akun teknisi &amp; admin, otorisasi role berjenjang, dan reset password dengan sesi aktif 12 jam.
        </p>
      </div>
      <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
        <?php if (has_role('superadmin')): ?>
          <button type="button" class="btn btn-secondary" onclick="openBroadcastModal()" style="display: inline-flex; align-items: center; gap: 7px; min-height: 44px; padding: 0.6rem 1.15rem; font-weight: 700; background: var(--bg-card); color: var(--text-main); border: 1px solid var(--border-strong);" title="Kirim Notifikasi Push ke Seluruh Akun">
            <?= app_icon('megaphone', 16, '', 'var(--primary)') ?>
            <span>Kirim Notifikasi Sistem</span>
          </button>
        <?php endif; ?>
        <button type="button" class="btn btn-primary" onclick="openAddUserModal()" style="display: inline-flex; align-items: center; gap: 7px; min-height: 44px; padding: 0.6rem 1.35rem; font-weight: 700; box-shadow: 0 4px 12px rgba(0, 128, 128, 0.25);">
          <?= app_icon('user-plus', 16) ?>
          <span>Tambah Pengguna Baru</span>
        </button>
      </div>
    </div>
  </div>

  <?php if (!empty($successMsg)): ?>
    <div style="background: var(--status-ok-bg); color: var(--status-ok); border: 1px solid var(--status-ok-border); padding: 0.85rem 1.25rem; border-radius: var(--radius-md); font-weight: 600; font-size: 0.9rem; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
      <?= app_icon('check-circle', 18) ?>
      <span><?= htmlspecialchars($successMsg) ?></span>
    </div>
  <?php endif; ?>

  <?php if (!empty($errorMsg)): ?>
    <div style="background: var(--status-nok-bg); color: var(--status-nok); border: 1px solid var(--status-nok-border); padding: 0.85rem 1.25rem; border-radius: var(--radius-md); font-weight: 600; font-size: 0.9rem; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
      <?= app_icon('alert-triangle', 18) ?>
      <span><?= htmlspecialchars($errorMsg) ?></span>
    </div>
  <?php endif; ?>

  <!-- Stat Cards -->
  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
    <!-- Stat 1: Total Pengguna -->
    <div class="card stat-card-elevated">
      <div>
        <div style="color: var(--text-subtle); font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em;">Total Pengguna</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--text-main); margin-top: 3px; line-height: 1.1;"><?= $totalUsers ?></div>
        <div style="font-size: 0.75rem; color: var(--text-subtle); margin-top: 4px;">Akun terdaftar dalam sistem</div>
      </div>
      <div class="stat-icon-wrapper" style="background: rgba(0, 128, 128, 0.12); color: var(--primary);">
        <?= app_icon('users', 24) ?>
      </div>
    </div>

    <!-- Stat 2: Super Admin -->
    <div class="card stat-card-elevated">
      <div>
        <div style="color: #6d28d9; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em;">Super Admin</div>
        <div style="font-size: 2rem; font-weight: 800; color: #6d28d9; margin-top: 3px; line-height: 1.1;"><?= $totalSuperadmin ?></div>
        <div style="font-size: 0.75rem; color: var(--text-subtle); margin-top: 4px;">Akses penuh &amp; reset semua level</div>
      </div>
      <div class="stat-icon-wrapper" style="background: #ede9fe; color: #6d28d9;">
        <?= app_icon('shield', 24) ?>
      </div>
    </div>

    <!-- Stat 3: Administrator -->
    <div class="card stat-card-elevated">
      <div>
        <div style="color: var(--primary); font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em;">Administrator</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--primary); margin-top: 3px; line-height: 1.1;"><?= $totalAdmin ?></div>
        <div style="font-size: 0.75rem; color: var(--text-subtle); margin-top: 4px;">Manajemen user biasa &amp; form</div>
      </div>
      <div class="stat-icon-wrapper" style="background: var(--primary-subtle); color: var(--primary);">
        <?= app_icon('user-check', 24) ?>
      </div>
    </div>

    <!-- Stat 4: User Biasa -->
    <div class="card stat-card-elevated">
      <div>
        <div style="color: #0284c7; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em;">User Biasa / Teknisi</div>
        <div style="font-size: 2rem; font-weight: 800; color: #0284c7; margin-top: 3px; line-height: 1.1;"><?= $totalRegular ?></div>
        <div style="font-size: 0.75rem; color: var(--text-subtle); margin-top: 4px;">Pengisi checklist &amp; logbook</div>
      </div>
      <div class="stat-icon-wrapper" style="background: #e0f2fe; color: #0284c7;">
        <?= app_icon('tool', 24) ?>
      </div>
    </div>
  </div>

  <!-- Table Container Card -->
  <div class="card">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; padding: 1.1rem 1.4rem;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="font-weight: 800; font-size: 1.05rem; color: var(--text-main);">
          Daftar Akun Pengguna
        </span>
        <span class="badge" style="background: var(--bg-alt); color: var(--text-subtle); border: 1px solid var(--border); font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 999px;">
          <?= $totalUsers ?> Akun
        </span>
      </div>
      <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
        <input type="text" id="user_search_input" class="table-search-input" placeholder="Cari nama, username..." style="min-width: 220px; min-height: 38px;">
        <select id="user_role_filter" class="filter-select" style="min-width: 150px; min-height: 38px;">
          <option value="all">Semua Role</option>
          <option value="superadmin">Super Admin</option>
          <option value="admin">Admin</option>
          <option value="user">User Biasa</option>
        </select>
      </div>
    </div>

    <div class="card-body" style="padding: 0;">
      <div class="desktop-table-container">
        <table class="checklist-table" id="users_table">
          <thead>
            <tr>
              <th style="width: 50px;">No</th>
              <th>Nama Lengkap, Jabatan &amp; Username</th>
              <th>Role / Level Akses</th>
              <th>Status</th>
              <th>Terakhir Login</th>
              <th style="text-align: right; width: 230px;">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($users as $idx => $u): ?>
              <?php 
                $canManage = can_manage_role($u['role']);
                $isSelf = ($u['id'] == $currentUser['id']);
                $roleLabel = ($u['role'] === 'superadmin') ? 'Super Admin' : (($u['role'] === 'admin') ? 'Admin' : 'User Biasa');
                $roleClass = 'role-' . $u['role'];
                $lastLoginFormatted = $u['last_login'] ? date('d/m/Y H:i', strtotime($u['last_login'])) : 'Belum pernah';
                $searchMeta = strtolower($u['full_name'] . ' ' . $u['username'] . ' ' . ($u['jabatan'] ?? '') . ' ' . $u['role']);
                $initials = strtoupper(substr(trim($u['full_name'] ?: $u['username']), 0, 2));
                $uAvatarPath = $u['avatar_path'] ?? '';
                $uHasAvatar = !empty($uAvatarPath) && file_exists(__DIR__ . '/' . $uAvatarPath);
                $uAvatarUrl = $uHasAvatar ? (htmlspecialchars($uAvatarPath) . '?v=' . @filemtime(__DIR__ . '/' . $uAvatarPath)) : '';
              ?>
              <tr class="user-row" data-search="<?= htmlspecialchars($searchMeta) ?>" data-role="<?= htmlspecialchars($u['role']) ?>">
                <td style="font-weight: 700; color: var(--text-subtle); width: 45px; text-align: center;"><?= $idx + 1 ?></td>
                <td>
                  <div style="display: flex; align-items: center; gap: 12px;">
                    <div class="user-table-avatar <?= $roleClass ?>" style="overflow: hidden;" title="Role: <?= $roleLabel ?>">
                      <?php if ($uHasAvatar): ?>
                        <img src="<?= $uAvatarUrl ?>" alt="Avatar" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                      <?php else: ?>
                        <?= htmlspecialchars($initials) ?>
                      <?php endif; ?>
                    </div>
                    <div>
                      <div style="display: flex; align-items: center; gap: 6px;">
                        <strong style="color: var(--text-main); font-size: 0.95rem;">
                          <?= htmlspecialchars($u['full_name']) ?>
                        </strong>
                        <?php if ($isSelf): ?>
                          <span style="font-size: 0.7rem; background: var(--bg-alt); color: var(--text-subtle); padding: 2px 6px; border-radius: 4px; border: 1px solid var(--border); font-weight: 600;">(Anda)</span>
                        <?php endif; ?>
                      </div>
                      <div style="display: flex; align-items: center; gap: 8px; margin-top: 2px;">
                        <span style="font-size: 0.78rem; color: #0284c7; font-weight: 600;">
                          <?= htmlspecialchars($u['jabatan'] ?: 'Teknisi Jaga NOC') ?>
                        </span>
                        <span style="color: var(--border); font-size: 0.75rem;">&bull;</span>
                        <span style="font-size: 0.78rem; color: var(--text-subtle); font-family: monospace;">
                          @<?= htmlspecialchars($u['username']) ?>
                        </span>
                      </div>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="user-role-pill <?= $roleClass ?>"><?= $roleLabel ?></span>
                </td>
                <td>
                  <?php if (!empty($u['is_active'])): ?>
                    <span class="user-status-pill status-active">
                      <span class="status-dot-pulse"></span>
                      <span>Aktif</span>
                    </span>
                  <?php else: ?>
                    <span class="user-status-pill status-inactive">
                      <span class="status-dot-off"></span>
                      <span>Non-Aktif</span>
                    </span>
                  <?php endif; ?>
                </td>
                <td>
                  <div style="display: flex; align-items: center; gap: 6px; font-size: 0.825rem; color: var(--text-subtle);">
                    <?= app_icon('clock', 13) ?>
                    <span><?= $lastLoginFormatted ?></span>
                  </div>
                </td>
                <td style="text-align: right;">
                  <?php if ($canManage): ?>
                    <div class="table-action-group">
                      <button type="button" class="btn-action-view" title="Reset Password" onclick='openResetModal(<?= json_encode($u) ?>)'>
                        <?= app_icon('key', 13) ?>
                        <span>Reset</span>
                      </button>
                      <button type="button" class="btn-action-dl" title="Edit Pengguna" onclick='openEditModal(<?= json_encode($u) ?>)'>
                        <?= app_icon('edit', 13) ?>
                        <span>Edit</span>
                      </button>
                      <?php if (!$isSelf): ?>
                        <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Apakah Anda yakin ingin menghapus pengguna <?= htmlspecialchars($u['full_name']) ?>?');">
                          <input type="hidden" name="action" value="delete">
                          <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                          <button type="submit" class="btn-action-del" title="Hapus Pengguna">
                            <?= app_icon('trash-2', 13) ?>
                          </button>
                        </form>
                      <?php endif; ?>
                    </div>
                  <?php else: ?>
                    <span style="font-size: 0.75rem; color: var(--text-subtle); font-style: italic;">Wewenang Superadmin</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- Mobile Cards Container for Screens <= 768px -->
      <div class="mobile-cards-container" id="users_mobile_cards">
        <?php foreach ($users as $idx => $u): ?>
          <?php 
            $canManage = can_manage_role($u['role']);
            $isSelf = ($u['id'] == $currentUser['id']);
            $roleLabel = ($u['role'] === 'superadmin') ? 'Super Admin' : (($u['role'] === 'admin') ? 'Admin' : 'User Biasa');
            $roleClass = 'role-' . $u['role'];
            $lastLoginFormatted = $u['last_login'] ? date('d/m/Y H:i', strtotime($u['last_login'])) : 'Belum pernah login';
            $searchMeta = strtolower($u['full_name'] . ' ' . $u['username'] . ' ' . ($u['jabatan'] ?? '') . ' ' . $u['role']);
            $initials = strtoupper(substr(trim($u['full_name'] ?: $u['username']), 0, 2));
            $uAvatarPath = $u['avatar_path'] ?? '';
            $uHasAvatar = !empty($uAvatarPath) && file_exists(__DIR__ . '/' . $uAvatarPath);
            $uAvatarUrl = $uHasAvatar ? (htmlspecialchars($uAvatarPath) . '?v=' . @filemtime(__DIR__ . '/' . $uAvatarPath)) : '';
          ?>
          <div class="mobile-user-card user-row" data-search="<?= htmlspecialchars($searchMeta) ?>" data-role="<?= htmlspecialchars($u['role']) ?>">
            <div class="mobile-user-card-header">
              <div class="mobile-user-info">
                <div class="mobile-user-avatar <?= $roleClass ?>" style="overflow: hidden;">
                  <?php if ($uHasAvatar): ?>
                    <img src="<?= $uAvatarUrl ?>" alt="Avatar" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                  <?php else: ?>
                    <?= htmlspecialchars($initials) ?>
                  <?php endif; ?>
                </div>
                <div>
                  <div style="font-weight: 800; font-size: 0.95rem; color: var(--text-main); display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                    <span><?= htmlspecialchars($u['full_name']) ?></span>
                    <?php if ($isSelf): ?>
                      <span style="font-size: 0.7rem; background: var(--bg-alt); color: var(--text-subtle); padding: 2px 6px; border-radius: 4px;">(Anda)</span>
                    <?php endif; ?>
                  </div>
                  <div style="font-size: 0.76rem; color: #0284c7; font-weight: 600; margin-top: 1px;">
                    <?= htmlspecialchars($u['jabatan'] ?: 'Teknisi Jaga NOC') ?>
                  </div>
                  <div style="font-size: 0.8rem; color: var(--text-subtle); margin-top: 2px;">
                    @<?= htmlspecialchars($u['username']) ?>
                  </div>
                </div>
              </div>
              <div style="text-align: right;">
                <span class="user-role-pill <?= $roleClass ?>" style="font-size: 0.72rem;"><?= $roleLabel ?></span>
              </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.78rem; padding: 0.4rem 0.6rem; background: var(--bg-alt); border-radius: var(--radius-sm);">
              <div>
                <span style="color: var(--text-subtle);">Status: </span>
                <?php if (!empty($u['is_active'])): ?>
                  <span style="font-weight: 700; color: var(--status-ok);">Aktif</span>
                <?php else: ?>
                  <span style="font-weight: 700; color: var(--status-nok);">Non-Aktif</span>
                <?php endif; ?>
              </div>
              <div style="color: var(--text-subtle); font-size: 0.74rem;">
                Login: <?= $lastLoginFormatted ?>
              </div>
            </div>

            <?php if ($canManage): ?>
              <div class="mobile-user-card-actions">
                <button type="button" class="btn btn-sm btn-secondary" onclick='openResetModal(<?= json_encode($u) ?>)' style="flex: 1; min-height: 40px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                  <?= app_icon('key', 14) ?> <span>Reset Pwd</span>
                </button>
                <button type="button" class="btn btn-sm btn-primary-soft" onclick='openEditModal(<?= json_encode($u) ?>)' style="flex: 1; min-height: 40px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                  <?= app_icon('edit', 14) ?> <span>Edit</span>
                </button>
                <?php if (!$isSelf): ?>
                  <form method="POST" action="" style="display: contents;" onsubmit="return confirm('Apakah Anda yakin ingin menghapus pengguna <?= htmlspecialchars($u['full_name']) ?>?');">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger" style="min-width: 44px; min-height: 40px; display: inline-flex; align-items: center; justify-content: center;" title="Hapus Pengguna">
                      <?= app_icon('trash-2', 15) ?>
                    </button>
                  </form>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <div style="font-size: 0.74rem; color: var(--text-subtle); font-style: italic; text-align: center; padding-top: 0.25rem;">
                Hanya dapat dikelola oleh Superadmin
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

</main>

<!-- MODAL TAMBAH PENGGUNA -->
<div id="modal_add_user" class="qr-modal-overlay" style="display: none;">
  <div class="card" style="max-width: 480px; width: 90%; margin: auto; animation: fadeIn 0.2s ease; border-radius: var(--radius-lg, 14px);">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
      <h3 style="font-size: 1.1rem; font-weight: 700; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('user-plus', 18, 'text-primary') ?>
        <span>Tambah Pengguna Baru</span>
      </h3>
      <button type="button" onclick="closeAddUserModal()" style="background: none; border: none; font-size: 1.5rem; color: var(--text-subtle); cursor: pointer; min-width: 40px; min-height: 40px;">&times;</button>
    </div>
    <form method="POST" action="">
      <input type="hidden" name="action" value="add">
      <div class="card-body">
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Nama Lengkap *</label>
          <input type="text" name="full_name" class="form-control" required placeholder="Contoh: Budi Santoso">
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Jabatan / Posisi Resmi *</label>
          <input type="text" name="jabatan" class="form-control" required value="Teknisi Jaga NOC" placeholder="Contoh: Teknisi Jaga NOC, Supervisor NOC">
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Username (Login) *</label>
          <input type="text" name="username" class="form-control" required placeholder="Contoh: budi.s" pattern="[a-zA-Z0-9_.-]{3,30}" title="3-30 karakter alfanumerik">
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Role / Level Akses *</label>
          <select name="role" class="form-control" required>
            <?php if ($currentUser['role'] === 'superadmin'): ?>
              <option value="superadmin">Super Administrator (Akses Penuh)</option>
              <option value="admin">Administrator (Manajemen User & Form)</option>
            <?php endif; ?>
            <option value="user" selected>User Biasa / Teknisi Lapangan</option>
          </select>
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Password Sementara *</label>
          <input type="password" name="password" class="form-control" required minlength="6" placeholder="Minimal 6 karakter">
        </div>
        <div style="display: flex; align-items: center; gap: 8px; margin-top: 0.5rem;">
          <input type="checkbox" id="add_active_check" name="is_active" value="1" checked style="width: 18px; height: 18px; accent-color: var(--primary);">
          <label for="add_active_check" style="font-size: 0.85rem; font-weight: 600; color: var(--text-main); cursor: pointer; margin: 0;">Akun Langsung Aktif</label>
        </div>
      </div>
      <div class="card-header" style="display: flex; justify-content: flex-end; gap: 0.75rem; border-top: 1px solid var(--border);">
        <button type="button" class="btn btn-secondary" onclick="closeAddUserModal()">Batal</button>
        <button type="submit" class="btn btn-primary" style="font-weight: 700;">Simpan Pengguna</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL RESET PASSWORD -->
<div id="modal_reset_pwd" class="qr-modal-overlay" style="display: none;">
  <div class="card" style="max-width: 440px; width: 90%; margin: auto; animation: fadeIn 0.2s ease; border-radius: var(--radius-lg, 14px);">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
      <h3 style="font-size: 1.1rem; font-weight: 700; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('key', 18, 'text-primary') ?>
        <span>Reset Password Pengguna</span>
      </h3>
      <button type="button" onclick="closeResetModal()" style="background: none; border: none; font-size: 1.5rem; color: var(--text-subtle); cursor: pointer; min-width: 40px; min-height: 40px;">&times;</button>
    </div>
    <form method="POST" action="">
      <input type="hidden" name="action" value="reset_password">
      <input type="hidden" name="user_id" id="reset_user_id">
      <div class="card-body">
        <p style="font-size: 0.85rem; color: var(--text-subtle); margin-bottom: 1rem;">
          Mereset password untuk akun: <strong id="reset_user_name" style="color: var(--text-main);"></strong> (<span id="reset_user_role"></span>).
        </p>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Password Baru *</label>
          <input type="password" id="new_password_input" name="new_password" class="form-control" required minlength="6" placeholder="Masukkan password baru (min 6 karakter)">
        </div>
        <div style="display: flex; align-items: center; gap: 8px;">
          <input type="checkbox" id="chk_show_reset_pwd" onchange="toggleResetPwdVisibility(this)" style="width: 16px; height: 16px; accent-color: var(--primary);">
          <label for="chk_show_reset_pwd" style="font-size: 0.8rem; color: var(--text-subtle); cursor: pointer; margin: 0;">Tampilkan Password</label>
        </div>
      </div>
      <div class="card-header" style="display: flex; justify-content: flex-end; gap: 0.75rem; border-top: 1px solid var(--border);">
        <button type="button" class="btn btn-secondary" onclick="closeResetModal()">Batal</button>
        <button type="submit" class="btn btn-primary" style="font-weight: 700;">Simpan Password Baru</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL EDIT PENGGUNA -->
<div id="modal_edit_user" class="qr-modal-overlay" style="display: none;">
  <div class="card" style="max-width: 460px; width: 90%; margin: auto; animation: fadeIn 0.2s ease; border-radius: var(--radius-lg, 14px);">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center;">
      <h3 style="font-size: 1.1rem; font-weight: 700; color: var(--text-main); margin: 0; display: flex; align-items: center; gap: 8px;">
        <?= app_icon('edit', 18, 'text-primary') ?>
        <span>Edit Data Pengguna</span>
      </h3>
      <button type="button" onclick="closeEditModal()" style="background: none; border: none; font-size: 1.5rem; color: var(--text-subtle); cursor: pointer; min-width: 40px; min-height: 40px;">&times;</button>
    </div>
    <form method="POST" action="">
      <input type="hidden" name="action" value="edit">
      <input type="hidden" name="user_id" id="edit_user_id">
      <div class="card-body">
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Username (Tetap)</label>
          <input type="text" id="edit_username" class="form-control" disabled style="background: var(--bg-alt); opacity: 0.8;">
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Nama Lengkap *</label>
          <input type="text" id="edit_fullname" name="full_name" class="form-control" required>
        </div>
        <div class="form-group" style="margin-bottom: 1rem;">
          <label class="form-label">Jabatan / Posisi Resmi *</label>
          <input type="text" id="edit_jabatan" name="jabatan" class="form-control" required placeholder="Contoh: Teknisi Jaga NOC, Supervisor NOC">
        </div>
        <?php if ($currentUser['role'] === 'superadmin'): ?>
          <div class="form-group" style="margin-bottom: 1rem;">
            <label class="form-label">Role / Level Akses</label>
            <select id="edit_role" name="role" class="form-control">
              <option value="superadmin">Super Administrator</option>
              <option value="admin">Administrator</option>
              <option value="user">User Biasa</option>
            </select>
          </div>
        <?php endif; ?>
        <div style="display: flex; align-items: center; gap: 8px; margin-top: 0.5rem;">
          <input type="checkbox" id="edit_is_active" name="is_active" value="1" style="width: 18px; height: 18px; accent-color: var(--primary);">
          <label for="edit_is_active" style="font-size: 0.85rem; font-weight: 600; color: var(--text-main); cursor: pointer; margin: 0;">Status Akun Aktif</label>
        </div>
      </div>
      <div class="card-header" style="display: flex; justify-content: flex-end; gap: 0.75rem; border-top: 1px solid var(--border);">
        <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Batal</button>
        <button type="submit" class="btn btn-primary" style="font-weight: 700;">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<script>
  // Search and Role Filter Logic
  (function() {
    const searchInput = document.getElementById('user_search_input');
    const roleFilter = document.getElementById('user_role_filter');
    const rows = document.querySelectorAll('.user-row');

    function applyFilter() {
      const q = (searchInput ? searchInput.value : '').toLowerCase().trim();
      const r = (roleFilter ? roleFilter.value : 'all');

      rows.forEach(function(row) {
        const searchMeta = row.getAttribute('data-search') || '';
        const role = row.getAttribute('data-role') || '';

        const matchSearch = !q || searchMeta.includes(q);
        const matchRole = (r === 'all') || (role === r);

        row.style.display = (matchSearch && matchRole) ? '' : 'none';
      });
    }

    if (searchInput) searchInput.addEventListener('input', applyFilter);
    if (roleFilter) roleFilter.addEventListener('change', applyFilter);
  })();

  // Modal Control Functions
  function openAddUserModal() {
    document.getElementById('modal_add_user').style.display = 'flex';
  }
  function closeAddUserModal() {
    document.getElementById('modal_add_user').style.display = 'none';
  }

  function openResetModal(user) {
    document.getElementById('reset_user_id').value = user.id;
    document.getElementById('reset_user_name').innerText = user.full_name;
    document.getElementById('reset_user_role').innerText = user.role;
    document.getElementById('new_password_input').value = '';
    document.getElementById('modal_reset_pwd').style.display = 'flex';
  }
  function closeResetModal() {
    document.getElementById('modal_reset_pwd').style.display = 'none';
  }
  function toggleResetPwdVisibility(checkbox) {
    const input = document.getElementById('new_password_input');
    if (input) {
      input.type = checkbox.checked ? 'text' : 'password';
    }
  }

  function openEditModal(user) {
    document.getElementById('edit_user_id').value = user.id;
    document.getElementById('edit_username').value = user.username;
    document.getElementById('edit_fullname').value = user.full_name;
    const editJab = document.getElementById('edit_jabatan');
    if (editJab) {
      editJab.value = user.jabatan || 'Teknisi Jaga NOC';
    }
    const roleSelect = document.getElementById('edit_role');
    if (roleSelect) {
      roleSelect.value = user.role;
    }
    document.getElementById('edit_is_active').checked = (parseInt(user.is_active) === 1);
    document.getElementById('modal_edit_user').style.display = 'flex';
  }
  function closeEditModal() {
    document.getElementById('modal_edit_user').style.display = 'none';
  }
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
