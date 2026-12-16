<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 7-4 Planning：运行带上它的计划。7-5 Memory：跨运行保留的用户信息。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->json('plan')->nullable(); // [{tool, purpose}]；没有计划的运行为 null
        });

        Schema::create('agent_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 64);
            $table->string('content', 500);
            $table->foreignId('agent_run_id')->nullable()->constrained()->nullOnDelete(); // 哪次运行写下的
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_memories');
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropColumn('plan');
        });
    }
};
