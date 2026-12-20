<?php

namespace App\Models;

use App\Support\SourceUrlNormalizer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

#[Fillable(['source_url', 'source_url_hash', 'origin'])]
class UrlWatch extends Model
{
    public $timestamps = false;

    /** Writers hold the reader lock. Only an explicit choice can undo an unwatch. */
    public static function set(Navigator $navigator, string $url, string $origin): void
    {
        $identity = SourceUrlNormalizer::normalizeV1($url);
        $key = ['source_url_hash' => $identity['source_url_hash']];
        $fields = ['source_url' => $identity['source_url'], 'origin' => $origin];
        if ($origin === 'participation') {
            $navigator->watches()->firstOrCreate($key, $fields);

            return;
        }
        $navigator->watches()->updateOrCreate($key, $fields);
    }

    public function stop(): void
    {
        // Retain only the identity hash so enabling participation later cannot undo a stop.
        $this->update(['origin' => 'muted', 'source_url' => '']);
        DB::table('inbox_targets')->where('url_watch_id', $this->id)->delete();
    }

    public static function participated(int $actor, Post $post): void
    {
        if ($post->content_type !== 'link' || ! $post->source_url || $post->is_nsfw || $post->community->is_nsfw
            || $post->source_url_canonicalization_version !== SourceUrlNormalizer::CANONICALIZATION_VERSION) {
            return;
        }
        foreach (Navigator::where('user_id', $actor)->where('watch_participation', true)->get() as $navigator) {
            self::set($navigator, $post->source_url, 'participation');
        }
    }
}
