<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('script_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('script_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('schema_version');
            $table->json('payload');
            // sha256 hex of the canonical payload; the importer looks it up across all scripts (decision 36).
            $table->char('checksum', 64)->unique(); // decision 36: the same canonical payload is never imported twice
            $table->dateTime('imported_at');
            $table->json('warnings')->nullable();
            $table->timestamps();

            $table->unique(['script_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('script_revisions');
    }
};
