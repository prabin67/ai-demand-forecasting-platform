<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
       public function up(): void
    {
        Schema::create('import_errors', function (Blueprint $table) {
            $table->id();

            $table->foreignId('import_run_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->unsignedInteger('row_number');
            $table->string('column')->nullable();
            $table->string('message');
            $table->json('row_data')->nullable();

            $table->timestamps();

            $table->index(['import_run_id', 'row_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_errors');
    }
};
