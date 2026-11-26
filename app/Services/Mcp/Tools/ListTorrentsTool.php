<?php

namespace App\Services\Mcp\Tools;

use App\Services\Mcp\Tools\Support\TorrentMapper;
use App\Services\Mcp\Tools\Support\TorrentQueryRules;
use App\Services\QbittorrentService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * qBittorrent 种子列表工具
 *
 * 支持按状态过滤、排序、分类/标签/哈希过滤与分页。
 *
 * filter 取值以 WebUI-API 5.0 为准：
 * all / downloading / seeding / completed / stopped / active / inactive /
 * running / stalled / stalled_uploading / stalled_downloading / errored
 *
 * sort 可用 /torrents/info 响应里的任意字段名，如 name、size、progress、
 * dlspeed、added_on、ratio。
 */
#[IsReadOnly]
#[IsIdempotent]
class ListTorrentsTool extends Tool
{
    /**
     * The tool's description.
     */
    protected string $description = '获取 qBittorrent 中的种子列表，支持状态过滤、排序、分类/标签/哈希过滤和分页';

    /**
     * The tool's name.
     */
    protected string $name = 'list_torrents';

    /**
     * The tool's title.
     */
    protected string $title = 'List Torrents';

    /**
     * Get the tool's input schema.
     *
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'filter' => $schema->string('状态过滤器')
                ->description('状态过滤器，可选：all, downloading, seeding, completed, stopped, active, inactive, running, stalled, stalled_uploading, stalled_downloading, errored；默认 all'),
            'category' => $schema->string('分类名称')
                ->description('按分类名称过滤种子；传空字符串表示「无分类」，不传表示「不限制」'),
            'tag' => $schema->string('标签名称')
                ->description('按标签名称过滤种子；传空字符串表示「无标签」，不传表示「不限制」'),
            'sort' => $schema->string('排序字段')
                ->description('排序字段，可用 /torrents/info 响应里的任意字段，如 name, size, progress, dlspeed, added_on, ratio'),
            'reverse' => $schema->boolean('是否反向排序')
                ->description('设置是否为反向排序，默认 false'),
            'limit' => $schema->integer('限制数量')
                ->description('限制返回数量，最大 1000')
                ->max(1000)
                ->min(1),
            'offset' => $schema->integer('偏移量')
                ->description('分页偏移量'),
            'hashes' => $schema->string('按哈希过滤')
                ->description('按哈希过滤，多个用 | 分隔'),
            'name' => $schema->string('按名称搜索')
                ->description('按种子名做关键字搜索（大小写不敏感；空格分隔多个关键字取「与」）。注意 qBittorrent 的 ?name= 参数不生效，这里是拿到全量后在本地筛，因此会先取回全部种子再分页'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        // Request::string() 返回 Illuminate\Support\Stringable。直接塞进查询参数
        // 会被 http_build_query 静默丢弃（filter/sort/category/tag 全部不生效，
        // 实测只剩 reverse/limit/offset），所以这里统一转成原生 string。
        $arguments = $request->all();

        $filter = trim((string) $request->string('filter', 'all'));
        $sort = trim((string) $request->string('sort'));
        $hashes = trim((string) $request->string('hashes'));
        $keyword = trim((string) $request->string('name'));
        $reverse = $request->boolean('reverse');
        $limit = $request->integer('limit');
        $offset = $request->integer('offset');

        // category/tag 的空字符串有语义（「无分类」/「无标签」），只有调用方
        // 压根没传这两个 key 时才省略。
        $category = array_key_exists('category', $arguments) ? (string) $request->string('category') : null;
        $tag = array_key_exists('tag', $arguments) ? (string) $request->string('tag') : null;

        // 非法 filter 会被 qBittorrent 静默忽略并返回全部 4000+ 条，
        // 调用方会误以为过滤生效；非法 sort 则返回 400 + 非 JSON 文案。
        // 两者都在本地先拦，给出明确可选值。
        $filterError = $filter === '' ? null : TorrentQueryRules::validateFilter($filter);
        $sortError = $sort === '' ? null : TorrentQueryRules::validateSort($sort);

        if ($filterError !== null) {
            return Response::error('列出种子失败: '.$filterError);
        }

        if ($sortError !== null) {
            return Response::error('列出种子失败: '.$sortError);
        }

        try {
            $qbittorrent = QbittorrentService::getInstance();

            $torrentsData = $qbittorrent->executeWithAuth(function ($client) use ($qbittorrent, $filter, $category, $tag, $sort, $hashes, $keyword, $reverse, $limit, $offset) {
                $params = [];

                // 名字搜索是本地的：qBittorrent 的 `?name=` 参数不生效（实测带上
                // 它仍返回全部 4172 条），所以必须先取回全量、再自己筛再分页。
                // 因此关键字模式下 limit/offset/sort/reverse 都不能下推服务端，
                // 否则会先被服务端截断，导致命中被漏掉。
                $localNameMode = $keyword !== '';

                if ($filter !== '' && $filter !== 'all') {
                    $params['filter'] = $filter;
                }
                if ($category !== null) {
                    $params['category'] = $category;
                }
                if ($tag !== null) {
                    $params['tag'] = $tag;
                }
                if (! $localNameMode && $sort !== '') {
                    $params['sort'] = $sort;
                }
                if ($hashes !== '') {
                    $params['hashes'] = $hashes;
                }
                if (! $localNameMode && $reverse) {
                    $params['reverse'] = 'true';
                }
                if (! $localNameMode && $limit > 0 && $limit <= 1000) {
                    $params['limit'] = $limit;
                }
                if (! $localNameMode && $offset > 0) {
                    $params['offset'] = $offset;
                }

                $response = $client->torrents()->get('/info', $params);

                if (! $response->isSuccess()) {
                    throw new \Exception('无法获取种子列表: '.implode(', ', $response->getErrors()));
                }

                $torrents = json_decode($response->getRawResponse(), true);

                if (! is_array($torrents)) {
                    throw new \Exception('种子列表响应不是有效 JSON');
                }

                $matchedCount = count($torrents);

                if ($localNameMode) {
                    $torrents = array_values(array_filter(
                        $torrents,
                        static fn (array $torrent): bool => TorrentQueryRules::matchName((string) ($torrent['name'] ?? ''), $keyword)
                    ));

                    $matchedCount = count($torrents);

                    $torrents = TorrentQueryRules::sortRows($torrents, $sort, $reverse);

                    // 分页也放本地：命中集可能很小，服务端分页参数已丢弃。
                    $offsetApplied = max(0, $offset);
                    $limitApplied = ($limit > 0 && $limit <= 1000) ? $limit : null;

                    if ($offsetApplied > 0 || $limitApplied !== null) {
                        $torrents = array_slice($torrents, $offsetApplied, $limitApplied);
                    }
                }

                $result = array_map(
                    static fn (array $torrent): array => TorrentMapper::row($torrent),
                    $torrents
                );

                return [
                    'torrents' => $result,
                    'total_count' => count($result),
                    'filters_applied' => [
                        'filter' => $filter === '' ? 'all' : $filter,
                        'category' => $category,
                        'tag' => $tag,
                        'sort' => $sort === '' ? null : $sort,
                        'reverse' => $reverse,
                        'limit' => $limit > 0 ? $limit : null,
                        'offset' => $offset,
                        'hashes' => $hashes === '' ? null : $hashes,
                        'name' => $keyword === '' ? null : $keyword,
                    ],
                    'name_search' => $keyword === '' ? null : [
                        'keyword' => $keyword,
                        'matched_count' => $matchedCount,
                        'local' => true,
                        'note' => 'qBittorrent 的 ?name= 不生效，已取回全量后本地过滤',
                    ],
                    'connection_info' => [
                        'server_url' => $qbittorrent->getServerConfig()['base_url'] ?? 'unknown',
                        'username' => $qbittorrent->getServerConfig()['username'] ?? 'unknown',
                        'connected' => $qbittorrent->getServerConfig()['connected'] ?? false,
                    ],
                ];
            });

            return Response::text(json_encode($torrentsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (\Exception $e) {
            Log::error('列出种子失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return Response::error('列出种子失败: '.$e->getMessage());
        }
    }
}
