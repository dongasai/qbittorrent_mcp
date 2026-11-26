[根目录](../../../../AGENTS.md) > [app](../../../) > [Services](../../) > [Mcp](../) > **Tools**

# app/Services/Mcp/Tools — 17 个 MCP 工具（12 只读 + 5 写）

## 模块职责

一个工具一个类，共 17 个 `Laravel\Mcp\Server\Tool` 子类（12 个只读 + 5 个写操作）。每个类只负责「声明 JSON Schema → 调 `QbittorrentService` → 把结果 JSON 化返回」。全仓库唯一一处真正和 qBittorrent WebAPI 打交道的地方就是这里（经由 Service）。

## 入口与启动

不单独启动。由 [qBittorrentServer](../../../Mcp/Servers/AGENTS.md) 的 `protected array $tools` 显式注册；客户端通过 `tools/list` 发现，通过 `tools/call` 触发 `handle()`。

## 对外接口（`tools/list` 实测）

| 工具名（实测） | 类 | 声明了 `$name` | 调用的客户端 API |
| --- | --- | --- | --- |
| `get_server_info` | ServerInfoTool | ✅ | `application()->getVersion / getWebApiVersion / getBuildInfo / getPreferences` |
| `get_app_preferences` | GetAppPreferencesTool | ✅ | `application()->getPreferences` + `/sync/maindata`（取 use_alt_speed_limits） |
| `get_global_limits` | GetGlobalLimitsTool | ✅ | `transfer()->getGlobalTransferInfo` |
| `get_main_data` | GetMainDataTool | ✅ | `transfer()->getGlobalTransferInfo` + `/sync/maindata` |
| `get_torrent_peers_data` | GetTorrentPeersDataTool | ✅ | `/api/v2/sync/torrentPeers`（传输层直打） |
| `list_torrents` | ListTorrentsTool | ✅ | `torrents()->get('/info', params)` |
| `get_torrent_properties` | GetTorrentPropertiesTool | ✅ | `/info?hashes=` + `getTorrentProperties` + `getTorrentFiles` |
| `get_torrent_trackers` | GetTorrentTrackersTool | ✅ | `torrents()->get('/trackers')` |
| `get_torrent_web_seeds` | GetTorrentWebSeedsTool | ✅ | `torrents()->get('/webseeds')` |
| `get_torrent_contents` | GetTorrentContentsTool | ✅ | `torrents()->getTorrentFiles`（默认按大小降序 + 本地排序 + 分页） |
| `get_torrent_piece_states` | GetTorrentPieceStatesTool | ✅ | `torrents()->get('/pieceStates')` |
| `get_torrent_piece_hashes` | GetTorrentPieceHashesTool | ✅ | `torrents()->get('/pieceHashes')` |
| `pause_torrents` | PauseTorrentsTool | ✅ | `POST /stop`（+ 前后回读状态） |
| `resume_torrents` | ResumeTorrentsTool | ✅ | `POST /start`（+ 前后回读状态） |
| `delete_torrents` | DeleteTorrentsTool | ✅ | `POST /delete`（confirm 门控 + 删后回读） |
| `set_file_priority` | SetFilePriorityTool | ✅ | `POST /filePrio`（+ 前后核对优先级） |

`add_torrents`（`AddTorrentsTool`）调 `POST /torrents/add`，走传输层 multipart（URL 与 .torrent 两形态）。

12 个只读工具 + 5 个写操作工具 = **17 个工具**。写操作工具都不带 `readOnlyHint`：
`pause_torrents` / `resume_torrents` 标 `idempotentHint`（可重复调用、不销毁数据）；
`delete_torrents` / `set_file_priority` 标 `destructiveHint`。

参数方面：仅 `add_torrents`（urls/torrent_file_path/torrent_base64 三选一 + save_path/category/tags/stopped/skip_checking/sequential_download/force_start）、`list_torrents`（filter/category/tag/sort/reverse/limit/offset/hashes/name）、`get_torrent_properties`（include_files）、`get_app_preferences`（include_raw）、`get_torrent_contents`（sort/reverse/limit/offset，不传时默认 size 降序）与三个分片类工具带可选参数；其余工具无参数或只有 `hash`。

## 关键依赖与配置

