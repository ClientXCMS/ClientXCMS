<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

use App\Http\Controllers\InstallController;

Route::get('/settings', [InstallController::class, 'showSettings'])->name('settings');
Route::post('/settings', [InstallController::class, 'storeSettings'])->middleware('throttle:install-setup');
Route::get('/register', [InstallController::class, 'showRegister'])->name('register');
Route::post('/register', [InstallController::class, 'storeRegister']);
Route::get('/summary', [InstallController::class, 'showSummary'])->name('summary');
Route::post('/summary', [InstallController::class, 'storeSummary']);
