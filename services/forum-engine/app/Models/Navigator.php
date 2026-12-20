<?php

namespace App\Models;

use App\Support\SourceUrlNormalizationException;
use App\Support\SourceUrlNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Navigator extends Model
{
    public static function named(User $owner, string $name, ?self $existing = null): self
    {
        $name = Str::squish($name);
        $key = hash('sha256', mb_strtolower($name));
        $sameName = self::query()->where('user_id', $owner->id)->where('name_key', $key);
        if ($existing) {
            $sameName->whereKeyNot($existing->id);
        }
        if ($name === '' || $sameName->exists()) {
            throw ValidationException::withMessages(['name' => 'Choose a distinct Navigator name.']);
        }
        $workspace = $existing ?? new self;
        $workspace->user_id = $owner->id;
        $workspace->name = $name;
        $workspace->name_key = $key;
        $workspace->save();

        return $workspace;
    }

    protected function casts(): array
    {
        return ['dashboard' => 'array', 'watch_participation' => 'boolean', 'dashboard_revision' => 'integer'];
    }

    public function calendarEntries(): HasMany
    {
        return $this->hasMany(CalendarEntry::class);
    }

    public function watches(): HasMany
    {
        return $this->hasMany(UrlWatch::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(NavigatorSource::class);
    }

    public function searches(): HasMany
    {
        return $this->hasMany(NavigatorSearch::class);
    }

    public function discussions(): HasMany
    {
        return $this->hasMany(NavigatorDiscussion::class);
    }

    /** Link indexed pages and discussions to the same filtered library, even across result pages. */
    public function relatedSources(array $filters, array $urls, int $perPage): array
    {
        $hashes = array_map(static function (?string $url) {
            if ($url === null) {
                return null;
            }
            try {
                return SourceUrlNormalizer::normalizeV1($url)['source_url_hash'];
            } catch (SourceUrlNormalizationException) {
                return null;
            }
        }, $urls);
        $wanted = array_filter($hashes);
        if (! $wanted) {
            return $hashes;
        }

        // Rank before restricting to the requested URLs. Only return references, never note text.
        $ranked = $this->sources()->matching($filters)->select(['id', 'source_url_hash'])
            ->selectRaw('row_number() over (order by updated_at desc, id desc) as position')->toBase();
        $saved = DB::query()->fromSub($ranked, 'saved')->whereIn('source_url_hash', $wanted)
            ->get()->keyBy('source_url_hash');

        return array_map(static function ($hash) use ($saved, $perPage) {
            $source = $saved->get($hash);

            return $source ? ['id' => $source->id, 'page' => intdiv($source->position - 1, $perPage) + 1] : null;
        }, $hashes);
    }

    public function discussionBookmarks(): array
    {
        $bookmarks = $this->discussions()->latest('id')->get(['id', 'post_id']);
        $titles = NavigatorDiscussion::readablePosts($this->user_id)
            ->whereKey($bookmarks->pluck('post_id'))->pluck('title', 'id');

        return $bookmarks->map(fn ($bookmark) => [
            'id' => $bookmark->id,
            'navigator_id' => $this->id,
            'post_id' => $titles->has($bookmark->post_id) ? $bookmark->post_id : null,
            'title' => $titles->get($bookmark->post_id),
        ])->all();
    }
}
