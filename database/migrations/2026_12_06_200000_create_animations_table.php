<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Lottie animation library (decision 107, docs/data-model.md `animations`): Lottie JSON or dotLottie files of up
 * to 5 MB, global (`channel_id` null) or of one channel, used by the `lottie` template through their `key`.
 *
 * `key` is unique per channel and unique among globals, exactly like `templates` (decision 34): the generated column
 * `global_key` holds the key only for globals, and its unique index enforces uniqueness among them (MySQL unique
 * indexes ignore NULLs). Soft-deleted rows still hold their key: restore them instead (decision 39).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('animations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('key', 64);
            $table->string('name');
            $table->string('disk');
            $table->string('path');
            $table->enum('format', ['json', 'lottie']);
            $table->unsignedInteger('frames');
            $table->decimal('fps', 6, 3);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('sha256', 64);
            $table->unsignedInteger('size_bytes');
            $table->boolean('loopable')->default(false);
            $table->string('license')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->json('tags')->nullable();
            $table->string('global_key', 64)->nullable()->virtualAs('if(`channel_id` is null, `key`, null)');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['channel_id', 'key']);
            $table->unique('global_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('animations');
    }
};
