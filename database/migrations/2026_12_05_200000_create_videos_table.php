<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('videos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('script_revision_id')->constrained()->restrictOnDelete();
            $table->enum('kind', ['long', 'short']);
            $table->string('short_key')->nullable();
            $table->enum('renderer', ['hyperframes', 'remotion']);
            $table->enum('status', ['draft', 'producing', 'review', 'approved', 'published', 'failed', 'paused_budget'])
                ->default('draft');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('youtube_video_id')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();

            // Not unique: the same revision can be produced again.
            $table->index(['script_revision_id', 'kind', 'short_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('videos');
    }
};
