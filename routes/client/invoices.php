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
use App\Http\Controllers\Front\Billing\InvoiceController;
use Illuminate\Support\Facades\Route;

Route::prefix('/client')->name('front.')->group(function () {
    Route::prefix('/invoices')->name('invoices')->middleware(['auth'])->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('.index');
        Route::post('/export', [InvoiceController::class, 'export'])->name('.export');
        Route::get('/{invoice}', [InvoiceController::class, 'show'])->name('.show');
        Route::get('/{invoice}/download', [InvoiceController::class, 'download'])->name('.download');
        Route::get('/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('.pdf');
        Route::get('/{invoice}/pay/{gateway}', [InvoiceController::class, 'pay'])->name('.pay');
        Route::post('/{invoice}/balance', [InvoiceController::class, 'balance'])->name('.balance');
    });
});
