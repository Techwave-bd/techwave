<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('automation_messages', function (Blueprint $table) {
            $table->string('failure_reason')->nullable();
            $table->string('fallback_feature', 32)->nullable();
            $table->boolean('is_intake')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('automation_messages', function (Blueprint $table) {
            $table->dropColumn('failure_reason');
            $table->dropColumn('fallback_feature');
            $table->dropColumn('is_intake');
        });
    }
};
