// CampusLens admin: correction requests with SLA tracking. Needs AdminShared.js loaded first.
// Requests, reviews and student notifications live in the database (api/admin.php).
(function () {
    'use strict';

    var A = window.CampusLensAdmin;
    if (!A) return;

    var esc = A.escapeHTML;
    var HOUR = 3600000;
    var STATE_LABELS = { ok: 'On Track', warning: 'Due Soon', breached: 'SLA Breached' };

    var requests = [];          // rows from the server, newest data from the last refresh
    var loaded = false;
    var activeFilter = 'all';
    var searchText = '';
    var openId = null;
    var toastTimer = null;

    function byId(id) { return document.getElementById(id); }

    function showToast(message) {
        var toast = byId('adminToast');
        toast.textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toast.classList.remove('show'); }, 4200);
    }

    function longDate(timestamp) {
        return new Date(timestamp).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
    }

    function capitalize(text) {
        text = String(text || '');
        return text.charAt(0).toUpperCase() + text.slice(1);
    }

    function slaPill(state) {
        return '<span class="sla-pill ' + esc(state) + '">' + esc(STATE_LABELS[state]) + '</span>';
    }

    function slaNote(sla) {
        return sla.state === 'breached'
            ? 'Overdue by ' + A.formatDuration(sla.remaining)
            : 'Breaches in ' + A.formatDuration(sla.remaining);
    }

    function requestedBadge(status) {
        return '<span class="status-badge status-' + esc(String(status).toLowerCase()) + '">' + esc(status) + '</span>';
    }

    /* ---------- data ---------- */

    // SLA from the moment the server said the request was submitted (see A.at in AdminShared.js).
    function slaOf(submitted, now) {
        var remaining = A.SLA_HOURS * HOUR - (now - submitted);
        return { remaining: remaining, state: remaining < 0 ? 'breached' : (remaining <= 24 * HOUR ? 'warning' : 'ok') };
    }

    function buildRows(now) {
        var rows = requests.map(function (request) {
            var pending = request.status === 'pending';
            var submitted = request.submittedAtLocal;
            return { request: request, pending: pending, submitted: submitted, sla: pending ? slaOf(submitted, now) : null };
        });
        rows.sort(function (a, b) {
            if (a.pending !== b.pending) return a.pending ? -1 : 1;
            if (a.pending) return a.sla.remaining - b.sla.remaining;   // closest to breach first
            return (b.request.resolvedAt || b.submitted) - (a.request.resolvedAt || a.submitted);
        });
        return rows;
    }

    function matchesFilter(row) {
        if (activeFilter === 'urgent') return row.pending && row.sla.state !== 'ok';
        if (activeFilter === 'pending') return row.pending;
        if (activeFilter === 'resolved') return !row.pending;
        return true;
    }

    function matchesSearch(row) {
        if (!searchText) return true;
        var haystack = (row.request.student + ' ' + row.request.studentId + ' ' + row.request.course).toLowerCase();
        return haystack.indexOf(searchText) !== -1;
    }

    /* ---------- rendering ---------- */

    function render() {
        if (!loaded) return;
        var now = Date.now();
        var rows = buildRows(now);
        var pendingRows = rows.filter(function (row) { return row.pending; });
        var counts = { ok: 0, warning: 0, breached: 0 };
        pendingRows.forEach(function (row) { counts[row.sla.state] += 1; });

        byId('sumPending').textContent = String(pendingRows.length).padStart(2, '0');
        byId('sumOk').textContent = String(counts.ok).padStart(2, '0');
        byId('sumSoon').textContent = String(counts.warning).padStart(2, '0');
        byId('sumBreached').textContent = String(counts.breached).padStart(2, '0');
        byId('sumBreachedCard').classList.toggle('alert-card', counts.breached > 0);

        var tabCounts = {
            all: rows.length,
            urgent: counts.warning + counts.breached,
            pending: pendingRows.length,
            resolved: rows.length - pendingRows.length
        };
        document.querySelectorAll('[data-count]').forEach(function (element) {
            element.textContent = String(tabCounts[element.getAttribute('data-count')]);
        });
        document.querySelectorAll('[data-corr-filter]').forEach(function (tab) {
            var isActive = tab.getAttribute('data-corr-filter') === activeFilter;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-pressed', String(isActive));
        });

        var visible = rows.filter(function (row) { return matchesFilter(row) && matchesSearch(row); });

        byId('requestRows').innerHTML = visible.map(function (row) {
            var request = row.request;

            var slaCell;
            if (row.pending) {
                slaCell = slaPill(row.sla.state) + '<small class="cell-note">' + esc(slaNote(row.sla)) + '</small>';
            } else if (request.resolvedInSeconds !== null) {
                var took = request.resolvedInSeconds * 1000;
                slaCell = '<span class="sla-pill ' + (request.slaMet ? 'ok' : 'breached') + '">' + (request.slaMet ? 'Met SLA' : 'Missed SLA') + '</span>' +
                    '<small class="cell-note">Resolved in ' + esc(A.formatDuration(took)) + '</small>';
            } else {
                slaCell = '<small class="cell-note">Not tracked</small>';
            }

            return '<tr>' +
                '<td class="course-cell"><strong>' + esc(request.student) + '</strong><small>ID ' + esc(request.studentId) + '</small></td>' +
                '<td class="course-cell"><strong>' + esc(request.course) + '</strong><small>Class on ' + esc(A.formatShortDate(request.date)) + '</small></td>' +
                '<td>' + requestedBadge(request.requestedStatus) + '</td>' +
                '<td class="date-cell">' + esc(A.formatDateTime(row.submitted)) + '<small>' + esc(A.formatDuration(now - row.submitted)) + ' ago</small></td>' +
                '<td><span class="request-status ' + esc(request.status) + '">' + esc(capitalize(request.status)) + '</span></td>' +
                '<td>' + slaCell + '</td>' +
                '<td><button class="feed-btn" type="button" data-review="' + esc(request.id) + '">' + (row.pending ? 'Review' : 'View') + '</button></td>' +
                '</tr>';
        }).join('');

        byId('requestsEmpty').hidden = visible.length > 0;
        byId('requestsTableWrap').hidden = visible.length === 0;
        byId('requestsFooter').textContent = 'Showing ' + visible.length + ' of ' + rows.length + ' request' + (rows.length === 1 ? '' : 's');
        byId('liveSyncLabel').textContent = 'Live · updated ' + new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function load() {
        return A.get('corrections').then(function (payload) {
            requests = payload.requests.map(function (request) {
                request.submittedAtLocal = A.at(request.ageSeconds);
                return request;
            });
            loaded = true;
            render();
            // keep an open review dialog honest if someone else resolved the request meanwhile
            if (openId !== null && !dialog.open) openId = null;
        }).catch(function (error) {
            byId('liveSyncLabel').textContent = 'Could not refresh · ' + error.message;
        });
    }

    /* ---------- review dialog ---------- */

    var dialog = byId('reviewDialog');
    var noteInput = byId('reviewNote');

    function clearNoteError() {
        noteInput.closest('.field-control').classList.remove('has-error');
        noteInput.closest('.field-control').querySelector('.field-error').textContent = '';
    }

    function setNoteError(message) {
        noteInput.closest('.field-control').classList.add('has-error');
        noteInput.closest('.field-control').querySelector('.field-error').textContent = message;
        noteInput.focus();
    }

    function findRow(id) {
        var rows = buildRows(Date.now());
        for (var i = 0; i < rows.length; i += 1) {
            if (String(rows[i].request.id) === String(id)) return rows[i];
        }
        return null;
    }

    function openReview(id) {
        var row = findRow(id);
        if (!row) return;
        var request = row.request;
        var now = Date.now();
        openId = String(request.id);

        byId('reviewKicker').textContent = row.pending ? 'REVIEW REQUEST' : 'REQUEST DETAILS';
        byId('reviewHeading').textContent = request.student;
        byId('reviewSub').textContent = request.course + ' · ' + A.formatShortDate(request.date);

        var requestedDot = { present: 'present-dot', late: 'late-dot', absent: 'absent-dot' }[String(request.requestedStatus).toLowerCase()] || 'present-dot';
        var items = [
            ['Student', esc(request.student)],
            ['Student ID', '<span class="mono">' + esc(request.studentId) + '</span>'],
            ['Course', esc(request.course)],
            ['Class date', esc(longDate(new Date(request.date + 'T12:00:00').getTime()))],
            ['Requested status', '<span class="choice-dot ' + requestedDot + '"></span>' + esc(request.requestedStatus)],
            ['Submitted', esc(A.formatDateTime(row.submitted))]
        ];
        byId('reviewDetails').innerHTML = items.map(function (item) {
            return '<div><dt>' + item[0] + '</dt><dd>' + item[1] + '</dd></div>';
        }).join('');
        byId('reviewReason').textContent = request.reason || 'No reason was provided.';

        var slaBox = byId('reviewSla');
        var outcomeBox = byId('reviewOutcome');

        if (row.pending) {
            slaBox.innerHTML = slaPill(row.sla.state) +
                '<span class="review-sla-text">Submitted ' + esc(A.formatDuration(now - row.submitted)) + ' ago. ' + esc(slaNote(row.sla)) + '.</span>';
            slaBox.hidden = false;
            outcomeBox.hidden = true;
        } else {
            slaBox.hidden = true;
            var approved = request.status === 'approved';
            var by = request.resolvedBy ? ' by ' + esc(request.resolvedBy) : '';
            var when = request.resolvedAt ? ' on ' + esc(A.formatDateTime(request.resolvedAt)) : '';
            outcomeBox.className = 'outcome-box ' + request.status;
            outcomeBox.innerHTML = '<strong>' + (approved ? 'Approved' : 'Rejected') + by + when + '</strong>' +
                '<p>' + esc(request.reviewNote || (approved ? 'The attendance record was updated.' : 'No note was left.')) + '</p>';
            outcomeBox.hidden = false;
        }

        byId('noteField').hidden = !row.pending;
        byId('approveBtn').hidden = !row.pending;
        byId('rejectBtn').hidden = !row.pending;
        byId('approveBtn').disabled = false;
        byId('rejectBtn').disabled = false;
        noteInput.value = '';
        byId('noteCount').textContent = '0';
        clearNoteError();

        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
    }

    function closeReview() {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    }

    dialog.addEventListener('close', function () {
        openId = null;
        noteInput.value = '';
        clearNoteError();
    });
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) closeReview();
    });
    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', closeReview);
    });
    noteInput.addEventListener('input', function () {
        byId('noteCount').textContent = String(noteInput.value.length);
        clearNoteError();
    });

    /* ---------- approve / reject (the server applies the change and notifies the student) ---------- */

    function submitDecision(decision) {
        clearNoteError();
        var note = noteInput.value.trim();
        if (decision === 'rejected' && note.length < 5) {
            setNoteError('Add a short reason for the student (at least 5 characters).');
            return;
        }
        var id = openId;
        byId('approveBtn').disabled = true;
        byId('rejectBtn').disabled = true;

        A.post('correction-resolve', { id: Number(id), decision: decision, note: note }).then(function (result) {
            closeReview();
            var verb = decision === 'approved' ? 'Approved' : 'Rejected';
            showToast(verb + ' ' + result.request.student + '\u2019s request. The student was notified in their Alerts.');
            return A.notifyChange();   // reloads this page's list and the sidebar badges
        }).catch(function (error) {
            if (error.status === 409) {
                closeReview();
                showToast('That request was already resolved.');
                return A.notifyChange();
            }
            if (error.field === 'note') { setNoteError(error.message); }
            else { closeReview(); showToast(error.message); }
            byId('approveBtn').disabled = false;
            byId('rejectBtn').disabled = false;
        });
    }

    byId('approveBtn').addEventListener('click', function () { submitDecision('approved'); });
    byId('rejectBtn').addEventListener('click', function () { submitDecision('rejected'); });

    /* ---------- filters, search, row actions ---------- */

    document.querySelectorAll('[data-corr-filter]').forEach(function (tab) {
        tab.addEventListener('click', function () {
            activeFilter = tab.getAttribute('data-corr-filter');
            render();
        });
    });

    byId('requestSearch').addEventListener('input', function (event) {
        searchText = event.target.value.trim().toLowerCase();
        render();
    });

    byId('clearRequestFilters').addEventListener('click', function () {
        activeFilter = 'all';
        searchText = '';
        byId('requestSearch').value = '';
        render();
    });

    byId('requestRows').addEventListener('click', function (event) {
        var button = event.target.closest('[data-review]');
        if (button) openReview(button.getAttribute('data-review'));
    });

    /* ---------- start ---------- */

    var query = new URLSearchParams(window.location.search);
    var filterParam = query.get('filter');
    if (['all', 'urgent', 'pending', 'resolved'].indexOf(filterParam) !== -1) activeFilter = filterParam;

    A.init();
    A.onChange(load);
    load().then(function () {
        var idParam = query.get('id');
        if (idParam) openReview(idParam);   // used by the dashboard's SLA watchlist and the alert "Review" links
    });
}());
