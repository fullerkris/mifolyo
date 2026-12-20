<?php

namespace App\Support;

class PostTags
{
    public const PATTERN = '/\A[\pL\pN][\pL\pM\pN_-]{0,39}\z/u';

    public static function parse(?string $tags): array
    {
        return array_map(fn ($tag) => mb_strtolower(preg_replace('/^#/', '', $tag)),
            preg_split('/[\s,]+/u', $tags ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    public static function valid(mixed $tags): bool
    {
        return is_array($tags) && array_is_list($tags) && count($tags) <= 8
            && ! array_filter($tags, fn ($tag) => ! is_string($tag) || ! preg_match(self::PATTERN, $tag));
    }

    public static function rules(): array
    {
        return ['bail', 'nullable', 'string', 'max:400', function ($attribute, $value, $fail) {
            if (! mb_check_encoding($value, 'UTF-8') || ! self::valid(self::parse($value))) {
                $fail('Choose up to eight tags of 1–40 letters, numbers, hyphens or underscores. Start each with a letter or number.');
            }
        }];
    }
}
