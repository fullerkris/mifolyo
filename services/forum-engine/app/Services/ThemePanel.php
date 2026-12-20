<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/** Compile a small, closed HTML/CSS vocabulary. No author markup or selectors go to the board renderer. */
final class ThemePanel
{
    private const TAGS = 'section|div|h2|h3|p|span|strong|em|ul|ol|li|small';

    private const CLASS_NAME = '[a-z][a-z0-9-]{0,35}';

    public static function compile(?string $html, ?string $css): array
    {
        $rules = self::styles($css ?? '');
        if ($html === null || $html === '') {
            return [];
        }
        $stack = [];
        $tokens = [];
        $parts = preg_split('/(<[^<>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts as $part) {
            if (count($tokens) >= 160) {
                self::invalid('html');
            }
            $inList = in_array(end($stack), ['ul', 'ol'], true);
            if (preg_match('~\A<('.self::TAGS.')(?: class="('.self::CLASS_NAME.')")?>\z~', $part, $matches)) {
                $tag = $matches[1];
                if (count($stack) >= 8 || $inList !== ($tag === 'li')
                    || (in_array(end($stack), ['p', 'span', 'h2', 'h3', 'em', 'strong', 'small'], true)
                    && ! in_array($tag, ['span', 'strong', 'em', 'small'], true))) {
                    self::invalid('html');
                }
                $stack[] = $tag;
                $styles = ($rules['.'.($matches[2] ?? '')] ?? []) + ($rules[$tag] ?? []);
                $tokens[] = compact('tag', 'styles');
            } elseif (preg_match('~\A</('.self::TAGS.')>\z~', $part, $matches)) {
                if (array_pop($stack) !== $matches[1]) {
                    self::invalid('html');
                }
                $tokens[] = ['end' => $matches[1]];
            } else {
                if (($inList && trim($part) !== '') || str_contains($part, '<') || preg_match('/[{}]/', preg_replace('/\{\{(?:name|members|description|welcome)\}\}/', '', $part))) {
                    self::invalid('html');
                }
                $tokens[] = ['text' => html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
        }
        if ($stack) {
            self::invalid('html');
        }

        return $tokens;
    }

    private static function styles(string $css): array
    {
        $rules = [];
        $css = trim($css);
        while ($css !== '') {
            if (! preg_match('~\A('.self::TAGS.'|\.'.self::CLASS_NAME.')\s*\{([^{}]+)\}~', $css, $matches)) {
                self::invalid('css');
            }
            $css = trim(substr($css, strlen($matches[0])));
            $selector = $matches[1];
            foreach (explode(';', trim($matches[2], " \t\n\r;")) as $declaration) {
                [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
                $pattern = match ($property) {
                    'color', 'background-color', 'border-color' => '#[0-9a-fA-F]{6}',
                    'text-align' => 'left|right|center|start|end',
                    'font-size' => '(?:1[4-9]|[23]\d|4[0-2])px',
                    'font-weight' => '[4-8]00|bold|normal',
                    'font-style' => 'italic|normal',
                    'font-family' => 'serif|sans-serif|monospace|system-ui',
                    'padding', 'margin-top', 'border-radius' => '(?:[0-9]|[12]\d|3[0-2])px',
                    'border-width' => '[1-5]px',
                    'border-style' => 'solid|dashed|dotted',
                    default => null,
                };
                if (! $pattern || ! preg_match('~\A(?:'.$pattern.')\z~', $value)) {
                    self::invalid('css');
                }
                $rules[$selector][$property] = $value;
            }
        }
        // Keep author colors legible even when the visitor switches light/dark modes.
        foreach ($rules as &$rule) {
            if (isset($rule['color']) || isset($rule['background-color'])) {
                $rule += ['color' => '#161616', 'background-color' => '#ffffff'];
                $a = self::luminance($rule['color']);
                $b = self::luminance($rule['background-color']);
                if ((max($a, $b) + 0.05) / (min($a, $b) + 0.05) < 4.5) {
                    self::invalid('css');
                }
            }
        }

        return $rules;
    }

    private static function luminance(string $color): float
    {
        $channels = array_map(function ($hex) {
            $channel = hexdec($hex) / 255;

            return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;
    }

    private static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => 'Check the supported panel elements, colors and declarations.']);
    }
}
