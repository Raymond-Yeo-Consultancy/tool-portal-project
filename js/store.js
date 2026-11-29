/*
 * Store: who is playing, each pupil's best scores, and the record of every
 * answer each pupil has given. The quiz and the Parent Report only talk to
 * this file.
 *
 * Two ways of working, chosen automatically:
 *  - On this device only: everything is kept in the browser (localStorage).
 *    This is what happens when the site is opened as plain files or on a
 *    host with no server part.
 *  - With the family server (the "server" folder of this project, on a home
 *    NAS): each answer is still saved in the browser first, then sent to the
 *    server. If the server cannot be reached, answers wait and are sent the
 *    next time. Records are then the same on every device.
 *
 * One answer record: { id, p: pupil id, t: time (ms), q: question id,
 *   lv: easy | medium | hard, c: the option chosen, ok: true | false }
 * The topic is the first part of the question id (e.g. "magnets-e03").
 */
(function () {
  // Every answer is saved under its own key ("quiz-answer|pupil|time|number"), never as one big list.
  // Saving an answer therefore only ever adds an entry: it cannot overwrite answers saved earlier,
  // even if two pages are open at once or a page was showing an out-of-date copy.
  var ANSWER = 'quiz-answer|', UNSENT = 'quiz-unsent|', BEST = 'quiz-best|', PLAYER_KEY = 'quiz-player', MAX_RECORDS = 5000;
  var ROOT = ((document.currentScript && document.currentScript.src) || '').replace(/js\/store\.js.*$/, ''); // the site's top folder
  var memory = { extra: [], player: null, counter: 0 }; // extra: answers kept only in memory when storage is blocked
  var server = { on: false, parent: false, done: false, waiting: [], listeners: [], remote: {}, best: {}, sending: false, full: false, token: '' };
  // how far this device's clock is from the server's (ms), so answers are dated correctly even if the device clock is wrong
  function offset() { var v = Number(read('quiz-clock-offset')); return v && Math.abs(v) > 5000 ? v : 0; }

  function read(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }
  function write(key, value) {
    try { localStorage.setItem(key, value); return true; } catch (e) { return false; }
  }
  function remove(key) {
    try { localStorage.removeItem(key); } catch (e) { /* ignore */ }
  }
  function isPupil(id) {
    return (window.PLAYERS || []).some(function (p) { return p.id === id; });
  }
  function valid(r) {
    return r && typeof r.p === 'string' && typeof r.q === 'string' && typeof r.t === 'number' && typeof r.ok === 'boolean';
  }
  // the storage keys that start with a prefix
  function keysWith(prefix) {
    var out = [];
    try {
      for (var i = 0; i < localStorage.length; i++) {
        var k = localStorage.key(i);
        if (k && k.indexOf(prefix) === 0) out.push(k);
      }
    } catch (e) { /* storage blocked */ }
    return out;
  }
  function keys(playerId) { return keysWith(ANSWER + (playerId ? playerId + '|' : '')); }
  function localRecord(key) {
    var r;
    try { r = JSON.parse(read(key)); } catch (e) { r = null; }
    if (!valid(r)) return null;
    r.id = key.slice(ANSWER.length);
    return r;
  }
  // A browser can only hold so much. When one pupil has more than MAX_RECORDS answers, his own
  // oldest ones are dropped from this device. Another pupil's answers are never touched, and
  // answers not yet sent to the server are kept.
  function trim(playerId) {
    var mine = keys(playerId);
    if (mine.length <= MAX_RECORDS) return;
    mine.sort(function (a, b) { return Number(a.split('|')[2]) - Number(b.split('|')[2]); });
    mine.slice(0, mine.length - MAX_RECORDS).forEach(function (k) {
      if (read(UNSENT + k.slice(ANSWER.length)) === null) remove(k);
    });
  }

  /* ---------- talking to the family server ---------- */
  function call(method, path, body, done) {
    var xhr = new XMLHttpRequest();
    xhr.open(method, ROOT + 'api/' + path, true);
    xhr.timeout = 8000;
    xhr.setRequestHeader('X-Requested-With', 'psl');
    if (body) xhr.setRequestHeader('Content-Type', 'application/json');
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      done(xhr.status === 200 && data ? data : null, xhr.status);
    };
    xhr.onerror = xhr.ontimeout = function () { done(null, 0); };
    xhr.send(body ? JSON.stringify(body) : null);
  }
  function changed() { server.listeners.forEach(function (f) { try { f(); } catch (e) { /* ignore */ } }); }
  function finish() {
    if (server.done) return;
    server.done = true;
    server.waiting.splice(0).forEach(function (f) { f(); });
  }
  // send the answers that the server has not confirmed yet, a batch at a time
  function flush(then) {
    if (!server.on || server.sending) { if (then) then(); return; }
    var ids = keysWith(UNSENT).slice(0, 200).map(function (k) { return k.slice(UNSENT.length); });
    var records = ids.map(function (id) { return localRecord(ANSWER + id); }).filter(Boolean);
    ids.forEach(function (id) { if (!localRecord(ANSWER + id)) remove(UNSENT + id); }); // nothing left to send for these
    if (!records.length) { if (then) then(); return; }
    server.sending = true;
    call('POST', 'answers', { records: records }, function (data) {
      server.sending = false;
      if (data && data.saved) {
        server.full = !!data.full;
        data.saved.forEach(function (id) { remove(UNSENT + id); });
        // answers the server will never accept are not tried again (they stay on this device)
        (data.refused || []).forEach(function (id) { remove(UNSENT + id); });
        records.forEach(function (r) { if (data.saved.indexOf(r.id) !== -1) (server.remote[r.p] = server.remote[r.p] || {})[r.id] = r; });
        changed();
        if (keysWith(UNSENT).length && data.saved.length && !data.full) { flush(then); return; }
      } else changed();
      if (then) then();
    });
  }
  function pull(then) {
    var pupils = (window.PLAYERS || []).map(function (p) { return p.id; }), left = pupils.length + 1;
    var one = function () { left -= 1; if (!left) { changed(); if (then) then(); } };
    pupils.forEach(function (p) {
      call('GET', 'answers?p=' + p, null, function (data) {
        if (data && data.records) { server.remote[p] = {}; data.records.forEach(function (r) { if (valid(r)) server.remote[p][r.id] = r; }); }
        one();
      });
    });
    call('GET', 'best', null, function (data) {
      if (data && data.best) {
        server.best = data.best;
        // best scores made on this device before it knew the server
        keysWith(BEST).forEach(function (k) {
          var parts = k.slice(BEST.length).split('|'), v = Number(read(k));
          if (parts.length === 3 && isPupil(parts[0]) && v >= 0 && v <= 10 && !(server.best[parts.join('|')] >= v)) {
            call('POST', 'best', { p: parts[0], topic: parts[1], difficulty: parts[2], score: v }, function (d) { if (d && d.best) { server.best = d.best; changed(); } });
          }
        });
      }
      one();
    });
  }
  // has this device ever used the family server? (then answers must wait for it, not be forgotten)
  function known() { return read('quiz-server-seen') !== null; }
  function start() {
    // the family server always serves the site through ".../index.php/"; anywhere else there is no server to ask
    if (!/^https?:/.test(location.protocol) || ROOT.indexOf('/index.php/') === -1) { finish(); return; }
    server.lastTry = Date.now();
    setTimeout(finish, 6000); // never keep the page waiting long
    call('GET', 'state', null, function (state) {
      if (!state || state.family !== true) { finish(); changed(); return; }
      server.on = true;
      server.parent = !!state.parent;
      server.token = state.token || '';
      if (typeof state.now === 'number') write('quiz-clock-offset', String(state.now - Date.now()));
      // a parent cleared a record (on any device) since this device last looked:
      // drop this device's older answers and best scores for that pupil too
      Object.keys(state.cleared || {}).forEach(function (p) {
        if (!(state.cleared[p] > Number(read('quiz-cleared-seen|' + p) || 0))) return;
        keys(p).forEach(function (k) { if (Number(k.split('|')[2]) <= state.cleared[p]) { remove(k); remove(UNSENT + k.slice(ANSWER.length)); } });
        keysWith(BEST + p + '|').forEach(remove);
        write('quiz-cleared-seen|' + p, String(state.cleared[p]));
      });
      // the first time this device meets the server, everything it holds is sent
      if (read('quiz-server-seen') === null) {
        keys().forEach(function (k) { write(UNSENT + k.slice(ANSWER.length), '1'); });
        write('quiz-server-seen', '1');
      }
      flush(function () { pull(finish); });
    });
  }

  window.Store = {
    // can this browser save anything? (false in some private windows)
    canSave: function () {
      try { localStorage.setItem('quiz-test', '1'); localStorage.removeItem('quiz-test'); return true; } catch (e) { return false; }
    },
    // run f once the first exchange with the family server has finished (at once if there is no server)
    ready: function (f) { if (server.done) f(); else server.waiting.push(f); },
    // run f whenever records arrive from, or are confirmed by, the server
    onChange: function (f) { server.listeners.push(f); },
    // where records are kept, and how many answers are still waiting to be sent
    status: function () {
      var uses = server.on || known();
      return { server: uses, offline: uses && !server.on, full: server.full, parent: server.parent, unsent: uses ? keysWith(UNSENT).length : 0, signOut: ROOT + 'logout?t=' + server.token };
    },
    // try again to send waiting answers and fetch the latest records
    sync: function (then) {
      if (server.on) flush(function () { pull(then); });
      else { if (known()) start(); if (then) then(); }
    },
    // the pupil chosen on this device: a pupil id, 'guest', or null if nobody has been chosen yet
    player: function () {
      var id = memory.player || read(PLAYER_KEY);
      return id === 'guest' || isPupil(id) ? id : null;
    },
    setPlayer: function (id) { memory.player = id; write(PLAYER_KEY, id); },
    playerName: function (id) {
      var found = (window.PLAYERS || []).filter(function (p) { return p.id === id; })[0];
      return found ? found.name : 'Guest';
    },
    // record one answer (guests are not recorded)
    add: function (playerId, question, chosen, ok) {
      if (!isPupil(playerId)) return;
      var r = { p: playerId, t: Date.now() + offset(), q: question.id, lv: question.level, c: String(chosen), ok: !!ok };
      memory.counter += 1;
      r.id = playerId + '|' + r.t + '|' + memory.counter + Math.floor(Math.random() * 1e6);
      if (!write(ANSWER + r.id, JSON.stringify({ p: r.p, t: r.t, q: r.q, lv: r.lv, c: r.c, ok: r.ok }))) memory.extra.push(r);
      else {
        // remember it still has to be sent, if this device uses (or has ever used) the family server
        if (server.on || known()) write(UNSENT + r.id, '1');
        if (memory.counter % 50 === 0) trim(playerId);
      }
      if (server.on) flush();
      else if (known() && Date.now() - (server.lastTry || 0) > 30000) start(); // the server was out of reach: try again now and then
    },
    // every record for one pupil, oldest first (this device's and, with a server, everyone's)
    records: function (playerId) {
      var byId = {};
      Object.keys(server.remote[playerId] || {}).forEach(function (id) { byId[id] = server.remote[playerId][id]; });
      keys(playerId).forEach(function (k) {
        var r = localRecord(k);
        if (r && r.p === playerId) byId[r.id] = r;
      });
      var out = memory.extra.filter(function (r) { return r.p === playerId; });
      Object.keys(byId).forEach(function (id) { out.push(byId[id]); });
      return out.sort(function (a, b) { return a.t - b.t; });
    },
    // delete one pupil's answers and best scores; done(true) or done(false, why)
    clear: function (playerId, done) {
      var local = function () {
        memory.extra = memory.extra.filter(function (r) { return r.p !== playerId; });
        keys(playerId).forEach(function (k) { remove(k); remove(UNSENT + k.slice(ANSWER.length)); });
        keysWith(BEST + playerId + '|').forEach(remove);
        delete server.remote[playerId];
        Object.keys(server.best).forEach(function (k) { if (k.indexOf(playerId + '|') === 0) delete server.best[k]; });
        if (done) done(true);
      };
      if (!server.on) { local(); return; }
      call('POST', 'clear', { p: playerId }, function (data, status) {
        if (data && data.cleared) { write('quiz-cleared-seen|' + playerId, String(data.cleared)); local(); }
        else if (done) done(false, status === 403 ? 'The parent passcode is needed again. Reload this page and type it, then try once more.' : 'The server could not be reached, so nothing was cleared.');
      });
    },
    // the most answers kept on this device for one pupil; older ones are dropped after this
    limit: MAX_RECORDS,

    /* ----- best scores: one per pupil, topic and difficulty ----- */
    best: function (playerId, topic, difficulty) {
      var v = read(BEST + playerId + '|' + topic + '|' + difficulty), local = null;
      if (v !== null && Number(v) >= 0 && Number(v) <= 10 && Number(v) === Math.floor(Number(v))) local = Number(v); // ignore anything that is not 0 to 10
      var far = server.best[playerId + '|' + topic + '|' + difficulty];
      if (typeof far !== 'number') return local;
      return local === null ? far : Math.max(local, far);
    },
    saveBest: function (playerId, topic, difficulty, score) {
      var old = this.best(playerId, topic, difficulty);
      if (old !== null && old >= score) return;
      write(BEST + playerId + '|' + topic + '|' + difficulty, String(score));
      if (server.on && isPupil(playerId)) {
        call('POST', 'best', { p: playerId, topic: topic, difficulty: difficulty, score: score }, function (d) { if (d && d.best) server.best = d.best; });
      }
    },
    clearBest: function (playerId) { keysWith(BEST + playerId + '|').forEach(remove); },

    topicOf: function (questionId) { return questionId.split('-')[0]; },
    // questions this pupil still needs to practise: got wrong at least once and not yet
    // answered correctly twice in a row since. Most often wrong first.
    mistakes: function (playerId) {
      var byQ = {};
      this.records(playerId).forEach(function (r) {
        var m = byQ[r.q] || (byQ[r.q] = { q: r.q, wrong: 0, streak: 0, last: null, lastWrong: null });
        if (r.ok) m.streak += 1; else { m.wrong += 1; m.streak = 0; m.lastWrong = r; }
        m.last = r;
      });
      return Object.keys(byQ).map(function (k) { return byQ[k]; })
        .filter(function (m) { return m.wrong > 0 && m.streak < 2; })
        .sort(function (a, b) { return b.wrong - a.wrong || b.lastWrong.t - a.lastWrong.t; });
    }
  };

  start();
  // when the connection comes back, send whatever is waiting; and keep trying while anything is waiting
  window.addEventListener('online', function () { window.Store.sync(); });
  setInterval(function () { if ((server.on || known()) && keysWith(UNSENT).length) window.Store.sync(); }, 20000);
})();
