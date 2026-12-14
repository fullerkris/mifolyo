<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_themes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->boolean('published');
            $table->json('design');
            $table->timestamp('created_at');
            $table->unique(['community_id', 'revision']);
            $table->index(['community_id', 'published', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_themes');
    }
};
