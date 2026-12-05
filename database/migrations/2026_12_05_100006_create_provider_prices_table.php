<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider');
            $table->string('sku');
            $table->string('unit_type');
            $table->decimal('unit_price_usd', 12, 6);
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['provider', 'sku', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_prices');
    }
};
