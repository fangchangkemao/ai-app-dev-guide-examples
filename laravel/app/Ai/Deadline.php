<?php

namespace App\Ai;

use Illuminate\Support\Carbon;

/** 9-3：整个任务的总截止时间。每次请求的超时、每次等待都先问它还剩多少。 */
final class Deadline
{
    private function __construct(private readonly Carbon $at)
    {
    }

    public static function in(int $seconds): self
    {
        return new self(Carbon::now()->addSeconds($seconds));
    }

    public function remainingMs(): int
    {
        return max(0, (int) Carbon::now()->diffInMilliseconds($this->at, false));
    }
}
