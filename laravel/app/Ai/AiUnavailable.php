<?php

namespace App\Ai;

use RuntimeException;

/** 调用层没能给出结果，任务也没有提供降级结果。reason 是调用记录里的 error_type（如 http_503、timeout、deadline、quota_calls、output_blocked、unusable_response）。 */
final class AiUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $callId)
    {
        parent::__construct('模型结果不可用：'.$reason);
    }
}
