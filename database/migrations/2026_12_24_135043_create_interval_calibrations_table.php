<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interval_calibrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // Week ahead => multiple of sigma, learned from past forecast errors.
            $table->json('multipliers');
            $table->decimal('level', 3, 2)->default(0.80);
            // The setup it was learned with. The engine only uses it for the same holdout.
            $table->unsignedSmallInteger('holdout_periods');
            $table->unsignedSmallInteger('horizon_periods');
            $table->unsignedSmallInteger('origins');
            $table->unsignedSmallInteger('step_weeks');
            $table->unsignedInteger('forecasts_used');
            $table->string('rule');
            $table->json('methods');
            $table->string('python_status');
            // Held-out check: share of weeks inside the interval before and after, on the newest origins.
            $table->decimal('coverage_flat', 5, 4)->nullable();
            $table->decimal('coverage_calibrated', 5, 4)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'holdout_periods']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interval_calibrations');
    }
};
