<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('video_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('pipeline_step_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('budget_usd', 8, 2);
            $table->decimal('estimated_total_usd', 10, 4);
            $table->decimal('approved_limit_usd', 10, 4);
            $table->foreignUuid('approved_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at');
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_approvals');
    }
};
