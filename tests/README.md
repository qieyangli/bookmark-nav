# 测试

## 1. UA 分类器（单元测试）

```bash
php tests/ua_filter_test.php
```

输出示例：

```
UA 分类器测试：共 32 例，通过 32，失败 0
  [ OK ] 1  Chrome 131 / Windows             期望 true  实际 true
  ...
```

退出码 `0` 表示全部通过，`1` 表示有失败（可接入 CI）。

覆盖范围：

| 类别 | 例子 |
| --- | --- |
| 真实浏览器（应计数） | Chrome / Safari / Firefox / Edge / Android / iOS / IE11 / Chromium / 机型名含 CUBOT |
| 爬虫与工具（不计数） | Googlebot、bingbot、GPTBot、ClaudeBot、AhrefsBot、curl、wget、python-requests、python-httpx、Postman |
| 监控与预览（不计数） | UptimeRobot、Pingdom、HeadlessChrome、facebookexternalhit、TelegramBot |
| 异常（不计数） | 空串、纯空白、`null`、只有 `Mozilla/5.0`、无引擎标记、含控制字符、超过 512 字节 |

## 2. 点击计数（人工集成验证）

UA 过滤只影响 `bookmarks.click_count` 与 `click_log`，跳转本身不受影响。验证步骤：

1. 后台书签管理找到某个测试书签，记下当前点击数（或直接用 SQL 查）
2. 用浏览器 UA 请求一次跳转：

```bash
curl -s -o /dev/null -w "%{http_code}\n" \
  -A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36" \
  "https://你的域名/index.php?c=go&id=测试书签ID"
```

3. 点击数应 **+1**（302 正常返回）

4. 用爬虫 UA 请求同一地址：

```bash
curl -s -o /dev/null -w "%{http_code}\n" -A "curl/8.13.0" \
  "https://你的域名/index.php?c=go&id=测试书签ID"
```

5. 点击数应 **不变**，仍返回 302

6. 不带 UA 请求：

```bash
curl -s -o /dev/null -w "%{http_code}\n" -H "User-Agent:" \
  "https://你的域名/index.php?c=go&id=测试书签ID"
```

7. 点击数应 **不变**

判据：三种情况都必须是 302（跳转不受影响），只有第 2 步递增计数。
