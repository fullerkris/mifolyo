<?php

namespace Database\Seeders;

use App\Models\Community;
use Illuminate\Database\Seeder;

class TopicCommunitySeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('topics') as $slug => $name) {
            Community::query()->firstOrCreate(['slug' => $slug], [
                'name' => $name,
                'description' => 'Source-linked discussions about '.strtolower($name).'.',
                'is_private' => false,
                'is_nsfw' => false,
            ]);
        }
    }
}
