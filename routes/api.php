<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Middleware\EnsureIdempotency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

// Bắt buộc gửi kèm Bearer Token hợp lệ của Sanctum
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/orders', [OrderController::class, 'store'])
        ->middleware(['throttle:create-order', EnsureIdempotency::class]);

    Route::apiResource('orders', OrderController::class)->except(['store']);
});

// tạo token
Route::post('/tokens/create', function (Request $request) {
    $request->validate([
        'token_name' => ['required', 'string', 'max:255'],
    ]);

    $token = $request->user()->createToken($request->token_name);

    return ['token' => $token->plainTextToken];
})->middleware(['auth:sanctum', 'throttle:token-create']);
