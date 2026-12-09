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
use App\Http\Controllers\Front\Store\Basket\BasketController;
use App\Http\Controllers\Front\Store\StoreController;
use Illuminate\Support\Facades\Route;

Route::prefix('/store')->name('front.')->group(function () {
    Route::get('/', [StoreController::class, 'index'])->name('store.index');
    if (config('features.domain_management')) {
        Route::get('/domains', [\App\Http\Controllers\Front\DomainSearchController::class, 'index'])->name('store.domains.index');
        Route::post('/domains/search', [\App\Http\Controllers\Front\DomainSearchController::class, 'search'])
            ->middleware('throttle:30,1')
            ->name('store.domains.search');
        Route::post('/domains/check', [\App\Http\Controllers\Front\DomainSearchController::class, 'check'])
            ->middleware('throttle:30,1')
            ->name('store.domains.check');
    }

    Route::prefix('/basket')->name('store.basket.')->group(function () {
        Route::get('/', [BasketController::class, 'show'])->middleware('throttle:basket-coupon')->name('show');
        Route::get('/checkout', [BasketController::class, 'showCheckout'])->name('checkout');
        Route::post('/checkout', [BasketController::class, 'processCheckout']);
        Route::post('/coupon', [BasketController::class, 'coupon'])->middleware('throttle:basket-coupon')->name('coupon');
        Route::delete('/coupon', [BasketController::class, 'removeCoupon'])->name('coupon.remove');
        Route::any('/add/{product}', [BasketController::class, 'addProduct'])->name('add');
        Route::post('/config/{product}/preview', [BasketController::class, 'previewConfig'])->name('config.preview');
        Route::get('/config/{product}', [BasketController::class, 'showConfigProduct'])->middleware('throttle:basket-coupon')->name('config');
        Route::post('/config/{product}', [BasketController::class, 'configProduct'])->middleware('throttle:basket-coupon');
        Route::delete('/remove/{product}', [BasketController::class, 'removeRow'])->name('remove');
        Route::post('/quantity/{product}', [BasketController::class, 'changeQuantity'])->name('quantity');
    });

    Route::get('/{group:slug}', [StoreController::class, 'group'])->name('store.group');
    Route::get('/{group:slug}/{subgroup:slug}', [StoreController::class, 'subgroup'])->name('store.subgroup');
});
