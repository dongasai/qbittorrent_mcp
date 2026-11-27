# qbittorrent_mcp — 架构文档

## 项目愿景

把 qBittorrent WebAPI v2 的查询与核心写操作（添加/暂停/恢复/删除/文件优先级）能力暴露成一整套 MCP 工具，供任意 MCP 客户端（Inspector / DSH / Claude Code / opencode）直接调用，不依赖自建 UI。项目本身是一个单模块 Laravel 12 应用，除 MCP 层外不含业务页面。

## 架构总览

- **框架层**：Laravel 12（`laravel/framework v12.38.1`），路由入口 `public/index.php`，无自定义 `app/Http/Middleware`。
- **MCP 框架层**：`laravel/mcp v0.3.3`。服务注册入口是 [routes/ai.php](routes/ai.php)，工具注册入口是 [app/Mcp/Servers/qBittorrentServer.php](app/Mcp/Servers/qBittorrentServer.php) 的 `$tools` 数组。
- **传输层**：只有两条真正生效的路径——
  - **stdio**：`Mcp::local('qbittorrent', ...)` → `php artisan mcp:start qbittorrent`（`StdioTransport`）
  - **Streamable HTTP**：`Mcp::web('/mcp/qbittorrent', ...)` → `POST http://<host>:34009/mcp/qbittorrent`（`HttpTransport`；GET 同一路径固定返回 405）
  - ⚠️ [config/mcp.php](config/mcp.php) 的 `transports` / `session` / `capabilities` 段**没有任何代码读取**（`vendor/laravel/mcp/src` 全树只有 `config('mcp.redirect_domains')` 一处调用）。改这些段不会改变行为，实际行为由 `routes/ai.php` 的注册方式决定。
- **领域层**：`App\Services\QbittorrentService` 单例封装 `dongasai/php-qbittorrent` 客户端，负责登录复用、错误归一化与日志。
- **工具层**：17 个 Tool 类（12 只读 + 5 写），一处一个类（`app/Services/Mcp/Tools/`），每个类只映射一组 qBittorrent API 端点；格式化/映射/校验抽在 `Support/`。

## 模块结构图

```mermaid
graph TD
    ROOT["(根) qbittorrent_mcp"] --> APP["app"]
    APP --> SERVERS["Mcp/Servers<br/>MCP 服务器与工具注册表"]
    APP --> SERVICES["Services<br/>QbittorrentService 客户端封装"]
    SERVICES --> TOOLS["Mcp/Tools<br/>17 个 MCP 工具类（12 只读 + 5 写）"]
    ROOT --> ROUTES["routes<br/>ai.php 传输注册"]
    ROOT --> CONFIG["config<br/>mcp.php / cache / database"]
    ROOT --> DB["database<br/>迁移与种子"]
    ROOT --> TESTS["tests<br/>PHPUnit"]
    ROOT --> DOCS["docs<br/>laravel/mcp 参考手册"]

    click SERVERS "./app/Mcp/Servers/AGENTS.md" "查看 MCP 服务器模块"
    click SERVICES "./app/Services/AGENTS.md" "查看 Services 模块"
    click TOOLS "./app/Services/Mcp/Tools/AGENTS.md" "查看 MCP 工具模块"
    click ROUTES "./routes/AGENTS.md" "查看路由模块"
    click CONFIG "./config/AGENTS.md" "查看配置模块"
    click DOCS "./docs/AGENTS.md" "查看文档模块"
```

## 模块索引

