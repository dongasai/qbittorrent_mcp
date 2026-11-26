[根目录](../AGENTS.md) > **docs**

# docs — 参考文档

## 模块职责

两份 Markdown，都是「参考资料」而非项目规范：

- [laravelmcp.md](laravelmcp.md) — 1359 行，`laravel/mcp` 官方文档的中文/英文混合抄录版（Introduction / Installation / Creating Servers / Tools / Prompts / Resources / Authentication / Authorization / Testing Servers）。
- [mcp.md](mcp.md) — 本项目的工具清单（2026-11-12 全量重写，2026-11-15 增补 add_torrents，与实测一致）。

## 入口与启动

无。纯静态文档，不被代码加载（`config/mcp.php` 里没有任何指向 docs 的路径）。

## 对外接口

无接口。作为按需引用的资料使用（可用 `@docs/laravelmcp.md` import 语法引入，不必内联进根 AGENTS.md）。

## 关键依赖与配置

- `laravelmcp.md` 的权威来源是上游包，版本对应 `laravel/mcp v0.3.3`。上游有新版本时需重新抄录，不要手改零散段落。
- `mcp.md` 无外部依赖。

## 数据模型

无。

## 测试与质量

无测试。**正确性靠人工对照**：`mcp.md` 已于 2026-11-12 重写，历史错误见下方 FAQ 留存。

## 常见问题 (FAQ)

以下是 `mcp.md` **重写前**的错误陈述（保留作为教训，现已全部修正）：

| mcp.md 里的说法 | 实际 |
| --- | --- |
| `php artisan mcp:serve --transport=stdio` | 命令不存在；`php artisan list \| grep mcp` 只有 `mcp:inspector` / `mcp:start` |
| `php artisan mcp:start --transport=http` | `mcp:start` 只接收 `handle` 一个参数，无 `--transport` |
| 工具 `get_global_download_limit` / `get_global_upload_limit` | 实际只有一个 `get_global_limits`（`GetGlobalLimitsTool`） |
| 工具列表里的「暂停种子 / 重新校验 / Add trackers / 切换备选速度限制」等 | 2026-11-12 起 pause / resume / delete / set_file_priority 已实现，2026-11-15 又加了 add_torrents；仍缺 recheck / add trackers / 限速切换 |

另外 `mcp.md` 原列了 12 个只读工具，但名字是类名而非 MCP 工具名；后 5 个实际是 `get-torrent-xxx-tool` 回退名（已于 2026-11-12 补齐 `$name` 后统一为 snake_case）。

- **不要照 `mcp.md` 的命令执行**，会被 `Command "mcp:serve" is not defined` 打断。
- **`laravelmcp.md` 里的示例用 `WeatherServer`，不要直接抄成本仓库类名**；本仓库服务器类是 `qBittorrentServer`（小写 q 开头）。
- 本仓库**不是纯只读**：12 只读 + 5 写（add / pause / resume / delete / set_file_priority），别再按「只读 MCP」描述。

## 相关文件清单

| 文件 | 行数 | 说明 |
| --- | --- | --- |
| [laravelmcp.md](laravelmcp.md) | 1359 | 上游 `laravel/mcp` 手册抄录 |
| [mcp.md](mcp.md) | 97 | 本项目工具清单（2026-11-15 增补 add_torrents） |

## 变更记录 (Changelog)

- **2026-11-12T03:25:00+0800** — `mcp.md` 全量重写为实测口径：命令只留 `mcp:start` / `mcp:inspector`；工具名改 snake_case；补参数口径与枚举取值；删掉未实现的写操作条目。
- **2026-11-11T11:16:09+0800** — 首次创建；记录 `mcp.md` 的过期项。
- **2026-11-15T02:30:00+0800** — `mcp.md` 增补 `add_torrents`（17 个工具）并记录 `/torrents/add` 实测口径；FAQ 里「只读 MCP」的旧描述已修正。
