/* tradeGame front-end: tooltips, navigation, confirms, crate reel. No dependencies. */
(function () {
  'use strict';

  // --- Mobile navigation -----------------------------------------------
  document.querySelectorAll('[data-toggle-nav]').forEach(function (b) {
    b.addEventListener('click', function () {
      document.body.classList.toggle('nav-open');
    });
  });
  document.addEventListener('click', function (ev) {
    if (document.body.classList.contains('nav-open') && !ev.target.closest('#sidenav') && !ev.target.closest('[data-toggle-nav]')) {
      document.body.classList.remove('nav-open');
    }
  });

  // --- Item tooltips: hover on desktop, tap to toggle on touch ----------
  function closeTips(except) {
    document.querySelectorAll('.item.open').forEach(function (el) {
      if (el !== except) el.classList.remove('open');
    });
  }
  document.addEventListener('click', function (ev) {
    var it = ev.target.closest('.item');
    if (it) {
      if (ev.target.closest('a, button')) return;
      ev.preventDefault();
      closeTips(it);
      it.classList.toggle('open');
      positionTip(it);
    } else {
      closeTips(null);
    }
  });
  document.addEventListener('mouseover', function (ev) {
    var it = ev.target.closest('.item');
    if (it) positionTip(it);
  });
  function positionTip(it) {
    var tip = it.querySelector('.tip');
    if (!tip) return;
    tip.classList.remove('flip', 'left');
    var r = it.getBoundingClientRect();
    if (r.top < 220) tip.classList.add('flip');
    if (r.left + 260 > window.innerWidth) tip.classList.add('left');
  }

  // --- Confirm dialogs --------------------------------------------------
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (!window.confirm(f.getAttribute('data-confirm'))) ev.preventDefault();
    });
  });

  // --- Crate reel -------------------------------------------------------
  var crateRoot = document.querySelector('[data-crate-opener]');
  if (!crateRoot) return;

  var csrf = crateRoot.getAttribute('data-csrf');
  var reel = crateRoot.querySelector('.reel-track');
  var viewport = crateRoot.querySelector('.reel');
  var result = crateRoot.querySelector('.reel-result');
  var buttons = crateRoot.querySelectorAll('[data-open-crate]');
  var busy = false;
  var TILE = 128; // must match CSS .reel-tile width + margin

  function glyph(name) {
    return '<svg class="ico glyph"><use href="#i-' + name + '"></use></svg>';
  }
  function tile(entry) {
    return '<div class="reel-tile r' + entry.rarity + '"><span class="art r' + entry.rarity + '">' + glyph(entry.glyph) + '</span><span class="reel-name">' + escapeHtml(entry.name) + '</span></div>';
  }
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  buttons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (busy) return;
      busy = true;
      buttons.forEach(function (b) { b.disabled = true; });
      result.innerHTML = '';
      result.className = 'reel-result';
      crateRoot.classList.add('spinning');
      var body = new URLSearchParams({ crate: btn.getAttribute('data-open-crate'), csrf: csrf });
      fetch('api/open_crate.php', { method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.error) {
            showError(data.error);
            return;
          }
          spin(data, btn);
        })
        .catch(function () { showError('Something went wrong. Refresh and try again.'); });
    });
  });

  function showError(msg) {
    result.innerHTML = '<div class="flash flash-danger">' + escapeHtml(msg) + '</div>';
    crateRoot.classList.remove('spinning');
    busy = false;
    buttons.forEach(function (b) { b.disabled = false; });
  }

  function spin(data, btn) {
    reel.style.transition = 'none';
    reel.style.transform = 'translateX(0)';
    reel.innerHTML = data.reel.map(tile).join('');
    void reel.offsetWidth; // reflow
    var centre = viewport.clientWidth / 2;
    var jitter = (Math.random() - 0.5) * (TILE * 0.6);
    var target = data.index * TILE + TILE / 2 - centre + jitter;
    var duration = 5200 + Math.random() * 800;
    reel.style.transition = 'transform ' + duration + 'ms cubic-bezier(0.08, 0.7, 0.12, 1)';
    reel.style.transform = 'translateX(' + (-target) + 'px)';

    var done = false;
    function finish() {
      if (done) return;
      done = true;
      crateRoot.classList.remove('spinning');
      reveal(data, btn);
    }
    reel.addEventListener('transitionend', finish, { once: true });
    setTimeout(finish, duration + 300);
  }

  function reveal(data, btn) {
    var it = data.item;
    var stats = [];
    if (it.atkup) stats.push(glyph('atk') + ' +' + it.atkup + ' Atk');
    if (it.defup) stats.push(glyph('def') + ' +' + it.defup + ' Def');
    if (it.hpup) stats.push(glyph('hp') + ' +' + it.hpup + ' HP');
    var html = '<div class="card reveal r' + it.rarity + '">' +
      '<div class="reveal-art"><span class="art lg r' + it.rarity + '">' + glyph(it.glyph) + '</span></div>' +
      '<div class="reveal-body">' +
      '<div class="reveal-rarity badge r' + it.rarity + '">' + escapeHtml(it.rarity_name) + ' ' + escapeHtml(it.slot_name) + '</div>' +
      '<h3 class="r' + it.rarity + '">' + escapeHtml(it.name) + '</h3>' +
      (stats.length ? '<div class="reveal-stats">' + stats.join(' · ') + '</div>' : '') +
      (it.effects.length ? '<div class="fx">' + it.effects.map(escapeHtml).join('<br>') + '</div>' : '') +
      (it.description ? '<p class="muted">' + escapeHtml(it.description) + '</p>' : '') +
      '<p class="small muted">Pity counter: ' + data.pity + ' / ' + data.pity_max + '</p>' +
      '<p><a class="btn btn-ghost" href="inventory.php">Go to inventory</a></p>' +
      '</div></div>';
    result.innerHTML = html;
    result.className = 'reel-result show r' + it.rarity;

    // Update counts on the buttons.
    var countEl = btn.querySelector('[data-count]');
    if (countEl) {
      var n = parseInt(countEl.getAttribute('data-count'), 10) - 1;
      countEl.setAttribute('data-count', n);
      countEl.textContent = n;
      if (n <= 0) btn.classList.add('is-empty');
    }
    var keys = crateRoot.querySelector('[data-keys]');
    if (keys) {
      var k = parseInt(keys.getAttribute('data-keys'), 10) - 1;
      keys.setAttribute('data-keys', k);
      keys.textContent = k;
    }
    var pity = crateRoot.querySelector('[data-pity]');
    if (pity) pity.textContent = data.pity;

    busy = false;
    buttons.forEach(function (b) {
      var c = b.querySelector('[data-count]');
      var hasKeys = !keys || parseInt(keys.getAttribute('data-keys'), 10) > 0;
      b.disabled = !hasKeys || (c && parseInt(c.getAttribute('data-count'), 10) <= 0);
    });
  }
})();