| 模块 | 路径 | 一句话职责 | 文档 |
| --- | --- | --- | --- |
| MCP 服务器 | `app/Mcp/Servers/` | 定义 `qBittorrentServer`：名称、版本、instructions、`$tools` 注册表 | [AGENTS.md](app/Mcp/Servers/AGENTS.md) |
| Services | `app/Services/` | `QbittorrentService` 单例：配置解析、登录、错误归一、日志 | [AGENTS.md](app/Services/AGENTS.md) |
| MCP 工具 | `app/Services/Mcp/Tools/` | 17 个 Tool 类（12 只读 + 5 写），一工具一类，映射 qBittorrent WebAPI | [AGENTS.md](app/Services/Mcp/Tools/AGENTS.md) |
| 路由 | `routes/` | `ai.php` 注册 stdio + HTTP 两种传输；`web.php` 提供只读状态首页 | [AGENTS.md](routes/AGENTS.md) |
| 配置 | `config/` | Laravel 标准配置 + `mcp.php`（大部分段未被代码读取） | [AGENTS.md](config/AGENTS.md) |
| 数据层 | `database/` | 4 个迁移（users / cache / jobs / mcp_sessions）、1 工厂、1 种子 | 见本文件「数据模型」 |
| 测试 | `tests/` | PHPUnit 11，2 个脚手架 + 4 组回归测试（45 例） | 见本文件「测试策略」 |
| 文档 | `docs/` | `laravelmcp.md`（1359 行上游手册）、`mcp.md`（工具清单，2026-11-15 增补 add_torrents） | [AGENTS.md](docs/AGENTS.md) |
| CI | `.github/workflows/` | `ci.yml`：test（PHPUnit + pint）+ docker（构建 `Dockerfile.prod` 推 GHCR 并冒烟） | 见本文件「已知陷阱」8 |

## 对外接口（实测）

`php artisan route:list` 输出 7 条路由：

| 方法 | URI | 说明 |
| --- | --- | --- |
| GET/HEAD | `/` | **只读状态首页** → `QbittorrentStatusController@index`，渲染 `resources/views/qbit-status.blade.php` |
| GET/HEAD | `status.json` | 同上一份数据的 JSON 版 → `QbittorrentStatusController@json` |
| POST | `mcp/qbittorrent` | MCP Streamable HTTP 入口，中间件 `ReorderJsonAccept` + `AddWwwAuthenticateHeader` |
| GET/HEAD | `mcp/qbittorrent` | 固定 405（MCP 规范要求） |
| GET/HEAD | `up` | 健康检查 |
| POST | `_boost/browser-logs` | Laravel Boost 注入，仅开发期 |
| GET/HEAD | `storage/{path}` | 本地磁盘公开读 |

17 个工具（`tools/list` 实测名称；12 只读 + 5 写）：

```
# 只读
get_server_info          get_app_preferences        get_global_limits
get_main_data            get_torrent_peers_data     list_torrents
get_torrent_properties   get_torrent_trackers       get_torrent_web_seeds
get_torrent_contents     get_torrent_piece_states   get_torrent_piece_hashes
# 写操作（无 readOnlyHint）
add_torrents             pause_torrents            resume_torrents
delete_torrents          set_file_priority
```

写操作：`pause_torrents` / `resume_torrents` 标 `idempotentHint`，`delete_torrents` /
`set_file_priority` 标 `destructiveHint`（`add_torrents` 两个都不标）；`delete_torrents` 必须显式
`confirm=true`，删数据文件还要 `confirm_delete_files=true`。
`add_torrents` 的 `/torrents/add` 成功失败都返回 HTTP 200（正文 `Ok.`/`Fails.`），
工具会先算预期 infohash 再回读核对。

## 数据模型

- 业务数据**全部来自 qBittorrent 远端 API**，本仓库不落库。
- 本地库仅承载框架设施：`users`（脚手架，`App\Models\User` **类文件不存在**，见「已知陷阱」）、`cache` / `cache_locks`、`jobs` / `job_batches` / `failed_jobs`、`mcp_sessions`（`id` 主键 + `payload` + `last_activity`，用于 MCP HTTP 会话持久化）。
- 默认连接 `sqlite`（`DB_CONNECTION` 未设置时回落），库文件 `database/database.sqlite`（被 `.gitignore` 忽略）。

## 运行与开发

