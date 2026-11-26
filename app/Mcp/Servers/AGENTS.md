[根目录](../../../AGENTS.md) > [app](../../) > [Mcp](../) > **Servers**

# app/Mcp/Servers — MCP 服务器

## 模块职责

定义唯一一个 MCP 服务器类 `qBittorrentServer`，它是整个 MCP 层的注册中心：服务器名/版本、给客户端的 instructions（Markdown）、以及 `$tools` / `$resources` / `$prompts` 三个注册数组。本模块不写业务逻辑，只做声明。

## 入口与启动

`qBittorrentServer` 由 [routes/ai.php](../../../routes/ai.php) 注册两次，对应两种传输：

- `Mcp::web('/mcp/qbittorrent', qBittorrentServer::class)` → HTTP（POST）
- `Mcp::local('qbittorrent', qBittorrentServer::class)` → `php artisan mcp:start qbittorrent`（stdio）

## 对外接口

- 服务器标识：`protected string $name = 'qBittorrentMcp'`，`protected string $version = '0.0.1'`（[qBittorrentServer.php](qBittorrentServer.php) L11-19）。
- `protected string $instructions`：一段较长 Markdown，逐个介绍 12 个工具；`initialize` 阶段原样返回给客户端。
- `protected array $tools`：12 个类名，顺序即为 `tools/list` 的返回顺序。
- `$resources` / `$prompts`：均为空数组。

## 关键依赖与配置

- 父类 `Laravel\Mcp\Server`（`laravel/mcp v0.3.3`）。
- **不读** [config/mcp.php](../../../config/mcp.php) 的任何配置项；服务器名/版本在这里是硬编码，无视 `MCP_SERVER_NAME` / `MCP_SERVER_VERSION`。

## 数据模型

无。服务器类不持有状态。

## 测试与质量

目前无任何测试覆盖本文件。若要用框架能力验证注册结果：

```bash
php artisan mcp:start qbittorrent <<< '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## 常见问题 (FAQ)

- **instructions 里写的工具名和实际不一致。** instructions 用 `### get_torrent_trackers` / `get_torrent_web_seeds` / `get_torrent_contents` / `get_torrent_piece_states` / `get_torrent_piece_hashes`，实际 `tools/list` 返回的是 `get-torrent-trackers-tool` 等回退名——因为这 5 个类没声明 `protected string $name`。详见 [Tools 模块](../../Services/Mcp/Tools/AGENTS.md)。
- **改 instructions 需要重启客户端**：instructions 只在 `initialize` 返回一次，已连上的会话不会刷新。
- **`$name` 与 `$version` 只影响展示**，不影响路由和传输。

## 相关文件清单

| 文件 | 说明 |
| --- | --- |
| [qBittorrentServer.php](qBittorrentServer.php) | 唯一服务器类（175 行） |

## 变更记录 (Changelog)

- **2026-11-11T11:16:09+0800** — 首次创建。
