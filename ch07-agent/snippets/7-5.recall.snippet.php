<?php
// 7-5：长期记忆放回上下文——只取这个用户的，最近的在前，装到预算为止。完整代码：laravel/app/Agent/MemoryStore.php

$memories = AgentMemory::query()->where('user_id', $user->id)->orderByDesc('updated_at')->orderByDesc('id')->get();
foreach ($memories as $memory) {
    $line = "- {$memory->key}：{$memory->content}";
    $cost = $this->counter->count($line."\n");
    if ($used + $cost > $budgetTokens) {
        continue;
    }
    $lines[] = $line;
    $used += $cost;
}
