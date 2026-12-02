/* ===========================================================================
 * assets/script.js —— 前台全部交互（原生 JS，无任何框架 / 无 CDN）
 *
 * 模块索引：
 *   1.  工具层        选择器、防抖、转义、toast、统一 API 请求、复制、相对时间
 *   2.  主题切换      亮 / 暗，共用 localStorage.theme
 *   3.  布局切换      网格 / 紧凑，localStorage.bn_layout
 *   4.  站内搜索      150ms 防抖过滤、清空按钮、回车用搜索引擎、无结果提示、引擎记忆
 *   5.  筛选          点击分类（清标签、恢复分组）/ 点击标签（清分类、合成单一区块）/ 搜索叠加
 *   6.  今日菜单      「换一个」随机换菜
 *   7.  移动端抽屉    汉堡 / 遮罩 / ESC / body 锁滚动
 *   8.  右键与长按菜单（仅管理员）
 *   9.  通用弹窗      openModal() + 草稿保护 + 软键盘处理
 *   10. 书签编辑      弹窗表单、标签自动补全、网址失焦抓取元信息 + 重复检测
 *   11. 快速添加浮层  n 键 / 工具栏 ➕，粘贴网址回车保存到「未分类」
 *   12. 分类快捷添加
 *   13. 检测全部      前端循环逐条 AJAX check_one，实时改描边色，可中断
 *   15. 多标签页同步  storage 事件 + 顶部提示条（不做自动刷新）
 * =========================================================================== */
