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
        Schema::create('automation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('automation_conversations')->cascadeOnDelete();
            $table->string('external_id')->nullable();
            $table->foreignId('reply_to')->nullable()->unique()->constrained('automation_messages')->nullOnDelete();
            $table->string('direction', 10);
            $table->text('body');
            $table->string('status', 20);
            $table->timestamps();
            $table->unique(['conversation_id', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('automation_messages');
    }
};
