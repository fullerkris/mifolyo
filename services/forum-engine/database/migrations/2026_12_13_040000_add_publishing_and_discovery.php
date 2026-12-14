<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', fn (Blueprint $table) => $table->text('reading_url')->nullable());
        Schema::create('post_tags', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->string('tag', 40);
            $table->primary(['post_id', 'tag']);
            $table->index(['tag', 'post_id']);
        });
        Schema::create('tag_follows', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tag', 40);
            $table->primary(['user_id', 'tag']);
        });
        Schema::table('navigator_searches', function (Blueprint $table) {
            $table->json('domains')->nullable();
            $table->json('communities')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE INDEX posts_discovery ON posts USING gin
                ((setweight(to_tsvector('simple', title), 'A') || setweight(to_tsvector('simple', coalesce(body, '')), 'B')))
                WHERE NOT is_removed AND author_deleted_at IS NULL");
            DB::statement("CREATE INDEX comments_discovery ON comments USING gin (to_tsvector('simple', body))
                WHERE NOT is_removed AND author_deleted_at IS NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS comments_discovery');
            DB::statement('DROP INDEX IF EXISTS posts_discovery');
        }
        Schema::table('navigator_searches', fn (Blueprint $table) => $table->dropColumn(['domains', 'communities']));
        Schema::dropIfExists('tag_follows');
        Schema::dropIfExists('post_tags');
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn('reading_url'));
    }
};
