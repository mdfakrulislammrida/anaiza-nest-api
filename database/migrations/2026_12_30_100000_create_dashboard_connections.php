<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An outside service the dashboard was connected to with a button instead of a key in .env (Google Search Console). The secret is what Google gave for it, encrypted
 * with the application key; it can only read, and "Disconnect" deletes it here and ends it at Google.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_connections', function (Blueprint $table) {
            $table->id();
            $table->string('service', 20)->unique();
            $table->text('secret');
            $table->string('connected_by')->nullable();
            $table->timestamp('connected_at');
            // When Google will end it by itself (only while the Google Cloud app is still "Testing"), and when Google said it has ended.
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_connections');
    }
};
