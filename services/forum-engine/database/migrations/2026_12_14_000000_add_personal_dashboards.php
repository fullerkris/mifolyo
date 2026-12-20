<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('navigators', function (Blueprint $table) {
            $table->json('dashboard')->nullable();
            $table->unsignedInteger('dashboard_revision')->default(1);
            $table->boolean('watch_participation')->default(false);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_replies')->default(false);
        });
        Schema::create('community_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('details')->nullable();
            $table->string('location', 240);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['community_id', 'starts_at']);
        });
        Schema::create('calendar_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            // A selection references either a whole calendar or one event, never a copy.
            $table->foreignId('community_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('community_event_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('alerts')->default(false);
            $table->unique(['navigator_id', 'community_id']);
            $table->unique(['navigator_id', 'community_event_id']);
            $table->index('community_id');
            $table->index('community_event_id');
        });
        Schema::create('url_watches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->char('source_url_hash', 64)->index();
            $table->text('source_url');
            $table->string('origin', 16);
            $table->unique(['navigator_id', 'source_url_hash']);
        });
        Schema::create('inbox_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('occurrence', 80);
            $table->string('kind', 24);
            $table->foreignId('post_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('community_event_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->timestamp('read_at')->nullable();
            $table->unique(['user_id', 'occurrence']);
            $table->index(['user_id', 'id']);
        });
        Schema::create('inbox_targets', function (Blueprint $table) {
            $table->foreignId('inbox_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->foreignId('url_watch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_entry_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unique(['inbox_item_id', 'url_watch_id']);
            $table->unique(['inbox_item_id', 'calendar_entry_id']);
            $table->index('navigator_id');
        });
    }

    public function down(): void
    {
        foreach (['inbox_targets', 'inbox_items', 'url_watches', 'calendar_entries', 'community_events'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notify_replies'));
        Schema::table('navigators', fn (Blueprint $table) => $table->dropColumn(['dashboard', 'dashboard_revision', 'watch_participation']));
    }
};
