<?php

use App\Modules\Order\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Modules\Order\Http\Controllers\Customer\OrderController;
use App\Modules\Order\Http\Controllers\DineIn\DineInOrderController;
use App\Modules\Order\Http\Controllers\Kitchen\KitchenController;
use Illuminate\Support\Facades\Route;

// Customer Order APIs (ORD-01 -> ORD-06)
Route::prefix('customer/orders')->middleware(['auth:sanctum', 'account.active', 'role:CUSTOMER'])->group(function () {
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/checkout', [OrderController::class, 'checkout']);
    Route::get('/{orderId}', [OrderController::class, 'show'])->whereNumber('orderId');
    Route::match(['post', 'put'], '/{orderId}/cancel', [OrderController::class, 'cancel'])->whereNumber('orderId');
});

// Admin & Staff Order APIs (ORD-07 -> ORD-13, ORD-DINE-01, Manual Payment Confirmation)
Route::prefix('admin/orders')->middleware(['auth:sanctum', 'account.active', 'role:ADMIN,STAFF'])->group(function () {
    Route::get('/', [AdminOrderController::class, 'index']);
    Route::post('/dine-in/open-table', [AdminOrderController::class, 'openDineInTable']);
    Route::get('/{orderId}', [AdminOrderController::class, 'show'])->whereNumber('orderId');
    Route::patch('/{orderId}/status', [AdminOrderController::class, 'updateStatus'])->whereNumber('orderId');
    Route::match(['post', 'put'], '/{orderId}/cancel', [AdminOrderController::class, 'cancel'])->whereNumber('orderId');
    Route::post('/{orderId}/confirm-payment', [AdminOrderController::class, 'confirmPayment'])->whereNumber('orderId');
});

// Dine-in Guest Self-ordering via Table QR (ORD-DINE-02, ORD-DINE-03)
Route::prefix('dine-in/{token}')->group(function () {
    Route::post('/items', [DineInOrderController::class, 'addItems']);
    Route::get('/tracking', [DineInOrderController::class, 'tracking']);
});

// FE Direct Dine-in Routes (supports fe/src/features/customer/order/services/dineInService.js)
Route::get('customer/orders/dine-in/{orderId}', [DineInOrderController::class, 'trackingByOrder'])->whereNumber('orderId');
Route::post('customer/orders/dine-in/{orderId}/items', [DineInOrderController::class, 'addItemsByOrder'])->whereNumber('orderId');
Route::get('orders/dine-in/{orderId}', [DineInOrderController::class, 'trackingByOrder'])->whereNumber('orderId');
Route::post('orders/dine-in/{orderId}/items', [DineInOrderController::class, 'addItemsByOrder'])->whereNumber('orderId');

// Kitchen Display System (KDS) APIs (KTC-01 -> KTC-03)
Route::prefix('kitchen')->middleware(['auth:sanctum', 'account.active', 'role:ADMIN,STAFF'])->group(function () {
    Route::get('/orders', [KitchenController::class, 'index']);
    Route::match(['put', 'patch'], '/orders/{orderId}/items/{dishId}/status', [KitchenController::class, 'updateItemStatus'])->whereNumber('orderId')->whereNumber('dishId');
    Route::match(['put', 'patch'], '/orders/{orderId}/dishes/{dishId}/status', [KitchenController::class, 'updateItemStatus'])->whereNumber('orderId')->whereNumber('dishId');
    Route::match(['put', 'patch'], '/orders/{orderId}/status', [KitchenController::class, 'updateOrderStatus'])->whereNumber('orderId');
    Route::match(['put', 'patch'], '/orders/{orderId}/items/{dishId}/serve', [KitchenController::class, 'serveItem'])->whereNumber('orderId')->whereNumber('dishId');
});

