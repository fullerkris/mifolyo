<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

final class Bibliography
{
    public const STYLES = ['apa' => 'APA', 'mla' => 'MLA', 'chicago' => 'Chicago'];

    public const FIELDS = [
        'title' => 'Citation title', 'authors' => 'Authors', 'publisher' => 'Website or publisher',
        'published' => 'Publication date', 'doi' => 'DOI', 'isbn' => 'ISBN', 'accessed' => 'Date accessed',
    ];

    public static function check(mixed $reference): void
    {
        abort_unless(is_array($reference) && is_string($reference['title'] ?? null)
            && SourceUrl::http($reference['source_url'] ?? null)
            && parse_url($reference['source_url'], PHP_URL_USER) === null
            && ! array_diff_key($reference, self::FIELDS + ['source_url' => '']), 503);
        foreach ($reference as $value) {
            abort_if($value !== null && (! is_string($value) || preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $value)), 503);
        }
        abort_if(Validator::make($reference, [
            'published' => ['nullable', 'date_format:Y,Y-m-d'], 'accessed' => ['nullable', 'date_format:Y-m-d'],
        ])->fails(), 503);
    }

    private static function authors(array $reference): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $reference['authors'] ?? '')), 'strlen'));
    }

    private static function date(?string $date, string $style): string
    {
        if (! $date || strlen($date) === 4) {
            return $date ?? 'n.d.';
        }

        return date(match ($style) {
            'apa' => 'Y, F j', 'mla' => 'j M. Y', 'chicago' => 'F j, Y',
        }, strtotime($date));
    }

    public static function line(array $ref, string $style): string
    {
        $people = self::authors($ref);
        $names = [];
        foreach ($people as $i => $name) {
            $parts = array_map('trim', explode(',', $name, 2));
            if (isset($parts[1]) && $parts[1] !== '') {
                if ($style === 'apa') {
                    $initials = array_map(fn ($s) => mb_substr($s, 0, 1).'.', preg_split('/\s+/u', $parts[1]));
                    $name = $parts[0].', '.implode(' ', $initials);
                } elseif ($i > 0) {
                    $name = $parts[1].' '.$parts[0];
                }
            }
            $names[] = $name;
        }
        if ($style === 'mla' && count($names) > 2) {
            $author = $names[0].', et al.';
        } elseif (count($names) > 1) {
            $last = array_pop($names);
            $author = implode(', ', $names).($style === 'apa' ? ', & ' : (count($names) === 1 ? ' and ' : ', and ')).$last;
        } else {
            $author = $names[0] ?? '';
        }
        $author = $author === '' ? '' : rtrim($author, '.').'. ';
        $title = rtrim($ref['title'], '.');
        $date = self::date($ref['published'] ?? null, $style);
        $site = $ref['publisher'] ?? '';
        $link = isset($ref['doi']) ? 'https://doi.org/'.$ref['doi'] : $ref['source_url'];
        $access = isset($ref['accessed']) ? self::date($ref['accessed'], $style === 'apa' ? 'chicago' : $style) : null;
        $text = match ($style) {
            'apa' => ($author ? "$author($date). $title." : "$title. ($date).").($site ? " $site." : '')
                .($access ? " Retrieved $access, from" : '')." $link",
            'mla' => $author."“$title.” ".($site ? "$site, " : '')."$date, $link.".($access ? " Accessed $access." : ''),
            'chicago' => $author."“$title.” ".($site ? "$site. " : '')."$date. ".($access ? "Accessed $access. " : '')."$link.",
        };

        return $text.(isset($ref['isbn']) ? ' ISBN '.$ref['isbn'] : '');
    }

    public static function export(array $references, string $format, string $style): string
    {
        $records = [];
        foreach ($references as $i => $ref) {
            $records[] = match ($format) {
                'bib' => self::bibtex($ref, $i + 1),
                'ris' => self::ris($ref),
                'md' => '- '.self::markdown($ref, $style),
                'txt' => self::line($ref, $style),
            };
        }

        return ($format === 'md' ? "# References\n\n" : '').implode("\n\n", $records)."\n";
    }

    private static function markdown(array $ref, string $style): string
    {
        // Keep Obsidian embeds, wiki links and raw HTML out of user-entered metadata.
        $text = preg_replace('/([\\\\`*_{}\\[\\]()#+.!|~<>$^=&-])/u', '\\\\$1', self::line($ref, $style));
        $url = strtr($ref['source_url'], ['<' => '%3C', '>' => '%3E', '&' => '&amp;']);

        return $text.' [Original source](<'.$url.'>)';
    }

    private static function bibtex(array $ref, int $number): string
    {
        $fields = [
            'title' => $ref['title'], 'author' => implode(' and ', self::authors($ref)),
            'publisher' => $ref['publisher'] ?? '', 'year' => substr($ref['published'] ?? '', 0, 4),
            'date' => $ref['published'] ?? '', 'doi' => $ref['doi'] ?? '', 'isbn' => $ref['isbn'] ?? '',
            'url' => $ref['source_url'], 'urldate' => $ref['accessed'] ?? '',
        ];
        $lines = [];
        foreach (array_filter($fields, 'strlen') as $key => $value) {
            $escaped = strtr($value, [
                '\\' => '\\textbackslash{}', '{' => '\\{', '}' => '\\}', '#' => '\\#', '$' => '\\$',
                '%' => '\\%', '&' => '\\&', '_' => '\\_', '~' => '\\textasciitilde{}', '^' => '\\textasciicircum{}',
            ]);
            $lines[] = '  '.$key.' = {'.$escaped.'}';
        }

        return "@misc{mifolyo$number,\n".implode(",\n", $lines)."\n}";
    }

    private static function ris(array $ref): string
    {
        $lines = ['TY  - ELEC', 'TI  - '.$ref['title']];
        foreach (self::authors($ref) as $author) {
            $lines[] = 'AU  - '.$author;
        }
        foreach (['publisher' => 'PB', 'published' => 'DA', 'accessed' => 'Y2', 'isbn' => 'SN', 'doi' => 'DO', 'source_url' => 'UR'] as $field => $tag) {
            if (isset($ref[$field])) {
                $lines[] = $tag.'  - '.(in_array($tag, ['DA', 'Y2'], true) ? str_replace('-', '/', $ref[$field]) : $ref[$field]);
            }
        }

        return implode("\n", $lines)."\nER  -";
    }
}
