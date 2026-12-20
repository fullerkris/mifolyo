<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('navigator_sources', function (Blueprint $table) {
            $table->string('review_status', 24)->default('unread');
        });
        Schema::create('navigator_annotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_source_id')->constrained()->cascadeOnDelete();
            $table->text('passage')->nullable();
            $table->text('commentary')->nullable();
            $table->text('question')->nullable();
            $table->boolean('resolved')->default(false);
            $table->date('accessed_on');
            $table->timestamps();
            $table->index(['navigator_source_id', 'id']);
        });
        Schema::create('navigator_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->string('label', 80);
            $table->char('label_key', 64);
            $table->string('q', 500)->nullable();
            $table->string('scope', 24);
            $table->string('collection', 80)->nullable();
            $table->string('review_status', 24)->nullable();
            $table->timestamps();
            $table->unique(['navigator_id', 'label_key']);
        });
        Schema::create('navigator_discussions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['navigator_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('navigator_discussions');
        Schema::dropIfExists('navigator_searches');
        Schema::dropIfExists('navigator_annotations');
        Schema::table('navigator_sources', fn (Blueprint $table) => $table->dropColumn('review_status'));
    }
};
