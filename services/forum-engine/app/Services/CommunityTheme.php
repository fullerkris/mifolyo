<?php

namespace App\Services;

use App\Models\Community;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CommunityTheme
{
    public const PRESETS = [
        'forum' => ['clay', 'sans', 'orbits', 'tabs', 'cards', [['about', 'resources'], ['feature'], ['events', 'tags', 'spheres', 'related']]],
        'magazine' => ['ocean', 'serif', 'wash', 'line', 'grid', [[], ['feature'], ['about', 'tags', 'events', 'resources', 'spheres', 'related']]],
        'gallery' => ['plum', 'sans', 'plain', 'line', 'grid', [['about', 'resources', 'spheres', 'events'], ['feature'], []]],
        'journal' => ['moss', 'serif', 'paper', 'line', 'cards', [[], ['feature'], ['about', 'resources', 'spheres', 'tags', 'events']]],
        'bulletin' => ['clay', 'mono', 'paper', 'tabs', 'compact', [['events', 'tags', 'resources'], ['feature'], ['about', 'spheres', 'related']]],
        'showcase' => ['ocean', 'sans', 'wash', 'pills', 'grid', [[], ['feature', 'events'], ['about', 'resources', 'spheres', 'tags']]],
    ];

    public static function preset(string $name): array
    {
        return array_combine(['palette', 'font', 'background', 'navigation', 'posts', 'layout'], self::PRESETS[$name])
            + ['preset' => $name, 'mark' => null, 'html' => null, 'css' => null];
    }

    public static function design(array $fields): array
    {
        $design = Validator::make($fields, [
            'preset' => ['required', 'string', Rule::in(array_keys(self::PRESETS))],
            'palette' => ['required', 'in:clay,ocean,moss,plum'],
            'font' => ['required', 'in:sans,serif,mono'],
            'background' => ['required', 'in:plain,orbits,paper,wash'],
            'navigation' => ['required', 'in:tabs,line,pills'],
            'posts' => ['required', 'in:cards,compact,grid'],
            'mark' => ['nullable', 'string', 'max:3', 'regex:/\A[\pL\pN]{1,3}\z/u'],
            'layout' => ['required', 'array', 'list', 'size:3'],
            'layout.*' => ['present', 'array', 'list', 'max:7'],
            'layout.*.*' => ['required', 'string', 'distinct:strict', 'in:about,resources,spheres,events,tags,related,feature'],
            'html' => ['nullable', 'string', 'max:5000'],
            'css' => ['nullable', 'string', 'max:3000'],
        ])->validate() + ['mark' => null, 'html' => null, 'css' => null];
        if (array_diff(['about', 'resources', 'spheres'], array_merge(...$design['layout']))) {
            throw ValidationException::withMessages(['layout' => 'Keep the core sections available.']);
        }
        ThemePanel::compile($design['html'], $design['css']);

        return $design;
    }

    public static function render(array $design): array
    {
        return Arr::except($design, ['html', 'css']) + ['panel' => ThemePanel::compile($design['html'], $design['css'])];
    }

    public static function stored(string $json): ?array
    {
        try {
            return self::design((array) json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        } catch (ValidationException|\JsonException) {
            return null;
        }
    }

    public static function published(Community $board): ?array
    {
        $json = DB::table('community_themes')->where('community_id', $board->id)->where('published', true)
            ->orderByDesc('revision')->value('design');
        $design = $json !== null ? self::stored($json) : null;

        return $design ? self::render($design) : null;
    }
}
