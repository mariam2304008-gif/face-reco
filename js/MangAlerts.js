// CampusLens admin: broadcasts, admin alerts and the system event log. Needs AdminShared.js loaded first.
// Broadcasts, alerts and logs are stored in the database (api/admin.php). Nothing is kept in the browser.
(function () {
    'use strict';

    var A = window.CampusLensAdmin;
    if (!A) return;

    var esc = A.escapeHTML;
    var LEVELS = { success: 'Success', info: 'Info', warn: 'Warning', error: 'Error' };
    var LEVEL_CLASS = { success: 'status-present', info: 'status-info', warn: 'status-late', error: 'status-absent' };
    var PRIORITY_PILL = { normal: ['ok', 'Normal'], urgent: ['warning', 'Urgent'], emergency: ['breached', 'Emergency'] };
    var PRIORITY_HINT = {
        normal: 'Shown to students as a standard update.',
        urgent: 'Shown as a reminder-style alert students should read soon.',
        emergency: 'Shown with a red warning icon. You will be asked to confirm before it is sent.'
    };
    var ALERT_DOT = { sla: 'level-error', system: 'level-warn', info: 'level-success', request: '' };

    var overview = null;                 // {summary, alerts, announcements}
    var logData = { logs: [], counts: { all: 0, success: 0, info: 0, warn: 0, error: 0 } };
    var logFilter = 'all';
    var logSearch = '';
    var paused = false;                  // "Live feed" toggle: pauses the automatic refresh (not saved anywhere)
    var toastTimer = null;

    var form = document.getElementById('broadcastForm');
    var titleInput = document.getElementById('announceTitle');
    var messageInput = document.getElementById('announceMessage');

    function byId(id) { return document.getElementById(id); }
    function pad2(number) { return String(number).padStart(2, '0'); }

    function showToast(message) {
        var toast = byId('adminToast');
        toast.textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('show'); }, 4200);
    }

    /* ---------- rendering ---------- */

    function renderSummary() {
        var s = overview.summary;
        var sent = overview.announcements;
        var warnings = s.issues24h.warnings;
        var errors = s.issues24h.errors;
        var cams = s.cameras;

        byId('sumSent').textContent = pad2(s.announcementsSent);
        byId('sumSentFoot').textContent = sent.length ? 'Last sent ' + A.timeAgo(A.at(sent[0].ageSeconds)) : 'Nothing sent yet';
        byId('sumUnread').textContent = pad2(s.unreadAlerts);
        byId('sumUnreadFoot').textContent = s.totalAlerts + ' alert' + (s.totalAlerts === 1 ? '' : 's') + ' in total';
        byId('sumIssues').textContent = pad2(warnings + errors);
        byId('sumIssuesFoot').textContent = errors + ' error' + (errors === 1 ? '' : 's') + ' · ' + warnings + ' warning' + (warnings === 1 ? '' : 's');
        byId('sumIssuesCard').classList.toggle('alert-card', errors > 0);
        byId('sumCams').innerHTML = cams.online + '<span class="summary-total">/ ' + cams.total + '</span>';
        byId('sumCamsFoot').textContent = cams.offlineRooms.length ? 'Offline: ' + cams.offlineRooms.join(', ') : 'All cameras online';
    }

    function renderSent() {
        var list = overview.announcements;
        byId('sentList').innerHTML = list.map(function (item) {
            var pill = PRIORITY_PILL[item.priority] || PRIORITY_PILL.normal;
            return '<li class="sent-item"><div class="sent-top"><strong>' + esc(item.title) + '</strong><span class="sla-pill ' + pill[0] + '">' + pill[1] + '</span></div>' +
                '<p>' + esc(item.message) + '</p><small>' + esc(A.formatDateTime(item.time)) + ' · by ' + esc(item.author || 'Admin') + '</small></li>';
        }).join('');
        byId('sentEmpty').hidden = list.length > 0;
    }

    function renderAlerts() {
        var alerts = overview.alerts;
        byId('alertFeed').innerHTML = alerts.slice(0, 8).map(function (alert) {
            var review = alert.ref ? '<a class="feed-btn" href="AdminCorr.html?id=' + encodeURIComponent(alert.ref.requestId) + '">Review</a>' : '';
            var mark = alert.unread
                ? '<button class="feed-btn" type="button" data-mark-read="' + esc(alert.id) + '">Mark read</button>'
                : '<span class="read-tag">Read</span>';
            return '<li class="activity-item feed-item' + (alert.unread ? '' : ' is-read') + '">' +
                '<span class="activity-dot ' + (ALERT_DOT[alert.type] || '') + '"></span>' +
                '<span class="activity-copy"><strong>' + esc(alert.title) + '</strong><span class="feed-msg">' + esc(alert.message) + '</span><small>' + esc(A.timeAgo(A.at(alert.ageSeconds))) + '</small></span>' +
                '<span class="feed-actions">' + review + mark + '</span></li>';
        }).join('');
        byId('alertEmpty').hidden = alerts.length > 0;
        byId('markAllRead').disabled = !alerts.some(function (alert) { return alert.unread; });
    }

    function renderLogs() {
        var counts = logData.counts;
        document.querySelectorAll('[data-log-count]').forEach(function (element) {
            element.textContent = String(counts[element.getAttribute('data-log-count')] || 0);
        });
        document.querySelectorAll('[data-log-filter]').forEach(function (tab) {
            var active = tab.getAttribute('data-log-filter') === logFilter;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-pressed', String(active));
        });

        var visible = logData.logs.filter(function (log) {
            if (logFilter !== 'all' && log.level !== logFilter) return false;
            return !logSearch || (String(log.message) + ' ' + String(log.source)).toLowerCase().indexOf(logSearch) !== -1;
        });
        byId('logRows').innerHTML = visible.map(function (log) {
            var time = A.at(log.ageSeconds);
            return '<tr><td class="date-cell">' + esc(A.formatDateTime(log.time)) + '<small>' + esc(A.timeAgo(time)) + '</small></td>' +
                '<td><span class="status-badge ' + (LEVEL_CLASS[log.level] || 'status-info') + '">' + esc(LEVELS[log.level] || 'Info') + '</span></td>' +
                '<td class="msg">' + esc(log.message) + '</td>' +
                '<td>' + esc(log.source) + '</td></tr>';
        }).join('');
        byId('logWrap').hidden = visible.length === 0;
        byId('logEmpty').hidden = visible.length > 0;
        byId('logFooter').textContent = 'Showing ' + visible.length + ' of ' + counts.all + ' event' + (counts.all === 1 ? '' : 's');
    }

    function renderAll() {
        if (overview) {
            renderSummary();
            renderSent();
            renderAlerts();
        }
        renderLogs();
        byId('liveSyncLabel').textContent = (paused ? 'Paused · last updated ' : 'Live · updated ') + new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function load() {
        return Promise.all([A.get('alerts'), A.get('logs', { limit: 500 })]).then(function (results) {
            overview = results[0];
            logData = results[1];
            renderAll();
        }).catch(function (error) {
            byId('liveSyncLabel').textContent = 'Could not refresh · ' + error.message;
        });
    }

    // Periodic refreshes are skipped while the live feed is paused; actions below always reload.
    function autoRefresh() { return paused ? null : load(); }

    function setLive(on) {
        paused = !on;
        byId('liveToggle').setAttribute('aria-pressed', String(on));
        byId('liveToggle').classList.toggle('is-paused', !on);
        byId('liveToggleText').textContent = on ? 'Live feed on' : 'Live feed paused';
        if (on) load();
        else renderAll();
    }

    /* ---------- broadcast form ---------- */

    function selectedPriority() { return form.querySelector('input[name="priority"]:checked').value; }
    function updateHint() { byId('prioHint').textContent = PRIORITY_HINT[selectedPriority()]; }

    function setError(input, message) {
        input.closest('.field-control').classList.add('has-error');
        input.closest('.field-control').querySelector('.field-error').textContent = message;
    }

    function clearErrors() {
        [titleInput, messageInput].forEach(function (input) {
            input.closest('.field-control').classList.remove('has-error');
            input.closest('.field-control').querySelector('.field-error').textContent = '';
        });
    }

    form.querySelectorAll('input[name="priority"]').forEach(function (radio) { radio.addEventListener('change', updateHint); });
    titleInput.addEventListener('input', function () { titleInput.closest('.field-control').classList.remove('has-error'); });
    messageInput.addEventListener('input', function () {
        byId('announceCount').textContent = String(messageInput.value.length);
        messageInput.closest('.field-control').classList.remove('has-error');
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearErrors();
        var title = titleInput.value.trim();
        var message = messageInput.value.trim();
        var priority = selectedPriority();
        var hasError = false;

        if (title.length < 3) { setError(titleInput, 'Add a short title (at least 3 characters).'); hasError = true; }
        if (message.length < 10) { setError(messageInput, 'Write a little more detail (at least 10 characters).'); hasError = true; }
        if (hasError) {
            var firstInvalid = form.querySelector('.has-error input, .has-error textarea');
            if (firstInvalid) firstInvalid.focus();
            return;
        }
        if (priority === 'emergency' && !window.confirm('Send this EMERGENCY alert to every student now?')) return;

        var submit = form.querySelector('[type="submit"]');
        if (submit) submit.disabled = true;
        A.post('announce', { title: title, message: message, priority: priority }).then(function () {
            form.reset();
            byId('announceCount').textContent = '0';
            updateHint();
            showToast((priority === 'emergency' ? 'Emergency alert' : 'Announcement') + ' sent. Students will see it in their Alerts.');
            return load();
        }).catch(function (error) {
            if (error.field === 'title') setError(titleInput, error.message);
            else if (error.field === 'message') setError(messageInput, error.message);
            else showToast(error.message);
        }).then(function () { if (submit) submit.disabled = false; });
    });

    /* ---------- admin alerts + log actions ---------- */

    function markRead(id) {
        var body = id === 'all' ? { all: true } : { id: Number(id) };
        A.post('alert-read', body).then(function () { return Promise.all([A.refreshBadges(), load()]); })
            .catch(function (error) { showToast(error.message); });
    }

    byId('alertFeed').addEventListener('click', function (event) {
        var button = event.target.closest('[data-mark-read]');
        if (button) markRead(button.getAttribute('data-mark-read'));
    });
    byId('markAllRead').addEventListener('click', function () { markRead('all'); });

    document.querySelectorAll('[data-log-filter]').forEach(function (tab) {
        tab.addEventListener('click', function () { logFilter = tab.getAttribute('data-log-filter'); renderLogs(); });
    });
    byId('logSearch').addEventListener('input', function (event) {
        logSearch = event.target.value.trim().toLowerCase();
        renderLogs();
    });
    byId('liveToggle').addEventListener('click', function () { setLive(byId('liveToggle').getAttribute('aria-pressed') !== 'true'); });
    byId('clearLogs').addEventListener('click', function () {
        if (!window.confirm('Clear the whole system event log? This also empties the dashboard activity list.')) return;
        A.post('logs-clear', {}).then(function () { return load(); })
            .catch(function (error) { showToast(error.message); });
    });

    /* ---------- start ---------- */

    A.init();
    A.onChange(autoRefresh);
    updateHint();
    setLive(true);
}());
