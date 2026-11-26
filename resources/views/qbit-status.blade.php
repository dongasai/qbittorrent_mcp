@php
    /** @var array $data */
    $ok = $data['ok'] ?? false;
    $server = $data['server'] ?? [];
    $app = $data['app'] ?? null;
    $transfer = $data['transfer'] ?? null;
    $stats = $data['stats'] ?? null;
    $torrents = $data['torrents'] ?? [];
    $error = $data['error'] ?? null;
@endphp
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>qBittorrent 状态 · {{ config('app.name', 'qbittorrent_mcp') }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px;
            font-family: -apple-system, "Segoe UI", "Helvetica Neue", "PingFang SC", "Microsoft YaHei", sans-serif;
            font-size: 14px;
            line-height: 1.5;
            color: #1f2328;
            background: #f6f8fa;
        }
        .wrap { max-width: 1200px; margin: 0 auto; }
        header { display: flex; flex-wrap: wrap; align-items: baseline; gap: 12px; margin-bottom: 20px; }
        h1 { font-size: 20px; margin: 0; font-weight: 600; }
        .badge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 3px 10px; border-radius: 999px;
            font-size: 12px; font-weight: 600;
        }
        .badge::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
        .badge.ok { color: #1a7f37; background: #dafbe1; }
        .badge.fail { color: #cf222e; background: #ffebe9; }
        .muted { color: #656d76; font-size: 12px; }
        .banner {
            padding: 12px 16px; border-radius: 6px; margin-bottom: 20px;
            border: 1px solid #ffcecb; background: #ffebe9; color: #a40e26;
            word-break: break-all;
        }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 20px; }
        .card {
            background: #fff; border: 1px solid #d0d7de; border-radius: 8px; padding: 16px;
        }
        .card h2 { font-size: 13px; margin: 0 0 12px; color: #656d76; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
        .kv { display: grid; grid-template-columns: auto 1fr; gap: 6px 16px; font-variant-numeric: tabular-nums; }
        .kv dt { color: #656d76; white-space: nowrap; }
        .kv dd { margin: 0; text-align: right; font-weight: 500; word-break: break-all; }
        .stat-list { display: grid; gap: 8px; }
        .stat-row { display: flex; justify-content: space-between; align-items: center; }
        .stat-value { font-size: 18px; font-weight: 600; font-variant-numeric: tabular-nums; }
        table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #d0d7de; border-radius: 8px; overflow: hidden; }
        thead th {
            text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em;
            color: #656d76; font-weight: 600; padding: 10px 12px; background: #f6f8fa;
            border-bottom: 1px solid #d0d7de; white-space: nowrap;
        }
        tbody td { padding: 10px 12px; border-bottom: 1px solid #eaeef2; vertical-align: top; }
        tbody tr:last-child td { border-bottom: 0; }
        .name { max-width: 420px; word-break: break-all; }
        .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .state { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; color: #fff; white-space: nowrap; }
        .bar { height: 6px; background: #eaeef2; border-radius: 999px; overflow: hidden; min-width: 80px; }
        .bar > i { display: block; height: 100%; background: #1f6feb; }
        .empty { padding: 32px; text-align: center; color: #656d76; background: #fff; border: 1px dashed #d0d7de; border-radius: 8px; }
        footer { margin-top: 20px; color: #656d76; font-size: 12px; }
        code { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; background: #f6f8fa; padding: 1px 5px; border-radius: 4px; }
    </style>
</head>
<body>
<div class="wrap">
    <header>
        <h1>qBittorrent 状态</h1>
        @if ($ok)
            <span class="badge ok">已连接</span>
        @else
            <span class="badge fail">未连接</span>
        @endif
        <span class="muted">只读 — 不提供任何写操作</span>
        <span class="muted">采集时间 {{ $data['fetched_at'] ?? '' }}</span>
    </header>

    @if (! $ok)
        <div class="banner">
            <strong>无法连接 qBittorrent：</strong>{{ $error }}
            <div style="margin-top:6px">
                目标地址 <code>{{ $server['base_url'] ?? '未知' }}</code>，账号 <code>{{ $server['username'] ?? '未知' }}</code>。
                请检查 <code>.env</code> 的 <code>QBITTORRENT_URL</code> 以及该地址的网络连通性。
            </div>
        </div>
    @endif

    <div class="grid">
        <div class="card">
            <h2>版本</h2>
            <dl class="kv">
                <dt>连接地址</dt><dd>{{ $server['base_url'] ?? '—' }}</dd>
                <dt>应用版本</dt><dd>{{ $app['version'] ?? '—' }}</dd>
                <dt>Web API</dt><dd>{{ $app['api_version'] ?? '—' }}</dd>
                <dt>Qt</dt><dd>{{ $app['build']['qt'] ?? '—' }}</dd>
                <dt>libtorrent</dt><dd>{{ $app['build']['libtorrent'] ?? '—' }}</dd>
                <dt>Boost</dt><dd>{{ $app['build']['boost'] ?? '—' }}</dd>
                <dt>OpenSSL</dt><dd>{{ $app['build']['openssl'] ?? '—' }}</dd>
                <dt>位数</dt><dd>{{ isset($app['build']['bitness']) && $app['build']['bitness'] ? $app['build']['bitness'] . ' bit' : '—' }}</dd>
            </dl>
        </div>

        <div class="card">
            <h2>实时传输</h2>
            <div class="stat-list">
                <div class="stat-row"><span class="muted">下载</span><span class="stat-value">{{ $transfer['download_speed_human'] ?? '—' }}/s</span></div>
                <div class="stat-row"><span class="muted">上传</span><span class="stat-value">{{ $transfer['upload_speed_human'] ?? '—' }}/s</span></div>
                <div class="stat-row"><span class="muted">下载限制</span><span>{{ $transfer['download_limit_human'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">上传限制</span><span>{{ $transfer['upload_limit_human'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">网络状态</span><span>{{ $transfer['connection_status'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">DHT 节点</span><span class="num">{{ $transfer['dht_nodes'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">分享率</span><span class="num">{{ isset($transfer['ratio']) ? number_format($transfer['ratio'], 2) : '—' }}</span></div>
            </div>
        </div>

        <div class="card">
            <h2>累计流量</h2>
            <div class="stat-list">
                <div class="stat-row"><span class="muted">累计下载</span><span class="stat-value">{{ $transfer['total_downloaded_human'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">累计上传</span><span class="stat-value">{{ $transfer['total_uploaded_human'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">种子总数</span><span class="stat-value">{{ $stats['total_count'] ?? '—' }}</span></div>
                <div class="stat-row"><span class="muted">种子总大小</span><span>{{ isset($stats['total_size']) ? number_format($stats['total_size'] / 1073741824, 2) . ' GB' : '—' }}</span></div>
            </div>
        </div>

        <div class="card">
            <h2>种子分布</h2>
            <dl class="kv">
                <dt>活动中</dt><dd>{{ $stats['active_count'] ?? '—' }}</dd>
                <dt>下载中</dt><dd>{{ $stats['downloading_count'] ?? '—' }}</dd>
                <dt>做种中</dt><dd>{{ $stats['uploading_count'] ?? '—' }}</dd>
                <dt>已完成</dt><dd>{{ $stats['completed_count'] ?? '—' }}</dd>
                <dt>已暂停</dt><dd>{{ $stats['paused_count'] ?? '—' }}</dd>
                <dt>停滞</dt><dd>{{ $stats['stalled_count'] ?? '—' }}</dd>
                <dt>出错</dt><dd>{{ $stats['errored_count'] ?? '—' }}</dd>
            </dl>
        </div>
    </div>

    <h2 style="font-size:14px;margin:0 0 10px;font-weight:600">种子列表（按进度排序，最多 30 条）</h2>

    @if (empty($torrents))
        <div class="empty">
            @if ($ok)
                当前没有种子
            @else
                未连接，无法读取种子列表
            @endif
        </div>
    @else
        <table>
            <thead>
            <tr>
                <th>名称</th>
                <th>状态</th>
                <th>进度</th>
                <th>大小</th>
                <th>下载</th>
                <th>上传</th>
                <th>分享率</th>
                <th>种子/用户</th>
                <th>分类</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($torrents as $t)
                <tr>
                    <td class="name">{{ $t['name'] }}</td>
                    <td><span class="state" style="background: {{ $t['state_color'] }}">{{ $t['state_label'] }}</span></td>
                    <td>
                        <div class="num">{{ $t['progress'] }}</div>
                        <div class="bar"><i style="width: {{ min(100, max(0, $t['progress_raw'] * 100)) }}%"></i></div>
                    </td>
                    <td class="num">{{ $t['size'] }}</td>
                    <td class="num">{{ $t['download_speed'] }}</td>
                    <td class="num">{{ $t['upload_speed'] }}</td>
                    <td class="num">{{ $t['ratio'] }}</td>
                    <td class="num">{{ $t['seeds'] }} / {{ $t['leechs'] }}</td>
                    <td>{{ $t['category'] ?: '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <footer>
        只读状态页 · 数据来自 qBittorrent WebAPI v2（app/version、app/webapiVersion、app/buildInfo、transfer/info、torrents/info）
        · 机器可读版本：<a href="{{ route('qbit.status.json') }}">/status.json</a>
        · MCP 端点：<code>POST /mcp/qbittorrent</code>
    </footer>
</div>
</body>
</html>
