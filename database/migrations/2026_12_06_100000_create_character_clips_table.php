<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clip bank of a `reference` character (decision 104, docs/data-model.md `character_clips`): uploaded or generated
 * clips with their expression/gesture codes, reused by the character scenes of every video of the character's channels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('character_clips', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('character_id')->constrained()->cascadeOnDelete();
            $table->string('disk');
            $table->string('path');
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('frames');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->decimal('fps', 6, 3);
            $table->char('sha256', 64);
            $table->json('codes');
            $table->string('label')->nullable();
            $table->boolean('reusable')->default(true);
            $table->enum('source', ['upload', 'omni']);
            $table->text('prompt')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            // The same clip never enters a character twice.
            $table->unique(['character_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('character_clips');
    }
};
