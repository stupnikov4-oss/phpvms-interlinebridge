<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\InterlineBridge\Http\Controllers\Pilot\FreightController;
use Modules\InterlineBridge\Services\PayloadPlanning;

/*
 * The pages of the pilots. The group (address, "web", "auth") is set by the provider.
 * A gateway has an address of its own: /interlinebridge/gateway/PANC. What is not the code of an airport is no
 * page at all (404).
 */
Route::get('/', [FreightController::class, 'index'])->name('index');
Route::get('/gateway/{gw}', [FreightController::class, 'gateway'])->where('gw', '[A-Za-z0-9]{3,4}')->name('gateway');
Route::post('/payload/prepare', fn (Request $request, PayloadPlanning $planning) => response()->json($planning->prepare($request)))
    ->middleware('throttle:12,1')->name('payload.prepare');
