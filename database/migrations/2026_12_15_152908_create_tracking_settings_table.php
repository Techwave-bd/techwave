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
        Schema::create('tracking_settings', function (Blueprint $table) {
            $table->id();
            $table->string('gtm_id', 40)->nullable();
            $table->boolean('gtm_enabled')->default(false);
            $table->string('pixel_id', 20)->nullable();
            $table->boolean('pixel_enabled')->default(false);
            $table->string('analytics_id', 40)->nullable();
            $table->boolean('analytics_enabled')->default(false);
            $table->string('clarity_id', 40)->nullable();
            $table->boolean('clarity_enabled')->default(false);
            $table->text('capi_token')->nullable();
            $table->boolean('capi_enabled')->default(false);
            $table->string('capi_version', 12)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracking_settings');
    }
};
