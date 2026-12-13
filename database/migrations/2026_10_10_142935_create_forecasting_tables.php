<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_runs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('status', 40)->default('pending');
            $table->string('granularity', 20)->default('weekly');
            $table->unsignedSmallInteger('horizon_periods')->default(12);
            $table->unsignedSmallInteger('holdout_periods')->default(8);

            $table->date('history_start')->nullable();
            $table->date('history_end')->nullable();

            $table->unsignedInteger('products_forecasted')->default(0);
            $table->unsignedInteger('products_skipped')->default(0);

            $table->json('parameters')->nullable();
            $table->json('metrics')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('forecast_run_products', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('forecast_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->string('selected_model', 50);
            $table->unsignedInteger('history_periods');
            $table->decimal('demand_mean', 14, 3);
            $table->decimal('demand_std', 14, 3);

            $table->decimal('wape', 8, 4)->nullable();
            $table->decimal('mae', 14, 3)->nullable();
            $table->decimal('bias', 14, 3)->nullable();
            $table->json('model_scores')->nullable();

            $table->timestamps();

            $table->unique(['forecast_run_id', 'product_id']);
        });

        Schema::create('demand_forecasts', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('forecast_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->cascadeOnDelete();

            $table->date('period_start');
            $table->date('period_end');
            $table->string('model', 50);

            $table->decimal('forecast_quantity', 14, 3);
            $table->decimal('lower_bound', 14, 3)->nullable();
            $table->decimal('upper_bound', 14, 3)->nullable();

            $table->timestamps();

            $table->unique(['forecast_run_id', 'product_id', 'period_start']);
            $table->index(['organization_id', 'product_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demand_forecasts');
        Schema::dropIfExists('forecast_run_products');
        Schema::dropIfExists('forecast_runs');
    }
};
