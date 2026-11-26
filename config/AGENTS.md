[根目录](../AGENTS.md) > **config**

# config — 配置层

## 模块职责

Laravel 标准配置（`app` / `auth` / `cache` / `database` / `filesystems` / `logging` / `mail` / `queue` / `services` / `session`）+ 一个由 `laravel/mcp` 发布的 [mcp.php](mcp.php)。**本仓库真正被代码读取的配置极少**，多数是脚手架默认值。

## 入口与启动

由框架在 `bootstrap/app.php` 阶段批量加载。`mcp.php` 通过 `McpServiceProvider::register()` 的 `mergeConfigFrom` 合并，可被 `php artisan vendor:publish --tag=mcp-config` 覆盖。

## 对外接口（实际生效的部分）

| 配置文件 | 关键键 | 默认值 | 谁在用 |
| --- | --- | --- | --- |
| [logging.php](logging.php) | `default` | `env('LOG_CHANNEL', 'stack')` | `.env` 设为 `daily` → 写 `storage/logs/laravel-YYYY-MM-DD.log` |
| [database.php](database.php) | `default` | `env('DB_CONNECTION', 'sqlite')` | `mcp_sessions` 表（HTTP 会话持久化） |
| [cache.php](cache.php) | `default` | `env('CACHE_STORE', 'database')` | 框架缓存 |
| [session.php](session.php) | `driver` | `env('SESSION_DRIVER', 'database')` | 仅 web 路由；MCP 用自己的 `mcp_sessions` |
| [mcp.php](mcp.php) | `server` / `discovery` / `transports` / `session` / `capabilities` / `pagination_limit` / `logging` | 见下 | ⚠️ **绝大部分无人读取** |

### config/mcp.php 的真实生效情况

grep `vendor/laravel/mcp/src` 全树，对 `config('mcp.*')` 的调用**只有一处**：

```php
config('mcp.redirect_domains', [])   // OAuthRegisterController，本仓库未启用 OAuth
```

即：`server`（`MCP_SERVER_NAME` / `MCP_SERVER_VERSION` / `MCP_SERVER_INSTRUCTIONS`）、`discovery`、`transports`（含 `http_dedicated` 的 host/port/path_prefix、`http_integrated` 的 route_prefix/middleware/sse_poll_interval/cors_origin）、`session`、`capabilities`、`pagination_limit`、`logging` **全部是死配置**。服务器名/版本硬编码在 `qBittorrentServer`；工具清单硬编码在 `$tools`；传输路径硬编码在 `routes/ai.php`。

## 关键依赖与配置

- `.env` 关键项：`LOG_CHANNEL=daily`、`APP_KEY`、`QBITTORRENT_*`。
- ⚠️ **不存在 `config/qbittorrent.php`**，`QbittorrentService` 的 `config('qbittorrent.url')` 恒为 null，靠 `env()` 兜底。
- ⚠️ `.env` 中的 `SERVE_PORT=34009`、`MCP_HTTP_DEDICATED_HOST=0.0.0.0` **没有任何代码读取**（全仓 grep 无命中）。

## 数据模型

无。

## 测试与质量

[phpunit.xml](../phpunit.xml) 覆盖了测试期环境：`CACHE_STORE=array`、`SESSION_DRIVER=array`、`DB_CONNECTION=sqlite`、`DB_DATABASE=:memory:`、`MAIL_MAILER=array`、`QUEUE_CONNECTION=sync`。测试期不会触碰真实 sqlite 文件。

## 常见问题 (FAQ)

- **不要 `php artisan config:cache`**：会让 `env()` 全部返回 null，`QbittorrentService` 静默退化到 `http://localhost:8080`（实测复现）。见根 AGENTS.md 陷阱 1。
- **改 `config/mcp.php` 的 `transports.port` 不会有任何效果。** 想换 HTTP 端口只能改宿主启动参数或容器 `ports` 映射。
- **`config/mcp.php` 的 `session.driver` 默认 `file`**，但 HTTP 传输实际用的会话表由迁移 `create_mcp_sessions_table` 提供，两者由框架内部逻辑决定，改这个键同样无效。
- **`discovery.auto_discover = true` 也不生效**：工具是显式注册的，`app/Mcp` 下只有 `Servers`，且 `discovery.directories` 指向 `app/Mcp` 而非 `app/Services/Mcp`。

## 相关文件清单

| 文件 | 说明 |
| --- | --- |
| [mcp.php](mcp.php) | 200 行，绝大部分为死配置 |
| [logging.php](logging.php) | `daily` 驱动来源 |
| [database.php](database.php) | sqlite 默认连接 |
| [cache.php](cache.php) | 默认 database store |
| [session.php](session.php) | 默认 database driver |
| [app.php](app.php) / [auth.php](auth.php) / [mail.php](mail.php) / [queue.php](queue.php) / [services.php](services.php) / [filesystems.php](filesystems.php) | 脚手架默认值，本仓库未定制 |

## 变更记录 (Changelog)

- **2026-11-11T11:16:09+0800** — 首次创建。
