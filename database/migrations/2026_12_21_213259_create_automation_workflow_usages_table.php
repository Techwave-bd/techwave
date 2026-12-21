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
        Schema::create('automation_workflow_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('automation_workspaces')->cascadeOnDelete();
            $table->string('event_id', 90);
            $table->unsignedBigInteger('tokens');
            $table->unsignedBigInteger('cost_nanos')->nullable();
            $table->timestamp('created_at');
            $table->unique(['workspace_id', 'event_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_workflow_usages');
    }
};
