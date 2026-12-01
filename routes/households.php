<?php

use App\Http\Controllers\HouseholdBudgetController;
use App\Http\Controllers\HouseholdController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'auth.session', 'active.account'])->prefix('households')->name('households.')->group(function (): void {
    Route::get('/', [HouseholdController::class, 'index'])->name('index');
    Route::post('/', [HouseholdController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::post('/{household}/invitations', [HouseholdController::class, 'invite'])->middleware('throttle:5,1')->whereNumber('household')->name('invite');
    Route::get('/invitations/{invitation}/{token}', [HouseholdController::class, 'showInvitation'])->middleware('throttle:10,1')->whereNumber('invitation')->name('invitations.show');
    Route::post('/invitations/{invitation}/{token}/accept', [HouseholdController::class, 'accept'])->middleware('throttle:5,1')->whereNumber('invitation')->name('invitations.accept');
    Route::delete('/{household}/invitations/{invitation}', [HouseholdController::class, 'revoke'])->whereNumber('household')->whereNumber('invitation')->name('invitations.revoke');
    Route::patch('/{household}/members/{member}', [HouseholdController::class, 'updateRole'])->whereNumber('household')->whereNumber('member')->name('members.role');
    Route::delete('/{household}/members/{member}', [HouseholdController::class, 'removeMember'])->whereNumber('household')->whereNumber('member')->name('members.remove');
    Route::post('/{household}/members/{member}/transfer-ownership', [HouseholdController::class, 'transferOwnership'])->whereNumber('household')->whereNumber('member')->name('members.transfer');
    Route::post('/{household}/budgets', [HouseholdBudgetController::class, 'store'])->whereNumber('household')->name('budgets.store');
    Route::post('/{household}/budgets/{budget}/contributions', [HouseholdBudgetController::class, 'contribute'])->whereNumber('household')->whereNumber('budget')->name('budgets.contribute');
    Route::delete('/{household}/budgets/{budget}', [HouseholdBudgetController::class, 'destroy'])->whereNumber('household')->whereNumber('budget')->name('budgets.destroy');
});
