<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 第 10 章 实战项目：10-2 的对话表、10-4 的订单表。订单是虚构的示例业务表，不对应任何真实系统。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        // 一问一答存成一行：历史按「轮」裁剪，不会只剩半轮
        Schema::create('chat_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);          // pending | complete | failed
            $table->text('user_message');
            $table->text('assistant_message')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('order_no', 20)->unique();
            $table->string('item', 100);
            $table->string('status', 20);          // paid | shipped | delivered | cancelled
            $table->string('tracking_no', 40)->nullable();
            $table->timestamp('paid_at');
            $table->timestamp('shipped_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
        Schema::dropIfExists('chat_turns');
        Schema::dropIfExists('chats');
    }
};
