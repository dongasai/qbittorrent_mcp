[根目录](../../AGENTS.md) > [app](../) > **Services**

# app/Services — 领域服务层

## 模块职责

只包含一个类 [QbittorrentService.php](QbittorrentService.php)：把 `dongasai/php-qbittorrent` 客户端包装成进程级单例，统一处理「配置解析 → 登录 → 复用连接 → 给工具层回调解构」这条链路，并把异常归一化成日志。它是所有 Tool 与 qBittorrent 之间唯一的通道。

## 入口与启动

无独立入口。被工具层以静态方式取用：

```php
$qbittorrent = QbittorrentService::getInstance();
$qbittorrent->executeWithAuth(fn ($client) => /* ... */);
```

## 对外接口

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `getInstance()` | `(): self` | 懒初始化单例 |
| `reset()` | `: void` | 登出并清空单例（测试/改配置用） |
| `getClient()` | `: Client` | 首次调用时 `new Client(...)` + `login()`；失败抛 `RuntimeException` |
| `testConnection()` | `: array` | 试取 Application version；返回 `['status' => 'success'\|'error', 'message', ...]`，**内部吞异常不抛** |
| `executeWithAuth(callable)` | `: mixed` | 取客户端 → 执行闭包 → 异常时 `Log::error` 后原样抛出 |
| `getServerConfig()` | `: array` | `['base_url', 'username', 'connected']`（**不含密码**） |
| `disconnect()` | `: void` | `logout()`，失败仅 `Log::warning` |
| `__destruct()` | | 自动 `disconnect()` |

构造函数是 `private`，单例不可被外部 new。

## 关键依赖与配置

- 依赖 `PhpQbittorrent\Client`（`dongasai/php-qbittorrent dev-main`）。
- 配置读取顺序：`config('qbittorrent.url', env('QBITTORRENT_URL', 'http://localhost:8080'))`。
- ⚠️ **`config/qbittorrent.php` 不存在**，所以 `config()` 永远返回 null → 实际完全靠 `env()` 兜底；一旦 `php artisan config:cache`，`env()` 也返回 null，连接静默退化为 `http://localhost:8080`（实测已复现）。
- 环境变量：`QBITTORRENT_URL` / `QBITTORRENT_USERNAME` / `QBITTORRENT_PASSWORD`。`QBITTORRENT_TIMEOUT`、`QBITTORRENT_VERIFY_SSL` 写在 `.env` 里但**本类没有读取**（由底层 client 决定是否消费）。

## 数据模型

无 ORM 模型。持有三个私有属性：`?Client $client`、`string $baseUrl`、`string $username`、`string $password`（外加静态 `?self $instance`）。

## 测试与质量

无单测。可用 `QbittorrentService::reset()` 在测试间隔离状态。真实连通性验证：

```bash
php artisan tinker --execute='print_r(App\Services\QbittorrentService::getInstance()->testConnection());'
```

## 常见问题 (FAQ)

- **`getClient()` 抛 `RuntimeException` 而不是 `AuthenticationException`**：`login()` 返回 false 时统一抛 `RuntimeException('无法连接到 qBittorrent 服务器...')`，工具层拿不到具体原因。
- **单例在常驻进程里会带着过期连接**：`octane` / 长驻 worker 场景需要 `reset()`，当前 stdio 与 `artisan serve` 每次请求进程独立，不构成问题。
- **`getServerConfig()['connected']` 只反映「本地是否已有 client 对象」**，不代表连接仍然有效。

## 相关文件清单

| 文件 | 说明 |
| --- | --- |
| [QbittorrentService.php](QbittorrentService.php) | 单例服务（175 行） |
| [Mcp/Tools/](Mcp/Tools/AGENTS.md) | 全部消费者 |

## 变更记录 (Changelog)

- **2026-11-11T11:16:09+0800** — 首次创建。
