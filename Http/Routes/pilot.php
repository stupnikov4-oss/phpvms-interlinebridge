<?php

use Illuminate\Support\Facades\Route;
use Modules\InterlineBridge\Http\Controllers\Pilot\FreightController;

/* The page of the pilots. The group (address, "web", "auth") is set by the provider. */
Route::get('/', [FreightController::class, 'index'])->name('index');
