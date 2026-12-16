<?php
// 7-4：有计划的运行只能用计划里出现过的工具。完整代码：laravel/app/Agent/AgentRunner.php

if ($run->plan !== null && !in_array($name, array_column($run->plan, 'tool'), true)) {
    $this->saveResult($run, $call, ['error' => '这个工具不在计划里'], 'tool', $name);

    return true;
}
