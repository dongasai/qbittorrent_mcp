<?php

namespace App\Mcp\Servers;

use Laravel\Mcp\Server;

class qBittorrentServer extends Server
{
    /**
     * 上游 laravel/mcp v0.3.3 只声明了 2025-06-18 / 2025-03-26 / 2024-11-05。
     *
     * 新版 MCP 客户端 SDK（@modelcontextprotocol/client v2.x）在 legacy 握手时
     * 首选它自己的 LATEST_PROTOCOL_VERSION = 2025-11-25，一次不成就直接报
     * "Unsupported protocol version" 并放弃，不会回退到 2025-06-18。
     * 2025-11-25 相对 2025-06-18 只是新增 tasks/experimental 等可选能力，
     * 传输与 initialize / tools 语义完全一致，所以这里把它加进白名单。
     */
    protected array $supportedProtocolVersion = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    /**
     * 工具数已达 16，超过 laravel/mcp 默认的每页 15 个。
     * 不抬高默认分页长度时，不主动翻页的客户端会看不到最后一个工具（set_file_priority）。
     */
    public int $defaultPaginationLength = 50;

    /**
     * The MCP server's name.
     */
    protected string $name = 'qBittorrentMcp';

    /**
     * The MCP server's version.
     */
    protected string $version = '0.0.1';

    /**
     * The MCP server's instructions for the LLM.
     */
    protected string $instructions = <<<'MARKDOWN'
        # qBittorrent MCP 服务器

        这是一个用于查询与管理 qBittorrent 下载任务的 MCP 服务器（WebAPI v2 / qBittorrent 5.x）。

        默认全部是只读查询工具；另有 4 个**受控写操作**工具（暂停 / 恢复 / 删除 / 文件优先级），
        它们不带 readOnlyHint，删除类还带 destructiveHint 并要求显式 confirm。

        ## 通用约定

        - 只读查询工具带 readOnlyHint；写操作工具（pause_torrents / resume_torrents /
          delete_torrents / set_file_priority）没有 readOnlyHint，其中 delete_torrents 还带
          destructiveHint，必须显式 `confirm=true` 才会执行。
        - `/torrents/stop|start|delete` 对**不存在的 hash 也返回 200**，所以这些工具都会回读
          状态核对，请以结果里的 stopped / running / deleted / applied 字段为准，不要只看 HTTP 码。
        - stop 与 start 是异步落地的（实测 start ≈0.3–2 s、stop ≈0.5–3.5 s 才改状态），
          工具内部会轮询到 `all_settled=true` 或超时后如返回 `all_settled=false`。
        - `hash` 参数是 40 位 SHA1（十六进制），不是种子名；可用 `list_torrents` 先取。
        - 时间戳字段同时给出原始 Unix 秒值和 ISO 8601 时间（形如 2026-11-12T03:00:00+00:00），
          服务端时区为 UTC；`-1` / `0` 一律表示「未知」并输出 null。
        - 速度限制的 `0` 与 `-1` 都表示「不限制」，输出为「无限制」。
        - `progress` 一律是 0..1 小数，`progress_percentage` 是对应的百分比字符串。

        ## 可用工具

        ### get_server_info
        应用版本、WebAPI 版本、构建信息（Qt / libtorrent / Boost / OpenSSL）与默认保存路径。

        ### get_app_preferences
        应用偏好设置，按 downloads / connections / speed_limits / bittorrent / ui /
        connection / advanced 分组，只挑常用字段；`include_raw=true` 时额外附带完整原始映射。

        ### get_global_limits
        全局上传/下载速度限制：原始字节值、格式化值、限制档位（无限制 / 低速 / 中速 / 高速）。

        ### get_main_data
        全局传输统计：实时速度、会话与累计流量、剩余磁盘空间、DHT 节点数、
        全局 peer 连接数、连接状态、备用限速开关。

        ### list_torrents
        种子列表。filter 取值：all / downloading / seeding / completed / stopped / active /
        inactive / running / stalled / stalled_uploading / stalled_downloading / errored
        （非法值会被本地拦截——qBittorrent 本身会静默忽略非法 filter 并返回全量）。
        sort 支持 28 个实测字段：name / size / total_size / progress / dlspeed / upspeed /
        added_on / completion_on / last_activity / time_active / seeding_time / ratio /
        num_seeds / num_complete / num_leechs / num_incomplete / eta / state / category /
        tags / save_path / priority / availability / popularity / trackers_count /
        downloaded / uploaded / amount_left（非法字段同样本地拦截，qBittorrent 会返回 400）。
        另支持 category / tag / hashes 过滤与 reverse / limit / offset 分页。

        ### get_torrent_properties
        单个种子的详细属性：基本信息、网络、存储、时间、分片统计，并默认附带文件列表
        （`include_files=false` 可关闭，大种子建议关闭）。

        ### get_torrent_trackers
        Tracker 列表（含 DHT/PeX/LSD 特殊项），带状态码与中文描述、层级、
        种子/peer/leech 数，以及按状态聚合的 status_counts 和真实 tracker 计数。

        ### get_torrent_web_seeds
        Web Seed URL 列表与数量（多数种子没有 Web Seed，返回空数组属正常）。

