# 本项目 MCP 工具清单（qBittorrent，17 个：12 只读 + 5 写）

> 以 `php artisan mcp:start qbittorrent` 的 `tools/list` 实测为准。2026-11-12 全量核对并重写；2026-11-15 增补 `add_torrents`。

## 常用命令

`laravel/mcp v0.3.3` **只有** `mcp:start` 与 `mcp:inspector` 两个命令，不存在 `mcp:serve`。
`mcp:start` 只接收「服务器名」一个参数，没有 `--transport` 选项（传输方式由 `routes/ai.php` 的
`Mcp::local()` / `Mcp::web()` 决定）。

```bash
# stdio
echo '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | php artisan mcp:start qbittorrent

# HTTP（本机裸跑或 Docker 挂载式）
php artisan serve --host=0.0.0.0 --port=34009 --no-reload
curl -X POST -H 'Content-Type: application/json' \
     -H 'Accept: application/json, text/event-stream' \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' \
     http://<host>:34009/mcp/qbittorrent

# Inspector（不要加 --transport）
npx @modelcontextprotocol/inspector
php artisan mcp:inspector qbittorrent        # local 服务器
php artisan mcp:inspector mcp/qbittorrent    # web 服务器
```

## 12 个只读工具

| MCP 工具名 | 类 | 数据源 |
| --- | --- | --- |
| `get_server_info` | ServerInfoTool | `/app/version`、`/app/webapiVersion`、`/app/buildInfo`、`/app/preferences` |
| `get_app_preferences` | GetAppPreferencesTool | `/app/preferences` + `/sync/maindata`（`use_alt_speed_limits`） |
| `get_global_limits` | GetGlobalLimitsTool | `/transfer/info` |
| `get_main_data` | GetMainDataTool | `/transfer/info` + `/sync/maindata` |
| `list_torrents` | ListTorrentsTool | `/torrents/info` |
| `get_torrent_properties` | GetTorrentPropertiesTool | `/torrents/info?hashes=`、`/torrents/properties`、`/torrents/files` |
| `get_torrent_trackers` | GetTorrentTrackersTool | `/torrents/trackers` |
| `get_torrent_web_seeds` | GetTorrentWebSeedsTool | `/torrents/webseeds` |
| `get_torrent_contents` | GetTorrentContentsTool | `/torrents/files` |
| `get_torrent_piece_states` | GetTorrentPieceStatesTool | `/torrents/pieceStates` |
| `get_torrent_peers_data` | GetTorrentPeersDataTool | `/sync/torrentPeers` |
| `get_torrent_piece_hashes` | GetTorrentPieceHashesTool | `/torrents/pieceHashes` |

12 个只读工具带 `readOnlyHint`；除 `get_torrent_properties`（附带文件列表）外 11 个带 `idempotentHint`。

## 5 个写操作工具

| MCP 工具名 | 类 | 调用的端点 |
| --- | --- | --- |
| `add_torrents` | AddTorrentsTool | `POST /torrents/add`（磁力/URL 与 .torrent multipart 两种形态） |
| `pause_torrents` | PauseTorrentsTool | `POST /torrents/stop`（+ 前后回读） |
| `resume_torrents` | ResumeTorrentsTool | `POST /torrents/start`（+ 前后回读） |
| `delete_torrents` | DeleteTorrentsTool | `POST /torrents/delete`（confirm 门控 + 删后回读） |
| `set_file_priority` | SetFilePriorityTool | `POST /torrents/filePrio`（+ 前后核对） |

`pause_torrents` / `resume_torrents` 标 `idempotentHint`；`delete_torrents` / `set_file_priority` 标 `destructiveHint`；
`add_torrents` 两者都不标。

## 参数与输出口径

- `hash`：40 位 SHA1（十六进制），不是种子名。传不存在的 hash 会得到 `isError: true`。
- `list_torrents`：`filter`（all / downloading / seeding / completed / stopped / active / inactive /
  running / stalled / stalled_uploading / stalled_downloading / errored）、`sort`（`/torrents/info`
  的任意字段名）、`category`、`tag`、`hashes`、`reverse`、`limit`（≤1000）、`offset`、`name`。
  - `name` 是**本地关键字搜索**（大小写不敏感，空格分隔多词取「与」）：qBittorrent 的 `?name=`
    参数不生效（实测带它仍返回全量 4172 条），所以工具会先取回全量、本地过滤，再把
    `sort` / `reverse` / `limit` / `offset` 全部改到本地执行，避免被服务端提前截断漏命中。
    代价是每次多取一次全量（约 1.7 s / 49 MB JSON），命中数在输出的 `name_search.matched_count` 里。
