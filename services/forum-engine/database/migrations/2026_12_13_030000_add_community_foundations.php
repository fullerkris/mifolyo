<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('community_active_days')->default(0);
            $table->date('last_community_activity_on')->nullable();
        });
        // Credit demonstrable past activity once per UTC date, never infer reading from account age.
        $days = DB::table('posts')->selectRaw('author_user_id as user_id, date(created_at) as day')
            ->union(DB::table('comments')->selectRaw('author_user_id, date(created_at)'))
            ->union(DB::table('votes')->selectRaw('user_id, date(created_at)'));
        DB::query()->fromSub($days, 'days')->whereNotNull('user_id')->where('day', '<=', now('UTC')->toDateString())
            ->groupBy('user_id')->selectRaw('user_id, count(*) as total, max(day) as latest')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('users')->where('id', $row->user_id)->update([
                        'community_active_days' => min(30, $row->total),
                        'last_community_activity_on' => $row->latest,
                    ]);
                }
            }, 'user_id');

        Schema::table('communities', function (Blueprint $table) {
            $table->text('welcome')->nullable();
            $table->text('rules')->nullable();
            $table->json('resources')->nullable();
        });
        Schema::table('reports', function (Blueprint $table) {
            $table->string('placement_name', 120)->nullable();
            $table->text('review_note')->nullable();
        });
        Schema::create('community_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unique(['community_id', 'user_id']);
        });
        Schema::create('spheres', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 140)->unique();
            $table->string('name', 120)->unique();
            $table->foreignId('parent_community_id')->nullable()->constrained('communities')->restrictOnDelete();
            $table->timestamp('promoted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('community_placements', function (Blueprint $table) {
            // Reports refer to this association, never just a community or sphere.
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sphere_id')->constrained()->cascadeOnDelete();
            $table->unique(['community_id', 'sphere_id']);
            $table->index(['sphere_id', 'community_id']);
        });
        foreach (config('topics') + ['electronics' => 'Electronics', 'education' => 'Education'] as $slug => $name) {
            $id = DB::table('spheres')->insertGetId([
                'slug' => $slug, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($community = DB::table('communities')->where('slug', $slug)->value('id')) {
                DB::table('community_placements')->insert(['community_id' => $community, 'sphere_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('community_placements');
        Schema::dropIfExists('spheres');
        Schema::dropIfExists('community_invitations');
        Schema::table('reports', fn (Blueprint $table) => $table->dropColumn(['placement_name', 'review_note']));
        Schema::table('communities', fn (Blueprint $table) => $table->dropColumn(['welcome', 'rules', 'resources']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['community_active_days', 'last_community_activity_on']));
    }
};
