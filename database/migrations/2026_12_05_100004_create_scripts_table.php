<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scripts', function (Blueprint $table): void {
            // Same value as `script_id` in the imported JSON.
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->enum('format', ['long', 'short']);
            $table->unsignedInteger('current_revision');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scripts');
    }
};