```bash
# stdio（本仓库最常用）
echo '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | php artisan mcp:start qbittorrent

# HTTP（本机裸跑）
composer run server                              # 34009，已内置 PHP_CLI_SERVER_WORKERS=4 + --no-reload
php artisan serve --host=0.0.0.0 --port=34009 --no-reload

# HTTP（Docker，挂载式开发）
docker compose up -d                             # 代码走卷挂载，改代码后只需 restart
docker compose restart

# HTTP（Docker，自包含生产镜像；CI 构建并推送到 GHCR）
docker build -f Dockerfile.prod -t qbittorrent-mcp:prod .
docker run -d -p 34009:34009 \
  -e QBITTORRENT_URL=http://192.168.4.105:8989 \
  -e QBITTORRENT_USERNAME=admin -e QBITTORRENT_PASSWORD=****** \
  qbittorrent-mcp:prod
bash scripts/smoke-prod.sh qbittorrent-mcp:prod   # 本地复现 CI 冒烟步骤

# Inspector
php artisan mcp:inspector mcp/qbittorrent           # web 服务器
php artisan mcp:inspector qbittorrent               # local 服务器
```

必填环境变量（`QBITTORRENT_URL` / `QBITTORRENT_USERNAME` / `QBITTORRENT_PASSWORD` / `QBITTORRENT_TIMEOUT` / `QBITTORRENT_VERIFY_SSL`），见 [.env.example](.env.example)。

## 已知陷阱（写代码前必读）

1. **不要执行 `php artisan config:cache`。** `QbittorrentService` 走 `config('qbittorrent.url', env(...))`，但 `config/qbittorrent.php` **不存在**，`config()` 恒返回 null，实际值靠 `env()` 兜底。配置缓存后 `env()` 返回 null，连接会静默回落到 `http://localhost:8080`。
   > 实测：未缓存时解析出 `http://192.168.4.105:8989/`；`config:cache` 后解析出 `http://localhost:8080`。
2. **新增工具必须显式写 `$name` / `$title`。** `Primitive::name()` 会回退到 `Str::kebab(class_basename)`，产出 `get-torrent-xxx-tool` 这类名字。2026-11-12 已把历史上 5 个漏写 `$name` 的工具补齐，现在 17/17 都是 snake_case；后续新增仍必须显式声明。
3. **`App\Models\User` 不存在**（`app/Models/` 目录缺失），但 `database/seeders/DatabaseSeeder.php` 引用它 → `php artisan db:seed` 必然 fatal。
4. **错误返回一律用 `Response::error()`。** 2026-11-12 已把 `ServerInfoTool` / `GetAppPreferencesTool` / `GetGlobalLimitsTool` 三个吞异常的 `Response::text('...失败: ...')` 改掉，现在 17/17 失败都返回 `isError: true`。
   - 配套坑：`Request::string()` 返回 `Stringable`，塞进 `http_build_query` 会被静默丢弃（`list_torrents` 的 filter/sort 曾经全部失效），也不能用于 `===` 比较（`get_torrent_properties` 曾经永远报「未找到种子」）。一律 `(string) $request->string(...)`。
5. **工具清单以 `php artisan mcp:start qbittorrent` 的 `tools/list` 为准。**（`docs/mcp.md` 已于 2026-11-12 重写，历史错误保留在 [docs/AGENTS.md](docs/AGENTS.md) 的 FAQ 里。）
6. **Docker 有两份 Dockerfile，别混用。**
   - [Dockerfile](Dockerfile)（挂载式开发，2026-11-11 定稿）：只有 `FROM php:8.3-cli` + 一行 ini + `CMD artisan serve`，**不 COPY 源码、不 composer install**；代码/配置/`database/database.sqlite` 全部由 [compose.yml](compose.yml) 的 `.:/var/www/html` 挂载。容器 `user: "1000:1000"`（宿主 uid）避免挂载目录写权限问题。改代码后**无需重建镜像**，直接 `docker compose restart` 即可。该镜像**不能独立运行**（不含源码）。
   - [Dockerfile.prod](Dockerfile.prod)（自包含生产镜像，2026-11-27 新增）：多阶段 `composer install --no-dev` → `COPY . .` → 运行时 `USER www-data` + [docker/entrypoint.sh](docker/entrypoint.sh)。entrypoint 做三件幂等事：缺 `APP_KEY` 时生成并落盘 `storage/app/.app_key`、SQLite 库文件不存在则 `touch` + `migrate --force`、**删除 `bootstrap/cache/config.php`**（见陷阱 1）。CI 构建并推送的就是这份。
   - 坑：`php:8.3-cli` 无 Apache（`artisan serve` 底层是 `php -S`，够用）；该镜像也**没有 zip/unzip**，`Dockerfile.prod` 的依赖阶段已 `apt-get install unzip`。
   - 坑：宿主 `app/Services/` 目录权限是 700，若改回 `COPY . .` 且以 `www-data` 运行会 `Permission denied`。
   - 坑：`entrypoint.sh` 必须 `chmod 755` 而不是 `chmod +x`——以 `www-data` 运行时 bash 要能**读**脚本，权限位只有 x 没有 r 会直接 `Permission denied`（本地实测踩过）。