        ### get_torrent_contents
        文件列表与整体进度汇总（文件 progress 是 0..1 小数，overall_progress 按字节加权）。
        `file_count` / `completed_file_count` / `total_size` / `overall_progress` 始终是全量口径，
        分页只影响 `files` 数组。**默认按 size 降序（文件从大到小）**，`sorting.defaulted=true` 表示用的是默认值；
        `sort` 可选 index/name/size/progress/priority/availability/path/filename（显式传 sort 时为升序，
        要降序再传 `reverse=true`；`sort=index&reverse=false` 回到种子内原始文件顺序）。
        排序在本地做完再分页（`/torrents/files` 本身不支持排序）。

        ### get_torrent_piece_states
        分片状态数组：0 未下载 / 1 下载中 / 2 已下载，附三种状态的计数与占比。

        ### get_torrent_peers_data
        来自 Sync API 的 peer 列表：地址、客户端、连接类型、国家、进度、实时速率，
        flags 为 qBittorrent 的字母串（如 "D U H X P"）并带官方中文图例。

        ### get_torrent_piece_hashes
        分片 SHA1 哈希数组，用于完整性校验，支持分页。

        ## 写操作工具（会改变下载状态，非只读）

        ### add_torrents
        添加下载任务。入参三选一：`urls`（磁力/http(s) 种子地址，多个换行分隔）、
        `torrent_file_path`（.torrent 绝对路径，按服务进程文件系统解析）、`torrent_base64`。
        可选 save_path / category / tags / stopped / skip_checking /
        sequential_download / force_start。
        `/torrents/add` 成功失败**都返回 HTTP 200**，正文只有 `Ok.` / `Fails.`，
        所以工具会先本地算出预期 infohash（磁力读 xt，.torrent 取 info 段 SHA1），
        加完回读 `/torrents/info` 核对，结果在 `added_count` / `verified`。

        ### pause_torrents
        暂停（停止）种子。`hashes` 支持单个、多个以 `|` 分隔、或 `all`。
        返回每项的 state_before / state_after / stopped，并给出 stopped_count 与 all_settled。

        ### resume_torrents
        恢复（开始）种子，参数与返回结构同 pause_torrents（看 running 字段）。

        ### delete_torrents
        删除种子。**必须显式 `confirm=true`**，否则拒绝执行且不产生任何变更。
        `delete_files=true` 时会连同已下载数据一起删除，这还需要再显式传
        `confirm_delete_files=true`；两项缺一即拒绝。
        返回每项的 found_before / still_exists / deleted，以及 deleted_count。

        ### set_file_priority
        单个种子内的文件增删（选择性下载）：`file_indexes` 是
        get_torrent_contents 返回的 index，`priority` ∈ {0,1,6,7}
        （0=不下载 → 减少文件；1/6/7 → 重新纳入下载）。
        返回每项 priority_before / priority_after / applied。

        ## 错误处理

        失败一律以 `isError: true` 返回并附带原因（连不上 qBittorrent、hash 格式非法、
        非法 filter/sort、confirm 缺失、端点返回非 200 等），不会伪装成成功文本。
        写操作特有的错误语义：
        - `delete_torrents` 缺 confirm → 拒绝且零变更
        - `set_file_priority` priority 非 0/1/6/7 → 本地拦截；文件 id 不存在 → qBittorrent 409「文件 ID 无效」

        排查顺序：
        1. qBittorrent 服务是否运行（curl 直连 /api/v2/app/version）
        2. `.env` 里的 QBITTORRENT_URL / USERNAME / PASSWORD / TIMEOUT 是否正确
        3. `php artisan mcp:start qbittorrent` 手发 tools/call 复现

        MARKDOWN;

    /**
     * The tools registered with this MCP server.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        \App\Services\Mcp\Tools\ServerInfoTool::class,
        \App\Services\Mcp\Tools\GetAppPreferencesTool::class,
        \App\Services\Mcp\Tools\GetGlobalLimitsTool::class,
        \App\Services\Mcp\Tools\GetMainDataTool::class,
        \App\Services\Mcp\Tools\GetTorrentPeersDataTool::class,
        \App\Services\Mcp\Tools\ListTorrentsTool::class,
        \App\Services\Mcp\Tools\GetTorrentPropertiesTool::class,
        \App\Services\Mcp\Tools\GetTorrentTrackersTool::class,
        \App\Services\Mcp\Tools\GetTorrentWebSeedsTool::class,
        \App\Services\Mcp\Tools\GetTorrentContentsTool::class,
        \App\Services\Mcp\Tools\GetTorrentPieceStatesTool::class,
        \App\Services\Mcp\Tools\GetTorrentPieceHashesTool::class,
        \App\Services\Mcp\Tools\AddTorrentsTool::class,
        \App\Services\Mcp\Tools\PauseTorrentsTool::class,
        \App\Services\Mcp\Tools\ResumeTorrentsTool::class,
        \App\Services\Mcp\Tools\DeleteTorrentsTool::class,
        \App\Services\Mcp\Tools\SetFilePriorityTool::class,
    ];

    /**
     * The resources registered with this MCP server.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Resource>>
     */
    protected array $resources = [
        //
    ];

    /**
     * The prompts registered with this MCP server.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Prompt>>
     */
    protected array $prompts = [
        //
    ];
}
