<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reorder_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('service_level', 5, 4)->nullable();
            $table->unsignedSmallInteger('cover_weeks')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'product_id']);
        });

        Schema::create('reorder_recommendations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('forecast_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();

            $table->string('status', 20)->default('pending');
            $table->string('risk_level', 20);
            $table->boolean('lead_time_assumed')->default(false);

            $table->decimal('on_hand', 14, 3);
            $table->decimal('reserved', 14, 3);
            $table->decimal('on_order', 14, 3);
            $table->decimal('inventory_position', 14, 3);

            $table->decimal('weekly_demand', 14, 3);
            $table->decimal('demand_std', 14, 3);
            $table->decimal('lead_time_days', 6, 1);
            $table->decimal('lead_time_std_days', 6, 1);
            $table->decimal('service_level', 5, 4);

            $table->decimal('lead_time_demand', 14, 3);
            $table->decimal('safety_stock', 14, 3);
            $table->decimal('reorder_point', 14, 3);
            $table->decimal('order_up_to_level', 14, 3);

            $table->decimal('stockout_risk', 5, 4);
            $table->decimal('days_of_cover', 8, 1)->nullable();
            $table->decimal('recommended_quantity', 14, 3);

            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();

            $table->timestamps();

            $table->unique(['forecast_run_id', 'product_id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'risk_level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reorder_recommendations');
        Schema::dropIfExists('reorder_rules');
    }
};
