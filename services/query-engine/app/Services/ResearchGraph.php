<?php

namespace App\Services;

use App\Support\SourceUrl;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Exception\Exception as MongoException;

class ResearchGraph
{
    public const KINDS = [
        'source' => 'Source', 'note' => 'Note', 'passage' => 'Highlight', 'question' => 'Question',
        'commentary' => 'Interpretation', 'discussion' => 'Discussion',
    ];

    public const RELATIONS = [
        'related' => 'is related to', 'supports' => 'supports', 'contradicts' => 'contradicts',
        'quotes' => 'quotes', 'answers' => 'answers',
    ];

    public static function present(array $data, ?string $focus): array
    {
        $nodes = $data['nodes'] ?? null;
        $links = $data['links'] ?? null;
        abort_unless(is_array($nodes) && is_array($links) && array_is_list($links), 503);
        $urls = [];
        foreach ($nodes as $key => &$node) {
            $parts = explode(':', $key, 2);
            abort_unless(isset(self::KINDS[$parts[0]]) && preg_match('/^[1-9]\d*$/D', $parts[1] ?? '')
                && is_string($node['label'] ?? null), 503);
            $node['kind'] = self::KINDS[$parts[0]];
            if ($parts[0] === 'discussion') {
                abort_unless(is_int($node['post_id'] ?? null), 503);
            } else {
                abort_unless(is_int($node['source_id'] ?? null) && is_int($node['page'] ?? null)
                    && isset($nodes['source:'.$node['source_id']]), 503);
                if ($parts[0] === 'source') {
                    abort_unless(SourceUrl::http($node['url'] ?? null) && $parts[1] === (string) $node['source_id'], 503);
                    $urls[explode('#', $node['url'], 2)[0]] = $key;
                }
            }
        }
        unset($node);
        foreach ($links as $edge) {
            abort_unless(is_int($edge['id'] ?? null) && is_string($edge['origin'] ?? null) && is_string($edge['target'] ?? null)
                && isset($nodes[$edge['origin']], $nodes[$edge['target']]) && is_string($edge['reason'] ?? '')
                && is_string($edge['relation'] ?? null) && isset(self::RELATIONS[$edge['relation']]), 503);
        }
        $indexAvailable = true;
        if (count($urls) > 1) {
            try {
                $links = array_merge($links, self::indexedLinks($urls));
            } catch (MongoException|QueryException) {
                $indexAvailable = false;
            }
        }
        $focus = isset($nodes[$focus]) ? $focus : ($links[0]['origin'] ?? array_key_first($nodes));

        return compact('nodes', 'links', 'focus', 'indexAvailable');
    }

    private static function indexedLinks(array $urls): array
    {
        $edges = [];
        foreach (array_chunk(array_keys($urls), 100) as $chunk) {
            $pages = DB::connection('mongodb')->table('outlinks')->whereIn('_id', $chunk)->get(['_id', 'links']);
            foreach ($pages as $page) {
                $origin = $urls[$page->id] ?? null;
                if ($origin === null || ! is_iterable($page->links ?? null)) {
                    continue;
                }
                foreach ($page->links as $url) {
                    $target = is_string($url) ? ($urls[explode('#', $url, 2)[0]] ?? null) : null;
                    if ($target && $target !== $origin) {
                        $edges["$origin/$target"] = compact('origin', 'target') + ['relation' => 'indexed'];
                    }
                }
            }
        }

        return array_values($edges);
    }
}
