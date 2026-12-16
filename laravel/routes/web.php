<?php

use App\Http\Controllers\CourseAssistantController;
use App\Http\Controllers\InstallIssueController;
use App\Http\Controllers\PostSummaryController;
use App\Http\Controllers\StreamSummaryController;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| 本仓库补充：本地演示用登录
|--------------------------------------------------------------------------
| 文章假定项目已有登录能力（路由带 auth 中间件）。全新的 Laravel 骨架没有登录页，
| 这里补一个只在 APP_ENV=local 生效的入口：访问 /login 即以演示用户登录。
| 不是文章内容，不要带到线上项目。
*/
Route::get('/login', function () {
    abort_unless(app()->environment('local'), 404);

    $user = User::firstOrCreate(
        ['email' => 'demo@example.com'],
        ['name' => 'Demo', 'password' => Str::random(32)],
    );
    Auth::login($user);

    return redirect('/ai/summary');
})->name('login');

/*
|--------------------------------------------------------------------------
| 2-4「Streaming：流式响应」需要合并的路由
|--------------------------------------------------------------------------
| 原文见 ch02-model-api/snippets/2-4.routes.example.php（已包含并替换 2-3 的 /ai/summary 路由）。
*/

// 打开页面不计入生成限流。
Route::view('/ai/summary', 'ai-summary')->middleware('auth');

Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/ai/summary', PostSummaryController::class);
    Route::post('/ai/summary/stream', StreamSummaryController::class);
});

/*
|--------------------------------------------------------------------------
| 第 4 章 Structured Output、第 5 章 Tool Calling
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/ai/install-issue', InstallIssueController::class);
    Route::post('/ai/assistant', CourseAssistantController::class);
});
