<?php
/**
 * admin_controllers/settings.php —— 后台「系统设置」
 *
 * 七个分组，每组一个独立表单：
 *   站点设置      站点名 / 搜索引擎列表（可增删改）/ 今日菜单（可增删改）/ 预设颜色列表（可增删改）
 *   安全设置      cron 密钥（可重新生成）/ API Token（可重新生成）
 *   修改密码      当前密码 → 新密码两次；当前浏览器自动续签，其他设备的旧登录会立即失效
 *   检测设置      懒惰检测开关 / 数量 / 间隔
 *   抓取设置      抓取开关 / 抓取超时 / 同域名限速（图标固定只存远程地址）
 *   回收站与清理  回收站保留天数 / 点击日志保留天数（0 = 永不自动清理）
 *   备份设置      备份保留份数
 *   外观设置      默认主题 / 主题色（6 个色块）
 *
 * 保存逻辑统一放在 includes/settings.php 的 bn_save_settings_group()，
 * 这样「设置页直接 POST」和「api.php?action=save_settings」两条路的行为完全一致。
 * admin.js 会把表单改成 AJAX 提交（体验更好），但即使禁用 JS，直接 POST 也能保存。
 *
 * 黄历 API Key（1.2.0 起）存在 settings 表里，本页可直接填写 / 清除。
 */

if (!defined('BN_APP')) {
    // 这些文件只能被 index.php / admin.php / api.php 引入执行。
    // 万一 .htaccess 没传上去（或主机不认 Require all denied），
    // 直接访问到这里也只会得到一个干净的 403，而不是一堆报错和路径。
    http_response_code(403);
    exit('Forbidden');
}

$bnErr = '';
$bnOk = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!bn_verify_csrf()) {
        $bnErr = '页面已过期，请刷新后重试。';
    } else {
        $bnGroup = bn_scalar_string($_POST['group'] ?? '');
        [$bnSaved, $bnMsg] = bn_save_settings_group($bnGroup, $_POST);
        if ($bnSaved) {
            if ($bnGroup !== 'password') {
                bn_log_action('settings', 'setting', 0, '修改设置分组：' . $bnGroup);
            }
            bn_redirect('admin.php?c=settings&ok=' . urlencode($bnMsg));
        }
        $bnErr = $bnMsg;
    }
}

if ($bnErr === '' && isset($_GET['ok']) && is_string($_GET['ok'])) {
    $bnOk = bn_str_limit(bn_scalar_string($_GET['ok']), 200);
}
if (isset($_GET['msg']) && is_string($_GET['msg']) && $_GET['msg'] !== '') {
    $bnErr = bn_str_limit(bn_scalar_string($_GET['msg']), 200);
}

// 当前值
$bnCronKey = setting('cron_key');
$bnApiToken = setting('api_token');
$bnXToken = bn_api_token_display();
$bnScheme = bn_is_https() ? 'https' : 'http';
$bnHost = (string) ($_SERVER['HTTP_HOST'] ?? 'your-domain');
$bnBase = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
$bnCronUrl = $bnScheme . '://' . $bnHost . $bnBase . '/cron.php?key=' . $bnCronKey;
$bnAlmanacOk = bn_almanac_configured();
$bnIconHref = bn_site_icon_href();

admin_header('系统设置', 'settings');
?>

<div class="page-head">
  <h1 class="page-title">系统设置</h1>
</div>

<?php if ($bnErr !== ''): ?><div class="notice error"><?= h($bnErr) ?></div><?php endif; ?>
<?php if ($bnOk !== ''): ?><div class="notice ok"><?= h($bnOk) ?></div><?php endif; ?>

