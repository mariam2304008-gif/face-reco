/* CampusLens admin API client.
 * Include on any admin page BEFORE that page's own script:   <script src="../js/AdminApi.js"></script>
 *
 *   CampusLensAdmin.ready                      -> Promise resolved after login check ({csrfToken, admin, badges}); redirects to Login.html if not an admin
 *   CampusLensAdmin.get('dashboard')           -> Promise<data>
 *   CampusLensAdmin.get('users', {filter: 'pending', q: 'sara'})
 *   CampusLensAdmin.post('correction-resolve', {id: 3, decision: 'approved', note: 'ok'})
 *   CampusLensAdmin.downloadUrl('export-attendance', {date: '2026-12-14'})   -> URL for a CSV download link
 * Rejected promises carry .message, .field (validation errors) and .status.
 */
(function () {
  'use strict';
  var ENDPOINT = '../api/admin.php';
  var csrfToken = '';

  function goToLogin() {
    window.location.href = 'Login.html';
    return new Promise(function () {});          // never settles: the page is leaving
  }

  function query(action, params) {
    var q = 'action=' + encodeURIComponent(action);
    Object.keys(params || {}).forEach(function (k) {
      var v = params[k];
      if (v !== undefined && v !== null && v !== '') q += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(v);
    });
    return q;
  }

  function request(action, method, params, body) {
    var init = { method: method, credentials: 'same-origin', headers: {} };
    if (method !== 'GET') {
      init.headers['Content-Type'] = 'application/json';
      init.headers['X-CSRF-Token'] = csrfToken;
      init.body = JSON.stringify(body || {});
    }
    return fetch(ENDPOINT + '?' + query(action, params), init).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (json) {
        var message = json && json.error && json.error.message;
        if (res.status === 401 || (res.status === 403 && /administrator/i.test(message || ''))) return goToLogin();
        if (!res.ok || !json || !json.success) {
          var err = new Error(message || 'Request failed');
          err.status = res.status;
          err.field = json && json.error && json.error.field;
          throw err;
        }
        return json.data;
      });
    });
  }

  var ready = request('bootstrap', 'GET').then(function (data) {
    csrfToken = data.csrfToken;
    return data;
  });

  window.CampusLensAdmin = {
    ready: ready,
    get: function (action, params) { return ready.then(function () { return request(action, 'GET', params); }); },
    post: function (action, body) { return ready.then(function () { return request(action, 'POST', null, body); }); },
    downloadUrl: function (action, params) { return ENDPOINT + '?' + query(action, params); }
  };
})();
