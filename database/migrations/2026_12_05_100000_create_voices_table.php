<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('provider')->default('elevenlabs');
            $table->string('provider_voice_id');
            $table->string('model_id');
            $table->string('language');
            $table->json('settings');
            $table->string('pronunciation_dict')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voices');
    }
};
