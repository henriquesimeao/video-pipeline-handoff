<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pipeline_steps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('video_id')->constrained()->restrictOnDelete();
            $table->enum('step', [
                'import', 'audio', 'alignment', 'lipsync', 'visual', 'captions', 'thumbnail',
                'seo', 'music', 'render', 'shorts', 'review', 'upload',
            ]);
            $table->string('scene_key')->nullable();
            $table->enum('status', ['pending', 'running', 'done', 'failed', 'paused'])->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->decimal('estimated_cost_usd', 10, 4)->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['video_id', 'step', 'scene_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pipeline_steps');
    }
};
