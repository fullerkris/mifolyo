<?php

namespace Database\Seeders;

use App\Models\Community;
use App\Models\Sphere;
use Illuminate\Database\Seeder;

class TopicCommunitySeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('topics') as $slug => $name) {
            $community = Community::query()->firstOrCreate(['slug' => $slug], [
                'name' => $name,
                'description' => 'Source-linked discussions about '.strtolower($name).'.',
                'is_private' => false,
                'is_nsfw' => false,
            ]);
            if ($community->wasRecentlyCreated) {
                $community->placements()->create(['sphere_id' => Sphere::where('slug', $slug)->firstOrFail()->id]);
            }
        }
    }
}
