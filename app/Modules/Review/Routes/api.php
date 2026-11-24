<?php

use App\Modules\Review\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Modules\Review\Http\Controllers\Customer\ReviewController as CustomerReviewController;
use Illuminate\Support\Facades\Route;

// 1. Public Dish Reviews & Rating Summary (REV-01)
Route::prefix('customer')->group(function () {
    Route::get('/dishes/{dishId}/reviews', [CustomerReviewController::class, 'indexByDish'])->whereNumber('dishId');
});

// 2. Customer Review Management APIs (REV-02 -> REV-05)
Route::prefix('customer')->middleware(['auth:sanctum', 'account.active', 'role:CUSTOMER'])->group(function () {
    Route::post('/dishes/{dishId}/reviews', [CustomerReviewController::class, 'store'])->whereNumber('dishId');
    Route::get('/reviews/my', [CustomerReviewController::class, 'myReviews']);
    Route::put('/reviews/{reviewId}', [CustomerReviewController::class, 'update']);
    Route::delete('/reviews/{reviewId}', [CustomerReviewController::class, 'destroy']);
});

// 3. Admin & Staff Review Moderation APIs (REV-06 -> REV-11)
Route::prefix('admin/reviews')->middleware(['auth:sanctum', 'account.active', 'role:ADMIN,STAFF'])->group(function () {
    Route::get('/', [AdminReviewController::class, 'index']);
    Route::get('/flagged', [AdminReviewController::class, 'flagged']);
    Route::post('/flagged/auto-hide', [AdminReviewController::class, 'autoHideFlagged']);
    Route::post('/{reviewId}/reply', [AdminReviewController::class, 'reply']);
    Route::patch('/{reviewId}/visibility', [AdminReviewController::class, 'toggleVisibility']);
    Route::delete('/{reviewId}', [AdminReviewController::class, 'destroy']);
});
