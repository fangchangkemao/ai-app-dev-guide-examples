<?php

use App\Capstone\AfterSalesController;
use App\Capstone\ChatController;
use App\Capstone\ErrorExplainController;
use App\Capstone\FeedbackController;
use App\Capstone\OrderAssistantController;
use App\Capstone\SupportController;
use App\Http\Controllers\AgentRunController;
use App\Http\Controllers\AiAuditController;
use App\Http\Controllers\CourseAssistantController;
use App\Http\Controllers\InstallIssueController;
use App\Http\Controllers\KbAnswerController;
use App\Http\Controllers\PostSummaryController;
use App\Http\Controllers\StreamSummaryController;
use App\Http\Controllers\SummaryTaskController;
use App\Http\Controllers\SupportTeamController;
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

/*
|--------------------------------------------------------------------------
| 第 6 章 RAG
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/ai/kb/answer', KbAnswerController::class);
});

/*
|--------------------------------------------------------------------------
| 第 7 章 AI Agent
|--------------------------------------------------------------------------
| 发起和确认会触发模型调用，计入限流；查看进度不计。
*/
Route::middleware('auth')->group(function () {
    Route::get('/ai/agent/runs/{run}', [AgentRunController::class, 'show']);
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/ai/agent/runs', [AgentRunController::class, 'store']);
        Route::post('/ai/agent/runs/{run}/confirm', [AgentRunController::class, 'confirm']);
    });
});

// 7-7 多智能体协作：协调者 + 只读专员，同步返回
Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('/ai/support/ask', SupportTeamController::class);
});

/*
|--------------------------------------------------------------------------
| 第 9 章 AI 应用工程化
|--------------------------------------------------------------------------
| 9-2：提交摘要任务计入限流，查询状态不计。9-8：审计记录只有查询，没有写入的路由。
*/
Route::middleware('auth')->group(function () {
    Route::get('/ai/summary-tasks/{task}', [SummaryTaskController::class, 'show']);
    Route::post('/ai/summary-tasks', [SummaryTaskController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/ai/audit', AiAuditController::class);
});

/*
|--------------------------------------------------------------------------
| 第 10 章 实战项目
|--------------------------------------------------------------------------
| 会请求模型的接口计入限流；页面、建对话、看对话不计。
*/
Route::middleware('auth')->group(function () {
    Route::view('/ai/kb', 'kb');                                   // 10-5
    Route::post('/ai/chats', [ChatController::class, 'store']);    // 10-2
    Route::get('/ai/chats/{chat}', [ChatController::class, 'show']);
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/ai/explain-error', ErrorExplainController::class);          // 10-1
        Route::post('/ai/chats/{chat}/messages', [ChatController::class, 'send']); // 10-2
        Route::post('/ai/feedback/analyze', FeedbackController::class);           // 10-3
        Route::post('/ai/orders/ask', OrderAssistantController::class);           // 10-4
        Route::post('/ai/desk/ask', [SupportController::class, 'ask']);           // 10-6
        Route::post('/ai/chats/{chat}/ticket-draft', [SupportController::class, 'draft']); // 10-7
        Route::post('/ai/after-sales/runs', [AfterSalesController::class, 'store']);        // 10-9
        Route::post('/ai/after-sales/runs/{run}/confirm', [AfterSalesController::class, 'confirm']);
    });
    Route::post('/ai/tickets/{ticket}/confirm', [SupportController::class, 'confirm']); // 10-7：确认草稿不请求模型
    Route::get('/ai/after-sales/runs/{run}', [AfterSalesController::class, 'show']);    // 10-9
});
