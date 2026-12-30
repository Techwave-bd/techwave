<?php

use App\Models\AutomationWorkspace;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $workspace = AutomationWorkspace::where('key', 'techwave')->lockForUpdate()->first();
            $settings = $workspace?->integration_settings ?? [];
            if (! array_key_exists('api_token', $settings)) {
                return;
            }

            unset($settings['api_token']);
            $workspace->integration_settings = $settings;
            $workspace->timestamps = false;
            $workspace->saveQuietly();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
