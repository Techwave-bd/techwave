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
        Schema::create('automation_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('automation_workspaces')->cascadeOnDelete();
            $table->string('title');
            $table->text('url')->nullable();
            $table->string('path')->nullable();
            $table->string('filename')->nullable();
            $table->uuid('revision');
            $table->boolean('enabled')->default(true);
            $table->string('status', 20)->default('pending');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_sources');
    }
};
