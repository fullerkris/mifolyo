<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class BoardTheme
{
    public const PRESETS = ['forum', 'magazine', 'gallery', 'journal', 'bulletin', 'showcase'];

    public const OPTIONS = [
        'palette' => ['clay' => 'Clay', 'ocean' => 'Ocean', 'moss' => 'Moss', 'plum' => 'Plum'],
        'font' => ['sans' => 'Modern sans', 'serif' => 'Editorial serif', 'mono' => 'Monospace'],
        'background' => ['orbits' => 'Orbits', 'paper' => 'Graph paper', 'plain' => 'Plain', 'wash' => 'Color wash'],
        'navigation' => ['tabs' => 'Tabs', 'pills' => 'Pills', 'line' => 'Underline'],
        'posts' => ['cards' => 'Cards', 'compact' => 'Compact', 'grid' => 'Gallery grid'],
    ];

    public const WIDGETS = [
        'about' => 'About & rules', 'resources' => 'Resources', 'spheres' => 'Sub-spheres',
        'events' => 'Upcoming events', 'tags' => 'Popular tags', 'related' => 'Related communities', 'feature' => 'Custom panel',
    ];

    public const REQUIRED = ['about', 'resources', 'spheres'];

    public const DEFAULT = [
        'preset' => 'forum', 'palette' => 'clay', 'font' => 'sans', 'background' => 'orbits', 'navigation' => 'tabs', 'posts' => 'cards',
        'layout' => [['about', 'resources'], [], ['events', 'tags', 'spheres', 'related']], 'mark' => null, 'panel' => [],
    ];

    public static function rules(): array
    {
        $rules = ['preset' => ['required', 'string', Rule::in(self::PRESETS)], 'mark' => ['nullable', 'string', 'regex:/\A[\pL\pN]{1,3}\z/u']];
        foreach (self::OPTIONS as $key => $values) {
            $rules[$key] = ['required', 'string', Rule::in(array_keys($values))];
        }

        return $rules;
    }

    public static function valid(mixed $theme): bool
    {
        if (! is_array($theme) || Validator::make($theme, self::rules() + [
            'layout' => ['required', 'array', 'list', 'size:3'],
            'layout.*' => ['present', 'array', 'list', 'max:7'],
            'layout.*.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(self::WIDGETS))],
            'panel' => ['present', 'array', 'list', 'max:160'],
        ])->fails() || array_diff(self::REQUIRED, array_merge(...$theme['layout']))) {
            return false;
        }
        $tags = ['section', 'div', 'h2', 'h3', 'p', 'span', 'strong', 'em', 'ul', 'ol', 'li', 'small'];
        $stack = [];
        foreach ($theme['panel'] as $part) {
            $parent = end($stack);
            $inList = in_array($parent, ['ul', 'ol'], true);
            if (is_string($part['text'] ?? null)) {
                if ($inList && trim($part['text']) !== '') {
                    return false;
                }

                continue;
            }
            if (isset($part['end'])) {
                if (array_pop($stack) !== $part['end']) {
                    return false;
                }

                continue;
            }
            if (! in_array($part['tag'] ?? null, $tags, true) || ! is_array($part['styles'] ?? null) || count($stack) >= 8
                || $inList !== ($part['tag'] === 'li')
                || (in_array($parent, ['p', 'span', 'h2', 'h3', 'em', 'strong', 'small'], true)
                    && ! in_array($part['tag'], ['span', 'strong', 'em', 'small'], true))) {
                return false;
            }
            $stack[] = $part['tag'];
            foreach ($part['styles'] as $key => $value) {
                if (! is_string($value) || ! self::validStyle($key, $value)) {
                    return false;
                }
            }
        }

        return ! $stack;
    }

    private static function validStyle(string $property, string $value): bool
    {
        return match ($property) {
            'color', 'background-color', 'border-color' => (bool) preg_match('/\A#[0-9a-fA-F]{6}\z/', $value),
            'text-align' => in_array($value, ['left', 'right', 'center', 'start', 'end'], true),
            'font-size' => (bool) preg_match('/\A(?:1[4-9]|[23]\d|4[0-2])px\z/', $value),
            'font-style' => in_array($value, ['italic', 'normal'], true),
            'font-weight' => in_array($value, ['400', '500', '600', '700', '800', 'bold', 'normal'], true),
            'font-family' => in_array($value, ['serif', 'sans-serif', 'monospace', 'system-ui'], true),
            'padding', 'margin-top', 'border-radius' => (bool) preg_match('/\A(?:[0-9]|[12]\d|3[0-2])px\z/', $value),
            'border-width' => (bool) preg_match('/\A[1-5]px\z/', $value),
            'border-style' => in_array($value, ['solid', 'dashed', 'dotted'], true),
            default => false,
        };
    }

    public static function forBoard(mixed $theme, array $board): array
    {
        $theme = self::valid($theme) ? $theme : self::DEFAULT;
        $theme['layout'] = array_map(fn ($widgets) => array_filter($widgets, fn ($key) => match ($key) {
            'feature' => ! empty($theme['panel']), 'tags' => ! empty($board['popular_tags']),
            'related' => ! empty($board['related']), 'events' => empty($board['is_nsfw']),
            default => true,
        }), $theme['layout']);

        return $theme;
    }
}
