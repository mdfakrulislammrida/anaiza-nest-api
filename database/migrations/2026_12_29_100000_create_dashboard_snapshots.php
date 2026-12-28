<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last good answer of each outside service the dashboard reads (Google Analytics, Microsoft Clarity), so the page never waits for one and still has
 * figures when one is down. Only totals: no visitor, no address, no key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->string('name', 60);
            $table->longText('data')->nullable();
            // When `data` was read, when it was last tried, and why the last try failed (null: it worked).
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('tried_at')->nullable();
            $table->string('error', 300)->nullable();

            $table->unique(['source', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_snapshots');
    }
};
