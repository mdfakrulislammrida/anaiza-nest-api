<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-orders: a product that has not arrived yet can be ordered on the site (cash on delivery only); the owner marks the order ready by hand. Everything here is
 * ADDITIVE: new nullable (or defaulted) columns, no existing row or figure is touched.
 *
 * products: is_preorder (default off), the expected date and a short note (both shown to customers), and a limit on units (blank = no limit).
 * orders / order_items: what the customer was told at the time (so editing the product later changes no order) and which lines were pre-orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_preorder')->default(false)->after('is_active');
            $table->date('preorder_expected_date')->nullable()->after('is_preorder');
            $table->string('preorder_note', 200)->nullable()->after('preorder_expected_date');
            $table->unsignedInteger('preorder_limit')->nullable()->after('preorder_note');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_preorder')->default(false)->after('status')->index();
            $table->date('preorder_expected_date')->nullable()->after('is_preorder');
            $table->string('preorder_note', 200)->nullable()->after('preorder_expected_date');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_preorder')->default(false)->after('quantity');
            $table->date('preorder_expected_date')->nullable()->after('is_preorder');
            $table->index(['product_id', 'is_preorder']);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'is_preorder']);
            $table->dropColumn(['is_preorder', 'preorder_expected_date']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['is_preorder']);
            $table->dropColumn(['is_preorder', 'preorder_expected_date', 'preorder_note']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['is_preorder', 'preorder_expected_date', 'preorder_note', 'preorder_limit']);
        });
    }
};
