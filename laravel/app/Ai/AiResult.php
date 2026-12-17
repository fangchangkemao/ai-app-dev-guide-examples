<?php

namespace App\Ai;

/** 调用层的返回值。source 说明这段文字是哪来的，业务代码据此决定怎么展示。 */
final class AiResult
{
    public const MODEL = 'model';

    public const CACHE = 'cache';

    public const DEGRADED = 'degraded';

    /**
     * @param string|null $model 实际产生结果的模型；缓存命中和降级时为 null
     * @param bool|null $passedCheck 任务自带检查的结果；任务没带检查或没有模型输出时为 null
     */
    public function __construct(
        public readonly string $text,
        public readonly string $source,
        public readonly ?string $model,
        public readonly ?bool $passedCheck,
        public readonly int $callId,
    ) {
    }
}
