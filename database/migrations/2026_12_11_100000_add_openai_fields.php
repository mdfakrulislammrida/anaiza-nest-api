<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room for OpenAI Ads: what an order keeps about the ad click (oppref, obref, the page it was placed on) and the admin's OpenAI settings.
 * Only adds columns. Nothing is sent to OpenAI yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('oppref', 512)->nullable();
            $table->string('obref', 255)->nullable();
            $table->string('source_url', 2048)->nullable();
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->string('openai_pixel_id', 100)->nullable();
            // Encrypted by the model, like the Meta token.
            $table->text('openai_capi_access_token')->nullable();
            $table->boolean('openai_capi_enabled')->default(false);
            $table->boolean('openai_validate_only')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['oppref', 'obref', 'source_url']);
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn(['openai_pixel_id', 'openai_capi_access_token', 'openai_capi_enabled', 'openai_validate_only']);
        });
    }
};
