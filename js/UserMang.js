// CampusLens admin: students and face-recognition management. Needs AdminShared.js loaded first.
// The roster, attendance history, suspensions and re-scan requests are all stored in the database (api/admin.php).
(function () {
    'use strict';

    var A = window.CampusLensAdmin;
    if (!A) return;

    var esc = A.escapeHTML;
    var DAY = 86400000;
    var PAGE_SIZE = 10;

    var students = [];                     // whole roster from the server (up to 500 students)
    var counts = { total: 0, enrolled: 0, pending: 0, suspended: 0 };
    var departments = [];
    var truncated = false;
    var loaded = false;
    var state = { filter: 'all', search: '', dept: 'all', sort: 'name', limit: PAGE_SIZE };
    var activeId = null;
    var deptSignature = '';
    var toastTimer = null;
    var scanMode = 'request';

    function byId(id) { return document.getElementById(id); }

    function showToast(message) {
        var toast = byId('adminToast');
        toast.textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('show'); }, 4200);
    }

    /* ---------- data ---------- */

    function findStudent(id) {
        for (var i = 0; i < students.length; i += 1) {
            if (String(students[i].id) === String(id)) return students[i];
        }
        return null;
    }

    function load() {
        return A.get('users', { limit: 500 }).then(function (payload) {
            students = payload.students.map(function (student) {
                student.lastActiveAt = student.lastActiveAgeSeconds === null ? null : A.at(student.lastActiveAgeSeconds);
                return student;
            });
            counts = payload.counts;
            departments = payload.departments;
            truncated = payload.truncated;
            loaded = true;
            render();
        }).catch(function (error) {
            byId('liveSyncLabel').textContent = 'Could not refresh · ' + error.message;
        });
    }

    /* ---------- formatting ---------- */

    function lastActiveParts(timestamp, now) {
        if (!timestamp) return { main: 'Never', sub: 'No sign-in yet' };
        var date = new Date(timestamp);
        var today = new Date(now);
        var startOfToday = new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime();
        var time = date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
        var main;
        if (timestamp >= startOfToday) main = 'Today, ' + time;
        else if (timestamp >= startOfToday - DAY) main = 'Yesterday, ' + time;
        else main = A.formatShortDate(A.localDateValue(timestamp));
        return { main: main, sub: A.formatDuration(now - timestamp) + ' ago' };
    }

    /* ---------- rendering ---------- */

    function matchesFilter(student) {
        if (state.filter === 'enrolled') return student.faceStatus === 'enrolled';
        if (state.filter === 'pending') return student.faceStatus === 'pending';
        if (state.filter === 'suspended') return !student.active;
        return true;
    }

    function matchesSearch(student) {
        if (!state.search) return true;
        var haystack = (student.name + ' ' + student.universityId + ' ' + student.email + ' ' + student.department).toLowerCase();
        return haystack.indexOf(state.search) !== -1;
    }

    function sortStudents(list) {
        list.sort(function (a, b) {
            if (state.sort === 'active') return (b.lastActiveAt || 0) - (a.lastActiveAt || 0);
            if (state.sort === 'pending') {
                var pendingA = a.faceStatus === 'pending' ? 0 : 1;
                var pendingB = b.faceStatus === 'pending' ? 0 : 1;
                if (pendingA !== pendingB) return pendingA - pendingB;
            }
            return a.name.localeCompare(b.name);
        });
        return list;
    }

    var ICONS = {
        history: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
        scan: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"/><circle cx="12" cy="11" r="2.5"/><path d="M8 17c1-2 2.2-2.5 4-2.5s3 .5 4 2.5"/></svg>',
        suspend: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/></svg>',
        restore: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12.5 3 3 5-6"/></svg>'
    };

    function actionButton(kind, label, id, extraClass) {
        return '<button class="um-btn ' + (extraClass || '') + '" type="button" data-action="' + kind + '" data-id="' + esc(id) + '" title="' + esc(label) + '" aria-label="' + esc(label) + '">' +
            ICONS[kind === 'toggle' ? (extraClass === 'success' ? 'restore' : 'suspend') : kind] + '<span class="um-btn-label">' + esc(label) + '</span></button>';
    }

    function render() {
        if (!loaded) return;
        var now = Date.now();
        var rate = counts.total ? Math.round((counts.enrolled / counts.total) * 100) : 0;

        byId('umTotal').textContent = String(counts.total);
        byId('umEnrolled').innerHTML = counts.enrolled + '<span class="summary-total">/' + counts.total + '</span>';
        byId('umRateTrack').style.width = rate + '%';
        byId('umRateFoot').textContent = rate + '% of students enrolled';
        byId('umPending').textContent = String(counts.pending).padStart(2, '0');
        byId('umSuspended').textContent = String(counts.suspended).padStart(2, '0');

        // one encrypted face template is stored per enrolled student
        var latest = 0;
        students.forEach(function (student) { if (student.enrolledAt && student.enrolledAt > latest) latest = student.enrolledAt; });
        byId('dbEmbeddings').textContent = String(counts.enrolled);
        byId('dbStudents').textContent = String(counts.enrolled);
        byId('dbIndexed').textContent = latest ? A.formatDateTime(latest) : 'Never';

        var tabCounts = { all: counts.total, enrolled: counts.enrolled, pending: counts.pending, suspended: counts.suspended };
        document.querySelectorAll('[data-count]').forEach(function (element) {
            element.textContent = String(tabCounts[element.getAttribute('data-count')]);
        });
        document.querySelectorAll('[data-um-filter]').forEach(function (tab) {
            var isActive = tab.getAttribute('data-um-filter') === state.filter;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-pressed', String(isActive));
        });

        // Rebuild the department list only when it changes, so an open dropdown is not reset.
        var signature = departments.join('|');
        var deptSelect = byId('deptFilter');
        if (signature !== deptSignature) {
            deptSignature = signature;
            deptSelect.innerHTML = '<option value="all">All departments</option>' + departments.map(function (department) {
                return '<option value="' + esc(department) + '">' + esc(department) + '</option>';
            }).join('');
        }
        if (state.dept !== 'all' && departments.indexOf(state.dept) === -1) state.dept = 'all';
        deptSelect.value = state.dept;

        var filtered = sortStudents(students.filter(function (student) {
            return matchesFilter(student) && matchesSearch(student) && (state.dept === 'all' || student.department === state.dept);
        }));
        var visible = filtered.slice(0, state.limit);

        byId('studentRows').innerHTML = visible.map(function (student) {
            var activity = lastActiveParts(student.lastActiveAt, now);
            var isEnrolled = student.faceStatus === 'enrolled';
            var faceNote = isEnrolled
                ? (student.enrolledAt ? 'Enrolled ' + A.formatShortDate(A.localDateValue(student.enrolledAt)) : 'Enrolled')
                : 'Not enrolled yet';

            var tag = student.active ? '' : '<span class="um-tag" title="' + esc(student.suspendReason || 'Suspended by an administrator') + '">Suspended</span>';
            var toggle = student.active
                ? actionButton('toggle', 'Suspend', student.id, 'danger')
                : actionButton('toggle', 'Reactivate', student.id, 'success');

            return '<tr class="' + (student.active ? '' : 'um-suspended') + '">' +
                '<td class="um-student" data-label="Student"><div class="um-person"><span class="sla-avatar">' + esc(A.initialsOf(student.name)) + '</span>' +
                '<span class="um-person-copy"><strong>' + esc(student.name) + tag + '</strong><small>' + esc(student.email) + '</small></span></div></td>' +
                '<td class="time-cell" data-label="ID">' + esc(student.universityId) + '</td>' +
                '<td data-label="Department">' + esc(student.department) + '</td>' +
                '<td data-label="Face data"><span class="um-cell-stack"><span class="status-badge status-' + (isEnrolled ? 'enrolled' : 'pending') + '">' + (isEnrolled ? 'Enrolled' : 'Pending') + '</span><small class="cell-note">' + esc(faceNote) + '</small></span></td>' +
                '<td data-label="Last active"><span class="um-cell-stack"><span class="um-main">' + esc(activity.main) + '</span><small class="cell-note">' + esc(activity.sub) + '</small></span></td>' +
                '<td class="um-actions-cell" data-label="Actions"><div class="um-actions">' +
                actionButton('history', 'History', student.id) + actionButton('scan', 'Re-scan', student.id) + toggle +
                '</div></td></tr>';
        }).join('');

        byId('studentsEmpty').hidden = filtered.length > 0;
        byId('studentsTableWrap').hidden = filtered.length === 0;
        byId('loadMoreWrap').hidden = visible.length >= filtered.length;
        byId('studentsFooter').textContent = 'Showing ' + visible.length + ' of ' + filtered.length + ' student' + (filtered.length === 1 ? '' : 's') +
            (filtered.length !== students.length ? ' (' + students.length + ' loaded)' : '') +
            (truncated ? ' · only the first 500 students are loaded, use search to narrow down' : '');
        byId('liveSyncLabel').textContent = 'Live · updated ' + new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    /* ---------- dialogs ---------- */

    function openDialog(dialog) {
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
    }

    function closeDialog(dialog) {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    }

    document.addEventListener('click', function (event) {
        var closer = event.target.closest('[data-close-dialog]');
        if (closer) {
            var owner = closer.closest('dialog');
            if (owner) closeDialog(owner);
            return;
        }
        if (event.target.tagName === 'DIALOG') closeDialog(event.target);   // click on the dim backdrop
    });

    /* ---------- attendance history (real records) ---------- */

    function openHistory(id) {
        var student = findStudent(id);
        if (!student) return;

        byId('historyHeading').textContent = student.name;
        byId('historySub').textContent = 'ID ' + student.universityId + ' · ' + student.department;
        byId('historyRows').innerHTML = '';
        byId('historyChips').hidden = true;
        byId('historyEmpty').hidden = true;
        byId('historyTableWrap').hidden = true;
        openDialog(byId('historyDialog'));

        A.get('user-history', { id: student.id }).then(function (payload) {
            var records = payload.records;
            var tally = payload.summary;
            var attended = tally.present + tally.late;
            var rate = records.length ? Math.round((attended / records.length) * 100) : 0;

            byId('historyChips').innerHTML = [
                ['Sessions', records.length], ['Present', tally.present], ['Late', tally.late], ['Absent', tally.absent], ['Rate', records.length ? rate + '%' : '—']
            ].map(function (chip) {
                return '<div class="um-chip"><strong>' + esc(chip[1]) + '</strong><span>' + esc(chip[0]) + '</span></div>';
            }).join('');

            byId('historyRows').innerHTML = records.map(function (record) {
                var weekday = new Date(record.date + 'T12:00:00').toLocaleDateString('en-US', { weekday: 'short' });
                var statusName = record.status.charAt(0).toUpperCase() + record.status.slice(1);
                return '<tr>' +
                    '<td class="date-cell">' + esc(A.formatShortDate(record.date)) + '<small>' + esc(weekday) + '</small></td>' +
                    '<td class="course-cell"><strong>' + esc(record.course) + '</strong><small>' + esc(record.code + ' · ' + record.room) + '</small></td>' +
                    '<td class="time-cell">' + esc(record.checkIn) + '</td>' +
                    '<td class="time-cell">' + esc(record.checkOut) + '</td>' +
                    '<td><span class="status-badge status-' + esc(record.status) + '">' + esc(statusName) + '</span>' + (record.corrected ? '<small class="cell-note">Corrected by admin</small>' : '') + '</td>' +
                    '</tr>';
            }).join('');

            byId('historyTableWrap').hidden = records.length === 0;
            byId('historyEmpty').hidden = records.length > 0;
            byId('historyChips').hidden = records.length === 0;
        }).catch(function (error) {
            closeDialog(byId('historyDialog'));
            showToast(error.message);
        });
    }

    /* ---------- request a new face scan ---------- */

    var scanDialog = byId('scanDialog');

    function setSteps(states) {
        document.querySelectorAll('#scanSteps li').forEach(function (item, index) {
            item.className = states[index] || 'idle';
        });
    }

    function setScanNote(text, isWarning) {
        var note = byId('scanNote');
        note.textContent = text;
        note.classList.toggle('warn', Boolean(isWarning));
    }

    function setScanPrimary(label, mode, disabled) {
        var button = byId('scanPrimary');
        button.textContent = label;
        button.disabled = Boolean(disabled);
        scanMode = mode;
    }

    function openScan(id) {
        var student = findStudent(id);
        if (!student) return;
        activeId = String(student.id);
        byId('scanHeading').textContent = student.name;
        byId('scanSub').textContent = 'ID ' + student.universityId + ' · ' + student.department;
        setSteps(['idle', 'idle', 'idle']);

        if (!student.active) {
            setScanNote('This account is suspended. Reactivate it before sending an onboarding request.', true);
            setScanPrimary('Send re-scan request', 'request', true);
        } else if (student.faceStatus === 'enrolled') {
            setScanNote('Sending a re-scan request marks this student\u2019s face data as pending until they complete a new scan. Face check-ins pause in the meantime.', true);
            setScanPrimary('Send re-scan request', 'request', false);
        } else {
            setScanNote('This student has not enrolled face data yet. Send them a reminder to complete their face scan.', false);
            setScanPrimary('Send onboarding request', 'request', false);
        }
        openDialog(scanDialog);
    }

    function sendScanRequest() {
        var id = activeId;
        setScanPrimary('Sending...', 'request', true);
        setScanNote('Sending the request...', false);
        setSteps(['doing', 'idle', 'idle']);

        A.post('user-scan-request', { id: Number(id) }).then(function (payload) {
            setSteps(['done', 'done', 'doing']);
            setScanNote('Request sent. The student sees it in their Alerts and finishes the scan from the Register Face page.', false);
            setScanPrimary('Done', 'close', false);
            showToast('Onboarding request sent to ' + payload.student.name + '.');
            return load();
        }).catch(function (error) {
            setSteps(['idle', 'idle', 'idle']);
            setScanNote(error.message, true);
            setScanPrimary('Send re-scan request', 'request', false);
        });
    }

    byId('scanPrimary').addEventListener('click', function () {
        if (scanMode === 'close') closeDialog(scanDialog);
        else sendScanRequest();
    });

    /* ---------- suspend / reactivate ---------- */

    var suspendDialog = byId('suspendDialog');
    var suspendReason = byId('suspendReason');

    function toggleAccount(id) {
        var student = findStudent(id);
        if (!student) return;
        if (student.active) {
            activeId = String(student.id);
            byId('suspendHeading').textContent = 'Suspend ' + student.name + '?';
            byId('suspendText').textContent = 'The account will be suspended and the student will not be able to sign in. You can reactivate it at any time.';
            suspendReason.value = '';
            byId('suspendCount').textContent = '0';
            openDialog(suspendDialog);
            return;
        }
        A.post('user-restore', { id: Number(student.id) }).then(function () {
            showToast(student.name + ' was reactivated.');
            return load();
        }).catch(function (error) { showToast(error.message); });
    }

    suspendReason.addEventListener('input', function () {
        byId('suspendCount').textContent = String(suspendReason.value.length);
    });

    byId('suspendConfirm').addEventListener('click', function () {
        var reason = suspendReason.value.trim();
        var student = findStudent(activeId);
        closeDialog(suspendDialog);
        if (!student) return;
        A.post('user-suspend', { id: Number(student.id), reason: reason }).then(function () {
            showToast(student.name + ' was suspended.');
            return load();
        }).catch(function (error) { showToast(error.message); });
    });

    /* ---------- export roster (CSV built by the server) ---------- */

    function exportRoster() {
        A.download('users-export');
        showToast('Roster downloading…');
    }

    /* ---------- filters and events ---------- */

    document.querySelectorAll('[data-um-filter]').forEach(function (tab) {
        tab.addEventListener('click', function () {
            state.filter = tab.getAttribute('data-um-filter');
            state.limit = PAGE_SIZE;
            render();
        });
    });

    byId('studentSearch').addEventListener('input', function (event) {
        state.search = event.target.value.trim().toLowerCase();
        state.limit = PAGE_SIZE;
        render();
    });
    byId('deptFilter').addEventListener('change', function (event) {
        state.dept = event.target.value;
        state.limit = PAGE_SIZE;
        render();
    });
    byId('sortSelect').addEventListener('change', function (event) {
        state.sort = event.target.value;
        render();
    });
    function clearFilters() {
        state = { filter: 'all', search: '', dept: 'all', sort: state.sort, limit: PAGE_SIZE };
        byId('studentSearch').value = '';
        render();
    }
    byId('clearStudentFilters').addEventListener('click', clearFilters);
    byId('emptyClearFilters').addEventListener('click', clearFilters);
    byId('loadMore').addEventListener('click', function () {
        state.limit += PAGE_SIZE;
        render();
    });

    byId('studentRows').addEventListener('click', function (event) {
        var button = event.target.closest('[data-action]');
        if (!button) return;
        var id = button.getAttribute('data-id');
        var action = button.getAttribute('data-action');
        if (action === 'history') openHistory(id);
        else if (action === 'scan') openScan(id);
        else if (action === 'toggle') toggleAccount(id);
    });

    byId('exportRoster').addEventListener('click', exportRoster);

    /* ---------- start ---------- */

    A.init();
    A.onChange(load);   // refreshes every 15 seconds
    load();
}());