7. **`compose.yml` 与 `docker-compose.dev.yml` 曾是同一份内容**；现在只有 [compose.yml](compose.yml) 是挂载式（`docker-compose.dev.yml` 仍是旧的镜像内构建写法，未同步）。`compose.yml` 仍未纳入版本控制（`.gitignore` 里写着 `compose.yml`）。
8. **CI（[.github/workflows/ci.yml](.github/workflows/ci.yml)）有两个 job。** `test`：setup-php 8.3 → composer install → `cp .env.example .env` + `key:generate`（必须在 install 之后，artisan 依赖 vendor）→ `pint --test app tests routes config` → `php artisan test`。`docker`：buildx 多架构（amd64+arm64）构建 `Dockerfile.prod` 推 GHCR，PR 只构建不推送，然后跑容器冒烟——`/status.json` 必须 200、MCP `tools/list` 必须**正好 17 个**（用来抓分页截断与注册漏项）。冒烟脚本在本地也能跑：[scripts/smoke-prod.sh](scripts/smoke-prod.sh)。

## 测试策略

- 框架：PHPUnit 11.5.44，配置见 [phpunit.xml](phpunit.xml)（testing 环境用 `array` cache/session、`sqlite :memory:`）。
- 现状：`QbittorrentFormatterTest`（13 例）+ `TorrentMapperTest`（8 例）+ `TorrentActionsTest`（13 例）+ `TorrentFileSupportTest`（5 例）覆盖枚举、哨兵值、字段映射、filter/sort 校验、名字搜索、写操作参数校验与种子文件解析；另有 2 个脚手架用例。Tool 类仍靠端到端手工验证（依赖真实 qBittorrent）。
- `php artisan test` 实测：45 passed / 227 assertions（含 `QbittorrentStatusController` 的 Feature 用例）。
- 若要补工具测试，用框架自带能力（避免真的打 qBittorrent）：
  ```php
  $response = qBittorrentServer::tool(ListTorrentsTool::class, ['filter' => 'all']);
  $response->assertOk();
  ```
- 改了 Tool 类后，必须跑 `vendor/bin/pint --dirty`。当前 `vendor/bin/pint --test app tests routes config` 全绿（48 个文件，与 CI 同范围）。

## 编码规范

- 命名空间：`App\Services\Mcp\Tools\{ClassName}`；**工具目录不在 `app/Mcp` 下**（`config/mcp.php` 的 `discovery.directories` 默认 `app/Mcp`，但本仓库工具是显式注册进 `$tools`，自动发现未参与）。
- 一个工具一个类，类里：`$description`（中文）、`$name`、`$title`、`schema(JsonSchema $schema)`、`handle(Request $request): Response`，外加 `private function execute(...): array` 做实际调用。
- 只读工具加 `#[IsReadOnly]`、幂等工具加 `#[IsIdempotent]`、破坏性工具加 `#[IsDestructive]`（12 只读全加 `IsReadOnly`；`pause/resume` 加 `IsIdempotent`；`delete/set_file_priority` 加 `IsDestructive`；`add_torrents` 不加额外注解）。
- 格式化/枚举/字段映射一律走 `Support/QbittorrentFormatter` 与 `Support/TorrentMapper`，不要在 Tool 里再写一份 `formatBytes`。
- 返回值统一 `json_encode(..., JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)` 包进 `Response::text()`。
- 一律用构造函数属性提升、显式返回类型、控制结构必带花括号（与仓库现有风格一致）。
- 提交前 `vendor/bin/pint --dirty`。

