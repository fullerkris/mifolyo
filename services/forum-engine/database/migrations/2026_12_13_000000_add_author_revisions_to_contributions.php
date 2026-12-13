<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['posts', 'comments'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                // Votes and replies also touch updated_at. Only author changes advance this revision.
                $table->unsignedBigInteger('content_revision')->default(1);
                $table->timestamp('edited_at')->nullable();
                $table->timestamp('author_deleted_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['posts', 'comments'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn(['content_revision', 'edited_at', 'author_deleted_at']);
            });
        }
    }
};