- `Laravel\Mcp\Server\Tool`、`Laravel\Mcp\Request`、`Laravel\Mcp\Response`、`Illuminate\JsonSchema\JsonSchema`。
- 注解：12 个只读工具都带 `#[IsReadOnly]`（其中 11 个还带 `#[IsIdempotent]`，`get_torrent_properties` 因附带文件列表不算幂等）；
  5 个写工具不带 `#[IsReadOnly]`——`add_torrents` 不加额外注解，`pause_torrents` / `resume_torrents` 带 `#[IsIdempotent]`，
  `delete_torrents` / `set_file_priority` 带 `#[IsDestructive]`。
- 全部通过 `QbittorrentService::getInstance()` 取连接，无构造注入。

## 数据模型

无 ORM。输入 schema 一律 `$schema->string()/->integer()/->boolean()` 链式构造；输出是 `json_encode(..., JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)` 的字符串，包进 `Response::text()`。

## 测试与质量

- 覆盖情况：`QbittorrentFormatterTest`（13 例）+ `TorrentMapperTest`（8 例）+ `TorrentActionsTest`（17 例）+ `TorrentFileSupportTest`（5 例）覆盖枚举、字段映射、filter/sort 校验、hashes 解析、优先级校验、名字匹配与本地排序，共 45 例 / 227 断言全绿；Tool 类本身仍靠端到端手工验证（依赖真实 qBittorrent）。
- `vendor/bin/pint --test app tests` 全绿（34 个文件）。
- 快速冒烟：
  ```bash
  php artisan mcp:start qbittorrent <<< '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"get_server_info","arguments":{}}}'
  ```

## 常见问题 (FAQ)

- **新增工具必须显式写 `protected string $name`。** 不写会退化成 `Str::kebab(class_basename($this))`，即 `get-torrent-xxx-tool`（[Primitive.php](../../../../vendor/laravel/mcp/src/Server/Primitive.php) L22-26），与 instructions 里写的 snake_case 名不符。2026-11-12 已给全部 12 个补齐。
- **错误返回一律用 `Response::error()`。** 2026-11-12 已把 `ServerInfoTool` / `GetAppPreferencesTool` / `GetGlobalLimitsTool` 三个 `Response::text('...失败: ...')` 改掉，现在 12/12 都是 `isError: true`。
- **`Request::string()` 返回 `Stringable`，不是 string。** 直接塞进 `http_build_query`（即 `torrents()->get('/info', $params)`）会被静默丢弃，历史实现因此 filter/sort/category/tag 全不生效；也不能拿它做 `===` 比较（`'abc' === Str::of('abc')` 恒 false，这就是 `get_torrent_properties` 曾经永远报「未找到种子」的原因）。取参一律 `(string) $request->string(...)`。
- **`/torrents/files` 与 peer 的 `progress` 是 0..1 小数**（官方文档写 "percentage/100"），不是百分数；历史实现按百分数处理，整体进度小了 100 倍。
- **`/torrents/pieceStates` 的 2 才是「已下载」**，0 未下载、1 下载中。历史实现把 1 当已下载，`downloaded_pieces` 恒为 0。
- **tracker status 枚举**：0 已禁用（DHT/PeX/LSD）/ 1 尚未联系 / 2 正常工作 / 3 正在更新 / 4 已联系但不可用。历史实现整体错位一格，`working_trackers` 还统计 `=== 0` 恒为 0。
- **peers 数据不在 `/torrents/peers`**（该端点不存在，固定 404），而在 `/api/v2/sync/torrentPeers`，返回的是 `{rid, full_update, show_flags, peers: {"ip:port": {...}}}` 字典；`flags` 是 `"D U H X P"` 字母串并配 `flags_desc` 中文图例，不是整数位掩码。
- **webseeds 端点全小写** `/torrents/webseeds`，写成 `/webSeeds` 固定 404（路径大小写敏感）。
- **5.x 速度字段是 `dlspeed` / `upspeed`**，不是 4.x 记忆里的 `dl_speed` / `up_speed`；`dl_limit` 用 0、`up_limit` 常用 -1 表示不限制。
- **5.x 里 731 个种子是 `stoppedUP`**，不是 `pausedUP`；完成态判定必须把 stoppedUP 算进去。
- **非法 `filter` 会被 qBittorrent 静默忽略并返回全量**（实测 `filter=bogus` → 200 + 4044 条），
  非法 `sort` 则返回 400 且响应体是非 JSON 的「"sort" 参数无效」。两者都在
  `Support/TorrentQueryRules` 本地校验。
