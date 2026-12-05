<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('video_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('pipeline_step_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('type', ['audio', 'alignment', 'lipsync', 'visual', 'caption', 'thumbnail', 'music', 'render']);
            $table->string('scene_key')->nullable();
            $table->string('disk');
            $table->string('path');
            $table->json('meta');
            // sha256 hex of the file.
            $table->string('checksum');
            // sha256 of the inputs that produced the file, to reuse it (decision 56).
            $table->char('input_hash', 64)->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
