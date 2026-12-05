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
        Schema::table('automation_sources', function (Blueprint $table) {
            $table->string('indexing_driver', 12)->default('external');
            $table->uuid('indexed_revision')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('automation_sources', function (Blueprint $table) {
            $table->dropColumn(['indexing_driver', 'indexed_revision']);
        });
    }
};