- **`/torrents/info` 的 `?name=` 参数不生效。** 实测带上 `name=间谍` 仍返回全部 4172 条（49 MB JSON），
  qBittorrent 本身不支持按名字检索。`list_torrents` 的 `name` 参数因此是**本地实现**：
  先取全量 → `TorrentQueryRules::matchName` 过滤 → `TorrentQueryRules::sortRows` 排序 → 本地分页，
  `limit/offset/sort/reverse` 一概不下推服务端（否则会先被截断而漏命中）。命中数在 `name_search.matched_count`。
- **`/torrents/add` 成功失败都返回 HTTP 200**，正文只有 `Ok.` / `Fails.` 两个词，判成败只能看 body；
  `urls` 为空或非法同样是 200 + `Fails.`。所以 `add_torrents` 会先本地算预期 infohash
  （磁力读 `xt`，.torrent 解 bencode 取 info 段原始字节的 SHA1），加完再回读 `/torrents/info` 核对。
- **5.x 添加后的暂停参数叫 `stopped`**，旧名 `paused` 被静默忽略（实测传 `paused=true` 仍进 metaDL 继续下载）。
- **`/torrents/add` 的 multipart 里 `.torrent` 字段名是 `torrents`**；传错文件名/内容会得到
  HTTP 415「'upload.torrent' 不是一个有效的 torrent 文件」。
- **`/torrents/stop|start|delete` 对不存在的 hash 也返回 200**，所以写工具一律在调用前后
  回读状态核对（stop/start 还要轮询：实测 start ≈0.3–2 s、stop ≈0.5–3.5 s 才改状态）。
- **`/torrents/delete` 的 `deleteFiles` 只认字符串 `true`**，其它值都等于不删数据，必须显式传 `true`/`false`。
- **`/torrents/filePrio` 只接受 priority ∈ {0,1,6,7}**（5 → 400「优先级无效」），
  文件 id 不存在 → 409「文件 ID 无效」。
- **工具数 17 > laravel/mcp 默认每页 15 个**，`qBittorrentServer::$defaultPaginationLength` 已抬到 50，
  否则不翻页的客户端会看不到最后两个工具。
- **`hash` 参数是 SHA1，不是种子名。** 传错会得到 qBittorrent 的空响应而非清晰报错。
- **部分工具重复请求同一端点**（`GetGlobalLimitsTool` 与 `GetMainDataTool` 都调 `getGlobalTransferInfo`），但不共享缓存。
- **`get_torrent_properties` 与其他工具返回结构差异最大**（含文件列表），客户端处理时要分开写。

## 相关文件清单

| 文件 | 行数 | 说明 |
| --- | --- | --- |
| [ServerInfoTool.php](ServerInfoTool.php) | 113 | 服务器信息（含 build info） |
| [GetAppPreferencesTool.php](GetAppPreferencesTool.php) | 191 | 应用偏好（分 6 组 + 原始映射可选） |
| [GetGlobalLimitsTool.php](GetGlobalLimitsTool.php) | 132 | 全局速度限制 |
| [GetMainDataTool.php](GetMainDataTool.php) | 150 | 全局传输统计（含 sync/maindata） |
| [GetTorrentPeersDataTool.php](GetTorrentPeersDataTool.php) | 170 | Peer 连接信息（Sync API） |
| [ListTorrentsTool.php](ListTorrentsTool.php) | 228 | 种子列表（参数最多，含本地名字搜索） |
| [GetTorrentPropertiesTool.php](GetTorrentPropertiesTool.php) | 132 | 种子属性 + 文件列表 |
| [GetTorrentTrackersTool.php](GetTorrentTrackersTool.php) | 144 | Tracker 列表 + 状态聚合 |
| [GetTorrentWebSeedsTool.php](GetTorrentWebSeedsTool.php) | 111 | Web Seed 列表 |
| [GetTorrentContentsTool.php](GetTorrentContentsTool.php) | 176 | 文件列表 + 整体进度（默认按大小降序，支持排序/分页） |
| [GetTorrentPieceStatesTool.php](GetTorrentPieceStatesTool.php) | 152 | 分片状态 + 计数 |
| [GetTorrentPieceHashesTool.php](GetTorrentPieceHashesTool.php) | 129 | 分片 SHA1 哈希 |
| [PauseTorrentsTool.php](PauseTorrentsTool.php) | 144 | 暂停种子（写） |
| [ResumeTorrentsTool.php](ResumeTorrentsTool.php) | 144 | 恢复种子（写） |
| [DeleteTorrentsTool.php](DeleteTorrentsTool.php) | 161 | 删除种子（写，confirm 门控） |
| [AddTorrentsTool.php](AddTorrentsTool.php) | 300 | 添加种子（写，磁力/URL/.torrent） |
| [SetFilePriorityTool.php](SetFilePriorityTool.php) | 165 | 文件增删（写，选择性下载） |
| [Support/QbittorrentFormatter.php](Support/QbittorrentFormatter.php) | 282 | 共用格式化/枚举 |
| [Support/TorrentMapper.php](Support/TorrentMapper.php) | 305 | 行/文件/属性/peer 映射 |
| [Support/TorrentActionSupport.php](Support/TorrentActionSupport.php) | 197 | hashes 解析、状态快照、轮询落地 |
| [Support/TorrentQueryRules.php](Support/TorrentQueryRules.php) | 269 | filter / sort 白名单校验（种子与文件两套）+ 名字匹配 + 本地排序 + 文件默认排序解析 |
| [Support/TorrentFileSupport.php](Support/TorrentFileSupport.php) | 224 | 磁力 infohash / .torrent bencode 解析 |