## AI 使用指引

- 加一个工具：① 在 `app/Services/Mcp/Tools/` 建类（照抄 `ServerInfoTool` 结构）→ ② 加进 `qBittorrentServer::$tools` → ③ 在 `qBittorrentServer` 的 instructions MARKDOWN 里补一段 → ④ 用 `tools/list` 验证名字是 `snake_case`（不是 `xxx-tool`）→ ⑤ 工具数超过 `$defaultPaginationLength`（当前 50）时要同步抬高，否则会被分页截断。
- 改传输方式：只动 `routes/ai.php`，不要动 `config/mcp.php` 的 `transports` 段（死配置）。
- 排查「连不上」：先 `curl` qBittorrent 本体，再 `php artisan mcp:start qbittorrent` 手发 `tools/call`。
- 不要 `config:cache`；不要 `db:seed`；不要把 `http_dedicated` 当既有实现来改。
- 仓库分支为 `laravel`（实际开发分支）与 `main`（GitHub 默认分支，CI 两个分支都跑）；远端 `origin git@github.com:dongasai/qbittorrent_mcp.git`。

## 变更记录 (Changelog)

- **2026-11-27T13:00:00+0800** — 新增 GitHub CI 的 docker build。`.github/workflows/ci.yml` 两个 job：`test`（setup-php 8.3 + composer install + pint + phpunit）、`docker`（buildx 多架构构建 [Dockerfile.prod](Dockerfile.prod) → 推 GHCR `ghcr.io/dongasai/qbittorrent_mcp` → 容器冒烟）。配套新增 [Dockerfile.prod](Dockerfile.prod)（自包含多阶段生产镜像）、[docker/entrypoint.sh](docker/entrypoint.sh)（幂等生成 APP_KEY / 建 sqlite 并迁移 / 清配置缓存）、[scripts/smoke-prod.sh](scripts/smoke-prod.sh)（本地复现 CI 冒烟的同一套断言）。原有挂载式 [Dockerfile](Dockerfile) 与 `compose.yml` 保持不动。`.dockerignore` 扩写为「.env / 日志 / sqlite / tests / .dsh 一律不进 context」。
  - 坑 1：`docker/entrypoint.sh` 权限必须 755 而非 +x，否则以 `www-data`（非 root）运行时 bash 读不了脚本，直接 `Permission denied` 退出（本地实测踩过）。
  - 坑 2：CI 里 `php artisan key:generate` 必须在 `composer install` **之后**，否则 artisan 找不到 `vendor/autoload.php`。
  - 实测（本地 x86_64 宿主、linux/amd64 镜像）：镜像可独立启动、自动建库迁移、`/status.json` 返回 200（qBittorrent 不可达时 ok:false 而非 500）、MCP `initialize` 拿到 session、`tools/list` 正好 17 个工具。
