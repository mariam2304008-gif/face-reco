// CampusLens admin pages: shared API client, formatting helpers and the admin shell.
// Everything comes from the PHP/MySQL backend (api/admin.php). Nothing is stored in the browser.
(function () {
    'use strict';

    var ENDPOINT = '../api/admin.php';
    var SLA_HOURS = 48;
    var MINUTE = 60000;
    var HOUR = 3600000;
    var POLL_MS = 15000;

    var csrfToken = '';
    var listeners = [];
    var started = false;

    /* ---------- API client ---------- */

    function goToLogin() {
        window.location.replace('Login.html');
        return new Promise(function () {});          // never settles: the page is leaving
    }

    function query(action, params) {
        var text = 'action=' + encodeURIComponent(action);
        Object.keys(params || {}).forEach(function (key) {
            var value = params[key];
            if (value !== undefined && value !== null && value !== '') text += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(value);
        });
        return text;
    }

    function request(action, method, params, body) {
        var init = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
        if (method !== 'GET') {
            init.headers['Content-Type'] = 'application/json';
            init.headers['X-CSRF-Token'] = csrfToken;
            init.body = JSON.stringify(body || {});
        }
        return fetch(ENDPOINT + '?' + query(action, params), init).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (json) {
                var message = json && json.error && json.error.message;
                if (response.status === 401 || (response.status === 403 && /administrator/i.test(message || ''))) return goToLogin();
                if (!response.ok || !json || !json.success) {
                    var error = new Error(message || 'Request failed (' + response.status + ').');
                    error.status = response.status;
                    error.field = json && json.error && json.error.field;
                    throw error;
                }
                return json.data;
            });
        });
    }

    var ready = request('bootstrap', 'GET').then(function (data) {
        csrfToken = data.csrfToken;
        applyAdmin(data.admin);
        applyBadges(data.badges);
        return data;
    });

    function get(action, params) { return ready.then(function () { return request(action, 'GET', params); }); }
    function post(action, body) { return ready.then(function () { return request(action, 'POST', null, body); }); }
    function downloadUrl(action, params) { return ENDPOINT + '?' + query(action, params); }

    // Starts a server-generated CSV download without leaving the page.
    function download(action, params) {
        var link = document.createElement('a');
        link.href = downloadUrl(action, params);
        link.rel = 'noopener';
        document.body.appendChild(link);
        link.click();
        link.remove();
    }

    /* ---------- formatting helpers ---------- */

    function escapeHTML(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            var replacements = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
            return replacements[character];
        });
    }

    function pad2(number) { return String(number).padStart(2, '0'); }

    function localDateValue(timestamp) {
        var date = timestamp ? new Date(timestamp) : new Date();
        return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
    }

    function formatShortDate(dateText) {
        return new Date(dateText + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    }

    function formatDateTime(timestamp) {
        var date = new Date(timestamp);
        return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) + ' · ' +
            date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }

    function formatClock(timeText) {
        var parts = String(timeText).split(':');
        var hours = Number(parts[0]);
        return ((hours + 11) % 12 + 1) + ':' + parts[1] + ' ' + (hours >= 12 ? 'PM' : 'AM');
    }

    function formatDuration(milliseconds) {
        var total = Math.abs(milliseconds);
        var days = Math.floor(total / (24 * HOUR));
        var hours = Math.floor((total % (24 * HOUR)) / HOUR);
        var minutes = Math.floor((total % HOUR) / MINUTE);
        if (days > 0) return days + 'd ' + hours + 'h';
        if (hours > 0) return hours + 'h ' + minutes + 'm';
        return Math.max(minutes, 1) + 'm';
    }

    function initialsOf(name) {
        return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (part) {
            return part.charAt(0).toUpperCase();
        }).join('');
    }

    // The server sends "how many seconds ago" (computed with the database clock). Turning that into a
    // browser timestamp keeps every "x ago" label correct even if this computer's clock is wrong.
    function at(ageSeconds) { return Date.now() - Number(ageSeconds || 0) * 1000; }
    function timeAgo(timestamp) { return formatDuration(Date.now() - timestamp) + ' ago'; }

    /* ---------- admin shell: name, badges, clock, polling ---------- */

    function applyAdmin(admin) {
        if (!admin) return;
        document.querySelectorAll('.student-mini strong').forEach(function (element) { element.textContent = admin.name; });
        document.querySelectorAll('.student-mini .avatar, .top-avatar').forEach(function (element) {
            element.textContent = initialsOf(admin.name);
            if (element.classList.contains('top-avatar')) element.title = admin.name;
        });
    }

    function applyBadges(badges) {
        if (!badges) return;
        document.querySelectorAll('[data-unread-count]').forEach(function (badge) {
            badge.textContent = String(badges.unreadAlerts);
            badge.hidden = badges.unreadAlerts === 0;
        });
        document.querySelectorAll('[data-pending-count]').forEach(function (badge) {
            badge.textContent = String(badges.pending);
            badge.hidden = badges.pending === 0;
            badge.classList.toggle('danger', badges.breached > 0);
        });
        document.querySelectorAll('.top-alert i').forEach(function (dot) { dot.hidden = badges.unreadAlerts === 0; });
    }

    function refreshBadges() {
        return get('badges').then(applyBadges).catch(function () { /* keep the old numbers */ });
    }

    function tickClock() {
        var label = document.getElementById('todayLabel');
        if (!label) return;
        var now = new Date();
        label.textContent = (now.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' }) + ' · ' +
            now.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' })).toUpperCase();
    }

    function onChange(callback) { listeners.push(callback); }

    // Reloads the shell badges and asks every page to reload and redraw its data.
    function notifyChange() {
        return Promise.all([refreshBadges()].concat(listeners.map(function (callback) {
            try { return Promise.resolve(callback()); } catch (error) { return Promise.reject(error); }
        }))).catch(function () { /* each page shows its own errors */ });
    }

    function init() {
        if (started) return ready;
        started = true;
        tickClock();
        setInterval(tickClock, 1000);
        setInterval(function () { if (!document.hidden) notifyChange(); }, POLL_MS);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) notifyChange(); });
        return ready;
    }

    window.CampusLensAdmin = {
        SLA_HOURS: SLA_HOURS,
        ready: ready, get: get, post: post, downloadUrl: downloadUrl, download: download,
        escapeHTML: escapeHTML, localDateValue: localDateValue, formatShortDate: formatShortDate,
        formatDateTime: formatDateTime, formatClock: formatClock, formatDuration: formatDuration,
        initialsOf: initialsOf, at: at, timeAgo: timeAgo,
        onChange: onChange, notifyChange: notifyChange, refreshBadges: refreshBadges, init: init
    };
}());

document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.querySelector('.sidebar'); // match your sidebar selector
  if (!sidebar) return;

  // Restore saved state across all pages
  if (localStorage.getItem('sidebarCollapsed') === 'true') {
    sidebar.classList.add('is-collapsed');
  }

  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'sidebar-toggle';
  btn.setAttribute('aria-label', 'Toggle sidebar');
  btn.textContent = '☰';

  btn.addEventListener('click', () => {
    const collapsed = sidebar.classList.toggle('is-collapsed');
    localStorage.setItem('sidebarCollapsed', collapsed);
  });

  sidebar.prepend(btn);
});