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
        Schema::table('automation_workspaces', function (Blueprint $table) {
            $table->unsignedBigInteger('openai_embedding_tokens')->default(0);
            $table->unsignedBigInteger('openai_embedding_cost_nanos')->default(0);
            $table->unsignedBigInteger('openai_embedding_unpriced_tokens')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('automation_workspaces', function (Blueprint $table) {
            $table->dropColumn(['openai_embedding_tokens', 'openai_embedding_cost_nanos', 'openai_embedding_unpriced_tokens']);
        });
    }
};
