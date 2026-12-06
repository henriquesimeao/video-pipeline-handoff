<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test videos (decision 93): narration in PCM 24 kHz when the ElevenLabs plan cannot produce `pcm_44100`; the
 * upload (Phase 5) refuses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->boolean('test_mode')->default(false)->after('renderer');
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropColumn('test_mode');
        });
    }
};
