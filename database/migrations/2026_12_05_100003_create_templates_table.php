<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `key` is unique per channel and unique among globals (decision 34).
     *
     * MySQL unique indexes ignore NULLs, so (channel_id, key) alone would allow two globals with the same key.
     * The generated column `global_key` holds the key only for globals (channel_id null), and its unique
     * index enforces uniqueness among them. Soft-deleted rows still hold their key: restore them instead.
     */
    public function up(): void
    {
        Schema::create('templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('key');
            $table->json('params_schema');
            $table->string('global_key')->nullable()->virtualAs('if(`channel_id` is null, `key`, null)');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['channel_id', 'key']);
            $table->unique('global_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('templates');
    }
};
