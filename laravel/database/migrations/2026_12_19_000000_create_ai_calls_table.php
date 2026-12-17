<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 9-5 Observability：调用记录。只有标识、计数和哈希，没有输入输出原文。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('task', 50);
            $table->string('status', 20);                 // ok | cache | failed | blocked | over_quota
            $table->boolean('degraded')->default(false);   // 返回给业务代码的是不是降级结果
            $table->string('model', 100)->nullable();      // 最后一次请求用的模型；没有请求模型时为空
            $table->string('prompt_version', 50);
            $table->char('input_hash', 64);                // 脱敏后输入的 SHA-256
            $table->unsignedInteger('attempts')->default(0); // 发出的请求数，重试和换模型都算
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('cached_input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->double('cost_usd')->nullable();        // 空 = 未知，不是 0
            $table->unsignedInteger('elapsed_ms');
            $table->boolean('passed_check')->nullable();   // 任务自带检查的结果；没有检查或没有输出时为空
            $table->string('response_id', 100)->nullable();
            $table->string('error_type', 50)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'task', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_calls');
    }
};
