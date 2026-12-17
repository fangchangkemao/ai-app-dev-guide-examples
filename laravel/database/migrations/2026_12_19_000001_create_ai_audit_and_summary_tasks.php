<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 9-8 审计表；9-2 摘要任务表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();           // 谁发起的。不跟着用户删除
            $table->foreignId('ai_call_id')->constrained('ai_calls'); // 对应哪一条调用记录（9-5）
            $table->string('task', 50);
            $table->string('outcome', 20);                          // 与 ai_calls.status 相同
            $table->string('model', 100)->nullable();
            $table->string('prompt_version', 50);
            $table->char('input_hash', 64);
            $table->json('sources');                                // 让模型看了哪些内容：标识，不是原文
            $table->json('redactions');                             // 发送前换掉了哪几种内容、各几处
            $table->json('violations');                             // 输出检查没通过的原因
            $table->timestamp('created_at');
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('summary_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);          // queued | running | done | failed
            $table->text('body');                  // 首帖
            $table->json('updates');               // 楼主补充
            $table->string('summary', 200)->nullable();
            $table->string('source', 20)->nullable(); // model | cache | degraded（9-9）
            $table->string('error', 50)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('summary_tasks');
        Schema::dropIfExists('ai_audit_logs');
    }
};
