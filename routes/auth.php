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

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\TwoFactorAuthenticationController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Middleware\EnsurePasskeysEnabled;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Http\Controllers\PasskeyConfirmationController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;

Route::get('/register', [RegisterController::class, 'showForm'])
    ->middleware('guest')
    ->name('register');

Route::post('/register', [RegisteredUserController::class, 'store'])
    ->middleware(['guest', 'throttle:register']); // no mass account creation

Route::get('/register/confirm/{token}', [RegisteredUserController::class, 'showConfirm'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('register.confirm');

Route::post('/register/confirm/{token}', [RegisteredUserController::class, 'confirm'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('register.confirm.store');

Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware('guest');

Route::get('/login', [LoginController::class, 'showForm'])
    ->middleware('guest')
    ->name('login');

Route::middleware(EnsurePasskeysEnabled::class)->group(function () {
    Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'index'])->middleware(['guest:web', 'throttle:passkey-login'])->name('passkey.login-options');
    Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])->middleware(['guest:web', 'throttle:passkey-login'])->name('passkey.login');
    Route::get('/passkeys/confirm/options', [PasskeyConfirmationController::class, 'index'])->middleware(['auth:web', 'throttle:passkey-confirm'])->name('passkey.confirm-options');
    Route::post('/passkeys/confirm', [PasskeyConfirmationController::class, 'store'])->middleware(['auth:web', 'throttle:passkey-confirm'])->name('passkey.confirm');
});

Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->middleware('auth:web')->name('password.confirm');
Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])->middleware(['auth:web', 'throttle:profile-secret'])->name('password.confirm.store');

Route::get('/forgot-password', [PasswordResetLinkController::class, 'showForm'])
    ->middleware('guest')
    ->name('password.request');

Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
    ->middleware(['guest', 'throttle:password-email'])->name('password.email'); // no mail bombing

Route::get('/reset-password/{token}', [NewPasswordController::class, 'showForm'])
    ->middleware('guest')
    ->name('password.reset');
Route::post('/reset-password', [NewPasswordController::class, 'store'])
    ->middleware(['guest', 'throttle:password-store'])
    ->name('password.store');

Route::get('/verify-email/{id}/{hash}', VerifyEmailController::class)
    ->middleware(['auth', 'signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::get('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
    ->middleware(['auth', 'throttle:6,1'])
    ->name('verification.send');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');
Route::get('/2fa', [TwoFactorAuthenticationController::class, 'show'])
    ->middleware('auth')
    ->name('auth.2fa');
Route::post('/2fa/email', [TwoFactorAuthenticationController::class, 'sendEmailCode'])
    ->middleware(['auth', 'throttle:3,1'])
    ->name('auth.2fa.email');
Route::post('/2fa/reset', [TwoFactorAuthenticationController::class, 'reset'])
    ->middleware(['auth', 'throttle:6,1'])
    ->name('auth.2fa.reset');
Route::post('/2fa', [TwoFactorAuthenticationController::class, 'verify'])
    ->middleware(['auth', 'throttle:profile-secret']);
