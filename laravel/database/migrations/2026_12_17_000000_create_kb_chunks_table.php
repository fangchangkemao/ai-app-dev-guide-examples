<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 第 6 章 RAG：知识库片段与向量；users 加一个区分受众用的标记。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kb_chunks', function (Blueprint $table) {
            $table->id();
            $table->string('document', 200);       // 来源文档标识
            $table->string('title', 200);
            $table->string('audience', 20);        // public | moderators，与 3-4 的 visibility 取值相同
            $table->string('heading', 500);        // 标题路径，如「安装 > 数据库」
            $table->unsignedInteger('start_line'); // 在来源文档中的起止行
            $table->unsignedInteger('end_line');
            $table->text('content');
            $table->json('embedding');
            $table->string('embedding_model', 100); // 不同模型的向量不能混着比
            $table->timestamps();
            $table->index(['audience', 'embedding_model']);
            $table->index('document');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_moderator')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_moderator');
        });
        Schema::dropIfExists('kb_chunks');
    }
};
