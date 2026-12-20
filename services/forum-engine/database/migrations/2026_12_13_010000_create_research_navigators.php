<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('navigators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('name_key', 64);
            $table->timestamps();
            $table->unique(['user_id', 'name_key']);
        });

        Schema::create('navigator_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('navigator_id')->constrained()->cascadeOnDelete();
            $table->text('source_url');
            $table->char('source_url_hash', 64);
            $table->string('title', 300);
            $table->string('collection', 80)->nullable();
            $table->text('note')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['navigator_id', 'source_url_hash']);
            $table->index(['navigator_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('navigator_sources');
        Schema::dropIfExists('navigators');
    }
};
