<?php
// 第 7 章：推进循环——先补工具结果，再查上限，最后才请求模型。完整代码：laravel/app/Agent/AgentRunner.php

while ($run->status === AgentRun::RUNNING) {
    // 先处理还没有结果的工具调用。上次中断在「模型已回复、工具还没执行」时，也从这里接上
    foreach ($this->unresolvedCalls($run->input) as $call) {
        if (!$this->handleCall($run, $call)) {
            return $run;
        }
    }

    if ($run->model_calls >= (int) config('services.agent.max_steps')) {
        return $this->stop($run, 'max_steps');
    }
    // 费用只能事后知道：这里拦的是「已经花到上限，不再发起下一次」
    if ($run->cost_usd >= (float) config('services.agent.max_cost_usd')) {
        return $this->stop($run, 'budget');
    }

    $this->callModel($run);
}

return $run;
