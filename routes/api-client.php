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

use App\Http\Controllers\Api\Client\AuthController;
use App\Http\Controllers\Api\Client\InvoiceController;
use App\Http\Controllers\Api\Client\PaymentMethodController;
use App\Http\Controllers\Api\Client\ProfileController;
use App\Http\Controllers\Api\Client\ServiceController;
use App\Http\Controllers\Api\Client\TicketController;
use App\Http\Middleware\AuthorizeClientApi;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Client API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for the client application.
| These routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group with Sanctum authentication.
|
*/

// Public authentication routes (no auth required)

Route::prefix('auth')->name('auth.')->middleware('throttle:10,1')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register')->name('register');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-email')->name('forgot-password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-store')->name('reset-password');
});

// Protected routes (auth required)
Route::middleware(['auth:sanctum', AuthorizeClientApi::class])->group(function () {
    // Auth
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::middleware(['abilities:2fa:pending', 'throttle:6,1,api-2fa-verify'])
        ->post('/auth/2fa/verify', [AuthController::class, 'verify2fa'])
        ->name('auth.2fa.verify');
    Route::middleware(['abilities:2fa:pending', 'throttle:3,1,api-2fa-email'])
        ->post('/auth/2fa/email', [AuthController::class, 'sendTwoFactorEmailCode'])
        ->name('auth.2fa.email');

    Route::middleware('abilities:client-api')->group(function () {
        // Profile
        Route::prefix('profile')->name('profile.')->group(function () {
            Route::get('/', [ProfileController::class, 'show'])->name('show');
            Route::put('/', [ProfileController::class, 'update'])->name('update');
            Route::put('/fiscal', [ProfileController::class, 'updateFiscal'])->name('fiscal.update');
            Route::put('/password', [ProfileController::class, 'password'])->middleware('throttle:profile-secret')->name('password');
            Route::get('/2fa/setup', [ProfileController::class, 'setup2fa'])->name('2fa.setup');
            Route::post('/2fa', [ProfileController::class, 'toggle2fa'])->middleware('throttle:profile-secret')->name('2fa');
            Route::post('/2fa/recovery-codes', [ProfileController::class, 'recoveryCodes'])->middleware('throttle:profile-secret')->name('2fa.recovery-codes');
            Route::post('/security-question', [ProfileController::class, 'saveSecurityQuestion'])->middleware('throttle:profile-secret')->name('security-question');
            Route::delete('/', [ProfileController::class, 'deleteAccount'])->middleware('throttle:profile-secret')->name('delete');
        });

        // Tickets
        Route::prefix('tickets')->name('tickets.')->group(function () {
            Route::get('/', [TicketController::class, 'index'])->name('index');
            Route::post('/', [TicketController::class, 'store'])->middleware('throttle:ticket-message')->name('store');
            Route::get('/departments', [TicketController::class, 'departments'])->name('departments');
            Route::get('/{ticket}', [TicketController::class, 'show'])->name('show');
            Route::post('/{ticket}/reply', [TicketController::class, 'reply'])->middleware('throttle:ticket-message')->name('reply');
            Route::post('/{ticket}/close', [TicketController::class, 'close'])->middleware('throttle:ticket-status')->name('close');
            Route::post('/{ticket}/reopen', [TicketController::class, 'reopen'])->middleware('throttle:ticket-status')->name('reopen');
            Route::get('/{ticket}/attachments/{attachment}', [TicketController::class, 'downloadAttachment'])->name('attachment');
        });

        // Invoices
        Route::prefix('invoices')->name('invoices.')->group(function () {
            Route::get('/', [InvoiceController::class, 'index'])->name('index');
            Route::get('/{invoice}', [InvoiceController::class, 'show'])->name('show');
            Route::get('/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('pdf');
            Route::get('/{invoice}/download', [InvoiceController::class, 'download'])->name('download');
            Route::post('/{invoice}/pay/{gateway}', [InvoiceController::class, 'pay'])->name('pay');
            Route::post('/{invoice}/balance', [InvoiceController::class, 'balance'])->name('balance');
        });

        // Services
        Route::prefix('services')->name('services.')->group(function () {
            Route::get('/', [ServiceController::class, 'index'])->name('index');
            Route::get('/{service}', [ServiceController::class, 'show'])->name('show');
        });

        // Payment Methods
        Route::prefix('payment-methods')->name('payment-methods.')->group(function () {
            Route::get('/', [PaymentMethodController::class, 'index'])->name('index');
            Route::get('/gateways', [PaymentMethodController::class, 'gateways'])->name('gateways');
            Route::post('/{gateway}', [PaymentMethodController::class, 'add'])->middleware('throttle:payment-method-add')->name('add');
            Route::put('/{source}/default', [PaymentMethodController::class, 'setDefault'])->name('default');
            Route::delete('/{source}', [PaymentMethodController::class, 'delete'])->name('delete');
        });
    });
});
