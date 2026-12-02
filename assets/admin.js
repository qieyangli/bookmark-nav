/* ===========================================================================
 * assets/admin.js —— 后台全部交互（原生 JS，无任何框架）
 *
 * 模块索引：
 *   1.  工具层        选择器、转义、toast、统一 API 请求、确认弹窗
 *   2.  主题 / 抽屉
 *   3.  批量选择      全选 / 反选 / 取消、表头联动、底部操作栏显隐与计数
 *   4.  批量操作      删除 / 移动分类 / 私有 / 置顶 / 检测 / 批量加去标签
 *   5.  行内操作      单条检测 / 置顶 / 删除、仪表盘快捷删除
 *   6.  分类管理      重命名、删除（移到未分类 / 一起进回收站）、批量删除
 *   7.  回收站        恢复 / 彻底删除 / 清空
 *   8.  重复检测      扫描、逐组合并、全部自动合并
 *   9.  系统设置      分组 AJAX 提交、动态增删行、色块、复制
 *   10. 书签编辑页    网址失焦抓取元信息 + 重复检测、色块
 *   11. 仪表盘        检测所有链接 / 立即备份
 *   12. 杂项          每页条数记忆、上传恢复面板、数字输入守卫
 * =========================================================================== */
(function () {
  'use strict';

  var BN = window.BN || {};
  var TOKEN = BN.token || '';

  /* =========================================================================
   * 1. 工具层（实现在 assets/common.js，前台后台共用）
   * ========================================================================= */
  var BNU = window.BNU || {};
  var $ = BNU.$, $$ = BNU.$$, escapeHtml = BNU.escapeHtml, el = BNU.el;
  var toast = BNU.toast, api = BNU.api;
  function copyText(text) { BNU.copyText(text, '已复制'); }

  var modalState = { mask: null, onClose: null };

  function closeModal(force) {
    if (!modalState.mask) return;
    if (!force && modalState.confirmClose === false) return;
    if (modalState.onClose) { try { modalState.onClose(); } catch (e) {} }
    if (modalState.mask.parentNode) modalState.mask.parentNode.removeChild(modalState.mask);
    modalState = { mask: null, onClose: null };
    document.body.style.removeProperty('overflow');
  }

  /**
   * 通用弹窗。
   * @param {string} title
   * @param {string} bodyHtml
   * @param {Array}  buttons [{label, cls, onClick}]
   * @returns {HTMLElement} modal 元素
   */
  function openModal(title, bodyHtml, buttons) {
    closeModal(true);
    var mask = el('div', 'modal-mask');
    var modal = el('div', 'modal');
    var head = el('div', 'modal-head');
    head.appendChild(el('h3', null, title));
    var close = el('button', 'modal-close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', '关闭');
    close.addEventListener('click', function () { closeModal(true); });
    head.appendChild(close);
    var body = el('div', 'modal-body');
    body.innerHTML = bodyHtml;
    var foot = el('div', 'modal-foot');
    (buttons || []).forEach(function (b) {
      var btn = el('button', 'btn ' + (b.cls || 'ghost'), b.label);
      btn.type = 'button';
      btn.addEventListener('click', function () { b.onClick(modal); });
      foot.appendChild(btn);
    });
    modal.appendChild(head); modal.appendChild(body); modal.appendChild(foot);
    mask.appendChild(modal);
    mask.addEventListener('mousedown', function (e) { if (e.target === mask) closeModal(true); });
    document.body.appendChild(mask);
    document.body.style.overflow = 'hidden';
    modalState.mask = mask;
    return modal;
  }

  function confirmModal(title, message, onOk, okLabel) {
    openModal(title, '<p>' + message + '</p>', [
      { label: '取消', cls: 'ghost', onClick: function () { closeModal(true); } },
      { label: okLabel || '确定', cls: 'danger', onClick: function () { closeModal(true); onOk(); } }
    ]);
  }

  /* =========================================================================
   * 2. 主题 / 抽屉
   * ========================================================================= */
  function syncThemeButtons() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    $$('[data-act="theme"]').forEach(function (b) {
      b.textContent = dark ? '☀' : '☾';
      b.setAttribute('title', dark ? '切换到亮色' : '切换到暗色');
    });
  }
  function bindTheme() {
    syncThemeButtons();
    document.addEventListener('click', function (e) {
      if (!e.target.closest || !e.target.closest('[data-act="theme"]')) return;
      var dark = document.documentElement.getAttribute('data-theme') === 'dark';
      var next = dark ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      try { localStorage.setItem('theme', next); } catch (err) {}
      syncThemeButtons();
    });
  }

  function closeDrawer() {
    var side = document.getElementById('adminSide');
    var mask = document.getElementById('adminMask');
    if (side) side.classList.remove('open');
    if (mask) mask.classList.remove('open');
    document.body.classList.remove('admin-drawer-open');
  }
  function bindDrawer() {
    document.addEventListener('click', function (e) {
      if (e.target.closest && e.target.closest('[data-act="admin-drawer"]')) {
        var side = document.getElementById('adminSide');
        var mask = document.getElementById('adminMask');
        if (side) side.classList.add('open');
        if (mask) mask.classList.add('open');
        document.body.classList.add('admin-drawer-open');
        return;
      }
      if (e.target.id === 'adminMask') { closeDrawer(); }
      if (e.target.closest && e.target.closest('.admin-nav a')) { closeDrawer(); }
    });
  }

  /* =========================================================================
   * 3. 批量选择
   * ========================================================================= */
  function rowChecks() { return $$('.row-check'); }
  function selectedIds() {
    return rowChecks().filter(function (c) { return c.checked; })
      .map(function (c) { return parseInt(c.value, 10) || 0; })
      .filter(function (v) { return v > 0; });
  }

  function refreshSelection() {
    var ids = selectedIds();
    var n = ids.length;
    var bar = document.getElementById('batchBar');
    var count = document.getElementById('batchCount');
    var count2 = document.getElementById('selectCount');
    if (count) count.textContent = '已选 ' + n + ' 条';
    if (count2) count2.textContent = '已选 ' + n + ' 条';
    if (bar) {
      if (n > 0) { bar.removeAttribute('hidden'); } else { bar.setAttribute('hidden', 'hidden'); }
    }
    var all = document.getElementById('checkAll');
    if (all) {
      var list = rowChecks();
      var checked = list.filter(function (c) { return c.checked; }).length;
      all.checked = list.length > 0 && checked === list.length;
      all.indeterminate = checked > 0 && checked < list.length;
    }
  }

  function bindSelection() {
    document.addEventListener('change', function (e) {
      if (e.target.id === 'checkAll') {
        var on = e.target.checked;
        rowChecks().forEach(function (c) { c.checked = on; });
        refreshSelection();
        return;
      }
      if (e.target.classList && e.target.classList.contains('row-check')) { refreshSelection(); }
    });

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-select]') : null;
      if (!btn) return;
      var mode = btn.getAttribute('data-select');
      var list = rowChecks();
      if (mode === 'all') { list.forEach(function (c) { c.checked = true; }); }
      else if (mode === 'none') { list.forEach(function (c) { c.checked = false; }); }
      else if (mode === 'invert') { list.forEach(function (c) { c.checked = !c.checked; }); }
      refreshSelection();
    });

    if (rowChecks().length > 0) { refreshSelection(); }
  }

  /* =========================================================================
   * 4~5. 批量 / 行内操作
   * ========================================================================= */
  function removeRows(ids) {
    ids.forEach(function (id) {
      var tr = document.querySelector('tr[data-id="' + id + '"]');
      if (tr && tr.parentNode) tr.parentNode.removeChild(tr);
    });
    refreshSelection();
  }

  function setDotStatus(tr, status, lastChecked) {
    var dot = tr.querySelector('.dot');
    if (!dot) return;
    dot.classList.remove('dot-ok', 'dot-bad', 'dot-unknown');
    dot.classList.add(status === 1 ? 'dot-ok' : (status === 0 ? 'dot-bad' : 'dot-unknown'));
  }

  /**
   * 批量检测：一次请求检测一批（服务端每批最多 30 条 + 12 秒预算），前端按 remaining 循环。
   * 每条结果从返回的 items 里就地更新圆点。
   *
   * 1.2.0 之前这里是「每条发一次 check_one」：勾 100 条 = 100 次 HTTP + 100 次
   * PHP 引导 + 100 次连库，外加 120ms 的人为间隔。
   */
  function checkListLoop(trs) {
    if (trs.length === 0) { toast('没有可检测的书签'); return; }
    if (state.checking) { state.checking = false; toast('已请求中断'); return; }
    state.checking = true;

    var ids = trs.map(function (tr) { return parseInt(tr.getAttribute('data-id'), 10) || 0; })
      .filter(function (id) { return id > 0; });
    var done = 0, ok = 0, bad = 0, unknown = 0;
    var t = toast('正在检测 0/' + ids.length, null, 60000);
    var since = 0;

    var finish = function () {
      state.checking = false;
      if (t && t.parentNode) t.parentNode.removeChild(t);
      toast('检测完成：正常 ' + ok + '，异常 ' + bad + '，无法检测 ' + unknown, 'ok', 3400);
    };

    var step = function () {
      if (!state.checking) { finish(); return; }
      api('run_check', { ids: ids, limit: 20, budget: 12, since: since }).then(function (json) {
        var d = json.data || {};
        if (d.since) since = d.since;
        var items = d.items || [];
        items.forEach(function (it) {
          var id = parseInt(it.id, 10) || 0;
          if (!id) return;
          if (!it.ok) { unknown++; return; }
          var st = parseInt(it.status, 10);
          var tr = document.querySelector('tr[data-id="' + id + '"]');
          if (tr) setDotStatus(tr, st);
          if (st === 1) ok++; else if (st === 0) bad++; else unknown++;
        });
        done += items.length;
        if (t && t.parentNode) t.textContent = '正在检测 ' + done + '/' + ids.length + '（再点一次可中断）';
        if ((d.remaining || 0) > 0 && items.length > 0) {
          setTimeout(step, 120);
        } else {
          finish();
        }
      }).catch(function (err) {
        state.checking = false;
        if (t && t.parentNode) t.parentNode.removeChild(t);
        toast(err.message || '检测失败', 'err');
      });
    };
    step();
  }

  var state = { checking: false };

  function askTags(title, placeholder, onOk) {
    var modal = openModal(title,
      '<p>' + placeholder + '</p>'
      + '<div class="form-row"><input type="text" id="batch-tags" maxlength="240" placeholder="用逗号分隔，最多 10 个，每个不超过 20 字"></div>',
      [
        { label: '取消', cls: 'ghost', onClick: function () { closeModal(true); } },
        { label: '确定', cls: 'primary', onClick: function (m) {
          var v = ($('#batch-tags', m) || {}).value || '';
          if (v.trim() === '') { toast('请填写标签', 'err'); return; }
          closeModal(true);
          onOk(v.trim());
        } }
      ]);
    setTimeout(function () {
      var inp = $('#batch-tags', modal);
      if (inp) inp.focus();
    }, 60);
  }

  function bindBatchBar() {
    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-batch]') : null;
      if (!btn) return;
      var op = btn.getAttribute('data-batch');
      if (op === 'clear') {
        rowChecks().forEach(function (c) { c.checked = false; });
        refreshSelection();
        return;
      }

      var ids = selectedIds();
      if (ids.length === 0) { toast('请先选择要操作的项', 'err'); return; }

      if (op === 'delete') {
        confirmModal('批量删除', '将把选中的 ' + ids.length + ' 条书签移入回收站，确认？', function () {
          api('batch', { op: 'delete', ids: ids }).then(function (json) {
            var d = json.data || {};
            removeRows(ids);
            toast('已删除 ' + (d.count || ids.length) + ' 条' + (d.failed ? '，失败 ' + d.failed + ' 条' : ''), 'ok');
          }).catch(function (err) { toast(err.message, 'err'); });
        }, '移入回收站');
        return;
      }
      if (op === 'move') {
        var sel = document.getElementById('batchCat');
        var cat = sel ? parseInt(sel.value, 10) || 0 : 0;
        api('batch', { op: 'move', ids: ids, value: cat }).then(function (json) {
          var d = json.data || {};
          toast('已移动 ' + (d.count || ids.length) + ' 条', 'ok');
          setTimeout(function () { location.reload(); }, 600);
        }).catch(function (err) { toast(err.message, 'err'); });
        return;
      }
      if (op === 'private' || op === 'pin') {
        var value = parseInt(btn.getAttribute('data-value'), 10) === 1 ? 1 : 0;
        api('batch', { op: op, ids: ids, value: value }).then(function (json) {
          var d = json.data || {};
          toast('已更新 ' + (d.count || ids.length) + ' 条', 'ok');
          setTimeout(function () { location.reload(); }, 600);
        }).catch(function (err) { toast(err.message, 'err'); });
        return;
      }
      if (op === 'check') {
        var trs = ids.map(function (id) { return document.querySelector('tr[data-id="' + id + '"]'); })
          .filter(function (tr) { return !!tr; });
        checkListLoop(trs);
        return;
      }
      if (op === 'add_tags' || op === 'remove_tags') {
        askTags(op === 'add_tags' ? '批量加标签' : '批量去标签',
          op === 'add_tags' ? '给选中的 ' + ids.length + ' 条书签加上这些标签：' : '从选中的 ' + ids.length + ' 条书签里去掉这些标签：',
          function (tags) {
            api('batch', { op: op, ids: ids, tags: tags }).then(function (json) {
              var d = json.data || {};
              toast('已处理 ' + (d.count || ids.length) + ' 条', 'ok');
              setTimeout(function () { location.reload(); }, 700);
            }).catch(function (err) { toast(err.message, 'err'); });
          });
      }
    });
  }

  function bindRowActions() {
    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-act]') : null;
      if (!btn) return;
      var act = btn.getAttribute('data-act');
      var id = parseInt(btn.getAttribute('data-id'), 10) || 0;

      if (act === 'check-one') {
        var tr = btn.closest('tr');
        if (!tr) return;
        api('check_one', { id: id }).then(function (json) {
          var d = json.data || {};
          setDotStatus(tr, parseInt(d.status, 10), d.last_checked);
          toast('检测完成：' + (d.msg || ''), 'ok');
        }).catch(function (err) { toast(err.message, 'err'); });
        return;
      }
      if (act === 'toggle-pin') {
        var value = parseInt(btn.getAttribute('data-value'), 10) === 1 ? 1 : 0;
        api('toggle_pin', { id: id, value: value }).then(function () {
          toast('已更新', 'ok');
          setTimeout(function () { location.reload(); }, 500);
        }).catch(function (err) { toast(err.message, 'err'); });
        return;
      }
      if (act === 'delete-one') {
        var title = btn.getAttribute('data-title') || '';
        confirmModal('删除书签', '确定要删除「' + escapeHtml(title) + '」吗？删除后会进入回收站。', function () {
          api('bookmark_delete', { id: id }).then(function () {
            var tr2 = document.querySelector('tr[data-id="' + id + '"]');
            if (tr2 && tr2.parentNode) tr2.parentNode.removeChild(tr2);
            refreshSelection();
            toast('已移入回收站', 'ok');
          }).catch(function (err) { toast(err.message, 'err'); });
        }, '移入回收站');
        return;
      }
      if (act === 'quick-delete') {
        var title2 = btn.getAttribute('data-title') || '';
        confirmModal('删除书签', '确定要删除「' + escapeHtml(title2) + '」吗？删除后会进入回收站。', function () {
          api('bookmark_delete', { id: id }).then(function () {
            var li = btn.closest('li');
            if (li && li.parentNode) li.parentNode.removeChild(li);
            toast('已移入回收站', 'ok');
          }).catch(function (err) { toast(err.message, 'err'); });
        }, '移入回收站');
      }
    });
  }

  /* =========================================================================
   * 6. 分类管理
   * ========================================================================= */
  function submitHiddenForm(formId, fields) {
    var form = document.getElementById(formId);
    if (!form) return;
    Object.keys(fields).forEach(function (name) {
      if (name === 'ids') {
        var holder = form.querySelector('#catDeleteIds');
        if (holder) {
          holder.innerHTML = '';
          fields.ids.forEach(function (v) {
            var i = document.createElement('input');
            i.type = 'hidden'; i.name = 'ids[]'; i.value = String(v);
            holder.appendChild(i);
          });
        }
        return;
      }
      var input = form.querySelector('[name="' + name + '"]');
      if (input) { input.value = fields[name]; }
    });
    form.submit();
  }

  function bindCategories() {
    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-act]') : null;
      if (!btn) return;
      var act = btn.getAttribute('data-act');

      if (act === 'cat-rename') {
        var id = parseInt(btn.getAttribute('data-id'), 10) || 0;
        var name = btn.getAttribute('data-name') || '';
        var modal = openModal('重命名分类',
          '<div class="form-row"><label for="cat-new-name">分类名称</label>'
          + '<input type="text" id="cat-new-name" maxlength="50" value="' + escapeHtml(name) + '"></div>',
          [
            { label: '取消', cls: 'ghost', onClick: function () { closeModal(true); } },
            { label: '保存', cls: 'primary', onClick: function (m) {
              var v = ($('#cat-new-name', m) || {}).value || '';
              v = v.trim();
              if (v === '') { toast('分类名不能为空', 'err'); return; }
              if (v === name) { closeModal(true); return; }
              submitHiddenForm('catRenameForm', { id: id, name: v });
            } }
          ]);
        setTimeout(function () { var i = $('#cat-new-name', modal); if (i) { i.focus(); i.select(); } }, 60);
        return;
      }

      if (act === 'cat-delete' || act === 'cat-delete-batch') {
        var ids = act === 'cat-delete-batch'
          ? selectedIds()
          : [parseInt(btn.getAttribute('data-id'), 10) || 0].filter(function (v) { return v > 0; });
        if (ids.length === 0) { toast('请先选择要删除的分类', 'err'); return; }
        var tip = act === 'cat-delete-batch'
          ? '确定要删除选中的 ' + ids.length + ' 个分类吗？分类下的书签怎么处理：'
          : '确定要删除分类「' + escapeHtml(btn.getAttribute('data-name') || '') + '」吗？分类下的书签怎么处理：';
        openModal('删除分类', '<p>' + tip + '</p>', [
          { label: '取消', cls: 'ghost', onClick: function () { closeModal(true); } },
          { label: '移到未分类', cls: 'primary', onClick: function () {
              closeModal(true);
              submitHiddenForm('catDeleteForm', { mode: 'move', ids: ids });
            } },
          { label: '一起进回收站', cls: 'danger', onClick: function () {
              closeModal(true);
              submitHiddenForm('catDeleteForm', { mode: 'trash', ids: ids });
            } }
        ]);
      }
    });
  }

  /* =========================================================================
   * 7. 回收站
   * ========================================================================= */
  function bindTrash() {
    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-act]') : null;
      if (!btn) return;
      var act = btn.getAttribute('data-act');
      var id = parseInt(btn.getAttribute('data-id'), 10) || 0;

      if (act === 'trash-restore' || act === 'trash-purge') {
        var single = [id].filter(function (v) { return v > 0; });
        if (single.length === 0) return;
        doTrashAction(act === 'trash-restore' ? 'restore' : 'purge', single, btn.getAttribute('data-title') || '');
        return;
      }
      if (act === 'trash-restore-batch' || act === 'trash-purge-batch') {
        var ids = selectedIds();
        if (ids.length === 0) { toast('请先选择要操作的项', 'err'); return; }
        doTrashAction(act === 'trash-restore-batch' ? 'restore' : 'purge', ids, '');
        return;
      }
      if (act === 'trash-clear') {
        confirmModal('清空回收站', '将彻底删除回收站里的全部书签，此操作不可撤销，确认？', function () {
          submitHiddenForm('trashActionForm', { action: 'clear' });
        }, '清空回收站');
      }
    });
  }

  function doTrashAction(action, ids, title) {
    if (action === 'purge') {
      confirmModal('彻底删除',
        (title ? '将彻底删除「' + escapeHtml(title) + '」' : '将彻底删除选中的 ' + ids.length + ' 条书签')
        + '，此操作不可撤销，确认？',
        function () { submitTrashForm('purge', ids); }, '彻底删除');
      return;
    }
    submitTrashForm('restore', ids);
  }

  function submitTrashForm(action, ids) {
    var form = document.getElementById('trashActionForm');
    if (!form) return;
    var nameEl = document.getElementById('trashActionName');
    if (nameEl) nameEl.value = action;
    var holder = document.getElementById('trashActionIds');
    if (holder) {
      holder.innerHTML = '';
      ids.forEach(function (v) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = 'ids[]'; i.value = String(v);
        holder.appendChild(i);
      });
    }
    form.submit();
  }

  /* =========================================================================
   * 8. 重复检测
   * ========================================================================= */
  var dupGroups = [];

  function renderDupGroups(groups) {
    var box = document.getElementById('dupResult');
    if (!box) return;
    dupGroups = groups || [];
    var btnAll = document.getElementById('btnMergeAll');
    if (btnAll) btnAll.disabled = dupGroups.length === 0;

    if (dupGroups.length === 0) {
      box.innerHTML = '<div class="empty-state"><div class="empty-main">没有发现重复书签</div>'
        + '<div class="empty-sub">把 www.、末尾斜杠、#锚点和 utm_* 等追踪参数去掉之后，没有任何两条指向同一个地址</div></div>';
      return;
    }

    var html = '';
    dupGroups.forEach(function (g, gi) {
      var items = g.items || [];
      var keep = 0;
      items.forEach(function (it, i) { if ((it.click_count || 0) > (items[keep].click_count || 0)) keep = i; });
      html += '<div class="dup-group" data-gi="' + gi + '">';
      html += '<div class="dup-head"><span class="dup-url">规范化后：<code>' + escapeHtml(g.key || '') + '</code></span>'
        + '<button class="btn tiny primary" type="button" data-dup-merge="' + gi + '">合并这一组</button></div>';
      items.forEach(function (it, i) {
        html += '<label class="dup-item">'
          + '<input type="radio" name="dup-keep-' + gi + '" value="' + (parseInt(it.id, 10) || 0) + '"'
          + (i === keep ? ' checked' : '') + '>'
          + '<span class="du-title">' + escapeHtml(it.title || '') + (it.is_private ? ' 🔒' : '') + '</span>'
          + '<span class="dup-meta">' + escapeHtml(it.domain || '') + '</span>'
          + '<span class="dup-meta">' + escapeHtml(it.category || '未分类') + '</span>'
          + '<span class="dup-meta">点击 ' + (parseInt(it.click_count, 10) || 0) + '</span>'
          + '</label>';
      });
      html += '</div>';
    });
    box.innerHTML = html;
  }

  function mergeGroup(gi) {
    var g = dupGroups[gi];
    if (!g) return Promise.resolve();
    var items = g.items || [];
    var radios = $$('input[name="dup-keep-' + gi + '"]');
    var keepId = 0;
    radios.forEach(function (r) { if (r.checked) keepId = parseInt(r.value, 10) || 0; });
    if (!keepId && items.length > 0) keepId = parseInt(items[0].id, 10) || 0;
    var mergeIds = items.map(function (it) { return parseInt(it.id, 10) || 0; })
      .filter(function (v) { return v > 0 && v !== keepId; });
    if (mergeIds.length === 0) { return Promise.resolve(); }
    return api('merge_duplicates', { keep_id: keepId, merge_ids: mergeIds });
  }

  function bindDuplicates() {
    var scan = document.getElementById('btnScanDup');
    if (scan) {
      scan.addEventListener('click', function () {
        scan.disabled = true;
        scan.textContent = '扫描中…';
        api('find_duplicates').then(function (json) {
          var d = json.data || {};
          renderDupGroups(d.groups || []);
          toast('扫描完成，发现 ' + ((d.groups || []).length) + ' 组重复', 'ok');
        }).catch(function (err) {
          toast(err.message, 'err');
        }).then(function () {
          scan.disabled = false;
          scan.textContent = '重新扫描';
        });
      });
    }

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-dup-merge]') : null;
      if (!btn) return;
      var gi = parseInt(btn.getAttribute('data-dup-merge'), 10) || 0;
      confirmModal('合并这一组', '将把这一组里除了保留项之外的其它书签合并进来（点击数相加、创建时间取最早），确认？', function () {
        mergeGroup(gi).then(function () {
          toast('已合并这一组', 'ok');
          var node = document.querySelector('.dup-group[data-gi="' + gi + '"]');
          if (node && node.parentNode) node.parentNode.removeChild(node);
        }).catch(function (err) { toast(err.message, 'err'); });
      }, '合并');
    });

    var all = document.getElementById('btnMergeAll');
    if (all) {
      all.addEventListener('click', function () {
        if (dupGroups.length === 0) { toast('先点「开始扫描」'); return; }
        var total = dupGroups.reduce(function (s, g) { return s + ((g.items || []).length - 1); }, 0);
        confirmModal('全部自动合并',
          '将合并 ' + dupGroups.length + ' 组，涉及 ' + total + ' 条书签，确认？',
          function () {
            var i = 0, okCount = 0;
            var t = toast('正在合并 0/' + dupGroups.length, null, 60000);
            var step = function () {
              if (i >= dupGroups.length) {
                if (t && t.parentNode) t.parentNode.removeChild(t);
                toast('已合并 ' + okCount + ' 组', 'ok', 3200);
                setTimeout(function () { location.reload(); }, 700);
                return;
              }
              mergeGroup(i).then(function () { okCount++; }).catch(function () {}).then(function () {
                i++;
                t.textContent = '正在合并 ' + i + '/' + dupGroups.length;
                setTimeout(step, 80);
              });
            };
            step();
          }, '开始合并');
      });
    }
  }

  /* =========================================================================
   * 9. 系统设置
   * ========================================================================= */
  var rowTemplates = {
    se: '<div class="row-item">'
      + '<input type="text" name="se_name[]" maxlength="20" placeholder="名称" class="w-sm">'
      + '<input type="text" name="se_url[]" maxlength="500" placeholder="https://example.com/search?q=%s" class="w-lg">'
      + '<button type="button" class="btn tiny ghost" data-remove-row>删除</button></div>',
    food: '<div class="row-item">'
      + '<input type="text" name="food[]" maxlength="30" placeholder="菜名" class="w-lg">'
      + '<button type="button" class="btn tiny ghost" data-remove-row>删除</button></div>',
    color: '<div class="row-item">'
      + '<input type="text" name="color_key[]" maxlength="20" placeholder="key" class="w-xs">'
      + '<input type="text" name="color_label[]" maxlength="12" placeholder="显示名" class="w-sm">'
      + '<input type="text" name="color_hex[]" maxlength="9" placeholder="#4a7cff" class="w-sm">'
      + '<button type="button" class="btn tiny ghost" data-remove-row>删除</button></div>'
  };
  var rowTargets = { se: 'seList', food: 'foodList', color: 'colorList' };

  function bindSettings() {
    document.addEventListener('click', function (e) {
      var add = e.target.closest ? e.target.closest('[data-add-row]') : null;
      if (add) {
        var kind = add.getAttribute('data-add-row');
        var box = document.getElementById(rowTargets[kind] || '');
        if (box && rowTemplates[kind]) {
          var wrap = document.createElement('div');
          wrap.innerHTML = rowTemplates[kind];
          box.appendChild(wrap.firstChild);
        }
        return;
      }
      var rm = e.target.closest ? e.target.closest('[data-remove-row]') : null;
      if (rm) {
        var item = rm.closest('.row-item');
        if (item && item.parentNode) item.parentNode.removeChild(item);
        return;
      }
      var cp = e.target.closest ? e.target.closest('[data-copy]') : null;
      if (cp) {
        var target = document.querySelector(cp.getAttribute('data-copy'));
        if (target) copyText(target.textContent.trim());
        return;
      }
      var sw = e.target.closest ? e.target.closest('#st-colors .color-swatch') : null;
      if (sw) {
        $$('#st-colors .color-swatch').forEach(function (x) { x.classList.remove('active'); });
        sw.classList.add('active');
        var hidden = document.getElementById('st-color');
        if (hidden) hidden.value = sw.getAttribute('data-color') || 'blue';
      }
    });

    $$('.settings-group').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var group = form.getAttribute('data-group') || '';
        var hint = form.querySelector('.save-hint');
        if (hint) { hint.textContent = '保存中…'; hint.style.color = ''; }
        var body = new URLSearchParams(new FormData(form)).toString();
        fetch('api.php?action=save_settings&group=' + encodeURIComponent(group), {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': TOKEN,
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
          },
          body: body
        }).then(function (res) {
          return res.json().catch(function () { return null; }).then(function (json) {
            if (res.status === 401) { location.href = 'index.php?c=login'; throw new Error('unauthorized'); }
            if (!json || !json.ok) { throw new Error((json && json.msg) || '保存失败'); }
            return json;
          });
        }).then(function (json) {
          if (hint) { hint.textContent = json.msg || '已保存'; hint.style.color = ''; }
          toast(json.msg || '已保存', 'ok');
          // 外观设置改完刷新一下，让新的主题色立刻生效
          if (group === 'appearance') { setTimeout(function () { location.reload(); }, 600); }
        }).catch(function (err) {
          if (hint) { hint.textContent = err.message; hint.style.color = 'var(--status-bad)'; }
          toast(err.message, 'err');
        });
      });
    });
  }

  /* =========================================================================
   * 10. 书签编辑页
   * ========================================================================= */
  function bindBookmarkEdit() {
    var urlInput = document.getElementById('ae-url');
    var colors = document.getElementById('ae-colors');
    var hidden = document.getElementById('ae-color');

    if (colors) {
      colors.addEventListener('click', function (e) {
        var sw = e.target.closest('.color-swatch');
        if (!sw) return;
        $$('.color-swatch', colors).forEach(function (x) { x.classList.remove('active'); });
        sw.classList.add('active');
        if (hidden) hidden.value = sw.getAttribute('data-color') || '';
      });
    }

    // 网址失焦：抓取元信息 + 重复检测（实现在 assets/common.js，和前台弹窗共用）
    BNU.bindMetaLookup(urlInput, {
      hint: document.getElementById('ae-url-hint'),
      title: document.getElementById('ae-title'),
      desc: document.getElementById('ae-desc'),
      tags: document.getElementById('ae-tags')
    });
  }

  /* =========================================================================
   * 11. 仪表盘
   * ========================================================================= */
  function bindDashboard() {
    var check = document.getElementById('btnCheckAll');
    if (check) {
      check.addEventListener('click', function () {
        confirmModal('检测所有链接', '将对全部未删除的书签发起 HTTP 请求。检测是分批进行的，数量多时会自动循环，中途关掉页面也没关系（进度已写进数据库）。确认开始？', function () {
          var t = toast('正在检测…', null, 60000);
          var sum = { ok: 0, bad: 0, unknown: 0, checked: 0 };
          var rounds = 0;
          // 本轮起点由服务端第一次返回，之后原样带回去 —— 这样每次点按钮都是完整的一轮，
          // 不会出现「一分钟内点第二次就什么都不做」的情况
          var since = 0;
          // 服务端每次最多检测 30 条，并且有 12 秒时间预算，到点就返回，所以这里分批循环调用
          var step = function () {
            rounds++;
            api('run_check', { limit: 20, budget: 12, since: since }).then(function (json) {
              var d = json.data || {};
              if (d.since) { since = d.since; }
              sum.ok += d.ok || 0;
              sum.bad += d.bad || 0;
              sum.unknown += d.unknown || 0;
              sum.checked += d.checked || 0;
              if (t && t.parentNode) {
                t.textContent = '已检测 ' + sum.checked + ' 条（正常 ' + sum.ok + '，异常 ' + sum.bad + '）';
              }
              if ((d.remaining || 0) > 0 && (d.checked || 0) > 0 && rounds < 300) {
                setTimeout(step, 200);
                return;
              }
              if (t && t.parentNode) t.parentNode.removeChild(t);
              if (sum.checked === 0) {
                toast('本轮没有需要检测的书签（共 ' + (d.total || 0) + ' 条）', 'ok', 4200);
              } else {
                toast('检测完成：共 ' + sum.checked + ' 条，正常 ' + sum.ok + '，异常 ' + sum.bad + '，无法检测 ' + sum.unknown, 'ok', 4600);
              }
              setTimeout(function () { location.reload(); }, 1400);
            }).catch(function (err) {
              if (t && t.parentNode) t.parentNode.removeChild(t);
              toast(err.message, 'err');
            });
          };
          step();
        }, '开始检测');
      });
    }

    // 批量抓取图标：一条一条调 enrich_one，带上 after_id 游标，每条只处理一次
    var icons = document.getElementById('btnFetchIcons');
    if (icons) {
      var enriching = false;
      icons.addEventListener('click', function () {
        if (enriching) { enriching = false; toast('已请求中断'); return; }
        confirmModal('抓取缺失的图标',
          '将逐条访问「还没有图标地址」的书签，抓取它们的图标（顺带补空白的标题和简介）。一百多条大概需要几分钟，期间可以再点一次按钮中断，也可以直接关掉页面（进度已经写进数据库）。确认开始？',
          function () {
            enriching = true;
            var t = toast('正在抓取图标…', null, 60000);
            var cursor = 0, total = 0, okCount = 0, rounds = 0;
            var finish = function (msg) {
              enriching = false;
              if (t && t.parentNode) t.parentNode.removeChild(t);
              toast(msg, 'ok', 4200);
              setTimeout(function () { location.reload(); }, 1400);
            };
            var step = function () {
              if (!enriching) { finish('已中断：共处理 ' + total + ' 条，抓到 ' + okCount + ' 个图标'); return; }
              if (rounds++ > 3000) { finish('已处理 ' + total + ' 条，抓到 ' + okCount + ' 个图标'); return; }
              api('enrich_one', { after_id: cursor }).then(function (json) {
                var d = json.data || {};
                if (d.processed > 0) {
                  cursor = parseInt(d.processed, 10) || cursor;
                  total++;
                  if (d.icon_url || d.icon_local) { okCount++; }
                }
                if (d.done) { finish('全部处理完：共 ' + total + ' 条，抓到 ' + okCount + ' 个图标'); return; }
                if (t && t.parentNode) {
                  t.textContent = '已处理 ' + total + ' 条（抓到 ' + okCount + ' 个图标，还剩约 ' + (d.remaining || 0) + ' 条）';
                }
                setTimeout(step, 120);
              }).catch(function (err) {
                enriching = false;
                if (t && t.parentNode) t.parentNode.removeChild(t);
                toast(err.message, 'err');
              });
            };
            step();
          }, '开始抓取');
      });
    }

    var backup = document.getElementById('btnBackupNow');
    if (backup) {
      backup.addEventListener('click', function () {
        backup.disabled = true;
        api('backup').then(function (json) {
          var d = json.data || {};
          toast('备份成功：' + (d.file || ''), 'ok');
        }).catch(function (err) {
          toast(err.message, 'err');
        }).then(function () { backup.disabled = false; });
      });
    }
  }

  /* =========================================================================
   * 12. 杂项
   * ========================================================================= */
  function bindMisc() {
    // 每页条数记忆：从 localStorage 提示（服务端以 URL 参数为准）
    var pp = document.getElementById('bmPerPage');
    if (pp) {
      try {
        var saved = localStorage.getItem('bn_per_page');
        if (saved && !new URLSearchParams(location.search).get('per_page')) {
          var idx = Array.prototype.slice.call(pp.options).map(function (o) { return o.value; }).indexOf(saved);
          if (idx >= 0 && pp.selectedIndex !== idx) {
            pp.value = saved;
            var form = pp.form;
            if (form) form.submit();
            return;
          }
        }
      } catch (e) {}
      pp.addEventListener('change', function () {
        try { localStorage.setItem('bn_per_page', pp.value); } catch (e) {}
      });
    }

    // 备份页：上传恢复面板
    var upBtn = document.getElementById('btnUploadRestore');
    var panel = document.getElementById('uploadRestorePanel');
    if (upBtn && panel) {
      upBtn.addEventListener('click', function () {
        if (panel.hasAttribute('hidden')) { panel.removeAttribute('hidden'); panel.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
        else { panel.setAttribute('hidden', 'hidden'); }
      });
    }

    // Esc 关闭弹窗 / 抽屉
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      if (modalState.mask) { closeModal(true); return; }
      closeDrawer();
    });
  }

  /* =========================================================================
   * 初始化
   * ========================================================================= */
  function init() {
    bindTheme();
    bindDrawer();
    bindSelection();
    bindBatchBar();
    bindRowActions();
    bindCategories();
    bindTrash();
    bindDuplicates();
    bindSettings();
    bindBookmarkEdit();
    bindDashboard();
    bindMisc();
  }

  init();
})();
