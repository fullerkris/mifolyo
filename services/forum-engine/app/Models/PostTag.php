<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PostTag extends Model
{
    public const PATTERN = '/\A#?[\pL\pN][\pL\pM\pN_-]{0,39}\z/u';

    public const RULES = [
        'tags' => ['sometimes', 'array', 'list', 'max:8'],
        'tags.*' => ['required', 'string', 'regex:'.self::PATTERN],
    ];

    public static function normalize(string $tag): string
    {
        $name = mb_strtolower(ltrim($tag, '#'));
        if (mb_strlen($name) > 40) {
            throw ValidationException::withMessages(['tags' => 'Tags must be at most 40 characters.']);
        }

        return $name;
    }

    /** Call inside the post write transaction. A change to tags alone is an author revision. */
    public static function replace(Post $post, array $input): bool
    {
        $tags = array_unique(array_map(self::normalize(...), $input));
        sort($tags, SORT_STRING);
        $current = $post->tagLinks()->pluck('tag')->all();
        sort($current, SORT_STRING);
        if ($current === $tags) {
            return false;
        }
        $post->tagLinks()->delete();
        if ($tags) {
            static::insert(array_map(fn ($tag) => ['post_id' => $post->id, 'tag' => $tag], $tags));
        }
        $post->unsetRelation('tagLinks');

        return true;
    }
}
