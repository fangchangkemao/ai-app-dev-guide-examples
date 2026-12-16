<?php
// 6-6：按名次融合两路检索结果。完整代码：laravel/app/Rag/RankFusion.php

$scores = [];
foreach ($rankings as $ranking) {
    foreach (array_values($ranking) as $index => $id) {
        $scores[$id] = ($scores[$id] ?? 0.0) + 1 / ($k + $index + 1);
    }
}
uksort($scores, static fn (int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);
