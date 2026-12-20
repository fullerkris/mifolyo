<?php

namespace App\Services;

use App\Models\Navigator;
use App\Models\NavigatorSource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ResearchReferences
{
    public const FIELDS = ['title', 'authors', 'publisher', 'published', 'doi', 'isbn', 'accessed'];

    private const DOI = '10\.\d{4,9}/[-._;()/:a-z0-9]+';

    public static function review(array $input): array
    {
        $line = ['nullable', 'string', 'not_regex:/[\p{Cc}\x{2028}\x{2029}]/u'];
        $data = Validator::make($input, [
            'title' => ['required', 'max:300', ...$line],
            'authors' => ['max:500', ...$line],
            'publisher' => ['max:200', ...$line],
            'published' => ['nullable', 'string', 'date_format:Y,Y-m-d'],
            'accessed' => ['nullable', 'string', 'date_format:Y-m-d'],
            'doi' => ['nullable', 'string', 'max:255', 'regex:~\A(?:(?:https?://(?:dx\.)?doi\.org/)|doi:\s*)?'.self::DOI.'\z~i'],
            'isbn' => ['nullable', 'string', 'max:24', 'regex:/\A[0-9Xx -]+\z/'],
        ])->validate();
        if (isset($data['doi'])) {
            $data['doi'] = preg_replace('~\A(?:https?://(?:dx\.)?doi\.org/|doi:\s*)~i', '', $data['doi']);
        }
        if (isset($data['isbn'])) {
            $data['isbn'] = self::isbn($data['isbn']) ?? throw ValidationException::withMessages(['isbn' => 'Check the ISBN and its check digit.']);
        }

        return $data;
    }

    private static function isbn(string $input): ?string
    {
        $value = strtoupper(str_replace(['-', ' '], '', $input));
        if (! preg_match('/\A(?:\d{9}[\dX]|97[89]\d{10})\z/', $value)) {
            return null;
        }
        $short = strlen($value) === 10;
        $sum = 0;
        foreach (str_split($value) as $i => $digit) {
            $sum += ($digit === 'X' ? 10 : (int) $digit) * ($short ? 10 - $i : ($i % 2 ? 3 : 1));
        }

        return $sum % ($short ? 11 : 10) === 0 ? $value : null;
    }

    private static function suggestions(NavigatorSource $item): array
    {
        $text = $item->title.' '.rawurldecode($item->source_url);
        // Older private titles can span lines. Only the suggestion is single-line;
        // the saved title stays intact and is never itself a reviewed reference.
        $hints = ['title' => preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $item->title)];
        if (preg_match('~\b'.self::DOI.'~i', $text, $match)) {
            $hints['doi'] = rtrim($match[0], '.;');
        }
        if (preg_match('/\b(?:97[89][ -]?)?(?:\d[ -]?){9}[\dX]\b/i', $text, $match)) {
            $hints['isbn'] = self::isbn($match[0]);
        }

        return $hints;
    }

    /** Only these values can cross a library boundary. A saved title can itself be private. */
    public static function snapshot(NavigatorSource $source): array
    {
        abort_unless($source->citation, 422, 'Review each citation first.');

        return ['source_url' => $source->source_url] + Arr::only($source->citation, self::FIELDS);
    }

    public static function catalog(Navigator $workspace, array $input): array
    {
        $filters = Validator::make($input, [
            'collection' => ['nullable', 'string', 'max:80'],
            'sources' => ['sometimes', 'array', 'list', 'min:1', 'max:500'],
            'sources.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])->validate();
        $sources = $workspace->sources()
            ->when(isset($filters['collection']), fn ($q) => $q->where('collection', $filters['collection']))
            ->when(isset($filters['sources']), fn ($q) => $q->whereKey($filters['sources']))
            ->orderBy('title')->orderBy('id')->get(['id', 'revision', 'title', 'collection', 'source_url', 'citation']);
        abort_if(isset($filters['sources']) && count($filters['sources']) !== $sources->count(), 404);

        return $sources->map(fn ($source) => $source->only('id', 'revision', 'collection') + [
            'reviewed' => $source->citation !== null,
            'reference' => $source->citation ? self::snapshot($source) : ['source_url' => $source->source_url] + self::suggestions($source),
        ])->all();
    }
}
