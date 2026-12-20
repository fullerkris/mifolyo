<?php

namespace App\Services;

use App\Models\Navigator;
use App\Models\NavigatorSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResearchMap
{
    private const PARTS = ['passage', 'commentary', 'question'];

    public static function nodes(Navigator $workspace): array
    {
        $nodes = [];
        $sources = $workspace->sources()->with('annotations')->orderByDesc('updated_at')->orderByDesc('id')
            ->get(['id', 'title', 'source_url', 'note']);
        foreach ($sources as $index => $source) {
            $context = ['source_id' => $source->id, 'page' => intdiv($index, 12) + 1];
            $nodes["source:$source->id"] = $context + ['label' => $source->title, 'url' => $source->source_url];
            if ($source->note !== null) {
                $nodes["note:$source->id"] = $context + ['label' => Str::limit($source->note, 160)];
            }
            foreach ($source->annotations as $entry) {
                foreach (self::PARTS as $part) {
                    if ($entry->$part !== null) {
                        $nodes["$part:$entry->id"] = $context + [
                            'label' => Str::limit($entry->$part, 160),
                            'resolved' => $part === 'question' && $entry->resolved,
                        ];
                    }
                }
            }
        }
        foreach ($workspace->discussionBookmarks() as $bookmark) {
            if ($bookmark['post_id'] !== null) {
                $nodes['discussion:'.$bookmark['id']] = ['post_id' => $bookmark['post_id'], 'label' => $bookmark['title']];
            }
        }

        return $nodes;
    }

    public static function read(Navigator $workspace): array
    {
        $nodes = self::nodes($workspace);
        // Even a user-supplied explanation could disclose an inaccessible discussion.
        $links = DB::table('research_links')->where('navigator_id', $workspace->id)->orderBy('id')
            ->get(['id', 'origin', 'target', 'relation', 'reason'])
            ->filter(fn ($link) => isset($nodes[$link->origin], $nodes[$link->target]))->values();

        return compact('nodes', 'links');
    }

    public static function forget(int $navigator, array $keys): void
    {
        if ($keys) {
            DB::table('research_links')->where('navigator_id', $navigator)
                ->where(fn ($q) => $q->whereIn('origin', $keys)->orWhereIn('target', $keys))->delete();
        }
    }

    public static function forgetAnnotation(int $navigator, int $entry, array $fields): void
    {
        $keys = [];
        foreach (self::PARTS as $part) {
            if (! isset($fields[$part])) {
                $keys[] = "$part:$entry";
            }
        }
        self::forget($navigator, $keys);
    }

    public static function forgetSource(NavigatorSource $source): void
    {
        self::forget($source->navigator_id, ["source:$source->id", "note:$source->id"]);
        foreach ($source->annotations()->pluck('id')->chunk(100) as $ids) {
            $keys = [];
            foreach ($ids as $id) {
                foreach (self::PARTS as $part) {
                    $keys[] = "$part:$id";
                }
            }
            self::forget($source->navigator_id, $keys);
        }
    }
}
