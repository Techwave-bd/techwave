<?php

use App\Http\Controllers\Automation\AutomationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/automation')->name('automation.')->group(function (): void {
    Route::get('/meta', [AutomationController::class, 'verify'])->name('webhook');
    Route::post('/meta', [AutomationController::class, 'receive']);
    Route::get('/clients/{clientWorkspace}/meta', [AutomationController::class, 'verify'])
        ->whereNumber('clientWorkspace')->name('client.webhook');
    Route::post('/clients/{clientWorkspace}/meta', [AutomationController::class, 'receive'])->whereNumber('clientWorkspace');
    Route::middleware('throttle:120,1')->group(function (): void {
        Route::get('/manifest', [AutomationController::class, 'manifest'])->name('manifest');
        Route::post('/knowledge/ingest', [AutomationController::class, 'ingestKnowledge'])->name('knowledge.ingest');
        Route::post('/knowledge/search', [AutomationController::class, 'searchKnowledge'])->name('knowledge.search');
        Route::get('/messages/{message}/voice', [AutomationController::class, 'voice'])->whereNumber('message')->name('voice');
        Route::get('/clients/{clientWorkspace}/messages/{message}/voice', [AutomationController::class, 'clientVoice'])
            ->whereNumber(['clientWorkspace', 'message'])->middleware('signed:relative')->name('client.voice');
        Route::get('/sources/{source}/download', [AutomationController::class, 'download'])->whereNumber('source')->name('download');
        Route::patch('/sources/{source}', [AutomationController::class, 'indexing'])->whereNumber('source')->name('indexing');
    });
});
