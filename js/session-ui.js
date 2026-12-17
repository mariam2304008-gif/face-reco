(function () {
  const initials = n => n.trim().split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase();

  function semester(d) {
    const m = d.getMonth() + 1, y = d.getFullYear();
    if (m >= 9)  return ['Fall semester',   y + ' — ' + (y + 1)];
    if (m <= 6)  return ['Spring semester', (y - 1) + ' — ' + y];
    return ['Summer term', (y - 1) + ' — ' + y];
  }

  function tick() {
    const d = new Date();
    const day  = d.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' }).toUpperCase();
    const time = d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    document.querySelectorAll('#todayLabel').forEach(el => el.textContent = day + ' · ' + time);
  }

  function fill(data) {
    const u = data.user, n = data.unread_alerts;
    document.querySelectorAll('[data-user-name]').forEach(e => e.textContent = u.full_name);
    document.querySelectorAll('[data-user-first]').forEach(e => e.textContent = ', ' + u.full_name.trim().split(/\s+/)[0]);
    document.querySelectorAll('[data-user-initials]').forEach(e => e.textContent = initials(u.full_name));
    document.querySelectorAll('[data-user-dept]').forEach(e => e.textContent = u.department);
    document.querySelectorAll('[data-unread-count]').forEach(e => { e.textContent = n; e.hidden = n === 0; });
    document.querySelectorAll('.top-alert i').forEach(e => e.hidden = n === 0);

    const [name, years] = semester(new Date());
    document.querySelectorAll('[data-sem-name]').forEach(e => e.textContent = name);
    document.querySelectorAll('[data-sem-years]').forEach(e => e.textContent = years);
  }

  tick(); setInterval(tick, 1000);

  window.clReady = fetch('../api/me.php', { credentials: 'same-origin' })
    .then(r => {
      if (r.status === 401) { location.href = 'Login.html'; return new Promise(() => {}); }
      return r.json();
    })
    .then(d => { if (!d.success) throw new Error(d.message); fill(d); return d.user; });
})();