<!-- ① 站点设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="site">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="site">
  <h2 class="group-title">站点设置</h2>

  <div class="form-row">
    <label for="st-site-name">站点名</label>
    <input type="text" id="st-site-name" name="site_name" maxlength="60" value="<?= h(bn_site_name()) ?>">
  </div>

  <div class="form-row">
    <label>搜索引擎列表</label>
    <div class="hint">点击磁贴之外的「搜索」按钮或回车时会用这里选中的引擎。地址里的 <code>%s</code> 会被替换成关键词，必须保留。</div>
    <div class="row-list" id="seList">
      <?php foreach (bn_search_engines() as $bnE): ?>
        <div class="row-item">
          <input type="text" name="se_name[]" maxlength="20" value="<?= h($bnE['name']) ?>" placeholder="名称" class="w-sm">
          <input type="text" name="se_url[]" maxlength="500" value="<?= h($bnE['url']) ?>" placeholder="https://example.com/search?q=%s" class="w-lg">
          <button type="button" class="btn tiny ghost" data-remove-row>删除</button>
        </div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn ghost sm" data-add-row="se">＋ 添加搜索引擎</button>
  </div>

  <div class="form-row">
    <label>今日菜单</label>
    <div class="hint">前台「今天吃什么」卡随机从这里挑一个；留空则前台显示「还没有菜品」。</div>
    <div class="row-list" id="foodList">
      <?php foreach (bn_food_list() as $bnF): ?>
        <div class="row-item">
          <input type="text" name="food[]" maxlength="30" value="<?= h($bnF) ?>" placeholder="菜名" class="w-lg">
          <button type="button" class="btn tiny ghost" data-remove-row>删除</button>
        </div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn ghost sm" data-add-row="food">＋ 添加菜品</button>
  </div>

  <div class="form-row">
    <label>预设颜色列表</label>
    <div class="hint">书签编辑弹窗里的颜色选项。key 只能用小写字母 / 数字 / - / _，存库时用的就是它。</div>
    <div class="row-list" id="colorList">
      <?php foreach (bn_color_items() as $bnC): ?>
        <div class="row-item">
          <input type="text" name="color_key[]" maxlength="20" value="<?= h($bnC['key']) ?>" placeholder="key" class="w-xs">
          <input type="text" name="color_label[]" maxlength="12" value="<?= h($bnC['label']) ?>" placeholder="显示名" class="w-sm">
          <input type="text" name="color_hex[]" maxlength="9" value="<?= h($bnC['hex']) ?>" placeholder="#4a7cff" class="w-sm">
          <button type="button" class="btn tiny ghost" data-remove-row>删除</button>
        </div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn ghost sm" data-add-row="color">＋ 添加颜色</button>
  </div>

  <div class="form-foot">
    <button type="submit" class="btn primary">保存站点设置</button>
    <span class="save-hint"></span>
  </div>
</form>

<!-- ①-b 站点图标：独立表单。admin.js 会把 .settings-group 表单改成 AJAX 提交，
     而 AJAX 那条路用 URLSearchParams 序列化，文件会被丢掉，所以这里不挂 settings-group 类，
     让它走最普通的表单 POST。 -->
<form class="form-card" method="post" action="admin.php?c=settings" enctype="multipart/form-data">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="icon">
  <h2 class="group-title">站点图标</h2>

  <div class="form-row">
    <label>当前图标</label>
    <?php if ($bnIconHref !== ''): ?>
      <div class="icon-preview">
        <img src="<?= h($bnIconHref) ?>" alt="" width="32" height="32">
        <span class="hint">浏览器标签页、收藏夹里显示的就是它。</span>
      </div>
    <?php else: ?>
      <div class="hint">还没设置，标签页上是一个默认的空图标。</div>
    <?php endif; ?>
  </div>

  <div class="form-row">
    <label for="icon_file">上传新图标</label>
    <div class="hint">支持 ico / png / jpg / webp，建议 64×64 正方形，最大 512 KB。上传后前台和后台立刻生效。</div>
    <input type="file" id="icon_file" name="icon_file" accept=".ico,.png,.jpg,.jpeg,.webp">
  </div>

  <div class="form-foot">
    <button type="submit" class="btn primary">上传并保存</button>
    <?php if ($bnIconHref !== ''): ?>
      <label class="inline-check"><input type="checkbox" name="icon_remove" value="1"> 清除当前图标</label>
    <?php endif; ?>
  </div>
</form>

<!-- ② 安全设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="security">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="security">
  <h2 class="group-title">安全设置</h2>

  <div class="form-row">
    <label for="st-cron">cron 密钥</label>
    <input type="text" id="st-cron" name="cron_key" maxlength="64" value="<?= h($bnCronKey) ?>">
    <div class="hint">外部定时器（cron-job.org 之类）访问下面这个地址来触发检测和清理。密钥不对会直接返回 403 且没有任何输出。</div>
    <div class="copy-line">
      <code id="cronUrl"><?= h($bnCronUrl) ?></code>
      <button type="button" class="btn tiny ghost" data-copy="#cronUrl">复制</button>
    </div>
    <label class="inline-check">
      <input type="checkbox" name="regenerate_cron" value="1"> 重新生成 cron 密钥（保存后上面地址要重新替换）
    </label>
  </div>

  <div class="form-row">
    <label>API Token</label>
    <div class="hint">给脚本调用 api.php 用的。请求头 <code>X-Token</code> 可以填下面任意一个值。1.2.0 起派生值改为 HMAC-SHA256，旧的 md5 token 已失效。</div>
    <div class="copy-line"><code id="tokenA"><?= h($bnXToken) ?></code><span class="muted">HMAC-SHA256(管理员名 + secret)</span>
      <button type="button" class="btn tiny ghost" data-copy="#tokenA">复制</button></div>
    <div class="copy-line"><code id="tokenB"><?= h($bnApiToken) ?></code><span class="muted">settings.api_token</span>
      <button type="button" class="btn tiny ghost" data-copy="#tokenB">复制</button></div>
    <label class="inline-check"><input type="checkbox" name="regenerate_token" value="1"> 重新生成 API Token</label>
  </div>

  <div class="form-foot">
    <button type="submit" class="btn primary">保存安全设置</button>
    <span class="save-hint"></span>
  </div>
