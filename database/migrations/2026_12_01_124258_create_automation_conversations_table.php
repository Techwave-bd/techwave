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
        Schema::create('automation_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('automation_channels')->cascadeOnDelete();
            $table->string('sender_id', 40);
            $table->boolean('paused')->default(false);
            $table->timestamps();
            $table->unique(['channel_id', 'sender_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_conversations');
    }
};
