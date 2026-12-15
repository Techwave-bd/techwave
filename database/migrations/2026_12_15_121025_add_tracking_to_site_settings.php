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
        Schema::table('site_settings', function (Blueprint $table) {
            $table->string('gtm_id', 40)->nullable()->after('privacy_policy');
            $table->boolean('gtm_enabled')->default(false)->after('gtm_id');
            $table->string('pixel_id', 20)->nullable()->after('gtm_enabled');
            $table->boolean('pixel_enabled')->default(false)->after('pixel_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('site_settings', function (Blueprint $table) {
            $table->dropColumn(['gtm_id', 'gtm_enabled', 'pixel_id', 'pixel_enabled']);
        });
    }
};
