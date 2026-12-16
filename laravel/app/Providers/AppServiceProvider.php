<?php

namespace App\Providers;

use App\Agent\AgentRunner;
use App\Rag\ByteUpperBoundTokenCounter;
use App\Rag\TokenCounter;
use App\Tools\CoursePurchaseLookup;
use App\Tools\CreateRefundRequest;
use App\Tools\ToolRegistry;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // 第 5 章：模型可以请求的工具只有这里登记的几个
        $this->app->singleton(ToolRegistry::class, fn (): ToolRegistry => new ToolRegistry(
            new CoursePurchaseLookup(),
        ));

        // 第 6 章：Token 计数的默认实现是字节数上界；接入真实分词器时改这里
        $this->app->bind(TokenCounter::class, ByteUpperBoundTokenCounter::class);

        // 第 7 章：Agent 有自己的工具清单——第 5 章的只读查询，加一个需要人确认的写入工具
        $this->app->when(AgentRunner::class)->needs(ToolRegistry::class)->give(fn (): ToolRegistry => new ToolRegistry(
            new CoursePurchaseLookup(),
            new CreateRefundRequest(),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
