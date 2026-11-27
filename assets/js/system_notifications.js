/**
 * System Broadcast & Push Notification Manager
 * IASS SBU ICT KNO
 * 
 * Handles:
 * - Real-time polling of system announcements
 * - Web Audio API gentle notification chime
 * - Native Browser Web Push Notification (Desktop & Mobile PWA)
 * - In-App Floating Toast Banners
 * - Topbar Notification Bell & Unread Counter
 * - Superadmin Announcement Creation Modal & Live Preview
 */

(function () {
  'use strict';

  var POLL_INTERVAL = 35000; // 35 seconds
  var pollTimer = null;
  var isPolling = false;
  var seenToastIds = {};

  // Load seen toast IDs from sessionStorage to prevent spamming on page refreshes
  try {
    var storedSeen = sessionStorage.getItem('iass_seen_broadcast_toasts');
    if (storedSeen) {
      seenToastIds = JSON.parse(storedSeen) || {};
    }
  } catch (e) {}

  function saveSeenToast(id) {
    seenToastIds[id] = true;
    try {
      sessionStorage.setItem('iass_seen_broadcast_toasts', JSON.stringify(seenToastIds));
    } catch (e) {}
  }

  // Soft Web Audio API Chime (harmonic two-tone pop)
  function playNotificationChime() {
    try {
      var AudioContext = window.AudioContext || window.webkitAudioContext;
      if (!AudioContext) return;
      var ctx = new AudioContext();
      
      var now = ctx.currentTime;
      var osc1 = ctx.createOscillator();
      var gain1 = ctx.createGain();

      osc1.type = 'sine';
      osc1.frequency.setValueAtTime(523.25, now); // C5
      osc1.frequency.exponentialRampToValueAtTime(783.99, now + 0.12); // G5

      gain1.gain.setValueAtTime(0, now);
      gain1.gain.linearRampToValueAtTime(0.15, now + 0.03);
      gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.4);

      osc1.connect(gain1);
      gain1.connect(ctx.destination);

      osc1.start(now);
      osc1.stop(now + 0.42);
    } catch (e) {
      // AudioContext could be blocked by autoplay policies until user interacts
    }
  }

  // Native Browser Web Push Notification
  function showBrowserNotification(item) {
    if (!('Notification' in window)) return;

    if (Notification.permission === 'granted') {
      try {
        var options = {
          body: item.message,
          icon: 'assets/img/pwa-icon-192.png',
          badge: 'assets/img/pwa-icon-192.png',
          tag: 'iass-broadcast-' + item.id,
          renotify: true,
          data: { url: item.action_url || './' }
        };
        var notif = new Notification('📢 ' + item.title, options);
        notif.onclick = function (e) {
          e.preventDefault();
          window.focus();
          if (item.action_url) {
            window.location.href = item.action_url;
          }
          notif.close();
        };
      } catch (err) {
        // Fallback for Service Worker notification if standalone constructor fails
        if (navigator.serviceWorker && navigator.serviceWorker.ready) {
          navigator.serviceWorker.ready.then(function (reg) {
            reg.showNotification('📢 ' + item.title, options);
          });
        }
      }
    }
  }

  // Request Notification Permission gracefully
  window.requestSystemNotificationPermission = function () {
    if ('Notification' in window && Notification.permission === 'default') {
      Notification.requestPermission().then(function (perm) {
        if (perm === 'granted') {
          var toast = createToastElement({
            id: 'perm_granted',
            title: 'Notifikasi Browser Diaktifkan',
            message: 'Anda akan menerima pengumuman penting sistem langsung di layar HP/Desktop Anda.',
            type: 'info',
            time_ago: 'Baru saja',
            sender_name: 'Sistem'
          }, false);
          showToast(toast);
        }
      });
    }
  };

  // Type styling helpers
  function getTypeBadge(type) {
    switch (type) {
      case 'urgent':
        return '<span class="broadcast-type-pill pill-urgent">🚨 Mendesak</span>';
      case 'maintenance':
        return '<span class="broadcast-type-pill pill-maintenance">🛠️ Pemeliharaan</span>';
      case 'warning':
        return '<span class="broadcast-type-pill pill-warning">⚠️ Peringatan</span>';
      default:
        return '<span class="broadcast-type-pill pill-info">ℹ️ Info Sistem</span>';
    }
  }

  // Floating In-App Toast
  function createToastElement(item, canDismissServer) {
    var toast = document.createElement('div');
    toast.className = 'broadcast-toast broadcast-toast-' + (item.type || 'info');
    toast.setAttribute('data-id', item.id);

    var actionBtnHtml = '';
    if (item.action_url) {
      actionBtnHtml = '<a href="' + escapeHtml(item.action_url) + '" class="broadcast-toast-action-btn">Buka Tautan</a>';
    }

    toast.innerHTML = 
      '<div class="broadcast-toast-header">' +
        '<div class="broadcast-toast-type">' + getTypeBadge(item.type) + '</div>' +
        '<span class="broadcast-toast-time">' + escapeHtml(item.time_ago || 'Baru saja') + '</span>' +
        '<button type="button" class="broadcast-toast-close" title="Tutup" aria-label="Tutup">&times;</button>' +
      '</div>' +
      '<div class="broadcast-toast-body">' +
        '<h4 class="broadcast-toast-title">' + escapeHtml(item.title) + '</h4>' +
        '<p class="broadcast-toast-msg">' + escapeHtml(item.message) + '</p>' +
      '</div>' +
      '<div class="broadcast-toast-footer">' +
        '<span class="broadcast-toast-author">Oleh: <strong>' + escapeHtml(item.sender_name || 'Super Admin') + '</strong></span>' +
        '<div style="display: flex; gap: 6px; align-items: center;">' +
          actionBtnHtml +
          '<button type="button" class="broadcast-toast-dismiss-btn">Mengerti</button>' +
        '</div>' +
      '</div>';

    function dismissToast() {
      toast.classList.add('fade-out');
      setTimeout(function () {
        if (toast.parentNode) {
          toast.parentNode.removeChild(toast);
        }
      }, 350);

      saveSeenToast(item.id);

      if (canDismissServer && item.id && item.id !== 'perm_granted') {
        dismissOnServer(item.id);
      }
    }

    var btnClose = toast.querySelector('.broadcast-toast-close');
    var btnDismiss = toast.querySelector('.broadcast-toast-dismiss-btn');
    if (btnClose) btnClose.addEventListener('click', dismissToast);
    if (btnDismiss) btnDismiss.addEventListener('click', dismissToast);

    return toast;
  }

  function showToast(toastEl) {
    var container = document.getElementById('system_notification_toast_container');
    if (!container) {
      container = document.createElement('div');
      container.id = 'system_notification_toast_container';
      container.className = 'broadcast-toast-container';
      document.body.appendChild(container);
    }
    container.appendChild(toastEl);
  }

  function dismissOnServer(broadcastId) {
    var fd = new FormData();
    fd.append('action', 'dismiss');
    fd.append('broadcast_id', broadcastId);

    fetch('api/broadcast_notifications.php', {
      method: 'POST',
      body: fd
    }).catch(function () {});
  }

  // Update Topbar Bell UI
  function updateBellUi(unreadCount, broadcasts, canBroadcast, taskReminders) {
    var badge = document.getElementById('topbar_notif_badge');
    var listContainer = document.getElementById('topbar_notif_list');
    var emptyMsg = document.getElementById('topbar_notif_empty');

    if (badge) {
      if (unreadCount > 0) {
        badge.textContent = unreadCount > 9 ? '9+' : unreadCount;
        badge.style.display = 'inline-flex';
        badge.classList.add('pulse-badge');
      } else {
        badge.style.display = 'none';
        badge.classList.remove('pulse-badge');
      }
    }

    if (listContainer) {
      var hasBroadcasts = broadcasts && broadcasts.length > 0;
      var hasReminders = taskReminders && taskReminders.length > 0;

      if (!hasBroadcasts && !hasReminders) {
        listContainer.innerHTML = '';
        if (emptyMsg) emptyMsg.style.display = 'block';
      } else {
        if (emptyMsg) emptyMsg.style.display = 'none';
        var html = '';

        // Render Task Reminders if any
        if (hasReminders) {
          html += 
            '<div class="notif-dropdown-item notif-task-reminder-item" style="background: rgba(245, 158, 11, 0.08); border-left: 3px solid #f59e0b;">' +
              '<div class="notif-item-top">' +
                '<span style="display:inline-flex;align-items:center;gap:4px;font-size:0.68rem;font-weight:700;color:#d97706;background:#fef3c7;padding:1px 6px;border-radius:4px;">📋 Ruang Kerja</span>' +
                '<span class="notif-item-time">Mendekati Deadline</span>' +
              '</div>' +
              '<div class="notif-item-title" style="color:var(--text-main);font-size:0.82rem;">Ada ' + taskReminders.length + ' task pribadi perlu perhatian</div>' +
              '<div style="font-size:0.75rem;color:var(--text-muted);margin:3px 0 6px;">' + escapeHtml(taskReminders[0].title) + (taskReminders.length > 1 ? ' dan ' + (taskReminders.length - 1) + ' lainnya...' : '') + '</div>' +
              '<div class="notif-item-meta">' +
                '<span>Target: <strong>' + escapeHtml(taskReminders[0].due_date || 'Hari ini') + '</strong></span>' +
                '<a href="workspace" class="notif-link-btn" style="background: #f59e0b; color: #ffffff;">Buka Ruang Kerja</a>' +
              '</div>' +
            '</div>';
        }

        for (var i = 0; i < (broadcasts ? broadcasts.length : 0); i++) {
          var b = broadcasts[i];
          var unreadClass = b.is_read ? '' : 'is-unread';
          
          var timerBadgeHtml = '';
          if (b.expires_text) {
            timerBadgeHtml = '<span class="notif-item-timer-badge">' + escapeHtml(b.expires_text) + '</span>';
          }

          var deleteBtnHtml = '';
          if (canBroadcast) {
            deleteBtnHtml = 
              '<button type="button" class="notif-item-delete-btn" onclick="deleteBroadcast(event, ' + b.id + ')" title="Hapus pengumuman ini dari seluruh akun">' +
                '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"></path></svg>' +
                '<span>Hapus</span>' +
              '</button>';
          }

          html += 
            '<div class="notif-dropdown-item ' + unreadClass + '" data-id="' + b.id + '">' +
              '<div class="notif-item-top">' +
                '<div style="display: flex; align-items: center; gap: 6px;">' +
                  getTypeBadge(b.type) +
                  timerBadgeHtml +
                '</div>' +
                '<span class="notif-item-time">' + escapeHtml(b.time_ago) + '</span>' +
              '</div>' +
              '<div class="notif-item-title">' + escapeHtml(b.title) + '</div>' +
              '<div class="notif-item-snippet">' + escapeHtml(b.message) + '</div>' +
              '<div class="notif-item-meta">' +
                '<span>Oleh: ' + escapeHtml(b.sender_name) + '</span>' +
                '<div style="display: flex; align-items: center; gap: 6px;">' +
                  (b.action_url ? '<a href="' + escapeHtml(b.action_url) + '" class="notif-link-btn">Lihat</a>' : '') +
                  deleteBtnHtml +
                '</div>' +
              '</div>' +
            '</div>';
        }
        listContainer.innerHTML = html;
      }
    }
  }

  // Main Poll Routine
  function pollNotifications() {
    if (isPolling) return;
    isPolling = true;

    fetch('api/broadcast_notifications.php?action=poll&t=' + Date.now())
      .then(function (res) {
        if (!res.ok) throw new Error('Poll failed');
        return res.json();
      })
      .then(function (data) {
        isPolling = false;
        if (!data || !data.success) return;

        updateBellUi(data.unread_count, data.broadcasts, data.can_broadcast, data.task_reminders);

        // Check for undismissed notifications to pop up
        if (data.undismissed && data.undismissed.length > 0) {
          var hasNewToast = false;
          data.undismissed.forEach(function (item) {
            if (!seenToastIds[item.id]) {
              var toast = createToastElement(item, true);
              showToast(toast);
              showBrowserNotification(item);
              seenToastIds[item.id] = true;
              hasNewToast = true;
            }
          });

          if (hasNewToast) {
            playNotificationChime();
            saveSeenToast('saved');
          }
        }
      })
      .catch(function () {
        isPolling = false;
      });
  }

  // Escape HTML helper
  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // Delete Broadcast (Superadmin only)
  window.deleteBroadcast = function (e, id) {
    if (e) {
      e.stopPropagation();
      e.preventDefault();
    }

    if (!confirm('Hapus notifikasi ini dari seluruh akun sistem sekarang?')) {
      return;
    }

    var fd = new FormData();
    fd.append('action', 'delete');
    fd.append('broadcast_id', id);

    fetch('api/broadcast_notifications.php', {
      method: 'POST',
      body: fd
    })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (data && data.success) {
          pollNotifications();
        } else {
          alert('Gagal menghapus: ' + (data.message || 'Terjadi kesalahan'));
        }
      })
      .catch(function (err) {
        alert('Kesalahan jaringan: ' + err.message);
      });
  };

  // Mark all as read
  window.markAllBroadcastsRead = function () {
    var fd = new FormData();
    fd.append('action', 'mark_all_read');

    fetch('api/broadcast_notifications.php', {
      method: 'POST',
      body: fd
    })
      .then(function (r) { return r.json(); })
      .then(function () {
        pollNotifications();
      });
  };

  // Superadmin Broadcast Modal Controls
  window.openBroadcastModal = function () {
    var modal = document.getElementById('broadcast_send_modal');
    if (modal) {
      modal.style.display = 'flex';
      var input = document.getElementById('broadcast_input_title');
      if (input) input.focus();
      updateBroadcastPreview();
    }
  };

  window.closeBroadcastModal = function () {
    var modal = document.getElementById('broadcast_send_modal');
    if (modal) modal.style.display = 'none';
  };

  window.updateBroadcastPreview = function () {
    var title = document.getElementById('broadcast_input_title');
    var msg = document.getElementById('broadcast_input_message');
    var typeInputs = document.querySelectorAll('input[name="broadcast_type"]');
    var selectedType = 'info';
    typeInputs.forEach(function (r) {
      if (r.checked) selectedType = r.value;
    });

    var previewBadge = document.getElementById('broadcast_preview_badge');
    var previewTitle = document.getElementById('broadcast_preview_title');
    var previewMsg = document.getElementById('broadcast_preview_message');

    if (previewBadge) previewBadge.innerHTML = getTypeBadge(selectedType);
    if (previewTitle) previewTitle.textContent = (title && title.value.trim()) ? title.value.trim() : 'Judul Pengumuman';
    if (previewMsg) previewMsg.textContent = (msg && msg.value.trim()) ? msg.value.trim() : 'Isi pesan pengumuman akan ditampilkan di sini kepada seluruh pengguna sistem...';
  };

  window.submitBroadcastForm = function (e) {
    if (e && e.preventDefault) e.preventDefault();

    var form = document.getElementById('form_broadcast_send');
    if (!form) return;

    var btnSubmit = document.getElementById('btn_submit_broadcast');
    var title = form.querySelector('[name="title"]');
    var msg = form.querySelector('[name="message"]');

    if (!title || !title.value.trim()) {
      alert('Mohon masukkan judul pengumuman sistem.');
      if (title) title.focus();
      return;
    }
    if (!msg || !msg.value.trim()) {
      alert('Mohon masukkan isi pesan pengumuman.');
      if (msg) msg.focus();
      return;
    }

    if (!confirm('Kirim pengumuman push ini ke seluruh akun sistem sekarang?')) {
      return;
    }

    if (btnSubmit) {
      btnSubmit.disabled = true;
      btnSubmit.innerHTML = '<span>Mengirimkan...</span>';
    }

    var fd = new FormData(form);
    fd.append('action', 'send');

    // Ensure type field is populated
    var selectedRadio = form.querySelector('input[name="broadcast_type"]:checked');
    if (selectedRadio) {
      fd.set('type', selectedRadio.value);
    }

    fetch('api/broadcast_notifications.php', {
      method: 'POST',
      body: fd
    })
      .then(function (res) {
        return res.text();
      })
      .then(function (rawText) {
        if (btnSubmit) {
          btnSubmit.disabled = false;
          btnSubmit.innerHTML = '<span>Kirim ke Semua Akun</span>';
        }

        var data = null;
        try {
          // If pure JSON
          data = JSON.parse(rawText);
        } catch (e) {
          // If PHP notice or HTML preceded the JSON, extract JSON portion
          var firstBrace = rawText.indexOf('{');
          var lastBrace = rawText.lastIndexOf('}');
          if (firstBrace !== -1 && lastBrace !== -1 && lastBrace > firstBrace) {
            try {
              data = JSON.parse(rawText.substring(firstBrace, lastBrace + 1));
            } catch (err2) {}
          }
        }

        if (data && data.success) {
          closeBroadcastModal();
          form.reset();
          updateBroadcastPreview();
          alert('Berhasil! Notifikasi push telah disiarkan ke seluruh akun sistem.');
          pollNotifications();
        } else if (data && data.message) {
          alert('Gagal mengirimkan notifikasi: ' + data.message);
        } else {
          // Show sanitized plain text error message
          var cleanMsg = rawText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
          alert('Pemberitahuan Sistem: ' + (cleanMsg || 'Notifikasi telah diproses.'));
          pollNotifications();
        }
      })
      .catch(function (err) {
        if (btnSubmit) {
          btnSubmit.disabled = false;
          btnSubmit.innerHTML = '<span>Kirim ke Semua Akun</span>';
        }
        alert('Kesalahan jaringan: ' + err.message);
      });
  };

  // Document Ready Initialization
  document.addEventListener('DOMContentLoaded', function () {
    // Topbar Bell toggle
    var bellBtn = document.getElementById('btn_topbar_notif_bell');
    var dropdown = document.getElementById('topbar_notif_dropdown');

    if (bellBtn && dropdown) {
      bellBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        var isShown = dropdown.classList.toggle('show');
        if (isShown) {
          // If browser notifications default, quietly ask permission on first bell interaction
          if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission();
          }
          pollNotifications();
        }
      });

      document.addEventListener('click', function (e) {
        if (!dropdown.contains(e.target) && !bellBtn.contains(e.target)) {
          dropdown.classList.remove('show');
        }
      });
    }

    // Modal close listeners
    var modal = document.getElementById('broadcast_send_modal');
    if (modal) {
      modal.addEventListener('click', function (e) {
        if (e.target === modal) {
          closeBroadcastModal();
        }
      });
    }

    // Initial Poll
    pollNotifications();

    // Start interval
    pollTimer = setInterval(pollNotifications, POLL_INTERVAL);

    // Also poll when tab regains focus
    window.addEventListener('focus', function () {
      pollNotifications();
    });
  });

})();
