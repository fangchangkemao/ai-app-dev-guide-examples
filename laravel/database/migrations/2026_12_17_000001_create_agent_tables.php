<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 第 7 章 AI Agent：运行状态、每步记录，以及示例里唯一有副作用的业务表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('course_slug', 100);
            $table->string('reason', 200);
            $table->string('status', 20)->default('pending_review');
            $table->timestamps();
            $table->unique(['user_id', 'course_slug']);
        });

        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30);                 // running | waiting_confirmation | completed | stopped
            $table->string('stop_reason', 30)->nullable(); // max_steps | budget | cost_unknown | repeated_call | incomplete
            $table->json('input');                         // 发给模型的全部输入项：恢复时从这里继续
            $table->unsignedInteger('model_calls')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->double('cost_usd')->default(0);
            $table->json('pending_call')->nullable();      // 等人确认的那次工具调用
            $table->text('answer')->nullable();
            $table->timestamps();
        });

        Schema::create('agent_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);  // model | tool | wait | confirm | stop
            $table->string('name', 100)->nullable();
            $table->json('detail')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_steps');
        Schema::dropIfExists('agent_runs');
        Schema::dropIfExists('refund_requests');
    }
};
