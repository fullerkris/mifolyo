<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

final class WidgetLayout
{
    public static function fromForm(array $input, array $widgets): array
    {
        $keys = ['required', 'array:'.implode(',', $widgets), 'size:'.count($widgets)];
        $fields = Validator::make($input, [
            'column' => $keys, 'column.*' => ['required', 'in:0,1,2,hidden'],
            'position' => $keys, 'position.*' => ['required', 'integer', 'min:1', 'max:'.count($widgets)],
        ])->validate();
        $layout = [[], [], []];
        asort($fields['position'], SORT_NUMERIC);
        foreach ($fields['position'] as $widget => $position) {
            $column = $fields['column'][$widget];
            if ($column !== 'hidden') {
                $layout[$column][] = $widget;
            }
        }

        return $layout;
    }
}
