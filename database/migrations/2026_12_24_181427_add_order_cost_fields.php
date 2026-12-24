<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cost of placing one order with this supplier for this product (null = use the default).
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->decimal('order_cost', 12, 2)->nullable();
        });

        // Yearly holding cost as a share of unit cost for this product (null = use the default).
        Schema::table('reorder_rules', function (Blueprint $table) {
            $table->decimal('holding_cost_rate', 5, 4)->nullable();
        });

        // What the planner used and what a year at that order size costs. All null when cost-based ordering is off.
        Schema::table('reorder_recommendations', function (Blueprint $table) {
            $table->decimal('economic_order_quantity', 14, 3)->nullable();
            $table->decimal('order_cost', 12, 2)->nullable();
            $table->decimal('holding_cost_rate', 5, 4)->nullable();
            $table->decimal('annual_ordering_cost', 14, 2)->nullable();
            $table->decimal('annual_holding_cost', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reorder_recommendations', function (Blueprint $table) {
            $table->dropColumn(['economic_order_quantity', 'order_cost', 'holding_cost_rate', 'annual_ordering_cost', 'annual_holding_cost']);
        });

        Schema::table('reorder_rules', function (Blueprint $table) {
            $table->dropColumn('holding_cost_rate');
        });

        Schema::table('supplier_products', function (Blueprint $table) {
            $table->dropColumn('order_cost');
        });
    }
};
