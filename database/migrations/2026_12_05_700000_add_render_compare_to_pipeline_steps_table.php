<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `pipeline_steps.step` gains `render_compare` (decision 102): the scene renders and the assembly of the side-by-side
 * comparison with the other engine. Placed right after `render`, as in docs/data-model.md and the PHP enum.
 */
return new class extends Migration
{
    private const array BEFORE = [
        'import', 'audio', 'alignment', 'lipsync', 'visual', 'captions', 'thumbnail',
        'seo', 'music', 'render', 'shorts', 'review', 'upload',
    ];

    private const array AFTER = [
        'import', 'audio', 'alignment', 'lipsync', 'visual', 'captions', 'thumbnail',
        'seo', 'music', 'render', 'render_compare', 'shorts', 'review', 'upload',
    ];

    public function up(): void
    {
        Schema::table('pipeline_steps', function (Blueprint $table): void {
            $table->enum('step', self::AFTER)->change();
        });
    }

    /**
     * Fails while a `render_compare` step exists (MySQL refuses to drop an enum value in use).
     */
    public function down(): void
    {
        Schema::table('pipeline_steps', function (Blueprint $table): void {
            $table->enum('step', self::BEFORE)->change();
        });
    }
};
