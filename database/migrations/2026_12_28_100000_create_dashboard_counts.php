<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily totals for the website dashboard (Dhaka calendar days). Only numbers: no visitor, no address, no cookie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('add_to_carts')->default(0);

            $table->unique(['product_id', 'day']);
            $table->index('day');
        });

        Schema::create('search_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('term', 80);
            $table->unsignedInteger('searches')->default(0);
            // How many of those searches found nothing.
            $table->unsignedInteger('zero_results')->default(0);

            $table->unique(['day', 'term']);
        });

        // Anything else worth a number a day (blocked_order: an order refused because the buyer is on the blocked list).
        Schema::create('shop_daily_counts', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('metric', 40);
            $table->unsignedInteger('total')->default(0);

            $table->unique(['day', 'metric']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_daily_counts');
        Schema::dropIfExists('search_daily_counts');
        Schema::dropIfExists('product_daily_counts');
    }
};
