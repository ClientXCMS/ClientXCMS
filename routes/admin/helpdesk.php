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

use App\Http\Controllers\Admin\Helpdesk\HelpdeskSettingsController;
use App\Http\Controllers\Admin\Helpdesk\Support\DepartmentController;
use App\Http\Controllers\Admin\Helpdesk\Support\TicketController;
use Illuminate\Support\Facades\Route;

Route::name('helpdesk.')->prefix('/helpdesk')->group(function () {
    Route::delete('/tickets/{ticket}/messages/{message}/delete', [TicketController::class, 'destroyMessage'])->name('tickets.messages.destroy');
    Route::post('/tickets/{ticket}/messages/{message}/update', [TicketController::class, 'updateMessage'])->name('tickets.messages.update');
    Route::delete('/tickets/{ticket}/close', [TicketController::class, 'close'])->name('tickets.close');
    Route::post('/tickets/{ticket}/reopen', [TicketController::class, 'reopen'])->name('tickets.reopen');
    Route::get('/tickets/{ticket}/download/{attachment}', [TicketController::class, 'download'])->name('tickets.download');
    Route::post('/tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('tickets.reply');
    Route::post('/tickets/{ticket}/comments', [TicketController::class, 'addComment'])->name('tickets.comments');
    Route::delete('/tickets/{ticket}/comments/{comment}', [TicketController::class, 'deleteComment'])->name('tickets.comments.delete');
    Route::get('/tickets/statistics', [TicketController::class, 'statistics'])->name('tickets.statistics');
    Route::resource('/tickets', TicketController::class)->names('tickets')->except('edit');
    Route::resource('/departments', DepartmentController::class)->names('departments')->except('edit');
});

Route::name('settings.')->prefix('settings')->middleware('admin')->group(function () {
    Route::get('/helpdesk/settings', [HelpdeskSettingsController::class, 'showSettings'])->name('helpdesk');
    Route::put('/helpdesk/settings', [HelpdeskSettingsController::class, 'storeSettings'])->middleware('password.confirm.admin');
});
