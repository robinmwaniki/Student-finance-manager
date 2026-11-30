<?php

use App\Http\Controllers\AuditEventController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'auth.session', 'active.account'])
    ->get('/activity', [AuditEventController::class, 'index'])
    ->name('activity.index');
