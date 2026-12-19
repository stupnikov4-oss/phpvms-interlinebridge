<?php

use Illuminate\Support\Facades\Route;
use Modules\InterlineBridge\Http\Controllers\Admin\BridgeController;

/*
 * The pages of the administrator. The group (address, "web", "auth", "role:admin") is set by the provider.
 * Everything that changes something is a POST with the CSRF token. How often an action that asks the Bridge may be
 * pressed is counted by the controller itself (BridgeController::tooOften): the "throttle" middleware of Laravel
 * keeps ONE count for a signed-in user over every route that uses it - other modules' routes included - and
 * answers with a bare error page.
 */
Route::get('/', [BridgeController::class, 'index'])->name('index');
Route::post('/settings', [BridgeController::class, 'save'])->name('save');
Route::post('/key', [BridgeController::class, 'key'])->name('key');
Route::post('/key/remove', [BridgeController::class, 'forgetKey'])->name('key.remove');
Route::post('/check', [BridgeController::class, 'check'])->name('check');
Route::post('/networks', [BridgeController::class, 'networks'])->name('networks');
Route::post('/sync', [BridgeController::class, 'sync'])->name('sync');
Route::get('/remove', [BridgeController::class, 'removal'])->name('removal');
Route::post('/remove', [BridgeController::class, 'remove'])->name('remove');
