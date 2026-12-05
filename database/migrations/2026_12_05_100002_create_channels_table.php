<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('language');
            // One voice per channel (decision 28).
            $table->foreignUuid('voice_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('character_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('default_renderer', ['hyperframes', 'remotion']);
            $table->json('style');
            $table->text('bible');
            $table->string('youtube_channel_ref')->nullable();
            $table->decimal('budget_long_usd', 8, 2);
            $table->decimal('budget_short_usd', 8, 2);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channels');
    }
};
