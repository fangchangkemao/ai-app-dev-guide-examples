<?php
// 6-7：模型给的排序不可信时返回 null，调用方退回原顺序。完整代码：laravel/app/Rag/LlmReranker.php

if (!is_array($ranking) || !array_is_list($ranking) || $ranking === []) {
    return null;
}
foreach ($ranking as $number) {
    if (!is_int($number) || $number < 1 || $number > $candidates) {
        return null;
    }
}
if (count(array_unique($ranking)) !== count($ranking)) {
    return null;
}

// 模型没列出的候选保持原来的先后，接在后面
return [...$ranking, ...array_values(array_diff(range(1, $candidates), $ranking))];
