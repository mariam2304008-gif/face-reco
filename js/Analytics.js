// CampusLens admin: analytics. Needs AdminShared.js loaded first.
// Every number is calculated by api/admin.php from the real attendance records in the database.
(function () {
    'use strict';

    var A = window.CampusLensAdmin;
    if (!A) return;

    var esc = A.escapeHTML;
    var state = { range: 'week', style: 'bar' };
    var data = null;
    var TARGET = 85;

    function byId(id) { return document.getElementById(id); }
    function round1(number) { return Math.round(number * 10) / 10; }
    function pct(value) { return value === null || value === undefined ? '—' : Number(value).toFixed(1) + '%'; }
    function dateOf(text) { return new Date(text + 'T12:00:00'); }

    function clock(minutes) {
        return A.formatClock(Math.floor(minutes / 60) + ':' + ('0' + (minutes % 60)).slice(-2));
    }

    function hourLabel(minutes) {
        var hour = Math.floor(minutes / 60);
        return ((hour + 11) % 12 + 1) + (hour >= 12 ? ' PM' : ' AM');
    }

    function deltaHTML(difference) {
        if (difference === null || difference === undefined) return '<span class="delta">—</span>';
        var rounded = round1(difference);
        return '<span class="delta ' + (rounded >= 0 ? 'up' : 'down') + '">' + (rounded >= 0 ? '▲ +' : '▼ ') + rounded.toFixed(1) + '</span>';
    }

    /* ---------- attendance trend chart ---------- */

    function renderTrend() {
        // Days with no classes (weekends, holidays) come back as null and are left out of the chart.
        var series = data.series.filter(function (point) { return point.value !== null; }).map(function (point) {
            return { date: dateOf(point.date), value: point.value };
        });
        var holder = byId('trendChart');
        if (!series.length) {
            holder.innerHTML = '<p class="chart-empty">No attendance has been recorded in this period yet.</p>';
            return series;
        }

        var W = 720, H = 280, L = 42, R = 14, T = 16, B = 34;
        var iw = W - L - R;
        var ih = H - T - B;
        var min = 50;
        var max = 100;
        var step = iw / series.length;
        var parts = [];

        function y(value) { return T + ih - ((Math.max(min, value) - min) / (max - min)) * ih; }

        [50, 60, 70, 80, 90, 100].forEach(function (tick) {
            parts.push('<line class="grid" x1="' + L + '" x2="' + (W - R) + '" y1="' + y(tick).toFixed(1) + '" y2="' + y(tick).toFixed(1) + '"/>' +
                '<text class="axis" x="' + (L - 8) + '" y="' + (y(tick) + 4).toFixed(1) + '" text-anchor="end">' + tick + '%</text>');
        });
        parts.push('<line class="target" x1="' + L + '" x2="' + (W - R) + '" y1="' + y(TARGET).toFixed(1) + '" y2="' + y(TARGET).toFixed(1) + '"/>' +
            '<text class="target-label" x="' + (W - R - 4) + '" y="' + (y(TARGET) - 6).toFixed(1) + '" text-anchor="end">' + TARGET + '% requirement</text>');

        var points = [];
        series.forEach(function (point, index) {
            var cx = L + step * index + step / 2;
            var low = point.value < TARGET;
            var tip = point.date.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' }) + ': ' + point.value.toFixed(1) + '% attendance';

            if (state.style === 'bar') {
                var barWidth = Math.min(40, step * 0.62);
                parts.push('<rect class="bar' + (low ? ' low' : '') + '" x="' + (cx - barWidth / 2).toFixed(1) + '" y="' + y(point.value).toFixed(1) + '" width="' + barWidth.toFixed(1) + '" height="' + (T + ih - y(point.value)).toFixed(1) + '" rx="4"><title>' + esc(tip) + '</title></rect>');
                if (series.length <= 7) parts.push('<text class="val" x="' + cx.toFixed(1) + '" y="' + (y(point.value) - 6).toFixed(1) + '">' + point.value.toFixed(0) + '%</text>');
            } else {
                points.push({ cx: cx, cy: y(point.value), tip: tip, low: low });
            }

            if (series.length <= 7 || (series.length - 1 - index) % 5 === 0) {
                var label = series.length <= 7
                    ? point.date.toLocaleDateString('en-US', { weekday: 'short' })
                    : point.date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
                parts.push('<text class="axis" x="' + cx.toFixed(1) + '" y="' + (H - 11) + '" text-anchor="middle">' + esc(label) + '</text>');
            }
        });

        if (state.style === 'line' && points.length) {
            var path = points.map(function (p, i) { return (i ? 'L' : 'M') + p.cx.toFixed(1) + ' ' + p.cy.toFixed(1); }).join(' ');
            parts.push('<path class="area" d="' + path + ' L' + points[points.length - 1].cx.toFixed(1) + ' ' + (T + ih) + ' L' + points[0].cx.toFixed(1) + ' ' + (T + ih) + ' Z"/>');
            parts.push('<path class="line" d="' + path + '"/>');
            points.forEach(function (p) {
                parts.push('<circle class="dot' + (p.low ? ' low' : '') + '" cx="' + p.cx.toFixed(1) + '" cy="' + p.cy.toFixed(1) + '" r="' + (series.length <= 7 ? 4.5 : 3) + '"><title>' + esc(p.tip) + '</title></circle>');
            });
        }

        var values = series.map(function (p) { return p.value; });
        var summary = 'Attendance rate for ' + series.length + ' class days, from ' + Math.min.apply(null, values).toFixed(1) + '% to ' + Math.max.apply(null, values).toFixed(1) + '%';
        holder.innerHTML = '<svg class="chart-svg" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc(summary) + '">' + parts.join('') + '</svg>';
        return series;
    }

    /* ---------- department table ---------- */

    function renderDepartments() {
        var rows = data.departments.rows;
        var uni = data.departments.university;

        var html = rows.map(function (row) {
            var rate = row.rate;
            return '<tr>' +
                '<td class="course-cell"><strong>' + esc(row.name) + '</strong></td>' +
                '<td class="time-cell">' + row.students.toLocaleString('en-US') + '</td>' +
                '<td><div class="attend-cell"><span class="mini-track' + (rate !== null && rate < TARGET ? ' low' : '') + '"><span style="width:' + (rate === null ? 0 : rate.toFixed(1)) + '%"></span></span><strong class="time-cell">' + pct(rate) + '</strong></div></td>' +
                '<td class="time-cell">' + pct(row.onTime) + '</td>' +
                '<td class="time-cell">' + pct(row.late) + '</td>' +
                '<td class="time-cell">' + pct(row.absent) + '</td>' +
                '<td>' + deltaHTML(row.delta) + '</td></tr>';
        }).join('');

        html += '<tr class="total-row"><td>University</td><td class="time-cell">' + uni.students.toLocaleString('en-US') + '</td>' +
            '<td class="time-cell">' + pct(uni.rate) + '</td><td class="time-cell">' + pct(uni.onTime) + '</td>' +
            '<td class="time-cell">' + pct(uni.late) + '</td><td class="time-cell">' + pct(uni.absent) + '</td>' +
            '<td>' + deltaHTML(uni.delta) + '</td></tr>';

        byId('deptRows').innerHTML = html;
    }

    /* ---------- peak entry times ---------- */

    var LEVEL_PILL = { congested: ['breached', 'Congested'], busy: ['warning', 'Busy'], normal: ['ok', 'Normal'] };
    function level(perMinute) { return perMinute >= 5.5 ? 'congested' : (perMinute >= 3.5 ? 'busy' : 'normal'); }

    function renderPeak() {
        var peak = data.peak;
        var has = peak.buckets.length > 0;
        byId('peakEmpty').hidden = has;
        byId('peakBody').hidden = !has;
        if (!has) return;

        // continuous 10-minute slots, padded to whole half hours
        var first = peak.buckets[0].startMinute;
        var last = peak.buckets[peak.buckets.length - 1].startMinute;
        var minT = Math.floor((first - 10) / 30) * 30;
        var maxT = Math.ceil((last + 20) / 30) * 30;
        var byStart = {};
        peak.buckets.forEach(function (bucket) { byStart[bucket.startMinute] = bucket; });
        var slots = [];
        for (var t = minT; t < maxT; t += 10) slots.push({ start: t, bucket: byStart[t] || null });

        var W = 720, H = 250, L = 40, R = 14, T = 14, B = 30;
        var iw = W - L - R;
        var ih = H - T - B;
        var top = Math.max(5, Math.ceil(Math.max.apply(null, peak.buckets.map(function (b) { return b.avgEntries; })) / 5) * 5);
        var step = iw / slots.length;
        var parts = [];

        function y(value) { return T + ih - (value / top) * ih; }

        for (var g = 0; g <= 4; g += 1) {
            var tick = top / 4 * g;
            parts.push('<line class="grid" x1="' + L + '" x2="' + (W - R) + '" y1="' + y(tick).toFixed(1) + '" y2="' + y(tick).toFixed(1) + '"/>' +
                '<text class="axis" x="' + (L - 8) + '" y="' + (y(tick) + 4).toFixed(1) + '" text-anchor="end">' + (Math.round(tick * 10) / 10) + '</text>');
        }
        slots.forEach(function (slot, index) {
            var x = L + index * step;
            if (slot.bucket) {
                var bucket = slot.bucket;
                var tip = clock(slot.start) + ' – ' + clock(slot.start + 10) + ' · ' + bucket.avgEntries + ' entries per day' +
                    (bucket.busiestRoom ? ' · busiest doorway ' + bucket.busiestRoom + ' (' + bucket.busiestPerMin.toFixed(1) + '/min)' : '');
                parts.push('<rect class="pbar ' + level(bucket.busiestPerMin) + '" x="' + (x + step * 0.1).toFixed(1) + '" y="' + y(bucket.avgEntries).toFixed(1) + '" width="' + (step * 0.8).toFixed(1) + '" height="' + (T + ih - y(bucket.avgEntries)).toFixed(1) + '" rx="2"><title>' + esc(tip) + '</title></rect>');
            }
            if (slot.start % 60 === 0) parts.push('<text class="axis" x="' + (x + step / 2).toFixed(1) + '" y="' + (H - 9) + '" text-anchor="middle">' + hourLabel(slot.start) + '</text>');
        });
        byId('peakChart').innerHTML = '<svg class="chart-svg" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Average students checking in per 10 minutes through the day">' + parts.join('') + '</svg>';

        byId('hotspotList').innerHTML = peak.doors.slice(0, 5).map(function (door, index) {
            var pill = LEVEL_PILL[door.level] || LEVEL_PILL.normal;
            return '<li class="hotspot-item"><span class="hotspot-rank">' + (index + 1) + '</span>' +
                '<span class="hotspot-copy"><strong>' + esc(door.room) + ' <span class="code-chip">' + esc(door.code) + '</span></strong>' +
                '<small>' + esc(clock(door.windowStartMinute) + ' – ' + clock(door.windowStartMinute + 10)) + ' · ' + door.entries + ' entries · ' + door.perMin.toFixed(1) + ' per min' + (door.cameraOffline ? ' · camera offline' : '') + '</small></span>' +
                '<span class="sla-pill ' + pill[0] + '">' + pill[1] + '</span></li>';
        }).join('');
    }

    /* ---------- summary cards + render ---------- */

    function renderSummary(days) {
        var s = data.summary;

        if (s.averageRate === null) {
            byId('sumAvg').textContent = '—';
            byId('sumAvgFoot').innerHTML = '<span>No attendance recorded yet</span>';
        } else {
            byId('sumAvg').innerHTML = s.averageRate.toFixed(1) + '<span class="value-percent">%</span>';
            byId('sumAvgFoot').innerHTML = (s.delta === null ? '' : deltaHTML(s.delta)) + '<span>' + (s.delta === null ? 'No earlier period to compare' : 'vs previous ' + days + ' days') + '</span>';
        }

        if (s.bestDay) {
            byId('sumBest').textContent = dateOf(s.bestDay.date).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
            byId('sumBestFoot').textContent = s.bestDay.value.toFixed(1) + '% attendance';
        } else {
            byId('sumBest').textContent = '—';
            byId('sumBestFoot').textContent = 'No class days in this period';
        }

        if (s.lowestDepartment) {
            byId('sumDept').textContent = s.lowestDepartment.name;
            byId('sumDeptFoot').textContent = s.lowestDepartment.rate.toFixed(1) + '% · ' + (s.lowestDepartment.rate < TARGET ? 'below' : 'above') + ' the ' + TARGET + '% requirement';
        } else {
            byId('sumDept').textContent = '—';
            byId('sumDeptFoot').textContent = 'No department data yet';
        }

        var door = s.busiestDoor;
        byId('sumDoor').textContent = door ? door.room : '—';
        byId('sumDoorFoot').textContent = door
            ? clock(door.windowStartMinute) + ' – ' + clock(door.windowStartMinute + 10) + ' · ' + door.perMin.toFixed(1) + ' per min'
            : 'No check-ins recorded';
    }

    function render() {
        if (!data) return;
        var days = state.range === 'week' ? 7 : 30;
        TARGET = data.target || 85;

        document.querySelectorAll('[data-range]').forEach(function (tab) {
            var active = tab.getAttribute('data-range') === state.range;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-pressed', String(active));
        });
        document.querySelectorAll('[data-style]').forEach(function (tab) {
            var active = tab.getAttribute('data-style') === state.style;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-pressed', String(active));
        });
        byId('trendPill').textContent = 'Last ' + days + ' days';

        renderTrend();
        renderDepartments();
        renderPeak();
        renderSummary(days);
    }

    function load() {
        return A.get('analytics', { range: state.range }).then(function (payload) {
            data = payload;
            render();
        }).catch(function (error) {
            byId('trendChart').innerHTML = '<p class="chart-empty">Could not load analytics: ' + esc(error.message) + '</p>';
        });
    }

    document.querySelectorAll('[data-range]').forEach(function (tab) {
        tab.addEventListener('click', function () { state.range = tab.getAttribute('data-range'); load(); });
    });
    document.querySelectorAll('[data-style]').forEach(function (tab) {
        tab.addEventListener('click', function () { state.style = tab.getAttribute('data-style'); render(); });
    });

    A.init();
    A.onChange(load);
    load();
}());
