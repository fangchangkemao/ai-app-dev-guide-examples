<?php

// 这一组替换上一节在 routes/web.php 中添加的 /ai/summary 路由。
use App\Http\Controllers\PostSummaryController;
use App\Http\Controllers\StreamSummaryController;
use Illuminate\Support\Facades\Route;

// 打开页面不计入生成限流。
Route::view('/ai/summary', 'ai-summary')->middleware('auth');

Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/ai/summary', PostSummaryController::class);
    Route::post('/ai/summary/stream', StreamSummaryController::class);
});