- `add_torrents`：`urls` / `torrent_file_path` / `torrent_base64` 三选一（磁力可多个、换行分隔），
  另有 `save_path`、`category`、`tags`、`stopped`、`skip_checking`、`sequential_download`、`force_start`。
  **`/torrents/add` 成功失败都返回 HTTP 200**，正文只有 `Ok.` / `Fails.`；工具因此会先本地算出
  预期 infohash（磁力直接读 xt，.torrent 解 bencode 取 info 段 SHA1），加完再回读 `/torrents/info` 核对，
  结果在 `added_count` / `verified`。5.x 的暂停参数叫 `stopped`，旧名 `paused` 会被静默忽略（实测仍会开始下载）。
  注意 `torrent_file_path` 是按 **MCP 服务进程所在文件系统**解析的：Docker 部署时要写成容器内路径（`/var/www/html/...`）。
- `get_torrent_properties`：`include_files`（默认 true，大种子建议设 false）。
- `get_app_preferences`：`include_raw`（默认 false，为 true 时附带完整 221 个原始字段）。
- 三个分片/文件类工具支持 `limit` / `offset` 分页。
- `get_torrent_contents` 额外支持 `sort` / `reverse`：`sort` 取 `index` / `name` / `size` / `progress` /
  `priority` / `availability` / `path` / `filename` 之一，`/torrents/files` 本身**没有排序参数**（返回顺序
  就是种子内文件索引），所以排序在本地做完**再**分页（先切后排会变成随机取样）。`file_count` /
  `completed_file_count` / `total_size` / `overall_progress` 始终是全量口径，只有 `files` 受分页影响；
  排序状态在输出的 `sorting` 段（`sort` / `reverse` / `applied` / `defaulted`）。非法 `sort` 本地拦下并 `isError`。
  - **默认排序：`size` 降序（文件从大到小）**。`sort` 与 `reverse` 都不传时走默认值，输出里
    `sorting.defaulted=true`；显式传 `sort` 时为该字段升序（不偷偷反向），要降序自己传 `reverse=true`；
    `sort=index&reverse=false` 可回到种子内的原始文件顺序。
- `progress` 一律 0..1 小数，另给 `progress_percentage` 字符串。
- 速度限制的 `0` 与 `-1` 都表示「不限制」，输出「无限制」；实时速度 0 输出 `0 B/s`。
- 时间戳同时给 Unix 秒和 ISO 8601（服务端时区 UTC，形如 `2026-11-12T03:00:00+00:00`）；`-1`/`0` 输出 `null`。
- 失败一律 `Response::error()`，客户端看到 `isError: true` 和原因。

## 枚举取值（WebUI-API 5.0）

- tracker status：`0` 已禁用（DHT/PeX/LSD 等特殊项）、`1` 尚未联系、`2` 正常工作、`3` 正在更新、`4` 已联系但不可用。
- 分片状态 `pieceStates`：`0` 未下载、`1` 下载中、`2` 已下载。
- 文件优先级：`0` 不下载、`1` 普通、`6` 高、`7` 最高。

## 变更记录 (Changelog)

- **2026-11-12T03:20:00+0800** — 全量重写。删掉不存在命令 `mcp:serve` / `mcp:start --transport=http`、
  不存在的 `get_global_download_limit` / `get_global_upload_limit`，删除「暂停/校验/加 tracker/切换限速」
  等未实现写操作条目；工具名改为实测 snake_case（原 `get-torrent-xxx-tool` 回退名已修）。
- **2025-11-16** — 原版（`TorrentDetailTool` 拆分说明，已随本次重写移除）。
- **2026-11-25T20:40:00+0800** — `get_torrent_contents` 默认排序改为 `size` 降序（文件从大到小），
  用 `sorting.defaulted` 标明是否走默认；显式传 `sort` 仍为升序，`sort=index&reverse=false` 可回到原始顺序；补 2 例单测（共 45 例 / 227 断言）。
- **2026-11-25T11:00:00+0800** — `get_torrent_contents` 增加 `sort` / `reverse`（本地排序后再分页，
  实测 `/torrents/files` 无服务端排序参数）；`completed_file_count` 从「当前页完成数」修正为全量口径
  （原先 `limit=3` 会把 26 个全完成文件报成「完成 3 个」）；新增 2 例单测（共 43 例 / 212 断言）。
- **2026-11-15T02:30:00+0800** — 新增 `add_torrents`（工具总数 16 → 17）。记录实测口径：`/torrents/add`
  成功失败都 200 + `Ok.`/`Fails.`，5.x 用 `stopped` 而非 `paused`，磁力未拿到 metadata 前就出现在
  `/torrents/info`（state=metaDL）故可用 infohash 回读核对。