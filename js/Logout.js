/* CampusLens: adds a "Log out" button to the sidebar of every signed-in page (student AND admin).
 * One line per page, anywhere before </body>:   <script src="../js/logout.js" defer></script>
 * It ends the PHP session through api/auth.php ({action:"logout"}) and returns to Login.html.
 */
(function () {
  'use strict';

  var LOGIN_PAGE = 'Login.html';
  var ICON = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" ' +
             'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
             '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>';

  function addStyles() {
    if (document.getElementById('cl-logout-style')) return;
    var style = document.createElement('style');
    style.id = 'cl-logout-style';
    style.textContent =
      '.cl-logout{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;margin-top:12px;' +
      'padding:10px 12px;border:1px solid rgba(255,255,255,.28);border-radius:10px;background:transparent;' +
      'color:#fff;font:inherit;font-size:13px;font-weight:700;cursor:pointer;opacity:.9;transition:background .15s,opacity .15s}' +
      '.cl-logout:hover{background:rgba(255,255,255,.12);opacity:1}' +
      '.cl-logout:focus-visible{outline:2px solid #fff;outline-offset:2px}' +
      '.cl-logout:disabled{cursor:wait;opacity:.6}';
    document.head.appendChild(style);
  }

  function logout(button) {
    button.disabled = true;
    button.querySelector('span').textContent = 'Signing out…';
    var leave = function () { window.location.replace(LOGIN_PAGE); };   // replace() so Back does not return to the page
    fetch('../api/auth.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'logout' })
    }).then(leave, leave);
  }

  function inject() {
    var host = document.querySelector('.sidebar-bottom');
    if (!host || host.querySelector('[data-logout]')) return;
    addStyles();
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'cl-logout';
    button.setAttribute('data-logout', '');
    button.innerHTML = ICON + '<span>Log out</span>';
    button.addEventListener('click', function () { logout(button); });
    host.appendChild(button);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', inject);
  else inject();
  window.addEventListener('load', inject);   // re-add if another script rebuilt the sidebar
})();
