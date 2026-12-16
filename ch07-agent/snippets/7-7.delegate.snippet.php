<?php
// 7-7：协调者的一次委派。专员只收到 question。完整代码：laravel/app/Agent/Team/Coordinator.php

$question = is_array($arguments) && array_keys($arguments) === ['question'] ? $arguments['question'] : null;
if (!is_string($question) || trim($question) === '' || mb_strlen($question) > 1000) {
    return ['error' => '参数只能有 question，且不能为空或过长'];
}

$trace[] = ['agent' => 'coordinator', 'type' => 'delegate', 'name' => $specialist->name];

return $specialist->answer($question, $user, $budget, $trace);
