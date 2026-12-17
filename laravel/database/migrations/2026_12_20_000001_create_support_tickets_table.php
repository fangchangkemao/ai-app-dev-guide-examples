<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 10-6、10-7、10-9：工单表，以及 10-9 用来标记「哪些运行属于售后 Agent」的表。都是虚构的示例业务表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);            // draft | open | discarded
            $table->string('source', 20);            // handoff（10-6）| draft（10-7）| agent（10-9）
            $table->string('category', 20)->nullable();
            $table->string('title', 100);
            $table->text('body');
            $table->string('order_no', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('capstone_agent_runs', function (Blueprint $table) {
            $table->foreignId('agent_run_id')->primary()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capstone_agent_runs');
        Schema::dropIfExists('support_tickets');
    }
};
