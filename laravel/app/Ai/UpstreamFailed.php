<?php

namespace App\Ai;

use RuntimeException;
use Throwable;

/** 一个模型上的尝试结束了，仍没有拿到结果。 */
final class UpstreamFailed extends RuntimeException
{
    public const DEADLINE = 'deadline';

    /**
     * @param int $attempts 实际发出了几次请求
     * @param bool $tryNextModel 要不要再试下一个模型；不重试的状态码、余额与花费 / 用量上限类 429、总时间用完时为 false
     * @param string $reason 写进调用记录的失败类型：deadline、timeout、http_429 等，不含上游正文
     */
    public function __construct(
        public readonly int $attempts,
        public readonly bool $tryNextModel,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
