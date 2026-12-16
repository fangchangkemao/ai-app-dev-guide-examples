<?php
// 第 7 章：有副作用的工具先预检，再停下来等人确认。完整代码：laravel/app/Agent/AgentRunner.php

if ($tool instanceof RequiresConfirmation) {
    $refusal = $tool->precheck($parsed['arguments'], $run->user);
    if ($refusal !== null) {
        $this->saveResult($run, $call, $refusal, 'tool', $name);

        return true;
    }
    $run->pending_call = [
        'call_id' => $call['call_id'] ?? '',
        'name' => $name,
        'arguments' => $arguments,
        'summary' => $tool->summary($parsed['arguments']),
    ];
    $run->status = AgentRun::WAITING;
    $this->save($run, 'wait', $name);

    return false;
}
