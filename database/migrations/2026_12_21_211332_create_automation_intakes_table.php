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
        Schema::create('automation_intakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setup_id')->constrained('client_automation_setups')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('automation_conversations')->nullOnDelete();
            $table->string('channel', 16);
            $table->string('feature', 32);
            $table->text('details');
            $table->dateTime('appointment_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['setup_id', 'appointment_at']);
            $table->index(['setup_id', 'confirmed_at']);
            $table->index(['conversation_id', 'confirmed_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_intakes');
    }
};
