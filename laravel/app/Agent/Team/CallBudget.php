<?php

namespace App\Agent\Team;

/** 7-7：协调者和所有专员共用的一份模型调用额度。谁用掉一次，大家都少一次。 */
final class CallBudget
{
    private int $used = 0;

    public function __construct(private readonly int $max)
    {
    }

    /** 还有额度就记一次并返回 true；用完了返回 false，调用方不得再请求模型。 */
    public function take(): bool
    {
        if ($this->used >= $this->max) {
            return false;
        }
        $this->used++;

        return true;
    }

    public function used(): int
    {
        return $this->used;
    }
}
