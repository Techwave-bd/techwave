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
        Schema::create('automation_workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('instructions')->nullable();
            $table->text('fallback')->nullable();
            $table->foreignId('company_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->text('integration_settings')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_workspaces');
    }
};
