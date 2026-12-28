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

use App\Http\Controllers\Admin\Core\AdminController;
use App\Http\Controllers\Admin\Core\AdminLocalesController;
use App\Http\Controllers\Admin\Core\DashboardController;
use App\Http\Controllers\Admin\Core\EmailController;
use App\Http\Controllers\Admin\Core\MetadataController;
use App\Http\Controllers\Admin\Core\RoleController;
use App\Http\Controllers\Admin\Core\TranslationController;
use App\Http\Controllers\Admin\Settings\SettingsCoreController;
use Illuminate\Support\Facades\Route;

Route::resource('/staffs', AdminController::class)->names('staffs')->except('edit');
Route::get('/profile', [AdminController::class, 'profile'])->name('staffs.profile');
Route::put('/profile', [AdminController::class, 'updateProfile']);
Route::post('/profile/layout/toggle', [AdminController::class, 'toggleLayout'])->name('profile.layout.toggle');
Route::post('/profile/layout/choose', [AdminController::class, 'chooseLayout'])->name('profile.layout.choose');
Route::post('/profile/2fa', [AdminController::class, 'save2fa'])->middleware('throttle:admin-profile-secret')->name('profile.2fa');
Route::post('/profile/2fa/options', [AdminController::class, 'save2faOptions'])->name('profile.2fa_options')->middleware('password.confirm.admin');
Route::post('/profile/2fa/trusted/revoke', [AdminController::class, 'revokeTrustedDevice'])->name('profile.2fa_trusted_revoke');
Route::post('/profile/2fa/trusted/revoke-all', [AdminController::class, 'revokeAllTrustedDevices'])->name('profile.2fa_trusted_revoke_all');
Route::get('/profile/download-codes', [AdminController::class, 'downloadCodes'])->name('profile.2fa_codes')->middleware('password.confirm.admin');
Route::put('/profile/password', [AdminController::class, 'updatePassword'])->middleware('throttle:admin-profile-secret')->name('profile.password');
Route::post('/profile/security-question', [AdminController::class, 'saveSecurityQuestion'])->middleware('throttle:admin-profile-secret')->name('profile.security_question');
Route::post('/profile/avatar', [AdminController::class, 'uploadOwnAvatar'])->name('profile.avatar.upload');
Route::delete('/profile/avatar', [AdminController::class, 'deleteOwnAvatar'])->name('profile.avatar.delete');
Route::post('/staffs/{staff}/avatar', [AdminController::class, 'uploadStaffAvatar'])->name('staffs.avatar.upload');
Route::delete('/staffs/{staff}/avatar', [AdminController::class, 'deleteStaffAvatar'])->name('staffs.avatar.delete');
Route::delete('/staffs/{staff}/2fa', [AdminController::class, 'disableStaff2fa'])->name('staffs.2fa.disable')->middleware('password.confirm.admin');
Route::resource('/roles', RoleController::class)->names('roles')->except('edit');

Route::resource('/emails', EmailController::class)->names('emails')->except(['edit', 'show', 'update']);
// Declared apart from the resource: the archived body needs its own policy.
Route::get('/emails/{email}', [EmailController::class, 'show'])->middleware('untrusted.html')->name('emails.show');
Route::get('/preview/emails', [EmailController::class, 'preview'])->middleware('untrusted.html')->name('emails.preview');
Route::get('/intelligent-search', [DashboardController::class, 'intelligentSearch'])->name('intelligent_search');
Route::post('/translations/settings', [TranslationController::class, 'storeSettingsTranslations'])->name('translations.settings');
Route::post('/translations', [TranslationController::class, 'storeTranslations'])->name('translations.index');
Route::get('/locales', [AdminLocalesController::class, 'index'])->name('locales.index');

Route::post('/locales/download/{locale}', [AdminLocalesController::class, 'download'])->name('locales.download');
Route::post('/locales/toggle/{locale}', [AdminLocalesController::class, 'toggle'])->name('locales.toggle');
Route::post('/locales/countries', [AdminLocalesController::class, 'countries'])->name('locales.countries');
Route::put('/metadata', [MetadataController::class, 'update'])->name('metadata.update');

Route::name('settings.')->prefix('settings')->middleware('admin')->group(function () {
    Route::put('/core/email', [SettingsCoreController::class, 'storeEmailSettings'])->name('core.email')->middleware('password.confirm.admin');
    Route::put('/core/app', [SettingsCoreController::class, 'storeAppSettings'])->name('core.app');
    Route::put('/core/maintenance', [SettingsCoreController::class, 'storeMaintenanceSettings'])->name('core.maintenance')->middleware('password.confirm.admin');
});
