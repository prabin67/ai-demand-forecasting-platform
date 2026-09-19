<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
       public function up(): void
    {
        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('supplier_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('product_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('supplier_sku')->nullable();

            $table->decimal('unit_cost', 12, 2)->nullable();

            $table->unsignedSmallInteger('lead_time_days')->default(7);
            $table->unsignedSmallInteger('lead_time_std_dev_days')->nullable();

            $table->unsignedInteger('minimum_order_quantity')->default(1);
            $table->unsignedInteger('order_multiple')->nullable();

            $table->boolean('is_preferred')->default(false);
            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique(['supplier_id', 'product_id']);
            $table->index(['organization_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_products');
    }
};
