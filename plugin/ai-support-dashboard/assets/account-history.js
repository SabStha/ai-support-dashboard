(function () {
  'use strict';
  // 利用傾向分析 → アカウント別利用詳細: click a row (or 会話を見る) to read that account's conversations in a popup.
  // 管理ダッシュボード → 回答改善候補ランキング: the same popup shows the conversations that contain that question.
  var cfg = window.aisdAccountHistory;
  var section = document.querySelector('.aisd-trends .at-accounts[data-history]');
  var mode = 'account';
  if (!section) {
    // 管理ダッシュボード: 頻出質問 / 回答できなかった質問 / 回答改善候補ランキング all open this popup.
    section = document.querySelector('.aisd-overview[data-history]');
    mode = 'question';
  }
  if (!cfg || !section) {
    return;
  }
  var ROW = mode === 'account' ? 'tr[data-account]' : '[data-hashes]';
  var STATS = [['質問数', 2], ['会話数', 3], ['利用日数', 4], ['最初の質問', 5], ['最後の質問', 6]];

  var MASKS = {
    REDACTED_EMAIL: 'メール', REDACTED_PHONE: '電話番号', REDACTED_CARD: 'カード番号', REDACTED_SECRET: 'パスワード等',
    REDACTED_API_KEY: 'APIキー', REDACTED_AWS_KEY: 'AWSキー', REDACTED_TOKEN: 'トークン', REDACTED_JWT: 'トークン',
    REDACTED_PRIVATE_KEY: '秘密鍵', REDACTED_IP: 'IPアドレス', TRUNCATED: '以下省略'
  };
  var LONG = 420;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined && text !== null) { n.textContent = text; }
    return n;
  }

  // Text → nodes; masked tokens become small grey chips. Never uses innerHTML with data.
  function richText(text, query) {
    var frag = document.createDocumentFragment();
    var re = /\[(REDACTED_[A-Z_]+|TRUNCATED)\]/g;
    var pos = 0;
    var m;
    while ((m = re.exec(text)) !== null) {
      if (m.index > pos) { frag.appendChild(highlight(text.slice(pos, m.index), query)); }
      var chip = el('span', 'ah-mask', (MASKS[m[1]] || '非表示') + (m[1] === 'TRUNCATED' ? '' : '（非表示）'));
      chip.title = '個人情報保護のため自動で伏せています';
      frag.appendChild(chip);
      pos = re.lastIndex;
    }
    if (pos < text.length) { frag.appendChild(highlight(text.slice(pos), query)); }
    return frag;
  }

  function highlight(text, query) {
    var frag = document.createDocumentFragment();
    if (!query) { frag.appendChild(document.createTextNode(text)); return frag; }
    var lower = text.toLowerCase();
    var q = query.toLowerCase();
    var pos = 0;
    var i;
    while ((i = lower.indexOf(q, pos)) !== -1) {
      if (i > pos) { frag.appendChild(document.createTextNode(text.slice(pos, i))); }
      frag.appendChild(el('mark', 'ah-hit', text.slice(i, i + q.length)));
      pos = i + q.length;
    }
    if (pos < text.length) { frag.appendChild(document.createTextNode(text.slice(pos))); }
    return frag;
  }

  function plain(text) {
    return text.replace(/\[(REDACTED_[A-Z_]+|TRUNCATED)\]/g, function (_, k) { return '［' + (MASKS[k] || '非表示') + '］'; });
  }

  // ---------- modal skeleton ----------
  var overlay = el('div', 'ah-overlay');
  overlay.hidden = true;
  var dialog = el('div', 'ah-dialog');
  dialog.setAttribute('role', 'dialog');
  dialog.setAttribute('aria-modal', 'true');
  dialog.setAttribute('aria-labelledby', 'ah-title');
  dialog.tabIndex = -1;
  overlay.appendChild(dialog);

  var head = el('header', 'ah-head');
  var headText = el('div', 'ah-head-text');
  var title = el('h2', 'ah-title');
  title.id = 'ah-title';
  var sub = el('p', 'ah-sub');
  headText.appendChild(title);
  headText.appendChild(sub);
  var closeBtn = el('button', 'ah-close');
  closeBtn.type = 'button';
  closeBtn.setAttribute('aria-label', '閉じる');
  closeBtn.textContent = '×';
  head.appendChild(headText);
  head.appendChild(closeBtn);

  var stats = el('div', 'ah-stats');
  var notice = el('p', 'ah-notice', 'メール・電話番号・カード番号・パスワードなどは自動で伏せて表示しています。IPアドレスは一部を伏せて表示し、' + (cfg.canIp ? 'クリックすると全体を表示します（管理者のみ・閲覧は記録されます）。' : '全体の表示は管理者のみです。'));

  var body = el('div', 'ah-body');
  var side = el('aside', 'ah-side');
  var search = el('input', 'ah-search');
  search.type = 'search';
  search.placeholder = '会話内を検索…';
  search.setAttribute('aria-label', '会話内を検索');
  var list = el('ul', 'ah-list');
  list.setAttribute('role', 'listbox');
  list.setAttribute('aria-label', '会話の一覧');
  var listInfo = el('p', 'ah-list-info');
  side.appendChild(search);
  side.appendChild(list);
  side.appendChild(listInfo);

  var main = el('section', 'ah-main');
  main.setAttribute('aria-live', 'polite');
  body.appendChild(side);
  body.appendChild(main);

  dialog.appendChild(head);
  dialog.appendChild(stats);
  dialog.appendChild(notice);
  dialog.appendChild(body);
  document.body.appendChild(overlay);

  var state = { data: null, current: 0, opener: null, query: '', req: 0 };

  function setStats(row) {
    stats.textContent = '';
    var items;
    if (mode === 'account') {
      var cells = row ? row.cells : [];
      items = STATS.map(function (s) { return [s[0], cells[s[1]] ? cells[s[1]].textContent.trim() : null]; });
    } else {
      var data = {};
      try { data = JSON.parse(row.getAttribute('data-stats') || '{}') || {}; } catch (e) { data = {}; }
      items = Object.keys(data).map(function (k) { return [k, String(data[k])]; });
    }
    items.forEach(function (it) {
      if (it[1] === null || it[1] === undefined) { return; }
      var box = el('div', 'ah-stat');
      box.appendChild(el('span', '', it[0]));
      box.appendChild(el('strong', '', it[1]));
      stats.appendChild(box);
    });
  }

  function open(row) {
    state.opener = document.activeElement;
    state.data = null;
    state.query = '';
    search.value = '';
    var name = mode === 'question' ? (row.getAttribute('data-title') || '') : (row.cells[0] ? row.cells[0].textContent.trim() : '');
    var kind = mode === 'question' ? (row.getAttribute('data-kind') || '質問の詳細') : (row.cells[1] ? row.cells[1].textContent.trim() : '');
    title.textContent = name;
    sub.textContent = kind + ' · ' + (section.getAttribute('data-period') || '');
    setStats(row);
    list.textContent = '';
    listInfo.textContent = '';
    main.textContent = '';
    main.appendChild(el('div', 'ah-loading', '会話を読み込んでいます…'));
    body.classList.remove('ah-show-main');
    overlay.hidden = false;
    document.documentElement.classList.add('ah-lock');
    dialog.focus();
    state.kind = kind;
    load(row.getAttribute(mode === 'account' ? 'data-account' : 'data-hashes'));
  }

  function close() {
    overlay.hidden = true;
    document.documentElement.classList.remove('ah-lock');
    state.req++;
    if (state.opener && state.opener.focus) { state.opener.focus(); }
  }

  function load(key) {
    var req = ++state.req;
    var fd = new FormData();
    fd.append('action', mode === 'account' ? 'aisd_account_history' : 'aisd_question_history');
    fd.append('nonce', cfg.nonce);
    fd.append(mode === 'account' ? 'account' : 'hashes', key);
    fd.append('start', section.getAttribute('data-start') || '');
    fd.append('end', section.getAttribute('data-end') || '');
    fd.append('bot', section.getAttribute('data-bot') || '');
    fetch(cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { success: false, data: { message: '応答を読み取れませんでした。' } }; }); })
      .then(function (res) {
        if (req !== state.req) { return; }
        if (!res || !res.success) {
          showError((res && res.data && res.data.message) || '会話を取得できませんでした。');
          return;
        }
        state.data = res.data;
        sub.textContent = (mode === 'question' ? state.kind : res.data.kind) + ' · ' + res.data.period + '（JST）';
        renderList();
        if (res.data.conversations.length) { select(0, false); body.classList.remove('ah-show-main'); } else { showEmpty('この期間の会話はありません。'); }
      })
      .catch(function () {
        if (req === state.req) { showError('通信エラーのため会話を取得できませんでした。'); }
      });
  }

  function showError(msg) {
    main.textContent = '';
    var box = el('div', 'ah-error');
    box.setAttribute('role', 'alert');
    box.textContent = msg;
    main.appendChild(box);
  }

  function showEmpty(msg) {
    main.textContent = '';
    main.appendChild(el('div', 'ah-empty', msg));
  }

  function firstQuestion(c) {
    for (var h = 0; h < c.messages.length; h++) {
      if (c.messages[h].hit) { return c.messages[h].text; }
    }
    for (var i = 0; i < c.messages.length; i++) {
      if (c.messages[i].role === 'user' && !c.messages[i].out) { return c.messages[i].text; }
    }
    return c.messages.length ? c.messages[0].text : '';
  }

  function matches(c, q) {
    if (!q) { return true; }
    q = q.toLowerCase();
    return c.messages.some(function (m) { return plain(m.text).toLowerCase().indexOf(q) !== -1; });
  }

  function renderList() {
    var d = state.data;
    list.textContent = '';
    var shown = 0;
    d.conversations.forEach(function (c, i) {
      if (!matches(c, state.query)) { return; }
      shown++;
      var li = el('li', 'ah-item' + (i === state.current ? ' is-active' : ''));
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', i === state.current ? 'true' : 'false');
      li.tabIndex = i === state.current ? 0 : -1;
      li.setAttribute('data-i', String(i));
      var top = el('div', 'ah-item-top');
      top.appendChild(el('span', 'ah-item-date', c.first));
      top.appendChild(el('span', 'ah-badge', c.questions + '問'));
      if (c.messages.some(function (m) { return m.fb; })) { top.appendChild(el('span', 'ah-badge ah-badge-fb', '回答不能')); }
      li.appendChild(top);
      var q = el('div', 'ah-item-q');
      q.appendChild(richText(firstQuestion(c), state.query));
      li.appendChild(q);
      li.appendChild(el('div', 'ah-item-bot', c.bot));
      list.appendChild(li);
    });
    var info = [];
    if (state.query) { info.push('検索一致 ' + shown + '件'); }
    if (d.matched > d.shown) { info.push('新しい ' + d.shown + '件を表示（全 ' + d.matched + '件）· 期間を絞ると古い会話も見られます'); }
    if (d.scanLimited) { info.push('読み取り上限に達したため一部の会話が含まれない可能性があります'); }
    if (d.unreadable) { info.push('形式・サイズにより読めない会話 ' + d.unreadable + '件'); }
    listInfo.textContent = info.join(' · ');
    if (!shown && state.query) { list.appendChild(el('li', 'ah-none', '一致する会話はありません')); }
  }

  // IP: partial by default; administrators click to load the full IP for this one conversation (audit-logged).
  function ipNode(c) {
    var wrap = el('span', 'ah-ip');
    if (!c.ip) { wrap.textContent = 'IP 記録なし'; return wrap; }
    if (c.ipFull) { wrap.textContent = 'IP ' + c.ipFull; return wrap; }
    if (!cfg.canIp) { wrap.textContent = 'IP ' + c.ip; return wrap; }
    var btn = el('button', 'ah-ip-btn', 'IP ' + c.ip);
    btn.type = 'button';
    btn.title = 'クリックで IP アドレス全体を表示（閲覧は記録されます）';
    btn.setAttribute('aria-label', 'IP アドレス全体を表示（現在 ' + c.ip + '）');
    btn.addEventListener('click', function () {
      btn.disabled = true;
      var fd = new FormData();
      fd.append('action', 'aisd_conversation_ip');
      fd.append('nonce', cfg.nonce);
      fd.append('id', String(c.id));
      fetch(cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { success: false }; }); })
        .then(function (res) {
          if (res && res.success && res.data.ip) {
            c.ipFull = res.data.ip;
            wrap.textContent = 'IP ' + c.ipFull;
          } else {
            btn.disabled = false;
            btn.title = (res && res.data && res.data.message) || 'IP を取得できませんでした';
          }
        })
        .catch(function () { btn.disabled = false; });
    });
    wrap.appendChild(btn);
    return wrap;
  }

  function select(i, focusMain) {
    var d = state.data;
    var c = d && d.conversations[i];
    if (!c) { return; }
    state.current = i;
    Array.prototype.forEach.call(list.querySelectorAll('.ah-item'), function (li) {
      var on = Number(li.getAttribute('data-i')) === i;
      li.classList.toggle('is-active', on);
      li.setAttribute('aria-selected', on ? 'true' : 'false');
      li.tabIndex = on ? 0 : -1;
    });
    main.textContent = '';
    var bar = el('div', 'ah-conv-head');
    var back = el('button', 'ah-back', '‹ 一覧');
    back.type = 'button';
    back.addEventListener('click', function () {
      body.classList.remove('ah-show-main');
      var a = list.querySelector('.ah-item.is-active');
      if (a) { a.focus(); }
    });
    var meta = el('div', 'ah-conv-meta');
    meta.appendChild(el('strong', '', c.bot));
    meta.appendChild(el('span', '', c.first + (c.last !== c.first ? ' ～ ' + c.last : '') + ' · 期間内の質問 ' + c.questions + '問 · ' + c.messages.length + '件のメッセージ'));
    meta.appendChild(ipNode(c));
    var copy = el('button', 'ah-copy', 'コピー');
    copy.type = 'button';
    copy.title = 'この会話をテキストでコピー（伏せ字のまま）';
    copy.addEventListener('click', function () {
      var txt = c.messages.map(function (m) {
        return (m.role === 'user' ? 'Q' : 'A') + (m.time ? ' [' + m.time + ']' : '') + ' ' + plain(m.text);
      }).join('\n\n');
      var done = function () { copy.textContent = 'コピーしました ✓'; setTimeout(function () { copy.textContent = 'コピー'; }, 1500); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(txt).then(done);
      } else {
        var ta = el('textarea');
        ta.value = txt;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        dialog.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
        ta.remove();
      }
    });
    bar.appendChild(back);
    bar.appendChild(meta);
    bar.appendChild(copy);
    main.appendChild(bar);

    var thread = el('div', 'ah-thread');
    thread.tabIndex = 0;
    thread.setAttribute('aria-label', '会話の内容');
    var lastDay = '';
    c.messages.forEach(function (m) {
      var day = m.time ? m.time.slice(0, 10) : '';
      if (day && day !== lastDay) {
        thread.appendChild(el('div', 'ah-day', day));
        lastDay = day;
      }
      var row = el('div', 'ah-msg ' + (m.role === 'user' ? 'is-user' : 'is-bot') + (m.out ? ' is-out' : '') + (m.hit ? ' is-hit' : '') + (m.fb ? ' is-fb' : ''));
      var who = el('div', 'ah-who');
      who.appendChild(el('span', 'ah-role', m.role === 'user' ? '質問' : 'AI 回答'));
      if (m.time) { who.appendChild(el('span', 'ah-time', m.time.slice(11))); }
      if (m.kb) { who.appendChild(el('span', 'ah-kb', 'ナレッジ参照')); }
      if (m.out && m.role === 'user') { who.appendChild(el('span', 'ah-outtag', '期間外')); }
      if (m.hit) { who.appendChild(el('span', 'ah-hittag', '対象の質問')); }
      if (m.fb) { who.appendChild(el('span', 'ah-fbtag', '回答不能表現あり')); }
      var bubble = el('div', 'ah-bubble');
      var text = el('div', 'ah-text');
      text.appendChild(richText(m.text, state.query));
      bubble.appendChild(text);
      if (m.text.length > LONG) {
        bubble.classList.add('is-long');
        var more = el('button', 'ah-more', '続きを表示');
        more.type = 'button';
        more.addEventListener('click', function () {
          var openNow = bubble.classList.toggle('is-open');
          more.textContent = openNow ? '折りたたむ' : '続きを表示';
        });
        bubble.appendChild(more);
      }
      row.appendChild(who);
      row.appendChild(bubble);
      thread.appendChild(row);
    });
    main.appendChild(thread);
    body.classList.add('ah-show-main');
    if (focusMain) { thread.focus(); }
    var hit = thread.querySelector('mark') || thread.querySelector('.ah-msg.is-hit');
    thread.scrollTop = 0;
    if (hit) { hit.scrollIntoView({ block: 'center' }); }
  }

  // ---------- events ----------
  closeBtn.addEventListener('click', close);
  overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) { close(); } });
  search.addEventListener('input', function () {
    state.query = search.value.trim();
    if (!state.data) { return; }
    renderList();
    var firstHit = list.querySelector('.ah-item');
    if (firstHit) {
      var i = Number(firstHit.getAttribute('data-i'));
      if (!matches(state.data.conversations[state.current], state.query)) { select(i, false); } else { select(state.current, false); }
    }
    body.classList.remove('ah-show-main'); // on phones, stay on the filtered list while typing
  });
  list.addEventListener('click', function (e) {
    var li = e.target.closest('.ah-item');
    if (li) { select(Number(li.getAttribute('data-i')), false); }
  });
  list.addEventListener('keydown', function (e) {
    var items = Array.prototype.slice.call(list.querySelectorAll('.ah-item'));
    var idx = items.indexOf(document.activeElement);
    if (idx === -1) { return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      var next = items[Math.max(0, Math.min(items.length - 1, idx + (e.key === 'ArrowDown' ? 1 : -1)))];
      select(Number(next.getAttribute('data-i')), false);
      next.focus();
    } else if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      select(Number(items[idx].getAttribute('data-i')), true);
    }
  });
  document.addEventListener('keydown', function (e) {
    if (overlay.hidden) { return; }
    if (e.key === 'Escape') {
      if (e.target === search && search.value) { return; } // first Esc clears the search box
      e.preventDefault(); close(); return;
    }
    if (e.key !== 'Tab') { return; }
    var f = Array.prototype.filter.call(dialog.querySelectorAll('button, input, [tabindex="0"]'), function (n) {
      return n.offsetParent !== null && !n.disabled;
    });
    if (!f.length) { return; }
    if (e.shiftKey && (document.activeElement === f[0] || document.activeElement === dialog)) { e.preventDefault(); f[f.length - 1].focus(); }
    else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
  });

  // Rows: whole row is clickable; the 会話を見る button is the keyboard / screen-reader entry point.
  section.addEventListener('click', function (e) {
    var row = e.target.closest(ROW);
    if (!row || e.target.closest('a, input, select, textarea, td form')) { return; }
    open(row);
  });
}());
