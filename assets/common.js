/* ===========================================================================
 * assets/common.js —— 前台与后台共用的浏览器工具层
 *
 * 以前 assets/script.js 与 assets/admin.js 各自复制了一份「选择器 / 转义 / toast /
 * API 请求 / 复制 / 相对时间」，用 difflib 对比有 105 行完全相同的连续代码。
 * 任何一次交互层改动都要改两遍，两份实现已经开始漂移（toast 时长、复制文案）。
 *
 * 现在这里只放「两边都要用、且与业务无关」的东西，通过 window.BNU 暴露。
 * 业务脚本仍然各自独立：前台访客不会下载后台逻辑（后台反之亦然）。
 *
 * 约定：本文件必须在 script.js / admin.js 之前加载。
 * =========================================================================== */
(function () {
  'use strict';

  var BNU = {};

  /* ---- 选择器 ---- */
  BNU.$ = function (sel, root) { return (root || document).querySelector(sel); };
  BNU.$$ = function (sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  };

  BNU.debounce = function (fn, wait) {
    var timer = null;
    return function () {
      var args = arguments, self = this;
      clearTimeout(timer);
      timer = setTimeout(function () { fn.apply(self, args); }, wait);
    };
  };

  BNU.escapeHtml = function (s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };

  BNU.el = function (tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
  };

  /* ---- toast ---- */
  var toastWrap = null;
  BNU.toast = function (msg, type, ms) {
    if (!toastWrap) {
      toastWrap = BNU.el('div', 'toast-wrap');
      document.body.appendChild(toastWrap);
    }
    var t = BNU.el('div', 'toast' + (type ? ' ' + type : ''), msg);
    toastWrap.appendChild(t);
    requestAnimationFrame(function () { t.classList.add('show'); });
    setTimeout(function () {
      t.classList.remove('show');
      setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 220);
    }, ms || 2400);
    return t;
  };

  /* ---- 统一 API 请求 ---- */
  /** 表单编码（后端 $_POST 直接可用）+ CSRF 请求头；失败统一抛 Error */
  BNU.api = function (action, data) {
    var body = new URLSearchParams();
    Object.keys(data || {}).forEach(function (k) {
      var v = data[k];
      if (v === undefined || v === null) return;
      if (Array.isArray(v)) { v.forEach(function (x) { body.append(k + '[]', x); }); }
      else { body.append(k, v); }
    });
    var token = (window.BN && window.BN.token) || '';
    return fetch('api.php?action=' + encodeURIComponent(action), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': token,
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
      },
      body: body.toString()
    }).then(function (res) {
      return res.text().then(function (text) {
        var json = null;
        try { json = JSON.parse(text); } catch (e) { json = null; }
        if (res.status === 401) {
          BNU.toast('登录状态已过期，正在跳转登录页…', 'err');
          setTimeout(function () { location.href = 'index.php?c=login'; }, 900);
          throw new Error('unauthorized');
        }
        if (res.status === 403) { throw new Error((json && json.msg) || '无权限'); }
        if (!json) { throw new Error('服务器返回了无法解析的内容（HTTP ' + res.status + '）'); }
        if (!json.ok) { throw new Error(json.msg || '操作失败，请稍后再试'); }
        return json;
      });
    });
  };

  /* ---- 复制 ---- */
  function legacyCopy(text, okText) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', 'readonly');
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(ta);
    BNU.toast(ok ? okText : '复制失败，请手动复制', ok ? 'ok' : 'err');
  }
  BNU.copyText = function (text, okText) {
    var label = okText || '已复制';
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(
        function () { BNU.toast(label, 'ok'); },
        function () { legacyCopy(text, label); }
      );
      return;
    }
    legacyCopy(text, label);
  };

  /* ---- 时间 ---- */
  function pad2(n) { return n < 10 ? '0' + n : '' + n; }
  function fmtDate(ts) {
    var d = new Date(ts * 1000);
    return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
  }
  /** 相对时间：规则与 PHP 的 bn_relative_time() 完全一致 */
  BNU.relativeTime = function (ts) {
    ts = parseInt(ts, 10) || 0;
    if (ts <= 0) return '';
    var diff = Math.floor(Date.now() / 1000) - ts;
    if (diff < 0) return fmtDate(ts);
    if (diff < 60) return '刚刚';
    if (diff < 3600) return Math.floor(diff / 60) + ' 分钟前';
    if (diff < 86400) return Math.floor(diff / 3600) + ' 小时前';
    if (diff < 2592000) return Math.floor(diff / 86400) + ' 天前';
    return fmtDate(ts);
  };

  /* ---- 网址失焦：抓取元信息 + 重复检测（前台弹窗与后台编辑页共用） ---- */
  /**
   * @param {HTMLElement} urlInput 网址输入框
   * @param {{hint?: HTMLElement, title?: HTMLElement, desc?: HTMLElement, tags?: HTMLElement}} fields
   */
  BNU.bindMetaLookup = function (urlInput, fields) {
    if (!urlInput) return;
    var f = fields || {};
    var hint = f.hint || null;
    var lastLookup = '';
    urlInput.addEventListener('blur', function () {
      var url = (urlInput.value || '').trim();
      if (url === '' || url === lastLookup) return;
      lastLookup = url;
      if (hint) hint.textContent = '正在抓取网站信息…';

      BNU.api('fetch_meta', { url: url }).then(function (json) {
        var d = json.data || {};
        // 只填空字段，绝不覆盖用户已经填好的内容
        if (f.title && f.title.value.trim() === '' && d.title) f.title.value = d.title;
        if (f.desc && f.desc.value.trim() === '' && d.description) f.desc.value = d.description;
        if (f.tags && f.tags.value.trim() === '' && d.tags && d.tags.length) f.tags.value = d.tags.join(',');
        if (hint) hint.textContent = '已自动填充标题和简介（可修改）';
      }).catch(function (err) {
        lastLookup = '';   // 失败后允许同一地址重试
        if (hint) hint.textContent = '未能获取网站信息：' + err.message;
      });

      BNU.api('check_duplicate', { url: url }).then(function (json) {
        var d = json.data || {};
        if (d.count > 0 && hint) {
          hint.textContent = '⚠ 已经存在 ' + d.count + ' 条相同网址的书签：' + (d.titles || []).join('、');
        }
      }).catch(function () {});
    });
  };

  window.BNU = BNU;
})();