(function () {
  'use strict';

  var BN = window.BN || {};
  var IS_ADMIN = !!BN.isAdmin;

  /* =========================================================================
   * 1. 工具层（实现在 assets/common.js，前台后台共用）
   * ========================================================================= */
  var BNU = window.BNU || {};
  var $ = BNU.$, $$ = BNU.$$;
  var debounce = BNU.debounce, escapeHtml = BNU.escapeHtml, el = BNU.el;
  var toast = BNU.toast, api = BNU.api, relativeTime = BNU.relativeTime;
  /** 前台复制的是书签链接，提示语和后台（复制 token）不同 */
  function copyText(text) { BNU.copyText(text, '已复制链接'); }

  function store(key, val) {
    try {
      if (val === undefined) return localStorage.getItem(key);
      localStorage.setItem(key, val);
    } catch (e) { /* 隐私模式下 localStorage 可能不可用 */ }
    return null;
  }

  /** 任何写操作成功后调用，用于多标签页同步 */
  function bumpDataVersion() {
    try { localStorage.setItem('bn_data_updated', String(Date.now())); } catch (e) {}
  }

  /* =========================================================================
   * 2. 主题切换（亮 / 暗）
   * ========================================================================= */
  function currentTheme() {
    return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
  }
  function applyTheme(t) {
    document.documentElement.setAttribute('data-theme', t);
    store('theme', t);
    syncThemeButtons();
  }
  function syncThemeButtons() {
    var dark = currentTheme() === 'dark';
    $$('[data-act="theme"]').forEach(function (b) {
      b.textContent = dark ? '☀' : '☾';
      b.setAttribute('title', dark ? '切换到亮色' : '切换到暗色');
    });
  }
  function toggleTheme() { applyTheme(currentTheme() === 'dark' ? 'light' : 'dark'); }

  /* =========================================================================
   * 3. 布局切换（网格 / 紧凑）
   * ========================================================================= */
  function currentLayout() {
    return document.documentElement.getAttribute('data-layout') || 'grid';
  }
  function applyLayout(l) {
    // 只有网格和紧凑两种。localStorage 里如果还留着老版本的 'list'，这里会被纠正成 grid
    if (['grid', 'compact'].indexOf(l) === -1) l = 'grid';
    document.documentElement.setAttribute('data-layout', l);
    store('bn_layout', l);
    // 同时镜像一份到磁贴容器上，方便只针对容器写样式
    var wrap = $('#tilesWrap');
    if (wrap) {
      wrap.classList.remove('layout-grid', 'layout-compact');
      wrap.classList.add('layout-' + l);
    }
    $$('.layout-switch button').forEach(function (b) {
      b.classList.toggle('active', b.getAttribute('data-layout') === l);
    });
  }
  function bindLayoutSwitch() {
    $$('.layout-switch button').forEach(function (b) {
      b.addEventListener('click', function () { applyLayout(b.getAttribute('data-layout')); });
    });
    applyLayout(currentLayout());
  }

  /* =========================================================================
   * 4~5. 筛选状态 + 渲染
   * ========================================================================= */
  var state = {
    tiles: [],        // [{id, el, cat, tags[], hay, title, domain, desc, url, pinned, private, status}]
    cat: 0,
    tag: '',
    q: '',
    hasWrap: false,
    // 服务端带 ?category= / ?tag= / ?q= 渲染时，DOM 里只有过滤后的子集，
    // 这时点侧边栏必须走整页跳转，否则会"筛到只剩子集里的书签"
    fullSet: true,
    checking: false
  };

  function catName(id) {
    var list = BN.categories || [];
    for (var i = 0; i < list.length; i++) if (list[i].id === id) return list[i].name;
    return '未分类';
  }
  function catExists(id) {
    var list = BN.categories || [];
    for (var i = 0; i < list.length; i++) if (list[i].id === id) return true;
    return false;
  }

  function readTile(node) {
    var tags = (node.getAttribute('data-tags') || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
    var o = {
      id: parseInt(node.getAttribute('data-id'), 10) || 0,
      el: node,
      cat: parseInt(node.getAttribute('data-category-id'), 10) || 0,
      tags: tags,
      title: node.getAttribute('data-title') || '',
      domain: node.getAttribute('data-domain') || '',
      desc: node.getAttribute('data-desc') || '',
      note: node.getAttribute('data-note') || '',
      url: node.getAttribute('data-url') || '',
      pinned: node.getAttribute('data-pinned') === '1',
      priv: node.getAttribute('data-private') === '1',
      status: parseInt(node.getAttribute('data-status'), 10),
      lastChecked: parseInt(node.getAttribute('data-last-checked'), 10) || 0,
      color: node.getAttribute('data-color') || ''
    };
    if (isNaN(o.status)) o.status = -1;
    o.hay = (o.title + ' ' + o.domain + ' ' + o.desc + ' ' + catName(o.cat) + ' ' + o.tags.join(' ')).toLowerCase();
    return o;
  }

  function initTiles() {
    var wrap = document.getElementById('tilesWrap');
    state.hasWrap = !!wrap;
    if (!wrap) return;
    state.tiles = $$('.tile', wrap).map(readTile);
  }

  function appendGroup(wrap, cat, title, list) {
    var section = el('section', 'tile-group');
    section.setAttribute('data-cat', String(cat));
    var h = el('h2', 'group-title');
    h.setAttribute('data-group-title', title);
    h.appendChild(document.createTextNode(title));
    var cnt = el('span', 'group-count', String(list.length));
    h.appendChild(cnt);
    section.appendChild(h);
    var tiles = el('div', 'tiles');
    list.forEach(function (t) { tiles.appendChild(t.el); });
    section.appendChild(tiles);
    wrap.appendChild(section);
  }

  /** 按当前 state 重新排列磁贴（移动已有元素，不重建节点，图标不会重新加载） */
  function renderView() {
    var wrap = document.getElementById('tilesWrap');
    var noResult = document.getElementById('noResult');
    if (!wrap) return;

    var q = state.q.toLowerCase();
    var matched = state.tiles.filter(function (t) {
      if (state.cat > 0 && t.cat !== state.cat) return false;
      if (state.tag && t.tags.indexOf(state.tag) === -1) return false;   // 精确匹配，不能用 indexOf 子串
      if (q && t.hay.indexOf(q) === -1) return false;
      return true;
    });

    // wrap.textContent = '' 会一次性摘掉所有子节点（旧分组 + 磁贴），
    // 不需要再逐个 removeChild：书签多的时候那是 N 次多余的 DOM 操作。
    wrap.textContent = '';

    if (matched.length === 0) {
      if (noResult) {
        noResult.hidden = false;
        var txt = document.getElementById('noResultText');
        if (txt) {
          if (state.q) {
            var eng = currentEngine();
            txt.textContent = '站内没找到「' + state.q + '」，按回车用' + eng.name + '搜索';
          } else if (state.tag) {
            txt.textContent = '「' + state.tag + '」这个标签下还没有书签';
          } else {
            txt.textContent = '这个分类还没有书签';
          }
        }
      }
      return;
    }
    if (noResult) noResult.hidden = true;

    // 分组先挂到 fragment 上，最后一次性挂到 wrap，减少多次重排
    var frag = document.createDocumentFragment();

    if (state.tag) {
      // 标签视图：不按分类分组，全部合成一个区块
      appendGroup(frag, -1, '标签：' + state.tag + '（' + matched.length + '）', matched);
      wrap.appendChild(frag);
      return;
    }
    if (state.cat > 0) {
      appendGroup(frag, state.cat, catName(state.cat), matched);
      wrap.appendChild(frag);
      return;
    }
    // 默认：按分类分组，未分类最后，空分类不显示
    var buckets = {};
    matched.forEach(function (t) {
      var cid = (t.cat > 0 && catExists(t.cat)) ? t.cat : 0;
      (buckets[cid] = buckets[cid] || []).push(t);
    });
    (BN.categories || []).forEach(function (c) {
      if (buckets[c.id]) appendGroup(frag, c.id, c.name, buckets[c.id]);
    });
    if (buckets[0]) appendGroup(frag, 0, '未分类', buckets[0]);
    wrap.appendChild(frag);
  }

  function syncSidebar() {
    $$('.cat-item').forEach(function (a) {
      a.classList.toggle('active', parseInt(a.getAttribute('data-cat'), 10) === state.cat && !state.tag);
    });
    $$('.tag-item').forEach(function (a) {
      a.classList.toggle('active', !!state.tag && a.getAttribute('data-tag') === state.tag);
    });
  }

  function pushUrl() {
    var p = [];
    if (state.cat > 0) p.push('category=' + state.cat);
    if (state.tag) p.push('tag=' + encodeURIComponent(state.tag));
    if (state.q) p.push('q=' + encodeURIComponent(state.q));
    var url = 'index.php' + (p.length ? '?' + p.join('&') : '');
    history.pushState({ cat: state.cat, tag: state.tag, q: state.q }, '', url);
  }

  function setCategory(cat) {
    state.cat = cat;
    state.tag = '';       // 分类和标签互斥：点分类清空标签
    syncSidebar();
    renderView();
    pushUrl();
  }
  function setTag(tag) {
    state.tag = tag;
    state.cat = 0;        // 点标签清空分类
    syncSidebar();
    renderView();
    pushUrl();
  }

  function bindSidebarFilter() {
    document.addEventListener('click', function (e) {
      var catA = e.target.closest ? e.target.closest('.cat-item') : null;
      if (catA) {
        if (!state.hasWrap || !state.fullSet) return;   // 交给浏览器整页跳转
        e.preventDefault();
        setCategory(parseInt(catA.getAttribute('data-cat'), 10) || 0);
        return;
      }
      var tagA = e.target.closest ? e.target.closest('.tag-item') : null;
      if (tagA) {
        if (!state.hasWrap || !state.fullSet) return;
        e.preventDefault();
        setTag(tagA.getAttribute('data-tag') || '');
      }
    });

    window.addEventListener('popstate', function () {
      var sp = new URLSearchParams(location.search);
      state.cat = parseInt(sp.get('category'), 10) || 0;
      state.tag = sp.get('tag') || '';
      state.q = sp.get('q') || '';
      var input = document.getElementById('searchInput');
      if (input) input.value = state.q;
      updateClearButton();
      syncSidebar();
      renderView();
    });
  }

  /* =========================================================================
   * 4. 站内搜索
   * ========================================================================= */
  function currentEngine() {
    var list = BN.searchEngines || [];
    var sel = document.getElementById('engineSel');
    var idx = sel ? (parseInt(sel.value, 10) || 0) : 0;
    return list[idx] || { name: '百度', url: 'https://www.baidu.com/s?wd=%s' };
  }

  function updateClearButton() {
    var input = document.getElementById('searchInput');
    var btn = document.getElementById('searchClear');
    if (!input || !btn) return;
    btn.hidden = input.value.trim() === '';
  }

  function doEngineSearch() {
    var input = document.getElementById('searchInput');
    var kw = input ? input.value.trim() : '';
    if (kw === '') { toast('请先输入关键词'); return; }
    var eng = currentEngine();
    var url = String(eng.url || '').replace('%s', encodeURIComponent(kw));
    window.open(url, '_blank', 'noopener');
  }

  function bindSearch() {
    var input = document.getElementById('searchInput');
    var sel = document.getElementById('engineSel');
    var clearBtn = document.getElementById('searchClear');

    if (sel) {
      var saved = store('bn_engine');
      if (saved !== null && sel.options.length) {
        var idx = parseInt(saved, 10);
        if (!isNaN(idx) && idx >= 0 && idx < sel.options.length) sel.value = String(idx);
      }
      sel.addEventListener('change', function () { store('bn_engine', sel.value); });
    }

    if (input) {
      var onFilter = debounce(function () {
        state.q = input.value.trim();
        renderView();
      }, 150);
      input.addEventListener('input', function () {
        updateClearButton();
        onFilter();
      });
      input.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        // 边打字边过滤；回车就直接拿下拉里选中的引擎去外面搜（搜索按钮已去掉）
        state.q = input.value.trim();
        renderView();
        if (state.q !== '') { pushUrl(); }
        doEngineSearch();
      });
      updateClearButton();
    }

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        if (input) { input.value = ''; input.focus(); }
        state.q = '';
        updateClearButton();
        if (!state.fullSet) { location.href = 'index.php'; return; }
        renderView();
        pushUrl();
      });
    }
  }

  /* =========================================================================
   * 6. 今天吃什么
   * ========================================================================= */
  function bindFood() {
    var btn = document.getElementById('foodRefresh');
    var nameEl = document.getElementById('foodName');
    if (!btn || !nameEl) return;
    btn.addEventListener('click', function () {
      var list = BN.foodList || [];
      if (list.length === 0) return;
      var cur = nameEl.textContent;
      var next = cur;
      for (var i = 0; i < 12 && next === cur; i++) {
        next = list[Math.floor(Math.random() * list.length)];
      }
      nameEl.textContent = next;
    });
  }

  /* =========================================================================
   * 7. 移动端抽屉
   * ========================================================================= */
  function openDrawer() {
    var side = document.getElementById('sidebar');
    var mask = document.getElementById('drawerMask');
    if (!side) return;
    side.classList.add('open');
    if (mask) mask.classList.add('open');
    document.body.classList.add('drawer-open');
  }
  function closeDrawer() {
    var side = document.getElementById('sidebar');
    var mask = document.getElementById('drawerMask');
    if (side) side.classList.remove('open');
    if (mask) mask.classList.remove('open');
    document.body.classList.remove('drawer-open');
  }
  function bindDrawer() {
    document.addEventListener('click', function (e) {
      if (e.target.closest && e.target.closest('[data-act="drawer"]')) { openDrawer(); return; }
      if (e.target.id === 'drawerMask') { closeDrawer(); }
    });
    // 抽屉里点分类 / 标签后自动收起
    document.addEventListener('click', function (e) {
      if (!e.target.closest || !e.target.closest('.sidebar')) return;
      if (e.target.closest('.cat-item') || e.target.closest('.tag-item')) {
        if (window.matchMedia('(max-width: 767px)').matches) closeDrawer();
      }
    });
  }

  /* =========================================================================
   * 8. 右键 / 长按菜单（仅管理员）
   * ========================================================================= */
  var ctxMenu = null;
  function closeCtxMenu() {
    if (ctxMenu && ctxMenu.parentNode) ctxMenu.parentNode.removeChild(ctxMenu);
    ctxMenu = null;
  }
  function buildCtxMenuItems(tile) {
    var t = readTile(tile);
    var items = [];
    items.push({ label: '✏️ 编辑', fn: function () { openBookmarkEditor(t.id); } });
    items.push({ label: '🔍 立即检测', fn: function () { checkOneTile(tile); } });
    items.push(t.pinned
      ? { label: '📌 取消置顶', fn: function () { toggleTileField(t, 'pin', 0); } }
      : { label: '📌 置顶', fn: function () { toggleTileField(t, 'pin', 1); } });
    items.push(t.priv
      ? { label: '🔓 设为公开', fn: function () { toggleTileField(t, 'private', 0); } }
      : { label: '🔒 设为私有', fn: function () { toggleTileField(t, 'private', 1); } });
    items.push({ label: '🔗 复制链接', fn: function () { copyText(t.url); } });
    items.push({ sep: true });
    items.push({ label: '🗑️ 删除', danger: true, fn: function () {
      confirmModal('删除书签', '确定要删除「' + escapeHtml(t.title) + '」吗？删除后会进入回收站。', function () {
        api('bookmark_delete', { id: t.id }).then(function () {
          removeTile(t.id);
          bumpDataVersion();
          toast('已删除', 'ok');
        }).catch(function (err) { toast(err.message, 'err'); });
      });
    } });
    return items;
  }
  function showCtxMenu(tile, x, y) {
    closeCtxMenu();
    var menu = el('div', 'ctx-menu');
    buildCtxMenuItems(tile).forEach(function (it) {
      if (it.sep) { menu.appendChild(el('div', 'ctx-sep')); return; }
      var b = el('button', 'ctx-item' + (it.danger ? ' danger' : ''), it.label);
      b.type = 'button';
      b.addEventListener('click', function () { closeCtxMenu(); it.fn(); });
      menu.appendChild(b);
    });
    // 先渲染到屏幕外测量宽高，再定位，避免贴边溢出
    menu.style.left = '-9999px';
    menu.style.top = '0';
    document.body.appendChild(menu);
    var w = menu.offsetWidth, h = menu.offsetHeight;
    var left = x, top = y;
    if (left + w > window.innerWidth - 8) left = Math.max(8, window.innerWidth - w - 8);
    if (top + h > window.innerHeight - 8) top = Math.max(8, window.innerHeight - h - 8);
    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
    ctxMenu = menu;
  }
  function bindCtxMenu() {
    if (!IS_ADMIN) return;
    var pressTimer = null;
    var longPressed = false;

    document.addEventListener('contextmenu', function (e) {
      var tile = e.target.closest ? e.target.closest('.tile') : null;
      if (!tile) { closeCtxMenu(); return; }
      if (e.target.closest('.tile-admin')) return;
      e.preventDefault();
      showCtxMenu(tile, e.clientX, e.clientY);
    });

    // 移动端长按 500ms
    document.addEventListener('touchstart', function (e) {
      var tile = e.target.closest ? e.target.closest('.tile') : null;
      if (!tile) return;
      longPressed = false;
      var touch = e.touches[0];
      pressTimer = setTimeout(function () {
        longPressed = true;
        showCtxMenu(tile, touch.clientX, touch.clientY);
        if (navigator.vibrate) { try { navigator.vibrate(15); } catch (err) {} }
      }, 500);
    }, { passive: true });
    document.addEventListener('touchmove', function () { clearTimeout(pressTimer); }, { passive: true });
    document.addEventListener('touchend', function (e) {
      clearTimeout(pressTimer);
      if (longPressed) {
        // 长按已经弹了菜单，阻止随后的 click 跳到链接
        e.preventDefault();
        e.stopPropagation();
        longPressed = false;
      }
    }, { capture: true });

    document.addEventListener('click', function (e) {
      if (ctxMenu && !e.target.closest('.ctx-menu')) closeCtxMenu();
    });
    window.addEventListener('scroll', closeCtxMenu, true);
    window.addEventListener('blur', closeCtxMenu);
  }

  /* =========================================================================
   * 9. 通用弹窗
   * ========================================================================= */
  var modalState = { mask: null, dirty: false, onClose: null };
  // visualViewport 的 resize 监听只注册一次，不能每开一个弹窗就加一个
  var viewportBound = false;

  function closeModal(force) {
    if (!modalState.mask) return;
    if (!force && modalState.dirty) {
      if (!window.confirm('内容未保存，确认关闭？')) return;
    }
    if (modalState.onClose) { try { modalState.onClose(); } catch (e) {} }
    if (modalState.mask.parentNode) modalState.mask.parentNode.removeChild(modalState.mask);
    modalState = { mask: null, dirty: false, onClose: null };
    document.body.style.removeProperty('overflow');
  }

  /**
   * 打开一个通用弹窗。
   * @param {string} title   标题
   * @param {string} bodyHtml 内容（调用方负责转义）
   * @param {Array}  buttons [{label, cls, onClick}]
   * @param {object} opts    {width, onClose, noDraft}
   */
  function openModal(title, bodyHtml, buttons, opts) {
    closeModal(true);
    opts = opts || {};
    var mask = el('div', 'modal-mask');
    var modal = el('div', 'modal');
    if (opts.width) modal.style.maxWidth = opts.width;

    var head = el('div', 'modal-head');
    head.appendChild(el('h3', null, title));
    var closeBtn = el('button', 'modal-close', '×');
    closeBtn.type = 'button';
    closeBtn.setAttribute('aria-label', '关闭');
    closeBtn.addEventListener('click', function () { closeModal(false); });
    head.appendChild(closeBtn);

    var body = el('div', 'modal-body');
    body.innerHTML = bodyHtml;

    var foot = el('div', 'modal-foot');
    (buttons || []).forEach(function (b) {
      var btn = el('button', 'btn ' + (b.cls || 'ghost'), b.label);
      btn.type = 'button';
      btn.addEventListener('click', function () { b.onClick(modal); });
      foot.appendChild(btn);
    });

    modal.appendChild(head);
    modal.appendChild(body);
    modal.appendChild(foot);
    mask.appendChild(modal);
    mask.addEventListener('mousedown', function (e) { if (e.target === mask) closeModal(false); });
    document.body.appendChild(mask);
    document.body.style.overflow = 'hidden';

    modalState.mask = mask;
    modalState.dirty = false;
    modalState.onClose = opts.onClose || null;

    if (!opts.noDraft) {
      body.addEventListener('input', function () { modalState.dirty = true; });
      body.addEventListener('change', function () { modalState.dirty = true; });
    }

    // 移动端软键盘：输入框聚焦时滚到可视区中间
    bindKeyboardScroll(body);

    var first = body.querySelector('input,select,textarea,button');
    if (first && window.matchMedia('(min-width: 768px)').matches) {
      setTimeout(function () { try { first.focus(); } catch (e) {} }, 60);
    }
    return modal;
  }

  function confirmModal(title, message, onOk) {
    openModal(title, '<p style="margin:0;color:var(--text-2)">' + message + '</p>', [
      { label: '取消', cls: 'ghost', onClick: function () { closeModal(true); } },
      { label: '确定', cls: 'danger', onClick: function () { closeModal(true); onOk(); } }
    ], { noDraft: true, width: '420px' });
  }

  /** 软键盘处理：聚焦时把输入框滚到可视区中间 */
  function bindKeyboardScroll(container) {
    $$('input,textarea,select', container).forEach(function (inp) {
      inp.addEventListener('focus', function () {
        setTimeout(function () {
          try { inp.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) { inp.scrollIntoView(); }
        }, 280);
      });
    });
    if (window.visualViewport && !viewportBound) {
      viewportBound = true;
      window.visualViewport.addEventListener('resize', function () {
        if (!modalState.mask) return;
        var modal = $('.modal', modalState.mask);
        if (!modal) return;
        var h = window.visualViewport.height;
        modal.style.maxHeight = Math.max(220, h - 40) + 'px';
      });
    }
  }

  /* =========================================================================
   * 10. 书签编辑弹窗
   * ========================================================================= */
  function tileById(id) {
    for (var i = 0; i < state.tiles.length; i++) if (state.tiles[i].id === id) return state.tiles[i];
    return null;
  }

  /** 标签自动补全候选：直接取左侧栏已经渲染出来的标签列表 */
  function tagSuggestions() {
    return $$('.tag-item[data-tag]').map(function (a) { return a.getAttribute('data-tag'); });
  }

  function bookmarkFormHtml(b) {
    b = b || {};
    var catOpts = '<option value="0">未分类</option>';
    (BN.categories || []).forEach(function (c) {
      catOpts += '<option value="' + c.id + '"' + (parseInt(b.category_id, 10) === c.id ? ' selected' : '') + '>'
        + escapeHtml(c.name) + '</option>';
    });
    var swatches = '<button type="button" class="color-swatch' + (b.color ? '' : ' active') + '" data-color="" title="不设置"></button>';
    (BN.colorList || []).forEach(function (c) {
      swatches += '<button type="button" class="color-swatch' + (b.color === c.key ? ' active' : '')
        + '" data-color="' + escapeHtml(c.key) + '" style="background:' + escapeHtml(c.hex) + '" title="' + escapeHtml(c.label) + '"></button>';
    });
    var tagOptions = tagSuggestions().map(function (t) { return '<option value="' + escapeHtml(t) + '"></option>'; }).join('');

    return ''
      + '<div class="form-row"><label for="bm-title">标题</label>'
      + '<input type="text" id="bm-title" name="title" maxlength="255" value="' + escapeHtml(b.title || '') + '"></div>'
      + '<div class="form-row"><label for="bm-url">网址</label>'
      + '<input type="text" id="bm-url" name="url" maxlength="2000" value="' + escapeHtml(b.url || '') + '" placeholder="https://">'
      + '<div class="hint" id="bm-url-hint"></div></div>'
      + '<div class="form-row"><label for="bm-cat">分类</label>'
      + '<select id="bm-cat" name="category_id">' + catOpts + '</select></div>'
      + '<div class="form-row"><label for="bm-tags">标签（用逗号分隔，最多 10 个）</label>'
      + '<input type="text" id="bm-tags" name="tags" maxlength="240" list="bm-tag-list" value="' + escapeHtml(b.tags || '') + '">'
      + '<datalist id="bm-tag-list">' + tagOptions + '</datalist></div>'
      + '<div class="form-row"><label for="bm-desc">简介</label>'
      + '<textarea id="bm-desc" name="description" maxlength="500">' + escapeHtml(b.description || '') + '</textarea></div>'
      + '<div class="form-row"><label for="bm-note">备注</label>'
      + '<textarea id="bm-note" name="note" maxlength="1000">' + escapeHtml(b.note || '') + '</textarea></div>'
      + '<div class="form-row"><label>颜色</label><div class="color-picker" id="bm-colors">' + swatches + '</div>'
      + '<input type="hidden" id="bm-color" name="color" value="' + escapeHtml(b.color || '') + '"></div>'
      + '<div class="form-row switch-row"><input type="checkbox" id="bm-private" name="is_private" value="1"'
      + (parseInt(b.is_private, 10) === 1 ? ' checked' : '') + '><label for="bm-private" style="margin:0">私有（只有登录后可见）</label></div>';
  }

  function collectBookmarkForm(modal) {
    return {
      id: modal.getAttribute('data-bm-id') || '',
      title: ($('#bm-title', modal) || {}).value || '',
      url: ($('#bm-url', modal) || {}).value || '',
      category_id: ($('#bm-cat', modal) || {}).value || '0',
      tags: ($('#bm-tags', modal) || {}).value || '',
      description: ($('#bm-desc', modal) || {}).value || '',
      note: ($('#bm-note', modal) || {}).value || '',
      color: ($('#bm-color', modal) || {}).value || '',
      is_private: ($('#bm-private', modal) && $('#bm-private', modal).checked) ? 1 : 0
    };
  }

  function saveBookmark(modal, keepOpen) {
    var data = collectBookmarkForm(modal);
    if (data.url.trim() === '') { toast('请填写网址', 'err'); return; }
    if (data.title.trim() === '') { toast('请填写标题', 'err'); return; }
    api('bookmark_save', data).then(function (json) {
      modalState.dirty = false;
      var b = (json.data && json.data.bookmark) ? json.data.bookmark : null;
      upsertTile(b || { id: parseInt(data.id, 10) || 0 });
      bumpDataVersion();
      toast('已保存', 'ok');
      if (keepOpen) {
        var idEl = modal;
        idEl.setAttribute('data-bm-id', String((b && b.id) || ''));
        var urlEl = $('#bm-url', modal);
        if (urlEl) urlEl.value = '';
        var titleEl = $('#bm-title', modal);
        if (titleEl) titleEl.value = '';
        var descEl = $('#bm-desc', modal);
        if (descEl) descEl.value = '';
        if (urlEl) urlEl.focus();
      } else {
        closeModal(true);
      }
    }).catch(function (err) { toast(err.message, 'err'); });
  }

  function openBookmarkEditor(id, presetUrl) {
    var t = id ? tileById(id) : null;
    var base = t
      ? { id: t.id, title: t.title, url: t.url, category_id: t.cat, tags: t.tags.join(','), description: t.desc, note: t.note || '', color: t.color, is_private: t.priv ? 1 : 0 }
      : { id: '', title: '', url: presetUrl || '', category_id: state.cat > 0 ? state.cat : 0, tags: '', description: '', note: '', color: '', is_private: 0 };

    var modal = openModal(id ? '编辑书签' : '添加书签', bookmarkFormHtml(base), [
      { label: '取消', cls: 'ghost', onClick: function () { closeModal(false); } },
      { label: '保存并继续添加', cls: 'ghost', onClick: function (m) { saveBookmark(m, true); } },
      { label: '保存', cls: 'primary', onClick: function (m) { saveBookmark(m, false); } }
    ], { width: '560px' });

    if (id) modal.setAttribute('data-bm-id', String(id));

    // 颜色选择
    $$('#bm-colors .color-swatch', modal).forEach(function (sw) {
      sw.addEventListener('click', function () {
        $$('#bm-colors .color-swatch', modal).forEach(function (x) { x.classList.remove('active'); });
        sw.classList.add('active');
        var hidden = $('#bm-color', modal);
        if (hidden) hidden.value = sw.getAttribute('data-color') || '';
        modalState.dirty = true;
      });
    });

    // 网址失焦：抓取元信息 + 重复检测（实现在 assets/common.js，和后台编辑页共用）
    BNU.bindMetaLookup($('#bm-url', modal), {
      hint: $('#bm-url-hint', modal),
      title: $('#bm-title', modal),
      desc: $('#bm-desc', modal),
      tags: $('#bm-tags', modal)
    });
  }

  /** 由书签地址推导站点自己的 /favicon.ico，逻辑与 PHP 的 bn_site_favicon() 保持一致 */
  function siteFavicon(url) {
    try {
      var u = new URL(url, location.href);
      if (u.protocol !== 'http:' && u.protocol !== 'https:') return '';
      // 页面是 https 时统一用 https 请求图标，避免被浏览器按混合内容拦掉
      var proto = (location.protocol === 'https:') ? 'https:' : u.protocol;
      return proto + '//' + u.host + '/favicon.ico';
    } catch (e) { return ''; }
  }

  /** 把一条书签数据变成磁贴元素（结构与 PHP 的 bn_render_tile 保持一致） */
  function buildTile(b) {
    var node = el('div', 'tile');
    setTileFlags(node, b);
    var icon = el('span', 'tile-icon');
    var fb = el('span', 'icon-fallback', '🔗');
    icon.appendChild(fb);

    // 图标三级兜底：icon_local → icon_url → 站点自己的 /favicon.ico
    var fav = siteFavicon(b.url || '');
    var primary = '';
    if (b.icon_local) { primary = 'assets/icons/' + b.icon_local; }
    else if (b.icon_url) { primary = b.icon_url; }
    if (primary === '') { primary = fav; }

    if (primary !== '') {
      var img = document.createElement('img');
      img.alt = '';
      img.loading = 'lazy';
      img.referrerPolicy = 'no-referrer';
      img.src = primary;
      var tried = false;
      img.addEventListener('error', function () {
        // 主图标挂了就先换站点 favicon 再试一次，还失败才移除（露出下面的 🔗）
        if (fav && primary !== fav && !tried) { tried = true; img.src = fav; return; }
        img.remove();
      });
      icon.appendChild(img);
    }
    node.appendChild(icon);
    node.appendChild(el('span', 'tile-title', b.title || ''));
    if (b.is_pinned || b.is_private) {
      node.appendChild(el('span', 'tile-flags', (b.is_pinned ? '📌' : '') + (b.is_private ? '🔒' : '')));
    }
    var link = document.createElement('a');
    link.className = 'tile-link';
    link.href = 'index.php?c=go&id=' + (parseInt(b.id, 10) || 0);
    link.target = '_blank';                       // 新标签页打开
    link.rel = 'noopener noreferrer';
    link.setAttribute('aria-label', '打开 ' + (b.title || '') + '（新标签页）');
    link.title = '最后检测：' + (b.last_checked > 0 ? relativeTime(b.last_checked) : '从未检测');
    node.appendChild(link);
    if (IS_ADMIN) {
      var admin = el('span', 'tile-admin');
      var eb = el('button', null, '编辑'); eb.type = 'button'; eb.setAttribute('data-act', 'tile-edit'); eb.setAttribute('data-id', String(b.id || ''));
      var db = el('button', null, '删除'); db.type = 'button'; db.setAttribute('data-act', 'tile-delete'); db.setAttribute('data-id', String(b.id || ''));
      admin.appendChild(eb); admin.appendChild(db);
      node.appendChild(admin);
    }
    return node;
  }

  function setTileFlags(node, b) {
    node.className = 'tile ' + (b.status === 1 ? 's-ok' : (b.status === 0 ? 's-bad' : 's-unknown'));
    node.setAttribute('data-id', String(b.id || 0));
    node.setAttribute('data-category-id', String(b.category_id || 0));
    node.setAttribute('data-tags', b.tags || '');
    node.setAttribute('data-title', b.title || '');
    node.setAttribute('data-desc', b.description || '');
    node.setAttribute('data-note', b.note || '');
    node.setAttribute('data-url', b.url || '');
    // 域名和备注也要落到 DOM 上：新建/刚保存的磁贴如果不刷新页面，
    // 编辑弹窗和站内搜索都要靠这两个属性。
    var dom = String(b.url || '').replace(/^https?:\/\//i, '').split('/')[0].replace(/^www\./, '');
    node.setAttribute('data-domain', dom);
    node.setAttribute('data-pinned', b.is_pinned ? '1' : '0');
    node.setAttribute('data-private', b.is_private ? '1' : '0');
    node.setAttribute('data-status', String(b.status == null ? -1 : b.status));
    node.setAttribute('data-last-checked', String(b.last_checked || 0));
    // 从没测过的用虚线描边，跟「测过但连不上」的实线灰区分开
    node.setAttribute('data-checked', (parseInt(b.last_checked, 10) || 0) > 0 ? '1' : '0');
    node.setAttribute('data-color', b.color || '');
  }

  function upsertTile(b) {
    if (!b || !b.id) return;
    var found = tileById(b.id);
    if (found) {
      // 就地更新：重建这一个磁贴元素
      var old = found.el;
      setTileFlags(old, b);
      if (b.title) {
        var tt = old.querySelector('.tile-title');
        if (tt) tt.textContent = b.title;
      }
      var flags = old.querySelector('.tile-flags');
      if (b.is_pinned || b.is_private) {
        var txt = (b.is_pinned ? '📌' : '') + (b.is_private ? '🔒' : '');
        if (flags) { flags.textContent = txt; } else { old.appendChild(el('span', 'tile-flags', txt)); }
      } else if (flags) { flags.remove(); }
      state.tiles = state.tiles.map(function (t) { return t.id === b.id ? readTile(old) : t; });
      renderView();
      return;
    }
    var node = buildTile(b);
    var wrap = document.getElementById('tilesWrap');
    if (!wrap) { return; }
    wrap.appendChild(node);
    var rec = readTile(node);
    state.tiles.push(rec);
    // 新加的书签默认在「未分类」，直接把分类切到全部方便看到
    if (state.cat > 0 || state.tag) { state.cat = 0; state.tag = ''; syncSidebar(); }
    renderView();
  }

  function removeTile(id) {
    var t = tileById(id);
    if (t && t.el.parentNode) t.el.parentNode.removeChild(t.el);
    state.tiles = state.tiles.filter(function (x) { return x.id !== id; });
    renderView();
  }

  function toggleTileField(t, field, value) {
    var action = field === 'pin' ? 'toggle_pin' : 'toggle_private';
    api(action, { id: t.id, value: value }).then(function () {
      var node = t.el;
      node.setAttribute('data-' + (field === 'pin' ? 'pinned' : 'private'), value ? '1' : '0');
      var flags = node.querySelector('.tile-flags');
      var pinned = node.getAttribute('data-pinned') === '1';
      var priv = node.getAttribute('data-private') === '1';
      if (pinned || priv) {
        var txt = (pinned ? '📌' : '') + (priv ? '🔒' : '');
        if (flags) { flags.textContent = txt; } else { node.appendChild(el('span', 'tile-flags', txt)); }
      } else if (flags) { flags.remove(); }
      state.tiles = state.tiles.map(function (x) { return x.id === t.id ? readTile(node) : x; });
      renderView();
      bumpDataVersion();
      toast('已更新', 'ok');
    }).catch(function (err) { toast(err.message, 'err'); });
  }

  /* =========================================================================
   * 11. 快速添加浮层
   * ========================================================================= */
  var quickAdd = null;
  function closeQuickAdd() {
    if (quickAdd && quickAdd.parentNode) quickAdd.parentNode.removeChild(quickAdd);
    quickAdd = null;
    document.body.style.removeProperty('overflow');
  }
  function openQuickAdd() {
    if (!IS_ADMIN) return;
    closeQuickAdd();
    var mask = el('div', 'quickadd-mask');
    var box = el('div', 'quickadd');
    var input = document.createElement('input');
    input.type = 'text';
    input.placeholder = '粘贴网址，回车保存';
    input.setAttribute('autocomplete', 'off');
    var hint = el('div', 'quickadd-hint', '保存到「未分类」，稍后整理。ESC 关闭');
    box.appendChild(input);
    box.appendChild(hint);
    mask.appendChild(box);
    mask.addEventListener('mousedown', function (e) { if (e.target === mask) closeQuickAdd(); });
    document.body.appendChild(mask);
    document.body.style.overflow = 'hidden';
    quickAdd = mask;
    setTimeout(function () { input.focus(); }, 50);
    bindKeyboardScroll(box);

    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { closeQuickAdd(); return; }
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var raw = input.value.trim();
      if (raw === '') return;
      input.disabled = true;
      hint.textContent = '正在保存…';
      api('bookmark_save', { url: raw, quick: 1 }).then(function (json) {
        var b = (json.data && json.data.bookmark) ? json.data.bookmark : null;
        if (b) upsertTile(b);
        bumpDataVersion();
        toast('已添加', 'ok');
        closeQuickAdd();
      }).catch(function (err) {
        input.disabled = false;
        hint.textContent = err.message;
        input.focus();
      });
    });
  }

  /* =========================================================================
   * 12. 分类快捷添加
   * ========================================================================= */
  function openCategoryAdd() {
    if (!IS_ADMIN) return;
    var modal = openModal('添加分类',
      '<div class="form-row"><label for="cat-name">分类名称</label>'
      + '<input type="text" id="cat-name" maxlength="50" placeholder="例如：工具"></div>',
      [
        { label: '取消', cls: 'ghost', onClick: function () { closeModal(false); } },
        { label: '保存', cls: 'primary', onClick: function (m) {
          var name = ($('#cat-name', m) || {}).value || '';
          name = name.trim();
          if (name === '') { toast('请填写分类名称', 'err'); return; }
          api('category_save', { name: name }).then(function (json) {
            modalState.dirty = false;
            var cat = (json.data && json.data.category) ? json.data.category : null;
            if (cat) {
              BN.categories = BN.categories || [];
              BN.categories.push({ id: cat.id, name: cat.name, count: 0 });
            }
            bumpDataVersion();
            toast('分类已添加', 'ok');
            closeModal(true);
            // 侧边栏的「＋ 添加分类」按钮前面插入一项
            var nav = $('.cat-list');
            var addBtn = $('.cat-add');
            if (nav && cat) {
              var a = document.createElement('a');
              a.className = 'cat-item';
              a.href = 'index.php?category=' + cat.id;
              a.setAttribute('data-cat', String(cat.id));
              a.innerHTML = '<span class="nm">' + escapeHtml(cat.name) + '</span><span class="cnt">0</span>';
              nav.insertBefore(a, addBtn || null);
            }
          }).catch(function (err) { toast(err.message, 'err'); });
        } }
      ], { width: '420px' });
    void modal;
  }

  /* =========================================================================
   * 13. 检测链接
   * ========================================================================= */
  function applyStatusToTile(node, status, lastChecked) {
    node.classList.remove('s-ok', 's-bad', 's-unknown');
    node.classList.add(status === 1 ? 's-ok' : (status === 0 ? 's-bad' : 's-unknown'));
    node.setAttribute('data-status', String(status));
    node.setAttribute('data-last-checked', String(lastChecked || 0));
    node.setAttribute('data-checked', '1');   // 刚检测过，描边从虚线变实线
    var link = node.querySelector('.tile-link');
    if (link) link.title = '最后检测：' + (lastChecked ? relativeTime(lastChecked) : '从未检测');
  }

  function checkOneTile(node) {
    var id = parseInt(node.getAttribute('data-id'), 10) || 0;
    if (!id) return Promise.resolve();
    return api('check_one', { id: id }).then(function (json) {
      var d = json.data || {};
      applyStatusToTile(node, parseInt(d.status, 10), d.last_checked || Math.floor(Date.now() / 1000));
    });
  }

  function checkAllTiles() {
    if (state.checking) { state.checking = false; toast('已请求中断'); return; }
    var list = state.tiles.slice();
    if (list.length === 0) { toast('没有可检测的书签'); return; }
    state.checking = true;
    var done = 0, ok = 0, bad = 0, unknown = 0;
    var t = toast('正在检测 0/' + list.length, null, 60000);
    var step = function (i) {
      if (!state.checking || i >= list.length) {
        state.checking = false;
        if (t && t.parentNode) t.parentNode.removeChild(t);
        toast('检测完成：正常 ' + ok + '，异常 ' + bad + '，无法检测 ' + unknown, 'ok', 3200);
        bumpDataVersion();
        return;
      }
      checkOneTile(list[i].el).then(function () {
        var st = parseInt(list[i].el.getAttribute('data-status'), 10);
        if (st === 1) ok++; else if (st === 0) bad++; else unknown++;
        done++;
        t.textContent = '正在检测 ' + done + '/' + list.length + '（再点一次可中断）';
      }).catch(function () {
        unknown++; done++;
        t.textContent = '正在检测 ' + done + '/' + list.length;
      }).then(function () {
        setTimeout(function () { step(i + 1); }, 120);
      });
    };
    step(0);
  }

  /* =========================================================================
   * 15. 多标签页同步
   * ========================================================================= */
  function bindStorageSync() {
    window.addEventListener('storage', function (e) {
      if (e.key !== 'bn_data_updated') return;
      showSyncBar();
    });
  }
  function showSyncBar() {
    if (document.getElementById('syncBar')) return;
    var bar = el('div', 'sync-bar', '数据已在其他标签页更新，点此刷新');
    bar.id = 'syncBar';
    bar.addEventListener('click', function () { location.reload(); });
    document.body.appendChild(bar);
  }

  /* =========================================================================
   * 全局事件绑定
   * ========================================================================= */
  function bindGlobalClicks() {
    document.addEventListener('click', function (e) {
      var themeBtn = e.target.closest ? e.target.closest('[data-act="theme"]') : null;
      if (themeBtn) { toggleTheme(); return; }

      var tagMore = e.target.closest ? e.target.closest('[data-act="tag-more"]') : null;
      if (tagMore) {
        var list = document.getElementById('tagList');
        if (list) {
          var expanded = list.classList.toggle('expanded');
          tagMore.textContent = expanded ? '收起' : '展开全部';
        }
        return;
      }

      var act = e.target.closest ? e.target.closest('[data-act]') : null;
      if (!act) return;
      var a = act.getAttribute('data-act');

      if (a === 'top') { window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
      if (a === 'toolbar-toggle') {
        var bar = document.getElementById('adminToolbar');
        if (bar) bar.classList.toggle('open');
        return;
      }
      if (a === 'quick-add') { openQuickAdd(); return; }
      if (a === 'add-category') { openCategoryAdd(); return; }
      if (a === 'check-all') { checkAllTiles(); return; }
      if (a === 'tile-edit') {
        var id = parseInt(act.getAttribute('data-id'), 10) || 0;
        var tile = tileById(id);
        if (tile) openBookmarkEditor(id);
        return;
      }
      if (a === 'tile-delete') {
        var did = parseInt(act.getAttribute('data-id'), 10) || 0;
        var dt = tileById(did);
        if (!dt) return;
        confirmModal('删除书签', '确定要删除「' + escapeHtml(dt.title) + '」吗？删除后会进入回收站。', function () {
          api('bookmark_delete', { id: did }).then(function () {
            removeTile(did);
            bumpDataVersion();
            toast('已删除', 'ok');
          }).catch(function (err) { toast(err.message, 'err'); });
        });
        return;
      }
    });
  }

  function bindKeyboard() {
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        if (ctxMenu) { closeCtxMenu(); return; }
        if (quickAdd) { closeQuickAdd(); return; }
        if (modalState.mask) { closeModal(false); return; }
        closeDrawer();
        return;
      }
      // n 键快速添加（管理员，且焦点不在输入框里）
      if (IS_ADMIN && (e.key === 'n' || e.key === 'N') && !e.ctrlKey && !e.metaKey && !e.altKey) {
        var tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable) return;
        if (modalState.mask || quickAdd) return;
        e.preventDefault();
        openQuickAdd();
      }
    });
  }

  /** 工具栏「添加书签」按钮：点击打开快速添加，长按打开完整编辑弹窗 */
  function bindToolbarAdd() {
    $$('[data-act="quick-add"]').forEach(function (btn) {
      var timer = null, longPressed = false;
      var start = function () {
        longPressed = false;
        timer = setTimeout(function () { longPressed = true; openBookmarkEditor(0); }, 600);
      };
      var cancel = function () { clearTimeout(timer); };
      btn.addEventListener('mousedown', start);
      btn.addEventListener('mouseup', cancel);
      btn.addEventListener('mouseleave', cancel);
      btn.addEventListener('touchstart', start, { passive: true });
      btn.addEventListener('touchend', cancel);
      btn.addEventListener('touchcancel', cancel);
      // 长按已经打开完整弹窗时，拦掉随后的 click（否则还会再开快速添加浮层）
      btn.addEventListener('click', function (e) {
        if (longPressed) { e.preventDefault(); e.stopPropagation(); longPressed = false; }
      }, true);
    });
  }

  /* =========================================================================
   * 初始化
   * ========================================================================= */
  function init() {
    initTiles();
    syncThemeButtons();
    bindLayoutSwitch();
    bindSearch();
    bindFood();
    bindDrawer();
    bindCtxMenu();
    bindSidebarFilter();
    bindGlobalClicks();
    bindKeyboard();
    bindStorageSync();
    if (IS_ADMIN) bindToolbarAdd();

    // 从 URL 读取初始筛选状态
    var sp = new URLSearchParams(location.search);
    state.cat = parseInt(sp.get('category'), 10) || 0;
    state.tag = sp.get('tag') || '';
    state.q = sp.get('q') || '';
    state.fullSet = !(sp.get('category') || sp.get('tag') || sp.get('q'));
    syncSidebar();

  }

  init();
})();
