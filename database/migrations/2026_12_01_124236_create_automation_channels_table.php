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
        Schema::create('automation_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('automation_workspaces')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('external_id', 40);
            $table->text('access_token');
            $table->boolean('enabled')->default(false);
            $table->boolean('current_connection')->nullable()->default(true);
            $table->timestamps();
            $table->unique(['platform', 'external_id']);
            $table->unique(['workspace_id', 'platform', 'current_connection'], 'automation_channels_current_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_channels');
    }
};