// --- Filter forms that apply themselves (auction search) ------------------
(function () {
  'use strict';
  document.querySelectorAll('form[data-autosubmit]').forEach(function (form) {
    var timer = null;
    // Leave empty filters out of the URL so links stay short and shareable.
    form.addEventListener('submit', function () {
      form.querySelectorAll('input, select').forEach(function (el) {
        if (el.name && el.value === '' ) el.disabled = true;
      });
    });
    function go() { clearTimeout(timer); if (form.requestSubmit) form.requestSubmit(); else form.submit(); }
    form.addEventListener('change', function (ev) {
      if (ev.target.matches('select, input[type=checkbox]')) go();
    });
    form.addEventListener('input', function (ev) {
      if (!ev.target.matches('input[type=search], input[type=number]')) return;
      clearTimeout(timer);
      timer = setTimeout(go, 700);
    });
    // Keep the caret in the search box after the page reloads.
    var q = form.querySelector('input[type=search]');
    if (q && q.value && document.activeElement === document.body && location.search.indexOf('q=') !== -1) {
      q.focus();
      q.setSelectionRange(q.value.length, q.value.length);
    }
  });
})();


// --- Chat: world channel + whispers, polled from api/chat.php ---------------
(function () {
  'use strict';
  var root = document.getElementById('chat');
  if (!root || !window.fetch) return;

  var csrf = root.getAttribute('data-csrf');
  var toggle = root.querySelector('.chat-toggle');
  var panel = root.querySelector('.chat-panel');
  var log = root.querySelector('.chat-log');
  var form = root.querySelector('.chat-form');
  var input = form.querySelector('input');
  var unreadEl = root.querySelector('.chat-unread');
  var wcountEl = root.querySelector('.chat-wcount');
  var lastId = 0, timer = null, filter = 'all', failures = 0;

  function store(k, v) { try { if (v === undefined) return localStorage.getItem('chat.' + k); localStorage.setItem('chat.' + k, v); } catch (e) { return null; } }
  var seen = parseInt(store('seen') || '0', 10);
  var firstLoad = !store('seen');

  function isOpen() { return !panel.hidden; }
  function nearBottom() { return log.scrollHeight - log.scrollTop - log.clientHeight < 60; }
  function hhmm(t) { var d = new Date(t * 1000); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }

  function nameButton(name) {
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'chat-name'; b.textContent = name;
    b.title = 'Whisper ' + name;
    b.addEventListener('click', function () { input.value = '/w ' + name + ' '; input.focus(); });
    return b;
  }

  function render(m) {
    var li = document.createElement('li');
    li.className = 'chat-msg' + (m.system ? ' is-system' : '') + (m.to ? ' is-whisper' : '') + (m.mine ? ' is-mine' : '');
    li.dataset.id = m.id;
    var time = document.createElement('time'); time.textContent = hhmm(m.t); li.appendChild(time);
    if (m.system) {
      li.appendChild(document.createTextNode(' '));
    } else if (m.to) {
      var who = document.createElement('span'); who.className = 'chat-dir';
      who.textContent = m.mine ? ' To ' : ' From ';
      li.appendChild(who);
      li.appendChild(nameButton(m.mine ? m.to : m.from));
      li.appendChild(document.createTextNode(': '));
    } else {
      li.appendChild(document.createTextNode(' '));
      li.appendChild(m.mine ? Object.assign(document.createElement('b'), { className: 'chat-name chat-self', textContent: m.from }) : nameButton(m.from));
      li.appendChild(document.createTextNode(': '));
    }
    var body = document.createElement('span'); body.className = 'chat-text'; body.textContent = m.text;
    li.appendChild(body);
    if (filter === 'whisper' && !m.to) li.hidden = true;
    return li;
  }

  function add(messages) {
    if (!messages || !messages.length) return;
    var stick = nearBottom() || lastId === 0;
    var frag = document.createDocumentFragment();
    messages.forEach(function (m) {
      if (m.id <= lastId) return;
      frag.appendChild(render(m));
      lastId = m.id;
    });
    log.appendChild(frag);
    while (log.children.length > 200) log.removeChild(log.firstChild);
    if (stick) log.scrollTop = log.scrollHeight;
    if (firstLoad) { seen = lastId; store('seen', String(seen)); firstLoad = false; }
    if (isOpen()) markSeen();
    updateBadge();
  }

  function updateBadge() {
    var n = 0, w = 0;
    log.querySelectorAll('.chat-msg:not(.is-mine)').forEach(function (li) {
      if (+li.dataset.id > seen) { n++; if (li.classList.contains('is-whisper')) w++; }
    });
    unreadEl.hidden = n === 0 || isOpen();
    unreadEl.textContent = n > 99 ? '99+' : String(n);
    unreadEl.classList.toggle('has-whisper', w > 0);
    var unreadW = 0, wseen = parseInt(store('wseen') || '0', 10);
    log.querySelectorAll('.chat-msg.is-whisper:not(.is-mine)').forEach(function (li) { if (+li.dataset.id > wseen) unreadW++; });
    wcountEl.hidden = unreadW === 0 || filter === 'whisper';
    wcountEl.textContent = String(unreadW);
  }

  function markSeen() {
    if (lastId > seen) { seen = lastId; store('seen', String(seen)); }
    if (filter === 'whisper') store('wseen', String(lastId));
  }

  function schedule() {
    clearTimeout(timer);
    if (document.hidden) return;
    var delay = failures ? Math.min(60000, 5000 * failures) : (isOpen() ? 3000 : 15000);
    timer = setTimeout(poll, delay);
  }

  function poll() {
    fetch('api/chat.php?after=' + lastId, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { failures = 0; add(d.messages); })
      .catch(function () { failures++; })
      .then(schedule);
  }

  function notice(text) {
    var li = document.createElement('li');
    li.className = 'chat-msg is-error'; li.textContent = text;
    log.appendChild(li); log.scrollTop = log.scrollHeight;
    setTimeout(function () { li.remove(); }, 6000);
  }

  function setOpen(open) {
    panel.hidden = !open;
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    root.classList.toggle('is-open', open);
    store('open', open ? '1' : '0');
    if (open) { markSeen(); log.scrollTop = log.scrollHeight; if (window.innerWidth > 900) input.focus(); }
    updateBadge();
    poll();
  }

  toggle.addEventListener('click', function () { setOpen(!isOpen()); });
  root.querySelector('.chat-close').addEventListener('click', function () { setOpen(false); });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && isOpen()) setOpen(false); });

  root.querySelectorAll('.chat-filter [data-filter]').forEach(function (b) {
    b.addEventListener('click', function () {
      filter = b.getAttribute('data-filter');
      root.querySelectorAll('.chat-filter [data-filter]').forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
      log.querySelectorAll('.chat-msg').forEach(function (li) { li.hidden = filter === 'whisper' && !li.classList.contains('is-whisper'); });
      markSeen(); updateBadge();
      log.scrollTop = log.scrollHeight;
    });
  });

  var sending = false;
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var text = input.value.trim();
    if (!text || sending) return;
    sending = true;
    var body = new FormData();
    body.append('csrf', csrf); body.append('text', text); body.append('after', String(lastId));
    fetch('api/chat.php', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (res) {
        if (!res.ok) { notice(res.d.error || 'Could not send.'); return; }
        // Keep "/w name " so a whisper conversation can carry on.
        var m = text.match(/^\/(w|whisper|msg|tell)\s+\S+\s/i);
        input.value = m ? m[0] : '';
        log.scrollTop = log.scrollHeight;
        add(res.d.messages);
        log.scrollTop = log.scrollHeight;
      })
      .catch(function () { notice('Could not send. Check your connection.'); })
      .then(function () { sending = false; });
  });

  document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); else clearTimeout(timer); });

  if (store('open') === '1' && window.innerWidth > 900) setOpen(true); else poll();
})();
