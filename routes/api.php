<?php

declare(strict_types=1);

use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ResourceController;
use Illuminate\Support\Facades\Route;

Route::get('resources/{id}', ResourceController::class);
Route::post('resources/{id}/reservations', [ReservationController::class, 'store']);
Route::post('reservations/{id}/confirm', [ReservationController::class, 'confirm']);
Route::delete('reservations/{id}', [ReservationController::class, 'destroy']);
