<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_ledger', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('channel_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('video_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignUuid('pipeline_step_id')->nullable()->constrained()->restrictOnDelete();
            // Price in force when the cost was recorded; a referenced price can never be deleted (decision 40).
            $table->foreignUuid('provider_price_id')->constrained()->restrictOnDelete();
            $table->string('provider');
            $table->string('operation');
            $table->decimal('units', 14, 4);
            $table->string('unit_type');
            $table->decimal('cost_usd', 10, 4);
            $table->timestamps();

            $table->index(['provider', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_ledger');
    }
};
