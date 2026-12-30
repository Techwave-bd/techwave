<?php

use App\Http\Controllers\Automation\AutomationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/automation')->name('automation.')->group(function (): void {
    Route::get('/meta', [AutomationController::class, 'verify'])->name('webhook');
    Route::post('/meta', [AutomationController::class, 'receive']);

    Route::get('/clients/{clientWorkspace}/meta', [AutomationController::class, 'verify'])
        ->whereNumber('clientWorkspace')->name('client.webhook');
        
    Route::post('/clients/{clientWorkspace}/meta', [AutomationController::class, 'receive'])->whereNumber('clientWorkspace');
    Route::get('/clients/{clientWorkspace}/meta/whatsapp', [AutomationController::class, 'verify'])
        ->whereNumber('clientWorkspace')->defaults('clientPlatform', 'whatsapp')->name('client.whatsapp');
    Route::post('/clients/{clientWorkspace}/meta/whatsapp', [AutomationController::class, 'receive'])
        ->whereNumber('clientWorkspace')->defaults('clientPlatform', 'whatsapp');
    Route::middleware('throttle:120,1')->group(function (): void {
        Route::get('/setups/{setup}/context', [AutomationController::class, 'setupContext'])
            ->whereNumber('setup')->name('setup.context');
        Route::get('/admin/messages/{message}/voice', [AutomationController::class, 'adminVoice'])
            ->whereNumber('message')->middleware('signed:relative')->name('admin.voice');
        Route::get('/clients/{clientWorkspace}/messages/{message}/voice', [AutomationController::class, 'clientVoice'])
            ->whereNumber(['clientWorkspace', 'message'])->middleware('signed:relative')->name('client.voice');
    });
});
