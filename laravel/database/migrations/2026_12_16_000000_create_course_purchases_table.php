<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 第 5 章 Tool Calling 示例用的最小业务表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('course_slug', 100);
            $table->timestamp('purchased_at');
            $table->timestamps();
            $table->unique(['user_id', 'course_slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_purchases');
    }
};
