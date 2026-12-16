<?php

namespace App\Providers;

use App\Tools\CoursePurchaseLookup;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
