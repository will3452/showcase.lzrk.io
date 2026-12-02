<?php

use App\Http\Controllers\AgentTicketController;
use App\Http\Middleware\AuthenticateTicketAgent;
use Illuminate\Support\Facades\Route;

Route::prefix('agent/v1')
    ->name('agent.v1.')
    ->where(['attempt' => '[1-9][0-9]{0,17}'])
    ->middleware(['throttle:120,1,showcase-agent:', AuthenticateTicketAgent::class])
    ->group(function (): void {
        Route::get('/', [AgentTicketController::class, 'status'])->name('status');
        Route::post('/claims', [AgentTicketController::class, 'claim'])->name('claim');
        Route::post('/claims/{attempt}/renew', [AgentTicketController::class, 'renew'])->name('renew');
        Route::post('/claims/{attempt}/result', [AgentTicketController::class, 'result'])->name('result');
    });
