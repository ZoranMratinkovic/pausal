/* Connects the app to the PHP server (api.php).
   The app was written against a small document-store API (window.claude.use('db'), 'user',
   'downloads', 'assets'); this file provides the same API on top of api.php, so the app
   code itself stays unchanged. */
(function () {
  'use strict';
  var CFG = window.PAUSAL || {};
  var API = 'api.php';
  var META = { fromCache: false, hasPendingWrites: false };

  function err(code, message) { return { code: code, message: message || code }; }

  async function call(params, body, isForm) {
    var opts = { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: {} };
    if (body) {
      opts.headers['X-CSRF'] = CFG.csrf || '';
      if (isForm) opts.body = body;
      else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    }
    var r;
    try { r = await fetch(API + '?' + new URLSearchParams(params), opts); }
    catch (e) { throw err('unavailable', 'Nema veze sa serverom.'); }
    if (r.status === 401) { location.href = 'login.php'; throw err('revoked', 'Nisi prijavljena.'); }
    var j = null;
    try { j = await r.json(); } catch (e) { }
    if (!r.ok) throw err((j && j.code) || 'unavailable', (j && j.message) || ('Greška ' + r.status));
    return j;
  }

  function docSnap(path, data) {
    return { id: path.split('/').pop(), exists: data != null, data: function () { return data == null ? undefined : data; }, metadata: META };
  }
  function colSnap(rows) {
    var docs = rows.map(function (r) { return { id: r.id, exists: true, data: function () { return r.data; }, metadata: META }; });
    return { docs: docs, size: docs.length, empty: !docs.length, docChanges: function () { return []; }, metadata: META };
  }

  // Live updates: every listener is refreshed after each write and every 15 s (when the tab is visible).
  var listeners = new Set();
  async function refresh(l) {
    try {
      var r = l.kind === 'doc' ? await call({ op: 'get', path: l.path }) : await call({ op: 'list', path: l.path });
      var sig = JSON.stringify(r);
      if (sig === l.sig) return;
      l.sig = sig;
      l.cb(l.kind === 'doc' ? docSnap(l.path, r.doc) : colSnap(r.docs));
    } catch (e) {
      if (e.code === 'revoked' && l.err) { listeners.delete(l); l.err(e); }
    }
  }
  function refreshAll() { return Promise.all(Array.from(listeners).map(refresh)); }
  setInterval(function () { if (!document.hidden) refreshAll(); }, 15000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshAll(); });

  function rid() {
    var a = '0123456789abcdefghijklmnopqrstuvwxyz', b = crypto.getRandomValues(new Uint8Array(20)), s = '';
    for (var i = 0; i < b.length; i++) s += a[b[i] % 36];
    return s;
  }

  function docRef(path) {
    return {
      id: path.split('/').pop(), path: path,
      get: async function () { var r = await call({ op: 'get', path: path }); return docSnap(path, r.doc); },
      set: async function (data) { await call({ op: 'set', path: path }, { data: data }); await refreshAll(); },
      update: async function (data) { await call({ op: 'update', path: path }, { data: data }); await refreshAll(); },
      delete: async function () { await call({ op: 'delete', path: path }, {}); await refreshAll(); },
      onSnapshot: function (cb, onErr) {
        var l = { kind: 'doc', path: path, cb: cb, err: onErr }; listeners.add(l); refresh(l);
        return function () { listeners.delete(l); };
      },
      collection: function (sub) { return colRef(path + '/' + sub); },
      acquire: async function () { return { acquired: true }; }
    };
  }
  function colRef(path) {
    return {
      path: path,
      doc: function (id) { return docRef(path + '/' + (id || rid())); },
      add: async function (data) { var d = docRef(path + '/' + rid()); await d.set(data); return d; },
      get: async function () { var r = await call({ op: 'list', path: path }); return colSnap(r.docs); },
      onSnapshot: function (cb, onErr) {
        var l = { kind: 'col', path: path, cb: cb, err: onErr }; listeners.add(l); refresh(l);
        return function () { listeners.delete(l); };
      }
    };
  }

  var db = { doc: docRef, collection: colRef };

  var me = CFG.user || { id: '', name: '', email: '' };
  var user = {
    id: async function () { return String(me.id); },
    me: async function () { return { id: String(me.id), name: me.name, guest: false }; },
    isOwner: function () { return true; },
    canEdit: async function () { return true; },
    can: function () { return true; },
    profiles: async function () { return {}; }
  };

  var downloads = {
    save: async function (o) {
      var blob = o.data instanceof Blob ? o.data : new Blob([o.data]);
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = o.filename || 'fajl';
      document.body.appendChild(a); a.click();
      setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
      return { status: 'saved' };
    }
  };

  var assets = {
    upload: async function (blob) {
      var fd = new FormData();
      fd.append('file', blob, blob.name || 'fajl');
      return call({ op: 'upload' }, fd, true);
    },
    delete: async function (id) { await call({ op: 'delfile' }, { id: id }); },
    list: async function () { return { assets: [], usage: {} }; }
  };

  var caps = { db: db, user: user, downloads: downloads, assets: assets };
  window.claude = { use: async function (name) { return caps[name] || null; } };
})();
