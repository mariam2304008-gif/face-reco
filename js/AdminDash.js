// CampusLens admin dashboard overview. Needs AdminShared.js loaded first. All data comes from api/admin.php.
(function () {
    'use strict';

    var A = window.CampusLensAdmin;
    if (!A) return;

    var escapeHTML = A.escapeHTML;
    var toastTimer = null;
    var data = null;

    function byId(id) { return document.getElementById(id); }

    function showToast(message) {
        var toast = byId('adminToast');
        toast.textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('show'); }, 3200);
    }

    /* ---------- summary cards ---------- */

    function renderStats() {
        var today = data.today;
        var pending = data.pending;
        var health = data.health;

        byId('statClasses').textContent = String(today.totalClasses);
        byId('statClassesFoot').textContent = today.activeClasses + ' in session now · ' + today.completedClasses + ' completed';

        var rateValue = byId('statRate');
        var rateTrack = byId('statRateTrack');
        var rateFoot = byId('statRateFoot');
        if (today.attendanceRate === null) {
            rateValue.textContent = '—';
            rateTrack.style.width = '0%';
            rateFoot.textContent = 'No classes have started yet';
        } else {
            var rate = Math.round(today.attendanceRate);
            rateValue.innerHTML = rate + '<span class="value-percent">%</span>';
            rateTrack.style.width = rate + '%';
            rateFoot.textContent = rate >= today.requirement ? 'Above the ' + today.requirement + '% requirement' : 'Below the ' + today.requirement + '% requirement';
        }

        byId('statPending').textContent = String(pending.count).padStart(2, '0');
        byId('statPendingCard').classList.toggle('alert-card', pending.breached > 0);
        var pendingFoot = byId('statPendingFoot');
        if (pending.breached > 0) {
            pendingFoot.innerHTML = '<span class="sla-pill breached">' + pending.breached + ' SLA breached</span>' +
                (pending.warning > 0 ? '<span>' + pending.warning + ' at risk</span>' : '');
        } else if (pending.warning > 0) {
            pendingFoot.innerHTML = '<span class="sla-pill warning">' + pending.warning + ' nearing SLA</span>';
        } else {
            pendingFoot.innerHTML = '<span class="tiny-dot green"></span>All within the ' + pending.slaHours + '-hour SLA';
        }

        byId('statHealth').innerHTML = '<span class="health-dot state-' + escapeHTML(health.state) + '"></span>' + escapeHTML(health.label);
        var healthFoot = byId('statHealthFoot');
        healthFoot.textContent = health.online + '/' + health.total + ' cameras online';
        healthFoot.title = health.offlineRooms.length ? 'Offline: ' + health.offlineRooms.join(', ') : 'All cameras online';

        var urgent = pending.breached + pending.warning;
        var badge = byId('urgentBadge');
        badge.textContent = String(urgent);
        badge.hidden = urgent === 0;

        byId('liveSyncLabel').textContent = 'Live · updated ' + new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    /* ---------- active classes right now ---------- */

    function renderActiveClasses() {
        var active = data.activeClasses;
        byId('activeRows').innerHTML = active.map(function (course) {
            return '<tr>' +
                '<td class="course-cell"><strong><span class="code-chip">' + escapeHTML(course.code) + '</span>' + escapeHTML(course.name) + '</strong><small>' + escapeHTML(course.instructor) + '</small></td>' +
                '<td>' + escapeHTML(course.room) + '</td>' +
                '<td class="time-cell">' + escapeHTML(A.formatClock(course.start)) + ' – ' + escapeHTML(A.formatClock(course.end)) + '<small class="cell-note">Ends in ' + course.minutesLeft + ' min</small></td>' +
                '<td><div class="attend-cell"><strong class="time-cell">' + course.present + ' / ' + course.rostered + '</strong>' +
                '<span class="mini-track' + (course.percent < 85 ? ' low' : '') + '"><span style="width:' + course.percent + '%"></span></span><small>' + course.percent + '%</small></div></td>' +
                '<td><button class="feed-btn" type="button" data-live="' + escapeHTML(course.id) + '"><span class="live-pulse"></span>View live check-ins</button></td>' +
                '</tr>';
        }).join('');

        byId('activeCountPill').textContent = active.length + ' in session';
        byId('activeTableWrap').hidden = active.length === 0;
        byId('activeEmpty').hidden = active.length > 0;

        if (active.length === 0) {
            var next = data.nextClass;
            byId('activeEmptyText').textContent = next
                ? 'Next up: ' + next.name + ' (' + next.code + ') starts at ' + A.formatClock(next.start) + ' in ' + next.room + '.'
                : 'All of today\u2019s classes have finished.';
        }
    }

    /* ---------- SLA watchlist and system activity ---------- */

    function renderSlaWatch() {
        var items = data.slaWatchlist;
        byId('slaList').innerHTML = items.map(function (item) {
            var remaining = item.sla.remainingSeconds * 1000;
            var label = item.sla.state === 'breached'
                ? 'Breached ' + A.formatDuration(remaining) + ' ago'
                : A.formatDuration(remaining) + ' left';
            return '<li><a class="sla-item" href="AdminCorr.html?id=' + encodeURIComponent(item.id) + '">' +
                '<span class="sla-avatar">' + escapeHTML(A.initialsOf(item.student)) + '</span>' +
                '<span class="sla-copy"><strong>' + escapeHTML(item.student) + '</strong><small>' + escapeHTML(item.course) + ' · ' + escapeHTML(A.formatShortDate(item.date)) + ' → ' + escapeHTML(item.requestedStatus) + '</small></span>' +
                '<span class="sla-pill ' + escapeHTML(item.sla.state) + '">' + escapeHTML(label) + '</span></a></li>';
        }).join('');
        byId('slaEmpty').hidden = data.pending.count > 0;
        byId('slaCountPill').textContent = data.pending.count + ' pending';
    }

    function renderActivity() {
        byId('activityList').innerHTML = data.activity.map(function (log) {
            return '<li class="activity-item"><span class="activity-dot level-' + escapeHTML(log.level) + '"></span>' +
                '<span class="activity-copy"><strong>' + escapeHTML(log.message) + '</strong><small>' + escapeHTML(log.source) + ' · ' + escapeHTML(A.timeAgo(A.at(log.ageSeconds))) + '</small></span></li>';
        }).join('');
    }

    function renderAll() {
        if (!data) return;
        renderStats();
        renderActiveClasses();
        renderSlaWatch();
        renderActivity();
    }

    function load() {
        return A.get('dashboard').then(function (payload) {
            data = payload;
            renderAll();
            if (liveId !== null) loadLive();   // keep the open check-in list up to date
        }).catch(function (error) {
            byId('liveSyncLabel').textContent = 'Could not refresh · ' + error.message;
        });
    }

    /* ---------- live check-ins of one class ---------- */

    var liveDialog = byId('liveDialog');
    var liveId = null;
    var LIVE_STATUS = { present: 'Present', late: 'Late', absent: 'Absent' };

    function renderLive(payload) {
        var item = payload.class;
        var checkedIn = payload.students.filter(function (student) { return student.checkIn; }).length;
        byId('liveHeading').textContent = item.name;
        byId('liveSub').textContent = item.code + ' · ' + item.room + ' · ' + checkedIn + ' of ' + payload.students.length + ' checked in';
        byId('liveRows').innerHTML = payload.students.map(function (student) {
            var status = LIVE_STATUS[student.status] ? student.status : 'awaiting';
            return '<tr><td class="course-cell"><strong>' + escapeHTML(student.name) + '</strong><small>ID ' + escapeHTML(student.universityId) + '</small></td>' +
                '<td class="time-cell">' + (student.checkIn ? escapeHTML(A.formatClock(student.checkIn)) : '—') + '</td>' +
                '<td class="time-cell">' + (student.checkOut ? escapeHTML(A.formatClock(student.checkOut)) : '—') + '</td>' +
                '<td><span class="status-badge status-' + status + '">' + (LIVE_STATUS[status] || 'Not checked in') + '</span></td></tr>';
        }).join('');
        byId('liveWrap').hidden = payload.students.length === 0;
        byId('liveEmpty').hidden = payload.students.length > 0;
    }

    function loadLive() {
        var id = liveId;
        return A.get('class-live', { id: id }).then(function (payload) {
            if (id !== liveId) return;      // closed, or another class was opened meanwhile
            renderLive(payload);
            if (!liveDialog.open) liveDialog.showModal();
        }).catch(function (error) { showToast(error.message); });
    }

    byId('activeRows').addEventListener('click', function (event) {
        var button = event.target.closest('[data-live]');
        if (!button) return;
        liveId = button.getAttribute('data-live');
        loadLive();
    });
    liveDialog.addEventListener('close', function () { liveId = null; });
    liveDialog.addEventListener('click', function (event) {
        if (event.target === liveDialog || event.target.closest('[data-close-live]')) liveDialog.close();
    });

    /* ---------- quick action: export CSV (generated by the server) ---------- */

    byId('actionExport').addEventListener('click', function () {
        A.download('export-attendance', { date: A.localDateValue() });
        showToast('Attendance CSV downloading…');
        setTimeout(load, 1500);   // the export is written to the activity log
    });

    /* ---------- quick action: broadcast announcement ---------- */

    var dialog = byId('broadcastDialog');
    var form = byId('broadcastForm');
    var titleInput = byId('announceTitle');
    var messageInput = byId('announceMessage');
    var priorityInput = byId('announcePriority');

    function clearBroadcastErrors() {
        [titleInput, messageInput].forEach(function (input) {
            input.closest('.field-control').classList.remove('has-error');
            input.closest('.field-control').querySelector('.field-error').textContent = '';
        });
    }

    function setBroadcastError(input, message) {
        input.closest('.field-control').classList.add('has-error');
        input.closest('.field-control').querySelector('.field-error').textContent = message;
    }

    function openBroadcast() {
        form.reset();
        byId('announceCount').textContent = '0';
        clearBroadcastErrors();
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
        titleInput.focus();
    }

    function closeBroadcast() {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    }

    byId('actionBroadcast').addEventListener('click', openBroadcast);
    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', closeBroadcast);
    });
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) closeBroadcast();   // click on the dim backdrop
    });

    messageInput.addEventListener('input', function () {
        byId('announceCount').textContent = String(messageInput.value.length);
        messageInput.closest('.field-control').classList.remove('has-error');
    });
    titleInput.addEventListener('input', function () {
        titleInput.closest('.field-control').classList.remove('has-error');
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearBroadcastErrors();
        var title = titleInput.value.trim();
        var message = messageInput.value.trim();
        var hasError = false;

        if (title.length < 3) {
            setBroadcastError(titleInput, 'Add a short title (at least 3 characters).');
            hasError = true;
        }
        if (message.length < 10) {
            setBroadcastError(messageInput, 'Write a little more detail (at least 10 characters).');
            hasError = true;
        }
        if (hasError) {
            var firstInvalid = form.querySelector('.has-error input, .has-error textarea');
            if (firstInvalid) firstInvalid.focus();
            return;
        }

        var submit = form.querySelector('[type="submit"]');
        if (submit) submit.disabled = true;
        A.post('announce', { title: title, message: message, priority: priorityInput.value }).then(function () {
            closeBroadcast();
            showToast('Announcement sent. Students will see it in their Alerts.');
            return load();
        }).catch(function (error) {
            if (error.field === 'title') setBroadcastError(titleInput, error.message);
            else if (error.field === 'message') setBroadcastError(messageInput, error.message);
            else showToast(error.message);
        }).then(function () { if (submit) submit.disabled = false; });
    });

    /* ---------- start ---------- */

    A.init();
    A.onChange(load);
    load();
}());
