<?php

use App\Models\Sphere;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('spheres:promote {slug}', function (string $slug) {
    $promoted = Sphere::where('slug', $slug)->whereNotNull('parent_community_id')
        ->whereNull('promoted_at')->update(['promoted_at' => now()]);
    if (! $promoted) {
        $this->error('No unpromoted sub-sphere with that slug.');

        return 1;
    }
    $this->info("Promoted {$slug} in place.");
})->purpose('Make a reviewed sub-sphere available to other communities, preserving its parent and links');
