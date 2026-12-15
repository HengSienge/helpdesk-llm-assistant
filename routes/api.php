<?php

use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\UsageController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::get('/tickets', [TicketController::class, 'index']);
Route::post('/tickets', [TicketController::class, 'store']);
Route::get('/tickets/{ticket}', [TicketController::class, 'show']);
Route::post('/tickets/{ticket}/reply/stream', [TicketController::class, 'streamReply']);

Route::get('/usage/summary', [UsageController::class, 'summary']);