</form>

<!-- ③ 修改密码 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="password" autocomplete="off">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="password">
  <h2 class="group-title">修改密码</h2>
  <div class="form-row">
    <label for="st-cur">当前密码</label>
    <input type="password" id="st-cur" name="current" maxlength="128" required>
  </div>
  <div class="form-row">
    <label for="st-new">新密码（至少 <?= (int) bn_password_min() ?> 位）</label>
    <input type="password" id="st-new" name="new" maxlength="128" required>
  </div>
  <div class="form-row">
    <label for="st-new2">确认新密码</label>
    <input type="password" id="st-new2" name="new2" maxlength="128" required>
    <div class="hint">密码只写进 settings 表，不会碰 config/config.php；当前浏览器保持登录，其他设备需要重新登录。</div>
  </div>
  <div class="form-foot">
    <button type="submit" class="btn primary">修改密码</button>
    <span class="save-hint"></span>
  </div>
</form>

<!-- ④ 检测设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="check">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="check">
  <h2 class="group-title">检测设置</h2>
  <div class="form-row">
    <label class="inline-check">
      <input type="checkbox" name="lazy_check_enabled" value="1"<?= setting_bool('lazy_check_enabled', true) ? ' checked' : '' ?>>
      开启懒惰检测（有人看首页时顺手检测几条最久没检测的公开书签）
    </label>
  </div>
  <div class="form-row">
    <label for="st-lc">每次最多检测几条</label>
    <input type="number" id="st-lc" name="lazy_check_count" min="1" max="20" value="<?= (int) setting_int('lazy_check_count', 3) ?>">
  </div>
  <div class="form-row">
    <label for="st-li">同一条书签多少秒内不重复检测</label>
    <input type="number" id="st-li" name="lazy_check_interval" min="60" max="86400" value="<?= (int) setting_int('lazy_check_interval', 3600) ?>">
    <div class="hint">Byethost 免费套餐没有 cron，所以默认靠这个功能；如果你在外面挂了定时器，也可以把它关掉。</div>
  </div>
  <div class="form-foot"><button type="submit" class="btn primary">保存检测设置</button><span class="save-hint"></span></div>
</form>

<!-- ⑤ 抓取设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="fetch">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="fetch">
  <h2 class="group-title">抓取设置</h2>
  <div class="form-row">
    <label class="inline-check">
      <input type="checkbox" name="fetch_meta_enabled" value="1"<?= setting_bool('fetch_meta_enabled', true) ? ' checked' : '' ?>>
      开启「自动获取网站信息」（网址失焦时抓取标题 / 简介 / 图标）
    </label>
  </div>
  <div class="form-row">
    <label>图标方案</label>
    <div class="hint">
      固定为「只保存远程图标地址」：抓到 <code>&lt;link rel="icon"&gt;</code> 后直接记下图片地址，不下载到服务器。<br>
      省空间、也不会因为图片下载超时拖慢抓取；本地图标目录只用来兼容以前已经下载过的图标。
    </div>
  </div>
  <div class="form-row">
    <label for="st-ft">抓取超时（秒）</label>
    <input type="number" id="st-ft" name="fetch_timeout" min="2" max="30" value="<?= (int) setting_int('fetch_timeout', 8) ?>">
  </div>
  <div class="form-foot"><button type="submit" class="btn primary">保存抓取设置</button><span class="save-hint"></span></div>
</form>

