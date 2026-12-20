<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('navigator_sources', function (Blueprint $table) {
            $table->json('citation')->nullable();
        });
        Schema::create('research_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->string('origin', 40);
            $table->string('target', 40);
            $table->string('relation', 24);
            $table->string('reason', 500)->nullable();
            $table->unique(['navigator_id', 'origin', 'target', 'relation']);
        });
        Schema::create('research_libraries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('community_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('audience', 16);
            $table->timestamps();
            $table->index(['audience', 'id']);
            $table->index('community_id');
        });
        Schema::create('library_invitations', function (Blueprint $table) {
            $table->foreignId('library_id')->constrained('research_libraries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('accepted')->default(false);
            $table->primary(['library_id', 'user_id']);
            $table->index('user_id');
        });
        Schema::create('library_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_id')->constrained('research_libraries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('source_url_hash', 64);
            $table->json('reference');
            $table->boolean('approved');
            $table->unique(['library_id', 'source_url_hash']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_references');
        Schema::dropIfExists('library_invitations');
        Schema::dropIfExists('research_libraries');
        Schema::dropIfExists('research_links');
        Schema::table('navigator_sources', fn (Blueprint $table) => $table->dropColumn('citation'));
    }
};
