<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The wording, pictures, cards and product dots of the newer homepage sections (Gifting rituals, Unboxing, Shop the table, Gift finder band,
     * Corporate band, Customer reviews). One JSON column; the existing columns are untouched.
     */
    public function up(): void
    {
        Schema::table('homepage_sections', function (Blueprint $table) {
            $table->json('settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('homepage_sections', function (Blueprint $table) {
            $table->dropColumn('settings');
        });
    }
};
