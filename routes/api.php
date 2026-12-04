<?php

use App\Http\Controllers\Api\Admin\AdminInventoryController;
use App\Http\Controllers\Api\Admin\AdminMenuController;
use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReservationController;
use Illuminate\Support\Facades\Route;

// Public endpoints (accessible to anyone browsing the site)
Route::prefix('auth')->middleware('throttle:15,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

Route::get('/bootstrap', [ReservationController::class, 'bootstrap']);
Route::get('/menu', [MenuController::class, 'index']);
Route::get('/dining-areas', [ReservationController::class, 'diningAreas']);
Route::get('/reservations/availability', [ReservationController::class, 'checkAvailability']);

// Authenticated user endpoints (Patrons, Staff, and Admins)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/reservations', [ReservationController::class, 'index']);
    Route::post('/reservations', [ReservationController::class, 'store']);
    Route::get('/reservations/{reservationCode}', [ReservationController::class, 'show']);
    Route::post('/reservations/{reservationCode}/payments', [PaymentController::class, 'storeAdditionalPayment']);

    // Staff & Admin Operations
    Route::middleware('role:admin,staff')->prefix('admin')->group(function () {
        Route::get('/overview', [AdminReservationController::class, 'overview']);
        Route::get('/reservations', [AdminReservationController::class, 'index']);
        Route::post('/reservations/{id}/approve', [AdminReservationController::class, 'approve']);
        Route::post('/reservations/{id}/reject', [AdminReservationController::class, 'reject']);
        Route::post('/reservations/{id}/void', [AdminReservationController::class, 'void']);

        Route::get('/menu-items', [AdminMenuController::class, 'index']);
        Route::post('/menu-items', [AdminMenuController::class, 'store']);
        Route::match(['put', 'post'], '/menu-items/{id}', [AdminMenuController::class, 'update']);
        Route::patch('/menu-items/{id}/availability', [AdminMenuController::class, 'toggleAvailability']);
        Route::delete('/menu-items/{id}', [AdminMenuController::class, 'destroy']);

        Route::get('/inventory', [AdminInventoryController::class, 'index']);
        Route::post('/inventory', [AdminInventoryController::class, 'store']);
        Route::post('/inventory/transactions', [AdminInventoryController::class, 'storeTransaction']);
    });
});
