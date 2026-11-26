[根目录](../AGENTS.md) > **routes**

# routes — 传输与路由注册

## 模块职责

三个文件，分工明确：`ai.php` 注册 MCP 传输（**MCP 层唯一入口**），`web.php` 提供只读状态首页与 JSON 版，`console.php` 只有脚手架的 `inspire` 命令。

## 入口与启动

`routes/ai.php` 不在 `bootstrap/app.php` 的 `withRouting` 里注册——它由 `laravel/mcp` 的 `McpServiceProvider::registerRoutes()` 从 `base_path('routes/ai.php')` 自动加载（见 `vendor/laravel/mcp/src/Server/McpServiceProvider.php` L60-70）。因此**删除该文件会让 MCP 路由整体消失**。

`routes/web.php` 由 `bootstrap/app.php` 的 `withRouting(web: ...)` 正常加载，挂在 `web` 中间件组（含 `StartSession`，因此依赖 `database/database.sqlite` 的 `sessions` 表）。

## 对外接口

[ai.php](ai.php) 全文 4 行有效代码：

```php
Mcp::web('/mcp/qbittorrent', \App\Mcp\Servers\qBittorrentServer::class);   // → POST mcp/qbittorrent
Mcp::local('qbittorrent', \App\Mcp\Servers\qBittorrentServer::class);     // → mcp:start qbittorrent
```

`Mcp::web` 内部同时注册 `GET` 405 兜底与 `POST` 处理器，并挂 `ReorderJsonAccept` + `AddWwwAuthenticateHeader` 两个中间件（`Registrar.php` L26-45）。

[web.php](web.php) 两条：

```php
Route::get('/', [QbittorrentStatusController::class, 'index'])->name('qbit.status');       // 只读状态看板
Route::get('/status.json', [QbittorrentStatusController::class, 'json'])->name('qbit.status.json');
```

`route:list` 实测共 7 条：

| 方法 | URI | 来源 |
| --- | --- | --- |
| GET/HEAD | `/` | web.php → `QbittorrentStatusController@index` |
| GET/HEAD | `status.json` | web.php → `QbittorrentStatusController@json` |
| POST | `mcp/qbittorrent` | ai.php |
| GET/HEAD | `mcp/qbittorrent` | ai.php（405 兜底） |
| GET/HEAD | `up` | `bootstrap/app.php` 的 `health: '/up'` |
| POST | `_boost/browser-logs` | Laravel Boost（开发期） |
| GET/HEAD | `storage/{path}` | 框架 `storage.local` |

## 关键依赖与配置

- `Laravel\Mcp\Facades\Mcp`、`App\Http\Controllers\QbittorrentStatusController`。
- ⚠️ **路由前缀 `mcp` 在此处硬编码在字符串里**，不读 `config/mcp.php` 的 `transports.http_integrated.route_prefix`（该段无代码读取）。
- 没有 `api` 中间件组——`route:list` 显示 MCP POST 只有两个 MCP 自己的中间件，`config/mcp.php` 里配的 `'middleware' => ['api']` 不会被应用（也不存在 `routes/api.php`）。
- 首页走 `web` 组，**必须**有可用的 `sessions` 表（见 [Docker 陷阱](../AGENTS.md)）。

## 数据模型

无。首页数据全部由 `QbittorrentStatusController` 现场采集，不落库。

## 测试与质量

`tests/Feature/ExampleTest.php` 只测 `GET /` 返回 200，未覆盖 JSON 内容与 MCP 路由。手工验证：

```bash
php artisan route:list | grep -E 'mcp|status'
curl -s http://127.0.0.1:34009/status.json | head -c 200
curl -i -X POST http://127.0.0.1:34009/mcp/qbittorrent   # 期望 4xx/2xx 而非 404
```

## 常见问题 (FAQ)

- **改 HTTP 端口不会改这里**：端口由宿主（`artisan serve --port` 或容器 `ports`）决定，路由只认 path。
- **`Mcp::web` 的 URL 必须以 `/` 开头**，框架直接把它当 URI 传给 `Router::get/post`。
- **首页不依赖 Vite**：`qbit-status.blade.php` 是自包含内联 CSS，即使没 `npm run build` 也能正常渲染（旧 `welcome.blade.php` 需要 Vite 资源，但已不再使用）。
- **`console.php` 与业务无关**，不要往里加 MCP 命令（MCP 命令由 `laravel/mcp` 注册）。

## 相关文件清单

| 文件 | 行数 | 说明 |
| --- | --- | --- |
| [ai.php](ai.php) | 9 | MCP 传输注册（核心） |
| [web.php](web.php) | 7 | 只读状态首页 + `/status.json` |
| [console.php](console.php) | 8 | 脚手架 `inspire` |

## 变更记录 (Changelog)

- **2026-11-11T11:16:09+0800** — 首次创建。
- **2026-11-11T23:2x** — `web.php` 从脚手架 welcome 改为只读状态首页 + `/status.json`。