- **2026-11-15T02:30:00+0800** — 新增 `add_torrents`（工具总数 16 → 17，12 只读 + 5 写）：支持磁力/URL、本地 .torrent 路径、base64 三种入参，multipart 上传走传输层；配 `Support/TorrentFileSupport` 本地算 infohash 用于加完回读核对；补 5 例单测（共 41 例 / 190 断言）。同时 `list_torrents` 增加 `name` 本地搜索。
- **2026-11-12T05:00:00+0800** — 新增 4 个写操作工具（`pause_torrents` / `resume_torrents` / `delete_torrents` / `set_file_priority`），工具总数 12 → 16；`list_torrents` 增加 filter/sort 本地白名单（qBittorrent 会静默忽略非法 filter、并对非法 sort 返回非 JSON 400）；`qBittorrentServer::$defaultPaginationLength` 15 → 50（16 个工具否则被分页截断）；单元测试 23 → 34 例。
- **2026-11-12T03:20:00+0800** — 12 个 MCP 工具全量缺陷修复（详见 [app/Services/Mcp/Tools/AGENTS.md](app/Services/Mcp/Tools/AGENTS.md)）：补齐 `$name`/`$title`/注解、统一 `Response::error()`、修 Stringable 取参、peers 改走 `/sync/torrentPeers`、webseeds 端点大小写、`/files` 进度口径、pieceStates 已下载判定、tracker 状态枚举、5.x 字段名与 stoppedUP 完成态；新增 `Support/QbittorrentFormatter` 与 `Support/TorrentMapper`；单元测试 23 例全绿、pint 全绿；容器重启后 12 个工具经 HTTP `tools/call` 全部通过。
- **2026-11-11T11:16:09+0800** — init-architect 首次初始化。根 `AGENTS.md` 全量重写（运行时该文件为 0 字节；HEAD 版本是 `php artisan boost:install` 生成的 Laravel Boost guidelines，本次未恢复，需要时 `git checkout HEAD -- AGENTS.md`）。新建模块文档：`app/Mcp/Servers`、`app/Services`、`app/Services/Mcp/Tools`、`routes`、`config`、`docs`；新建 `.agents/index.json`。工作区另有未提交变更：`AGENTS.md` 被清空、`CLAUDE.md` 被删除、`compose.yml` 未跟踪——均保持原样未动。
- **2026-11-11T14:37:29+0800** — Docker 改为挂载式。`Dockerfile` 精简到 6 行有效指令（只保留 `php:8.3-cli` 基座、`max_execution_time=120`、`CMD artisan serve`），删掉 `COPY . .` / `composer install` / `unzip` / `chmod`；`compose.yml` 增加 `.:/var/www/html` 卷挂载、`user: "1000:1000"`、`working_dir`、`PHP_CLI_SERVER_WORKERS=4`；`.dockerignore` 收窄为仅排除 `vendor`/`node_modules`/`.git`。修复了 `GET /` 因 `database/database.sqlite` 不在镜像内而抛 QueryException 的问题（现由挂载提供库文件）。
- **2026-11-11T23:19:53+0800** — 首页改为只读 qBittorrent 状态看板。新增 `App\Http\Controllers\QbittorrentStatusController`（`index` 渲染 `resources/views/qbit-status.blade.php`，`json` 输出 `/status.json`），`routes/web.php` 从脚手架 welcome 切换到它。只调 5 个 GET 端点（app/version、app/webapiVersion、app/buildInfo、transfer/info、torrents/info），无任何写操作。
  - 关键坑 1：`torrents/info` 全量实测 **46MB / 4051 个种子 / json_decode 峰值 118MB**，容器默认 `memory_limit=128M` 直接 OOM 500。修法：`Dockerfile` 把 ini 改为 `memory_limit=512M`；同时控制器**不走**客户端对象化列表（会构造 4051 个 TorrentInfo 对象、内存翻倍），改为直接解析原始 JSON 只取前 30 条。
  - 关键坑 2：首页采集 ~2.5s，加 `Cache::remember('qbit.status.snapshot', 10, ...)` 缓存 10 秒，二次请求 15ms。
  - 关键坑 3：`QbittorrentService` 现在真正接线了 `QBITTORRENT_TIMEOUT` / `QBITTORRENT_VERIFY_SSL`（原来只写不读，连不上要空等库默认 30s）。
  - 实测：页面 200、`已连接`、30 行种子表格、`/status.json` 返回 `ok:true / v5.1.2 / api 2.11.4 / 4051 个种子`；MCP 端点 `tools/list` 仍 12 tools；`php artisan test` 2 passed。
