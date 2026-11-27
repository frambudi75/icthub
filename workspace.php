<?php
/**
 * Ruang Kerja (Personal Workspace: Kanban & Calendar)
 * IASS SBU ICT KNO
 * 
 * 100% Private Scoped per-user workspace.
 * Features:
 * - 4-Column Drag & Drop Kanban Board (To Do, In Progress, Pending, Done)
 * - Integrated Monthly Calendar View with Indonesian National Holidays & Collective Leave (SKB 3 Menteri)
 * - Due Date Tracking, Priority Badges, and Freeform Notes
 * - Mobile Touch & Swipe Friendly
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

require_login();

$page_title = 'Ruang Kerja';
$currentUser = current_user();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid workspace-container" style="max-width: 1400px; margin: 0 auto; padding: 1.25rem 1rem;">
  
  <!-- 1. Header Toolbar & View Switcher -->
  <div class="workspace-header-bar">
    <div class="workspace-title-box">
      <div class="workspace-badge-private">
        <?= app_icon('lock', 12) ?>
        <span>Private Workspace</span>
      </div>
      <h1 class="workspace-heading">
        <?= app_icon('kanban', 24, '', 'var(--primary)') ?>
        <span>Ruang Kerja Saya</span>
      </h1>
      <p class="workspace-subheading">Catatan tugas mandiri &amp; kalender agenda personal terintegrasi hari libur nasional.</p>
    </div>

    <div class="workspace-actions-box">
      <!-- View Switcher Tabs -->
      <div class="workspace-view-switch" role="tablist">
        <button type="button" class="view-switch-btn active" id="btn_switch_kanban" onclick="switchWorkspaceView('kanban')" role="tab" aria-selected="true">
          <?= app_icon('kanban', 15) ?>
          <span>Papan Kanban</span>
        </button>
        <button type="button" class="view-switch-btn" id="btn_switch_calendar" onclick="switchWorkspaceView('calendar')" role="tab" aria-selected="false">
          <?= app_icon('calendar', 15) ?>
          <span>Kalender Agenda</span>
        </button>
      </div>

      <!-- Quick Add Task Button -->
      <button type="button" class="btn btn-primary btn-add-task-main" onclick="openTaskModal(null)">
        <?= app_icon('plus', 16, '', '#ffffff') ?>
        <span>+ Tambah Task</span>
      </button>
    </div>
  </div>

  <!-- 2. Summary Mini KPI Cards -->
  <div class="workspace-summary-grid">
    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(14, 165, 233, 0.12); color: #0284c7;">
        <?= app_icon('list', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="stat_total">0</span>
        <span class="summary-mini-lbl">Total Task</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(0, 128, 128, 0.12); color: #008080;">
        <?= app_icon('zap', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="stat_in_progress">0</span>
        <span class="summary-mini-lbl">Sedang Dikerjakan</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(220, 38, 38, 0.12); color: #dc2626;">
        <?= app_icon('clock', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="stat_overdue" style="color: #dc2626;">0</span>
        <span class="summary-mini-lbl">Mendekati / Lewat Deadline</span>
      </div>
    </div>

    <div class="summary-mini-card">
      <div class="summary-mini-icon" style="background: rgba(16, 185, 129, 0.12); color: #059669;">
        <?= app_icon('check-circle', 18) ?>
      </div>
      <div class="summary-mini-info">
        <span class="summary-mini-num" id="stat_done" style="color: #059669;">0</span>
        <span class="summary-mini-lbl">Selesai</span>
      </div>
    </div>
  </div>

  <!-- 3. VIEW 1: KANBAN BOARD -->
  <div id="workspace_kanban_view" class="workspace-view-content active">
    <!-- Mobile Swipe Affordance Hint -->
    <div class="workspace-mobile-hint">
      <span class="hint-icon">↔️</span>
      <span>Geser papan ke samping untuk melihat seluruh kolom status</span>
    </div>

    <div class="kanban-board-container" id="kanban_board">
      
      <!-- Column 1: To Do -->
      <div class="kanban-column" data-status="todo">
        <div class="kanban-column-header col-hdr-todo">
          <div class="col-hdr-left">
            <span class="col-hdr-dot dot-todo"></span>
            <span class="col-hdr-title">Rencana Kerja</span>
            <span class="col-hdr-count" id="count_col_todo">0</span>
          </div>
          <button type="button" class="col-add-btn" onclick="openTaskModal(null, 'todo')" title="Tambah ke Rencana Kerja">
            <?= app_icon('plus', 14) ?>
          </button>
        </div>
        <div class="kanban-card-list" id="list_col_todo" ondragover="handleDragOver(event)" ondragenter="handleDragEnter(event)" ondragleave="handleDragLeave(event)" ondrop="handleDrop(event, 'todo')">
          <!-- Cards rendered by JS -->
        </div>
      </div>

      <!-- Column 2: In Progress -->
      <div class="kanban-column" data-status="in_progress">
        <div class="kanban-column-header col-hdr-progress">
          <div class="col-hdr-left">
            <span class="col-hdr-dot dot-progress"></span>
            <span class="col-hdr-title">Sedang Dikerjakan</span>
            <span class="col-hdr-count" id="count_col_in_progress">0</span>
          </div>
          <button type="button" class="col-add-btn" onclick="openTaskModal(null, 'in_progress')" title="Tambah ke Sedang Dikerjakan">
            <?= app_icon('plus', 14) ?>
          </button>
        </div>
        <div class="kanban-card-list" id="list_col_in_progress" ondragover="handleDragOver(event)" ondragenter="handleDragEnter(event)" ondragleave="handleDragLeave(event)" ondrop="handleDrop(event, 'in_progress')">
          <!-- Cards rendered by JS -->
        </div>
      </div>

      <!-- Column 3: Pending / Kendala -->
      <div class="kanban-column" data-status="pending">
        <div class="kanban-column-header col-hdr-pending">
          <div class="col-hdr-left">
            <span class="col-hdr-dot dot-pending"></span>
            <span class="col-hdr-title">Pending / Kendala</span>
            <span class="col-hdr-count" id="count_col_pending">0</span>
          </div>
          <button type="button" class="col-add-btn" onclick="openTaskModal(null, 'pending')" title="Tambah ke Pending">
            <?= app_icon('plus', 14) ?>
          </button>
        </div>
        <div class="kanban-card-list" id="list_col_pending" ondragover="handleDragOver(event)" ondragenter="handleDragEnter(event)" ondragleave="handleDragLeave(event)" ondrop="handleDrop(event, 'pending')">
          <!-- Cards rendered by JS -->
        </div>
      </div>

      <!-- Column 4: Selesai (Done) -->
      <div class="kanban-column" data-status="done">
        <div class="kanban-column-header col-hdr-done">
          <div class="col-hdr-left">
            <span class="col-hdr-dot dot-done"></span>
            <span class="col-hdr-title">Selesai</span>
            <span class="col-hdr-count" id="count_col_done">0</span>
          </div>
          <button type="button" class="col-add-btn" onclick="openTaskModal(null, 'done')" title="Tambah ke Selesai">
            <?= app_icon('plus', 14) ?>
          </button>
        </div>
        <div class="kanban-card-list" id="list_col_done" ondragover="handleDragOver(event)" ondragenter="handleDragEnter(event)" ondragleave="handleDragLeave(event)" ondrop="handleDrop(event, 'done')">
          <!-- Cards rendered by JS -->
        </div>
      </div>

    </div>
  </div>

  <!-- 4. VIEW 2: CALENDAR AGENDA -->
  <div id="workspace_calendar_view" class="workspace-view-content" style="display: none;">
    <div class="calendar-wrapper-card card">
      <!-- Calendar Nav Header -->
      <div class="calendar-nav-bar">
        <div class="calendar-nav-left">
          <button type="button" class="btn btn-sm btn-secondary" onclick="navCalendarMonth(-1)" title="Bulan Sebelumnya">
            &larr; Bulan Lalu
          </button>
          <button type="button" class="btn btn-sm btn-secondary" onclick="navCalendarToday()" title="Lompat ke Bulan Ini">
            Bulan Ini
          </button>
          <button type="button" class="btn btn-sm btn-secondary" onclick="navCalendarMonth(1)" title="Bulan Berikutnya">
            Bulan Depan &rarr;
          </button>
        </div>

        <div class="calendar-current-label">
          <span id="calendar_month_label">Memuat Kalender...</span>
        </div>

        <div class="calendar-nav-right">
          <button type="button" class="btn btn-sm btn-secondary btn-holidays-schedule" onclick="openHolidaysModal()" title="Lihat Daftar Lengkap Hari Libur Nasional & Cuti Bersama (SKB 3 Menteri)">
            <?= app_icon('calendar', 14) ?>
            <span>Jadwal Libur Nasional</span>
          </button>
          <button type="button" class="btn btn-sm btn-primary" onclick="openTaskModal(null, 'todo', currentCalendarMonth + '-01')">
            <?= app_icon('plus', 14) ?>
            <span>+ Task di Bulan Ini</span>
          </button>
        </div>
      </div>

      <!-- Legend Indicator -->
      <div class="calendar-legend-bar">
        <div class="legend-items-group">
          <div class="legend-item">
            <span class="legend-badge-color badge-holiday"></span>
            <span>Hari Libur Nasional</span>
          </div>
          <div class="legend-item">
            <span class="legend-badge-color badge-joint-leave"></span>
            <span>Cuti Bersama Resmi</span>
          </div>
          <div class="legend-item">
            <span class="legend-badge-color badge-personal-task"></span>
            <span>Task Agenda Pribadi</span>
          </div>
          <div class="legend-item">
            <span class="legend-badge-color badge-today-mark"></span>
            <span>Hari Ini</span>
          </div>
        </div>
        <div class="calendar-holiday-note-box" id="cal_holiday_note"></div>
      </div>

      <!-- Mobile Swipe Affordance Hint -->
      <div class="workspace-mobile-hint">
        <span class="hint-icon">↔️</span>
        <span>Geser kalender ke samping untuk melihat seluruh hari (Senin – Minggu)</span>
      </div>

      <!-- Calendar Table Grid (Scrollable Container on Mobile) -->
      <div class="calendar-grid-container">
        <div class="calendar-week-header">
          <div class="week-day-title">Senin</div>
          <div class="week-day-title">Selasa</div>
          <div class="week-day-title">Rabu</div>
          <div class="week-day-title">Kamis</div>
          <div class="week-day-title">Jumat</div>
          <div class="week-day-title week-day-weekend">Sabtu</div>
          <div class="week-day-title week-day-weekend week-day-sunday">Minggu</div>
        </div>
        <div class="calendar-days-grid" id="calendar_days_grid">
          <!-- Calendar day cells dynamically filled by JS -->
        </div>
      </div>

      <!-- Selected Date Agenda Detail Panel (Rendered on click date) -->
      <div class="calendar-selected-day-panel" id="calendar_selected_day_panel" style="display: none;">
        <!-- Filled dynamically by selectCalendarDate(dateStr) -->
      </div>
    </div>
  </div>

</div>

<!-- 5. Modal: Add / Edit Task -->
<div class="workspace-modal-backdrop" id="task_modal" style="display: none;">
  <div class="workspace-modal-dialog">
    <div class="workspace-modal-header">
      <div class="workspace-modal-title">
        <span id="task_modal_icon"><?= app_icon('edit', 18, '', 'var(--primary)') ?></span>
        <span id="task_modal_title">Tambah Task Baru</span>
      </div>
      <button type="button" class="workspace-modal-close" onclick="closeTaskModal()" title="Tutup">&times;</button>
    </div>

    <form id="task_form" onsubmit="submitTaskForm(event)">
      <input type="hidden" name="id" id="task_id" value="0">
      
      <div class="workspace-modal-body">
        <!-- Title Input -->
        <div class="form-group">
          <label class="form-label" for="task_input_title">
            Judul Task / Rencana <span style="color: #dc2626;">*</span>
          </label>
          <input type="text" class="form-control" id="task_input_title" name="title" required placeholder="Misal: Periksa kabel optik rack 4 atau susun dokumen O&M..." maxlength="255">
        </div>

        <!-- Row: Target Date & Status -->
        <div class="form-grid" style="grid-template-columns: 1fr 1fr; gap: 12px;">
          <div class="form-group">
            <label class="form-label" for="task_input_due_date">Tanggal Target / Deadline</label>
            <input type="date" class="form-control" id="task_input_due_date" name="due_date">
          </div>

          <div class="form-group">
            <label class="form-label" for="task_input_status">Status Kolom</label>
            <select class="form-control" id="task_input_status" name="status">
              <option value="todo">📝 Rencana Kerja (To Do)</option>
              <option value="in_progress">⚡ Sedang Dikerjakan</option>
              <option value="pending">⏳ Pending / Kendala</option>
              <option value="done">✅ Selesai (Done)</option>
            </select>
          </div>
        </div>

        <!-- Priority Selector -->
        <div class="form-group">
          <label class="form-label">Tingkat Prioritas</label>
          <div class="task-priority-selector">
            <label class="priority-opt">
              <input type="radio" name="priority" value="low" id="prio_low">
              <span class="priority-pill pill-low">Rendah</span>
            </label>
            <label class="priority-opt">
              <input type="radio" name="priority" value="medium" id="prio_medium" checked>
              <span class="priority-pill pill-medium">Sedang</span>
            </label>
            <label class="priority-opt">
              <input type="radio" name="priority" value="high" id="prio_high">
              <span class="priority-pill pill-high">Tinggi</span>
            </label>
            <label class="priority-opt">
              <input type="radio" name="priority" value="urgent" id="prio_urgent">
              <span class="priority-pill pill-urgent">🔥 Mendesak</span>
            </label>
          </div>
        </div>

        <!-- Freeform Notes -->
        <div class="form-group">
          <label class="form-label" for="task_input_notes">
            Catatan Bebas / Detail Keterangan (Opsional)
          </label>
          <textarea class="form-control" id="task_input_notes" name="notes" rows="4" placeholder="Tuliskan catatan bebas, checklist langkah, nomor kontak, kendala atau detail pendukung task ini..."></textarea>
        </div>
      </div>

      <div class="workspace-modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeTaskModal()">Batal</button>
        <button type="button" class="btn btn-danger" id="btn_delete_task_modal" onclick="deleteCurrentTask()" style="display: none; margin-right: auto;">
          <?= app_icon('trash', 14) ?>
          <span>Hapus Task</span>
        </button>
        <button type="submit" class="btn btn-primary" id="btn_submit_task">
          <?= app_icon('save', 15, '', '#ffffff') ?>
          <span id="btn_submit_task_text">Simpan Task</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- 6. Modal: National Holidays & Collective Leave Schedule -->
<div class="workspace-modal-backdrop" id="holidays_modal" style="display: none;">
  <div class="workspace-modal-dialog" style="max-width: 650px;">
    <div class="workspace-modal-header">
      <div class="workspace-modal-title">
        <?= app_icon('calendar', 18, '', '#ef4444') ?>
        <span>Jadwal Hari Libur Nasional &amp; Cuti Bersama</span>
      </div>
      <button type="button" class="workspace-modal-close" onclick="closeHolidaysModal()" title="Tutup">&times;</button>
    </div>

    <div class="workspace-modal-body" style="padding: 1rem 1.25rem;">
      <div class="holidays-modal-intro">
        <span>Berdasarkan keputusan resmi SKB 3 Menteri Republik Indonesia (offline-first). Klik baris jadwal mana pun untuk langsung membuka tanggal tersebut di kalender.</span>
      </div>

      <!-- Year Selector Tabs -->
      <div class="holidays-year-tabs" role="tablist">
        <button type="button" class="holiday-tab-btn" id="btn_holidays_2025" onclick="loadHolidaysForYear(2025)">2025</button>
        <button type="button" class="holiday-tab-btn active" id="btn_holidays_2026" onclick="loadHolidaysForYear(2026)">2026</button>
        <button type="button" class="holiday-tab-btn" id="btn_holidays_2027" onclick="loadHolidaysForYear(2027)">2027</button>
      </div>

      <!-- Holidays List Container -->
      <div class="holidays-list-container" id="holidays_list_container">
        <div style="text-align: center; padding: 1.5rem; color: var(--text-subtle);">Memuat jadwal libur...</div>
      </div>
    </div>

    <div class="workspace-modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeHolidaysModal()">Tutup</button>
    </div>
  </div>
</div>

<script>
// Workspace JavaScript Controller
var currentWorkspaceView = 'kanban';
var currentCalendarMonth = '<?= date('Y-m') ?>';
var activeTasksData = {};
var currentCalendarData = {};
var draggedTaskId = null;

document.addEventListener('DOMContentLoaded', function () {
  loadKanbanTasks();
});

// View Switcher
function switchWorkspaceView(view) {
  currentWorkspaceView = view;
  var btnKanban = document.getElementById('btn_switch_kanban');
  var btnCalendar = document.getElementById('btn_switch_calendar');
  var viewKanban = document.getElementById('workspace_kanban_view');
  var viewCalendar = document.getElementById('workspace_calendar_view');

  if (view === 'calendar') {
    btnKanban.classList.remove('active');
    btnKanban.setAttribute('aria-selected', 'false');
    btnCalendar.classList.add('active');
    btnCalendar.setAttribute('aria-selected', 'true');

    viewKanban.style.display = 'none';
    viewCalendar.style.display = 'block';
    loadCalendarMonth(currentCalendarMonth);
  } else {
    btnCalendar.classList.remove('active');
    btnCalendar.setAttribute('aria-selected', 'false');
    btnKanban.classList.add('active');
    btnKanban.setAttribute('aria-selected', 'true');

    viewCalendar.style.display = 'none';
    viewKanban.style.display = 'block';
    loadKanbanTasks();
  }
}

// 1. KANBAN CONTROLLER
function loadKanbanTasks() {
  fetch('api/tasks.php?action=list&t=' + Date.now())
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data || !data.success) return;
      activeTasksData = data.tasks || {};
      
      // Update Summary stats
      if (data.stats) {
        document.getElementById('stat_total').textContent = data.stats.total || 0;
        document.getElementById('stat_in_progress').textContent = data.stats.in_progress || 0;
        document.getElementById('stat_overdue').textContent = (data.stats.overdue || 0) + (data.stats.due_today || 0);
        document.getElementById('stat_done').textContent = data.stats.done || 0;
      }

      renderKanbanColumns(activeTasksData);
    })
    .catch(function(err) {
      console.error('Failed to load kanban tasks:', err);
    });
}

function renderKanbanColumns(tasksByStatus) {
  var statuses = ['todo', 'in_progress', 'pending', 'done'];
  
  statuses.forEach(function(status) {
    var container = document.getElementById('list_col_' + status);
    var countEl = document.getElementById('count_col_' + status);
    var items = tasksByStatus[status] || [];

    if (countEl) countEl.textContent = items.length;
    if (!container) return;

    if (items.length === 0) {
      container.innerHTML = '<div class="kanban-empty-state"><div style="font-size: 1.5rem; opacity: 0.4;">📭</div><div>Belum ada task di kolom ini</div></div>';
      return;
    }

    var html = '';
    items.forEach(function(t) {
      html += renderCardHtml(t);
    });
    container.innerHTML = html;
  });
}

function renderCardHtml(task) {
  var isDone = (task.status === 'done');
  var priorityPill = '';
  switch(task.priority) {
    case 'urgent':
      priorityPill = '<span class="task-card-pill pill-urgent">🔥 Mendesak</span>';
      break;
    case 'high':
      priorityPill = '<span class="task-card-pill pill-high">Tinggi</span>';
      break;
    case 'low':
      priorityPill = '<span class="task-card-pill pill-low">Rendah</span>';
      break;
    default:
      priorityPill = '<span class="task-card-pill pill-medium">Sedang</span>';
  }

  var duePill = '';
  if (task.due_date) {
    if (task.status === 'done') {
      duePill = '<span class="task-due-badge due-done">📅 ' + escapeHtml(task.due_date) + '</span>';
    } else if (task.is_overdue) {
      duePill = '<span class="task-due-badge due-overdue">⚠️ Lewat: ' + escapeHtml(task.due_date) + '</span>';
    } else if (task.is_due_today) {
      duePill = '<span class="task-due-badge due-today">⏰ Hari Ini!</span>';
    } else {
      duePill = '<span class="task-due-badge due-normal">📅 ' + escapeHtml(task.due_date) + '</span>';
    }
  }

  var notesHtml = '';
  if (task.notes && task.notes.trim()) {
    notesHtml = '<div class="task-card-notes">' + escapeHtml(task.notes) + '</div>';
  }

  var quickMoveHtml = '';
  if (task.status !== 'todo') {
    quickMoveHtml += '<button type="button" class="btn-card-quick-move" onclick="moveTaskDirect(' + task.id + ', \'todo\')" title="Pindah ke To Do">&larr; Todo</button>';
  }
  if (task.status !== 'in_progress') {
    quickMoveHtml += '<button type="button" class="btn-card-quick-move" onclick="moveTaskDirect(' + task.id + ', \'in_progress\')" title="Pindah ke In Progress">⚡ Progress</button>';
  }
  if (task.status !== 'pending') {
    quickMoveHtml += '<button type="button" class="btn-card-quick-move" onclick="moveTaskDirect(' + task.id + ', \'pending\')" title="Pindah ke Pending">⏳ Pending</button>';
  }
  if (task.status !== 'done') {
    quickMoveHtml += '<button type="button" class="btn-card-quick-move btn-move-done" onclick="moveTaskDirect(' + task.id + ', \'done\')" title="Tandai Selesai">✅ Selesai</button>';
  }

  return (
    '<div class="kanban-card kanban-card-' + (task.status || 'todo') + (isDone ? ' kanban-card-done' : '') + '" id="task_card_' + task.id + '" draggable="true" ondragstart="handleDragStart(event, ' + task.id + ')">' +
      '<div class="task-card-top">' +
        '<div style="display:flex; align-items:center; gap:6px;">' +
          '<label class="custom-task-checkbox" onclick="event.stopPropagation();" title="' + (isDone ? 'Tandai belum selesai' : 'Tandai selesai') + '">' +
            '<input type="checkbox" ' + (isDone ? 'checked' : '') + ' onchange="toggleTaskDoneDirect(' + task.id + ', \'' + (task.status || 'todo') + '\', event)">' +
            '<span class="checkbox-checkmark"></span>' +
          '</label>' +
          priorityPill +
        '</div>' +
        duePill +
      '</div>' +
      '<div class="task-card-title ' + (isDone ? 'done-line' : '') + '" onclick="editTaskFromCard(' + task.id + ')">' + escapeHtml(task.title) + '</div>' +
      notesHtml +
      '<div class="task-card-footer">' +
        '<div class="task-card-moves">' + quickMoveHtml + '</div>' +
        '<div class="task-card-actions">' +
          '<button type="button" class="card-btn-action" onclick="editTaskFromCard(' + task.id + ')" title="Edit Task">' +
            '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>' +
          '</button>' +
          '<button type="button" class="card-btn-action btn-del" onclick="deleteTaskDirect(' + task.id + ')" title="Hapus Task">' +
            '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"></path></svg>' +
          '</button>' +
        '</div>' +
      '</div>' +
    '</div>'
  );
}

// Drag & Drop Handlers
function handleDragStart(e, taskId) {
  draggedTaskId = taskId;
  e.dataTransfer.setData('text/plain', taskId);
  e.dataTransfer.effectAllowed = 'move';
  var card = document.getElementById('task_card_' + taskId);
  if (card) {
    card.classList.add('is-dragging');
  }
}

function handleDragOver(e) {
  e.preventDefault();
  e.dataTransfer.dropEffect = 'move';
}

function handleDragEnter(e) {
  e.preventDefault();
  var col = e.currentTarget;
  if (col) col.classList.add('is-drag-over');
}

function handleDragLeave(e) {
  var col = e.currentTarget;
  if (col && !col.contains(e.relatedTarget)) {
    col.classList.remove('is-drag-over');
  }
}

function handleDrop(e, newStatus) {
  e.preventDefault();
  var col = e.currentTarget;
  if (col) col.classList.remove('is-drag-over');

  var taskId = draggedTaskId || e.dataTransfer.getData('text/plain');
  draggedTaskId = null;
  
  var cards = document.querySelectorAll('.kanban-card.is-dragging');
  cards.forEach(function(c) { c.classList.remove('is-dragging'); });

  var allCols = document.querySelectorAll('.kanban-card-list');
  allCols.forEach(function(c) { c.classList.remove('is-drag-over'); });

  if (!taskId) return;
  moveTaskDirect(taskId, newStatus);
}

function toggleTaskDoneDirect(taskId, currentStatus, e) {
  if (e) e.stopPropagation();
  var newStatus = (currentStatus === 'done') ? 'todo' : 'done';
  moveTaskDirect(taskId, newStatus);
}

function moveTaskDirect(taskId, newStatus) {
  var fd = new FormData();
  fd.append('action', 'move');
  fd.append('id', taskId);
  fd.append('status', newStatus);

  fetch('api/tasks.php', {
    method: 'POST',
    body: fd
  })
  .then(function(res) { return res.json(); })
  .then(function(data) {
    if (data && data.success) {
      if (currentWorkspaceView === 'calendar') {
        loadCalendarMonth(currentCalendarMonth);
      } else {
        loadKanbanTasks();
      }
    } else {
      alert(data.message || 'Gagal memindahkan task.');
    }
  })
  .catch(function(err) {
    console.error('Error moving task:', err);
  });
}

// 2. CALENDAR CONTROLLER
function navCalendarMonth(delta) {
  var parts = currentCalendarMonth.split('-');
  var y = parseInt(parts[0], 10);
  var m = parseInt(parts[1], 10) + delta;

  if (m > 12) {
    y += 1;
    m = 1;
  } else if (m < 1) {
    y -= 1;
    m = 12;
  }

  var newMonthStr = y + '-' + (m < 10 ? '0' + m : m);
  loadCalendarMonth(newMonthStr);
}

function navCalendarToday() {
  var now = new Date();
  var y = now.getFullYear();
  var m = now.getMonth() + 1;
  var str = y + '-' + (m < 10 ? '0' + m : m);
  loadCalendarMonth(str);
}

function loadCalendarMonth(monthStr) {
  currentCalendarMonth = monthStr;
  var labelEl = document.getElementById('calendar_month_label');
  
  var dateObj = new Date(monthStr + '-01T00:00:00');
  var monthNames = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  if (labelEl) {
    labelEl.textContent = monthNames[dateObj.getMonth()] + ' ' + dateObj.getFullYear();
  }

  fetch('api/tasks.php?action=calendar&month=' + monthStr + '&t=' + Date.now())
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data || !data.success) return;
      currentCalendarData = data;

      var noteEl = document.getElementById('cal_holiday_note');
      if (noteEl) {
        var hKeys = Object.keys(data.holidays || {});
        if (hKeys.length > 0) {
          noteEl.innerHTML = '<span class="cal-note-red">🔴 <strong>' + hKeys.length + ' Hari Libur / Cuti Bersama</strong> di bulan ini</span>';
        } else {
          noteEl.innerHTML = '<span class="cal-note-muted">ℹ️ Tidak ada hari libur nasional di bulan ini. <a href="javascript:void(0)" onclick="openHolidaysModal()" style="color:var(--primary); font-weight:700; text-decoration:underline;">Lihat Jadwal Libur &rarr;</a></span>';
        }
      }

      renderCalendarGrid(monthStr, data.holidays || {}, data.tasks || {});
    })
    .catch(function(err) {
      console.error('Error loading calendar:', err);
    });
}

function renderCalendarGrid(monthStr, holidays, tasks) {
  var grid = document.getElementById('calendar_days_grid');
  if (!grid) return;

  grid.classList.remove('cal-grid-enter');
  void grid.offsetWidth; // trigger reflow for smooth animation
  grid.classList.add('cal-grid-enter');

  var parts = monthStr.split('-');
  var year = parseInt(parts[0], 10);
  var month = parseInt(parts[1], 10); // 1-based

  var firstDayIndex = new Date(year, month - 1, 1).getDay(); // 0 is Sun, 1 is Mon
  var daysInMonth = new Date(year, month, 0).getDate();
  var daysInPrevMonth = new Date(year, month - 1, 0).getDate();

  // Convert Sunday-first to Monday-first (0 = Monday, 6 = Sunday)
  var shiftStart = (firstDayIndex === 0) ? 6 : (firstDayIndex - 1);

  var now = new Date();
  var todayStr = now.getFullYear() + '-' + 
                 ((now.getMonth() + 1) < 10 ? '0' + (now.getMonth() + 1) : (now.getMonth() + 1)) + '-' +
                 (now.getDate() < 10 ? '0' + now.getDate() : now.getDate());

  var html = '';

  // Prev month filler cells
  for (var i = 0; i < shiftStart; i++) {
    var pDay = daysInPrevMonth - shiftStart + 1 + i;
    html += '<div class="calendar-day-cell is-other-month"><span class="day-num-ghost">' + pDay + '</span></div>';
  }

  // Active month cells
  for (var d = 1; d <= daysInMonth; d++) {
    var dStr = year + '-' + (month < 10 ? '0' + month : month) + '-' + (d < 10 ? '0' + d : d);
    var isToday = (dStr === todayStr);

    var dayHolidays = holidays[dStr] || [];
    var dayTasks = tasks[dStr] || [];

    var cellClasses = ['calendar-day-cell'];
    if (isToday) cellClasses.push('is-today');

    var hasNationalHoliday = false;
    var hasJointLeave = false;
    dayHolidays.forEach(function(h) {
      if (h.is_joint_leave) hasJointLeave = true;
      else hasNationalHoliday = true;
    });

    if (hasNationalHoliday) cellClasses.push('is-national-holiday');
    else if (hasJointLeave) cellClasses.push('is-joint-leave');

    // Day of week (0 = Monday, 6 = Sunday)
    var currentDayOfWeek = (shiftStart + d - 1) % 7;
    if (currentDayOfWeek === 6) {
      cellClasses.push('is-sunday');
    }

    var holidayBadgesHtml = '';
    dayHolidays.forEach(function(h) {
      var badgeCls = h.is_joint_leave ? 'cal-badge-joint-leave' : 'cal-badge-holiday';
      var icon = h.is_joint_leave ? '🏖️ ' : '🔴 ';
      holidayBadgesHtml += '<div class="cal-holiday-tag ' + badgeCls + '" title="' + escapeHtml(h.name) + '">' + icon + escapeHtml(h.name) + '</div>';
    });

    var taskBadgesHtml = '';
    dayTasks.forEach(function(t) {
      var isDone = (t.status === 'done');
      var doneCls = isDone ? 'cal-task-done' : '';
      var prioClass = 'prio-' + (t.priority || 'medium');
      var prioIcon = (t.priority === 'urgent') ? '🔥 ' : '';
      var checkIcon = isDone ? '✓ ' : '';
      taskBadgesHtml += 
        '<div class="cal-task-pill ' + doneCls + ' ' + prioClass + '" onclick="editTaskById(' + t.id + ', event)" title="' + (isDone ? '[Selesai] ' : '') + escapeHtml(t.title) + '">' +
          '<span class="cal-task-pill-dot"></span>' +
          '<span class="cal-task-pill-text">' + prioIcon + checkIcon + escapeHtml(t.title) + '</span>' +
        '</div>';
    });

    html += 
      '<div class="' + cellClasses.join(' ') + '" id="cal_cell_' + dStr + '" data-date="' + dStr + '" onclick="selectCalendarDate(\'' + dStr + '\', true)">' +
        '<div class="cal-day-header">' +
          '<span class="cal-day-number ' + (isToday ? 'today-pill' : '') + '">' + d + '</span>' +
          '<button type="button" class="cal-day-add-btn" title="Tambah task pada tanggal ini" onclick="event.stopPropagation(); openTaskModal(null, \'todo\', \'' + dStr + '\')">+</button>' +
        '</div>' +
        '<div class="cal-day-body">' +
          holidayBadgesHtml +
          taskBadgesHtml +
        '</div>' +
      '</div>';
  }

  // Next month filler cells to complete the 7-column grid
  var totalCells = shiftStart + daysInMonth;
  var trailingCells = (7 - (totalCells % 7)) % 7;
  for (var k = 1; k <= trailingCells; k++) {
    html += '<div class="calendar-day-cell is-other-month"><span class="day-num-ghost">' + k + '</span></div>';
  }

  grid.innerHTML = html;

  // Auto-select date: previously selected date, or today if in current month, or 1st day of month
  var targetDate = selectedCalendarDate;
  if (!targetDate || targetDate.indexOf(monthStr) !== 0) {
    if (todayStr.indexOf(monthStr) === 0) {
      targetDate = todayStr;
    } else {
      targetDate = monthStr + '-01';
    }
  }
  selectCalendarDate(targetDate);
}

function formatIndonesianFullDate(dateStr) {
  if (!dateStr) return '';
  var parts = dateStr.split('-');
  var y = parseInt(parts[0], 10);
  var m = parseInt(parts[1], 10) - 1;
  var d = parseInt(parts[2], 10);
  var dt = new Date(y, m, d);
  var days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
  var months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
  return days[dt.getDay()] + ', ' + d + ' ' + months[m] + ' ' + y;
}

function selectCalendarDate(dateStr, shouldScrollMobile) {
  selectedCalendarDate = dateStr;

  // Highlight active cell visually
  var allCells = document.querySelectorAll('.calendar-day-cell');
  allCells.forEach(function(c) { c.classList.remove('is-selected'); });
  var activeCell = document.getElementById('cal_cell_' + dateStr);
  if (activeCell) activeCell.classList.add('is-selected');

  var panel = document.getElementById('calendar_selected_day_panel');
  if (!panel) return;

  var holidays = (currentCalendarData && currentCalendarData.holidays && currentCalendarData.holidays[dateStr]) || [];
  var tasks = (currentCalendarData && currentCalendarData.tasks && currentCalendarData.tasks[dateStr]) || [];

  var now = new Date();
  var todayStr = now.getFullYear() + '-' + 
                 ((now.getMonth() + 1) < 10 ? '0' + (now.getMonth() + 1) : (now.getMonth() + 1)) + '-' +
                 (now.getDate() < 10 ? '0' + now.getDate() : now.getDate());
  var isToday = (dateStr === todayStr);
  var formattedDate = formatIndonesianFullDate(dateStr);

  // Holiday banners
  var holidayBannersHtml = '';
  holidays.forEach(function(h) {
    var icon = h.is_joint_leave ? '🏖️ Cuti Bersama: ' : '🔴 Hari Libur Nasional: ';
    var cls = h.is_joint_leave ? 'is-leave' : 'is-holiday';
    holidayBannersHtml += 
      '<div class="selected-day-holiday-banner ' + cls + '">' +
        '<span>' + icon + '<strong>' + escapeHtml(h.name) + '</strong></span>' +
      '</div>';
  });

  // Task list
  var tasksHtml = '';
  if (tasks.length === 0) {
    tasksHtml = 
      '<div class="selected-day-empty-tasks">' +
        '<div style="font-size: 1.6rem; opacity: 0.4;">📋</div>' +
        '<div style="font-weight: 700; color: var(--text-main);">Tidak ada agenda task pada tanggal ini</div>' +
        '<div style="font-size: 0.78rem; color: var(--text-subtle);">Gunakan tombol "+ Tambah Task" untuk membuat catatan rencana kerja pada tanggal ini.</div>' +
      '</div>';
  } else {
    tasksHtml = '<div class="selected-day-task-list">';
    tasks.forEach(function(t) {
      var prioPill = '';
      if (t.priority === 'urgent') prioPill = '<span class="task-card-pill pill-urgent">🔥 Mendesak</span>';
      else if (t.priority === 'high') prioPill = '<span class="task-card-pill pill-high">Tinggi</span>';
      else if (t.priority === 'low') prioPill = '<span class="task-card-pill pill-low">Rendah</span>';
      else prioPill = '<span class="task-card-pill pill-medium">Sedang</span>';

      var statusText = 'Rencana Kerja';
      var statusColor = '#0284c7';
      if (t.status === 'in_progress') { statusText = 'Sedang Dikerjakan'; statusColor = '#008080'; }
      else if (t.status === 'pending') { statusText = 'Pending / Kendala'; statusColor = '#f59e0b'; }
      else if (t.status === 'done') { statusText = 'Selesai'; statusColor = '#10b981'; }

      var isDone = (t.status === 'done');
      var notesHtml = (t.notes && t.notes.trim()) ? '<div class="selected-task-notes">' + escapeHtml(t.notes) + '</div>' : '';

      tasksHtml += 
        '<div class="selected-day-task-card ' + (isDone ? 'is-task-done' : '') + '">' +
          '<label class="custom-task-checkbox" onclick="event.stopPropagation();" title="' + (isDone ? 'Tandai belum selesai' : 'Tandai selesai') + '">' +
            '<input type="checkbox" ' + (isDone ? 'checked' : '') + ' onchange="toggleTaskDoneDirect(' + t.id + ', \'' + (t.status || 'todo') + '\', event)">' +
            '<span class="checkbox-checkmark"></span>' +
          '</label>' +
          '<div class="selected-task-left">' +
            '<div class="selected-task-badges">' +
              '<span class="task-status-badge" style="background: ' + statusColor + '18; color: ' + statusColor + '; border: 1px solid ' + statusColor + '40;">' + statusText + '</span>' +
              prioPill +
            '</div>' +
            '<div class="selected-task-title ' + (isDone ? 'done-line' : '') + '">' + escapeHtml(t.title) + '</div>' +
            notesHtml +
          '</div>' +
          '<div class="selected-task-right">' +
            '<button type="button" class="btn btn-sm btn-secondary" onclick="editTaskById(' + t.id + ', event)" title="Edit Task">' +
              '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg> <span>Edit</span>' +
            '</button>' +
            '<button type="button" class="btn btn-sm btn-danger" onclick="deleteTaskDirect(' + t.id + ')" title="Hapus Task">' +
              '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"></path></svg>' +
            '</button>' +
          '</div>' +
        '</div>';
    });
    tasksHtml += '</div>';
  }

  panel.innerHTML = 
    '<div class="selected-day-header">' +
      '<div class="selected-day-title-box">' +
        '<span style="font-size: 1.4rem;">📅</span>' +
        '<div>' +
          '<div class="selected-day-date">' + formattedDate + '</div>' +
          '<div style="font-size: 0.74rem; color: var(--text-subtle);">' + (isToday ? '<strong style="color: var(--primary);">Hari Ini</strong> &bull; ' : '') + tasks.length + ' task terjadwal</div>' +
        '</div>' +
      '</div>' +
      '<button type="button" class="btn btn-sm btn-primary" onclick="openTaskModal(null, \'todo\', \'' + dateStr + '\')">' +
        '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg> ' +
        '<span>+ Tambah Task di Tanggal Ini</span>' +
      '</button>' +
    '</div>' +
    holidayBannersHtml +
    tasksHtml;

  panel.style.display = 'flex';

  // Smooth scroll to selected day panel on mobile when user taps a date
  if (shouldScrollMobile && window.innerWidth <= 768) {
    setTimeout(function() {
      panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }, 60);
  }
}

// 2.5 HOLIDAYS MODAL CONTROLLER
var activeHolidaysYear = 2026;

function openHolidaysModal(targetYear) {
  var y = targetYear || parseInt(currentCalendarMonth.split('-')[0], 10) || 2026;
  if (y < 2025 || y > 2027) y = 2026;
  document.getElementById('holidays_modal').style.display = 'flex';
  loadHolidaysForYear(y);
}

function closeHolidaysModal() {
  document.getElementById('holidays_modal').style.display = 'none';
}

function loadHolidaysForYear(year) {
  activeHolidaysYear = year;
  [2025, 2026, 2027].forEach(function(y) {
    var btn = document.getElementById('btn_holidays_' + y);
    if (btn) {
      if (y === year) btn.classList.add('active');
      else btn.classList.remove('active');
    }
  });

  var container = document.getElementById('holidays_list_container');
  if (!container) return;
  container.innerHTML = '<div style="text-align: center; padding: 1.5rem; color: var(--text-subtle);">Memuat jadwal libur ' + year + '...</div>';

  fetch('api/tasks.php?action=holidays&year=' + year + '&t=' + Date.now())
    .then(function(res) { return res.json(); })
    .then(function(data) {
      if (!data || !data.success || !data.holidays || data.holidays.length === 0) {
        container.innerHTML = '<div style="text-align:center; padding: 1.5rem; color: var(--text-subtle);">Belum ada jadwal libur terdaftar untuk tahun ini.</div>';
        return;
      }

      var html = '<div class="holidays-table-wrapper"><table class="holidays-table"><tbody>';
      data.holidays.forEach(function(h) {
        var isLeave = (parseInt(h.is_joint_leave, 10) === 1);
        var badgeCls = isLeave ? 'badge-leave' : 'badge-nat-holiday';
        var badgeLabel = isLeave ? '🏖️ Cuti Bersama' : '🔴 Libur Nasional';
        var fullDateStr = formatIndonesianFullDate(h.holiday_date);

        html += 
          '<tr class="holiday-row" onclick="jumpCalendarToDate(\'' + h.holiday_date + '\')" title="Klik untuk membuka tanggal ini di kalender">' +
            '<td class="holiday-col-date"><strong>' + fullDateStr + '</strong></td>' +
            '<td class="holiday-col-name">' + escapeHtml(h.holiday_name) + '</td>' +
            '<td class="holiday-col-badge"><span class="holiday-type-pill ' + badgeCls + '">' + badgeLabel + '</span></td>' +
          '</tr>';
      });
      html += '</tbody></table></div>';
      container.innerHTML = html;
    })
    .catch(function(err) {
      container.innerHTML = '<div style="color: #dc2626; padding: 1rem; text-align: center;">Gagal memuat jadwal libur.</div>';
    });
}

function jumpCalendarToDate(dateStr) {
  closeHolidaysModal();
  var parts = dateStr.split('-');
  var monthStr = parts[0] + '-' + parts[1];
  selectedCalendarDate = dateStr;

  if (currentWorkspaceView !== 'calendar') {
    switchWorkspaceView('calendar');
  }

  loadCalendarMonth(monthStr);
}

// 3. TASK MODAL CONTROLLER
function openTaskModal(task, defaultStatus, defaultDueDate) {
  var modal = document.getElementById('task_modal');
  var titleEl = document.getElementById('task_modal_title');
  var form = document.getElementById('task_form');
  var btnDel = document.getElementById('btn_delete_task_modal');
  var submitText = document.getElementById('btn_submit_task_text');

  form.reset();

  if (task) {
    titleEl.textContent = 'Edit Task';
    submitText.textContent = 'Simpan Perubahan';
    document.getElementById('task_id').value = task.id;
    document.getElementById('task_input_title').value = task.title || '';
    document.getElementById('task_input_notes').value = task.notes || '';
    document.getElementById('task_input_status').value = task.status || 'todo';
    document.getElementById('task_input_due_date').value = task.due_date || '';

    var prioRadio = document.getElementById('prio_' + (task.priority || 'medium'));
    if (prioRadio) prioRadio.checked = true;

    btnDel.style.display = 'inline-flex';
  } else {
    titleEl.textContent = 'Tambah Task Baru';
    submitText.textContent = 'Tambah Task';
    document.getElementById('task_id').value = '0';
    document.getElementById('task_input_status').value = defaultStatus || 'todo';
    document.getElementById('task_input_due_date').value = defaultDueDate || '';
    document.getElementById('prio_medium').checked = true;
    btnDel.style.display = 'none';
  }

  modal.style.display = 'flex';
  setTimeout(function() {
    document.getElementById('task_input_title').focus();
  }, 100);
}

function closeTaskModal() {
  document.getElementById('task_modal').style.display = 'none';
}

function editTaskFromCard(taskId) {
  var found = null;
  var statuses = ['todo', 'in_progress', 'pending', 'done'];
  for (var s = 0; s < statuses.length; s++) {
    var list = activeTasksData[statuses[s]] || [];
    for (var i = 0; i < list.length; i++) {
      if (parseInt(list[i].id, 10) === parseInt(taskId, 10)) {
        found = list[i];
        break;
      }
    }
    if (found) break;
  }
  if (found) {
    openTaskModal(found);
  }
}

function editTaskById(taskId, e) {
  if (e) e.stopPropagation();
  // Find in calendar tasks
  var found = null;
  if (currentCalendarData && currentCalendarData.tasks) {
    for (var d in currentCalendarData.tasks) {
      var arr = currentCalendarData.tasks[d];
      for (var i = 0; i < arr.length; i++) {
        if (parseInt(arr[i].id, 10) === parseInt(taskId, 10)) {
          found = arr[i];
          break;
        }
      }
      if (found) break;
    }
  }

  if (found) {
    openTaskModal(found);
  } else {
    // Fallback: search in activeTasksData
    editTaskFromCard(taskId);
  }
}

function submitTaskForm(e) {
  e.preventDefault();
  var form = document.getElementById('task_form');
  var fd = new FormData(form);
  fd.append('action', 'save');

  var btnSubmit = document.getElementById('btn_submit_task');
  btnSubmit.disabled = true;

  fetch('api/tasks.php', {
    method: 'POST',
    body: fd
  })
  .then(function(res) { return res.json(); })
  .then(function(data) {
    btnSubmit.disabled = false;
    if (data && data.success) {
      closeTaskModal();
      if (currentWorkspaceView === 'calendar') {
        loadCalendarMonth(currentCalendarMonth);
      } else {
        loadKanbanTasks();
      }
    } else {
      alert(data.message || 'Gagal menyimpan task.');
    }
  })
  .catch(function(err) {
    btnSubmit.disabled = false;
    alert('Terjadi kesalahan jaringan.');
  });
}

function deleteCurrentTask() {
  var id = document.getElementById('task_id').value;
  if (!id || id === '0') return;
  if (!confirm('Apakah Anda yakin ingin menghapus task ini?')) return;

  deleteTaskDirect(id, function() {
    closeTaskModal();
  });
}

function deleteTaskDirect(taskId, callback) {
  if (!confirm('Hapus task ini secara permanen?')) return;

  var fd = new FormData();
  fd.append('action', 'delete');
  fd.append('id', taskId);

  fetch('api/tasks.php', {
    method: 'POST',
    body: fd
  })
  .then(function(res) { return res.json(); })
  .then(function(data) {
    if (data && data.success) {
      if (callback) callback();
      if (currentWorkspaceView === 'calendar') {
        loadCalendarMonth(currentCalendarMonth);
      } else {
        loadKanbanTasks();
      }
    } else {
      alert(data.message || 'Gagal menghapus task.');
    }
  })
  .catch(function(err) {
    alert('Terjadi kesalahan jaringan saat menghapus.');
  });
}

function escapeHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}
</script>

<?php
include __DIR__ . '/includes/footer.php';
?>
