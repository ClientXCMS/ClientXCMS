<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

use App\Http\Controllers\Admin\Security\ActionsLogController;
use App\Http\Controllers\Admin\Security\DatabaseController;
use App\Http\Controllers\Admin\Security\HistoryController;
use App\Http\Controllers\Admin\Security\LicenseController;
use App\Http\Controllers\Admin\Security\QueueMonitorController;
use App\Http\Controllers\Admin\Security\SecurityQuestionController;
use App\Http\Controllers\Admin\Security\UpdateController;
use App\Http\Controllers\Admin\Settings\SettingsSecurityController;
use Illuminate\Support\Facades\Route;

Route::name('history.')->prefix('history')->group(function () {
    Route::get('/', [HistoryController::class, 'index'])->name('index');
    Route::get('/download', [HistoryController::class, 'download'])->name('download');
});
Route::get('/database', [DatabaseController::class, 'index'])->name('database.index');
Route::post('/database', [DatabaseController::class, 'migrate']);
Route::get('/update', [UpdateController::class, 'index'])->name('update.index');
Route::post('/update', [UpdateController::class, 'update'])->name('update');
Route::post('/update/translations', [UpdateController::class, 'downloadTranslations'])->name('update.translations');

Route::resource('/logs', ActionsLogController::class)->names('logs')->except('edit', 'update', 'destroy', 'create', 'store');
Route::get('/queues', [QueueMonitorController::class, 'index'])->name('queues.index');
Route::post('/queues/actions', [QueueMonitorController::class, 'action'])->name('queues.action')->middleware('password.confirm.admin');
Route::get('/license', [LicenseController::class, 'index'])->name('license.index')->middleware('password.confirm.admin');
Route::post('/license/link', [LicenseController::class, 'link'])->name('license.link')->middleware('password.confirm.admin');
Route::post('/license/unlink', [LicenseController::class, 'unlink'])->name('license.unlink')->middleware('password.confirm.admin');
Route::get('/api-keys', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'index'])->name('api-keys.index')->middleware('password.confirm.admin');
Route::get('/api-keys/create', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'create'])->name('api-keys.create')->middleware('password.confirm.admin');
Route::post('/api-keys', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'store'])->name('api-keys.store')->middleware('password.confirm.admin');
Route::post('/api-keys/access', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'updateAccess'])->name('api-keys.access')->middleware('password.confirm.admin');
Route::delete('/api-keys/{apiKey}', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'destroy'])->name('api-keys.destroy')->middleware('password.confirm.admin');
Route::put('/api-keys/{apiKey}', [\App\Http\Controllers\Admin\Security\ApiKeysController::class, 'rotate'])->name('api-keys.rotate')->middleware('password.confirm.admin');
Route::name('settings.')->prefix('settings')->group(function () {
    Route::put('/security/security', [SettingsSecurityController::class, 'storeSecurity'])->name('security.security')->middleware('password.confirm.admin');
});
Route::resource('/security-questions', SecurityQuestionController::class)->names('security_questions')->except('edit');
