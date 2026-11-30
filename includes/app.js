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

