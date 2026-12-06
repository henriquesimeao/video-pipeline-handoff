<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reference characters (decision 100): `characters.kind` (existing rows stay `sprites`), `expressions`,
 * `prompt_suffix`, and the `character_images` table. The sprite columns (`sprite_disk`, `sprite_path`, `poses`) only
 * apply to `sprites` characters, so they become nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', function (Blueprint $table): void {
            $table->enum('kind', ['sprites', 'reference'])->default('sprites')->after('name');
            // A reference bible is long markdown; `text` stops at 64 KB. The app caps it at 512 KB (Character::MAX_BIBLE_BYTES).
            $table->mediumText('bible')->change();
            $table->string('sprite_disk')->nullable()->change();
            $table->string('sprite_path')->nullable()->change();
            $table->json('poses')->nullable()->change();
            $table->json('expressions')->nullable()->after('poses');
            $table->text('prompt_suffix')->nullable()->after('expressions');
        });

        Schema::create('character_images', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('character_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['sheet', 'set', 'portrait_square', 'portrait_wide']);
            $table->string('disk');
            $table->string('path');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('mime');
            $table->char('sha256', 64);
            $table->boolean('approved')->default(false);
            $table->string('label')->nullable();
            $table->timestamps();

            // The same image never enters a character twice.
            $table->unique(['character_id', 'sha256']);
            $table->index(['character_id', 'role', 'approved']);
        });
    }

    /**
     * Drops `character_images`, the new columns, and turns `bible` back into `text` (in MySQL strict mode a bible above
     * 64 KB makes this fail instead of being cut).
     *
     * `sprite_disk`, `sprite_path` and `poses` stay nullable on purpose: reference characters created after `up()`
     * have no sprite values, so making the columns `NOT NULL` again would fail or need invented values. A nullable
     * column accepts every row the original schema accepted.
     */
    public function down(): void
    {
        Schema::dropIfExists('character_images');

        Schema::table('characters', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'expressions', 'prompt_suffix']);
            $table->text('bible')->change();
        });
    }
};
