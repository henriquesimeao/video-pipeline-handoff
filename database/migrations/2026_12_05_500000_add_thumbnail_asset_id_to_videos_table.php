<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The thumbnail chosen among the three options of a video (decision 99), used by the upload (Phase 5). Null until the
 * owner picks one; cleared when the option asset is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->foreignUuid('thumbnail_asset_id')->nullable()->after('test_mode')->constrained('assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('thumbnail_asset_id');
        });
    }
};