17 个 Tool 合计 2784 行，`Support/` 5 个共用类合计 1269 行。

## 变更记录 (Changelog)

- **2026-11-11T11:16:09+0800** — 首次创建。
- **2026-11-12T05:00:00+0800** — 新增 4 个写操作工具（pause_torrents / resume_torrents / delete_torrents / set_file_priority）与 `Support/TorrentActionSupport`、`Support/TorrentQueryRules`；`list_torrents` 补 filter/sort 本地白名单校验（非法 filter 会被 qBittorrent 静默忽略）；`qBittorrentServer` 把每页工具数从 15 抬到 50（16 个工具否则会被分页截断）；新增 11 例 `TorrentActionsTest`。
- **2026-11-12T03:20:00+0800** — 12 个工具全量修复：补齐 `$name` / `$title` / 注解；统一 `Response::error()`；抽出 `Support/QbittorrentFormatter` 与 `Support/TorrentMapper` 承载格式化与枚举；修正 Stringable 取参（filter/sort 失效、hash 比较恒 false）、peers 端点与 flags、webseeds 大小写、files 进度口径、pieceStates 已下载判定、tracker 状态枚举、5.x 字段名与 stoppedUP 完成态；新增 23 例单元测试。
- **2026-11-15T02:10:00+0800** — `list_torrents` 新增 `name` 参数：qBittorrent 的 `?name=` 实测不生效，改为取全量后本地过滤 + 本地排序 + 本地分页（新增 `TorrentQueryRules::matchName` / `sortRows`），输出加 `name_search`；补 2 例单测（共 36 例 / 175 断言）。
- **2026-11-15T02:30:00+0800** — 新增第 17 个工具 `add_torrents`（磁力/URL/.torrent 三形态，写操作）与 `Support/TorrentFileSupport`（磁力 infohash + bencode 解析）；补 5 例单测（共 41 例 / 190 断言）；pint 34 文件全绿。
- **2026-11-25T11:00:00+0800** — `GetTorrentContentsTool` 增加 `sort` / `reverse`：`/torrents/files` 本身没有排序参数（返回顺序即种子内文件索引），所以新增 `TorrentQueryRules::FILE_SORT_FIELDS` / `sortFiles` / `validateFileSort`，先本地排序再 `limit`/`offset` 切片（先切后排等于随机取样）；同时把 `completed_file_count` 从「当前页完成数」改成全量口径（原先 `limit=3` 会把 26 个全完成文件报成完成 3 个）；输出新增 `sorting` 段；补 2 例单测（共 43 例 / 212 断言）。
- **2026-11-25T20:40:00+0800** — `GetTorrentContentsTool` 默认排序改为 `size` 降序（文件从大到小）：新增 `TorrentQueryRules::FILE_DEFAULT_SORT` / `resolveFileSort`，用 `$request->all()` 的 `array_key_exists` 区分「没传」与「显式传」——都不传走默认，只传 `sort` 时仍升序不偷偷反向，`sort=index&reverse=false` 可回原始顺序；输出 `sorting` 段加 `defaulted`；补 2 例单测（共 45 例 / 227 断言）。
