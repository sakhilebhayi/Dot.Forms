<?php

use App\Http\Controllers\Api\InfoDotProcessStartController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Knowledge to execution, Phase 3: InfoDot switches "start a business process on each copy" on and off for one form, in
// the name of the person who links it.
Route::prefix('connect/v1/process-start')->middleware(['throttle:dotconnect', 'dotconnect.pass:starts.manage,person'])->group(function () {
    Route::put('forms/{form}', [InfoDotProcessStartController::class, 'update'])->name('dotconnect.process-start.update');
    Route::delete('forms/{form}', [InfoDotProcessStartController::class, 'destroy'])->name('dotconnect.process-start.destroy');
});