<!-- ⑥ 回收站与清理 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="cleanup">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="cleanup">
  <h2 class="group-title">回收站与清理</h2>
  <div class="form-row">
    <label for="st-tr">回收站保留天数</label>
    <input type="number" id="st-tr" name="trash_retention_days" min="0" max="3650" value="<?= (int) setting_int('trash_retention_days', 30) ?>">
    <div class="hint">超过这个天数的回收站书签会被自动彻底删除。填 0 表示永不自动清理。</div>
  </div>
  <div class="form-row">
    <label for="st-cl">点击日志保留天数</label>
    <input type="number" id="st-cl" name="click_log_retention_days" min="0" max="3650" value="<?= (int) setting_int('click_log_retention_days', 90) ?>">
    <div class="hint">填 0 表示永不自动清理（点击日志表会一直变大，不建议）。</div>
  </div>
  <div class="form-foot"><button type="submit" class="btn primary">保存清理设置</button><span class="save-hint"></span></div>
</form>

<!-- ⑦ 备份设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="backup">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="backup">
  <h2 class="group-title">备份设置</h2>
  <div class="form-row">
    <label for="st-bk">最多保留几份备份</label>
    <input type="number" id="st-bk" name="backup_keep_count" min="1" max="200" value="<?= (int) setting_int('backup_keep_count', 10) ?>">
    <div class="hint">超出的最旧备份会被自动删除。</div>
  </div>
  <div class="form-foot">
    <button type="submit" class="btn primary">保存备份设置</button>
    <a class="btn ghost" href="admin.php?c=backups">打开数据备份页</a>
    <span class="save-hint"></span>
  </div>
</form>

<!-- ⑧ 外观设置 -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="appearance">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="appearance">
  <input type="hidden" name="theme_color" id="st-color" value="<?= h(setting('theme_color')) ?>">
  <h2 class="group-title">外观设置</h2>
  <div class="form-row">
    <label for="st-theme">首次访问的默认主题</label>
    <select id="st-theme" name="default_theme">
      <option value="auto"<?= setting('default_theme') === 'auto' ? ' selected' : '' ?>>跟随系统</option>
      <option value="light"<?= setting('default_theme') === 'light' ? ' selected' : '' ?>>亮色</option>
      <option value="dark"<?= setting('default_theme') === 'dark' ? ' selected' : '' ?>>暗色</option>
    </select>
  </div>
  <div class="form-row">
    <label for="st-tag-count">侧边栏标签显示数量</label>
    <input type="number" id="st-tag-count" name="tag_show_count" min="5" max="50"
           value="<?= (int) setting_int('tag_show_count', 20) ?>">
    <div class="hint">超出的标签会收进「展开全部」；范围 5–50，默认 20。</div>
  </div>
  <div class="form-row">
    <label>主题色</label>
    <div class="color-picker" id="st-colors">
      <?php foreach (bn_color_items() as $bnC): ?>
        <button type="button" class="color-swatch<?= setting('theme_color') === $bnC['key'] ? ' active' : '' ?>"
                data-color="<?= h($bnC['key']) ?>" style="background: <?= h($bnC['hex']) ?>" title="<?= h($bnC['label']) ?>"></button>
      <?php endforeach; ?>
    </div>
    <div class="hint">只影响按钮、链接、强调文字和选中态，不改变背景和正文颜色。</div>
  </div>
  <div class="form-foot"><button type="submit" class="btn primary">保存外观设置</button><span class="save-hint"></span></div>
</form>

<!-- ⑨ 今日宜忌 API Key（1.2.0 起从 config.php 迁移到这里） -->
<form class="form-card settings-group" method="post" action="admin.php?c=settings" data-group="almanac">
  <?= bn_csrf_field() ?>
  <input type="hidden" name="group" value="almanac">
  <h2 class="group-title">今日宜忌 API Key</h2>
  <div class="form-row">
    <label for="st-almanac">showapi appKey</label>
    <input type="text" id="st-almanac" name="almanac_api_key" maxlength="128" autocomplete="off"
           value="<?= h(bn_almanac_api_key()) ?>" placeholder="留空表示不启用">
    <div class="hint">
      当前状态：<?= $bnAlmanacOk
          ? '<strong class="dot-ok-text">已配置</strong>'
          : '<strong class="dot-bad-text">未配置</strong>' ?>。
      到 <a href="https://www.showapi.com/" target="_blank" rel="noopener noreferrer">showapi.com</a> 注册账号 → 创建一个「黄历」接口（编号 856-2）→ 复制 appKey 填到这里。
      保存后立即生效，前台不会暴露它。
    </div>
  </div>
  <div class="form-foot"><button type="submit" class="btn primary">保存黄历设置</button><span class="save-hint"></span></div>
</form>

<?php
admin_footer();
