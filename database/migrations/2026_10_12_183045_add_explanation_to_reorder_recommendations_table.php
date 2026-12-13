<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reorder_recommendations', function (Blueprint $table) {
            $table->text('explanation')->nullable();
            $table->string('explanation_source', 20)->nullable();
            $table->timestamp('explained_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reorder_recommendations', function (Blueprint $table) {
            $table->dropColumn(['explanation', 'explanation_source', 'explained_at']);
        });
    }
};
