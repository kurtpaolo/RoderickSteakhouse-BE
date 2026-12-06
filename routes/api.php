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
Route::middleware(['auth:sanctum', \App\Http\Middleware\EnsureAccountActive::class, \App\Http\Middleware\IdempotentMutation::class])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/reservations', [ReservationController::class, 'index']);
    Route::post('/reservations', [ReservationController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/reservations/{reservationCode}', [ReservationController::class, 'show']);
    Route::post('/reservations/{reservationCode}/payments', [PaymentController::class, 'storeAdditionalPayment'])->middleware('throttle:10,1');
    Route::post('/reservations/{reservationCode}/release-hold', [ReservationController::class, 'releaseHold']);
    Route::post('/reservations/{reservationCode}/requests', [ReservationController::class, 'submitRequest'])->middleware('throttle:10,1');

    // Staff & Admin Operations
    Route::middleware('role:admin,staff')->prefix('admin')->group(function () {
        Route::middleware('role:admin')->post('/payments/{id}/review', [\App\Http\Controllers\Api\Admin\AdminPaymentController::class, 'review']);
        Route::middleware('role:admin')->post('/payments/{id}/refund', [\App\Http\Controllers\Api\Admin\AdminPaymentController::class, 'refund']);
        Route::middleware('role:admin')->post('/reservations/{id}/service', [\App\Http\Controllers\Api\Admin\AdminServiceController::class, 'update']);
        Route::middleware('role:admin')->get('/free-tables', [AdminReservationController::class, 'freeTables']);
        Route::get('/operations', [AdminReservationController::class, 'operations']);
        Route::middleware('role:admin')->get('/overview', [AdminReservationController::class, 'overview']);
        Route::middleware('role:admin')->get('/reservations', [AdminReservationController::class, 'index']);
        Route::middleware('role:admin')->post('/reservations/{id}/approve', [AdminReservationController::class, 'approve']);
        Route::middleware('role:admin')->post('/reservations/{id}/reject', [AdminReservationController::class, 'reject']);
        Route::middleware('role:admin')->post('/reservations/{id}/void', [AdminReservationController::class, 'void']);
        Route::middleware('role:admin')->post('/reservation-requests/{requestId}/resolve', [AdminReservationController::class, 'resolveRequest']);

        Route::get('/menu-items', [AdminMenuController::class, 'index']);
        Route::middleware('role:admin')->post('/menu-items', [AdminMenuController::class, 'store']);
        Route::middleware('role:admin')->match(['put', 'post'], '/menu-items/{id}', [AdminMenuController::class, 'update']);
        Route::patch('/menu-items/{id}/availability', [AdminMenuController::class, 'toggleAvailability']);
        Route::middleware('role:admin')->delete('/menu-items/{id}', [AdminMenuController::class, 'destroy']);

        Route::get('/inventory', [AdminInventoryController::class, 'index']);
        Route::post('/inventory/transactions', [AdminInventoryController::class, 'storeTransaction']);
    });
});
