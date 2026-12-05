<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_quota_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider');
            // End of the billing cycle (ElevenLabs: next_character_count_reset_unix), UTC.
            $table->dateTime('cycle_resets_at');
            $table->unsignedInteger('extra_units');
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['provider', 'cycle_resets_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_quota_approvals');
    }
};
