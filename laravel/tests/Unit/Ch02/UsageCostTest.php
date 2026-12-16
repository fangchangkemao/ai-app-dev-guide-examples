<?php

namespace Tests\Unit\Ch02;

use App\Support\UsageCost;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 2-6「成本控制」。单价是文章里的教学假设，不是真实报价。 */
class UsageCostTest extends TestCase
{
    private const PRICE = ['input' => 2, 'cached_input' => 0.2, 'output' => 8];

    public function test_matches_the_worked_example_in_the_article(): void
    {
        // 输入 10000（其中 6000 命中缓存），输出 1000 → 0.008 + 0.0012 + 0.008 = 0.0172 美元
        $this->assertEqualsWithDelta(0.0172, UsageCost::estimate(10000, 6000, 1000, self::PRICE), 1e-12);
    }

    public function test_cached_input_is_a_subset_of_input(): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageCost::estimate(100, 101, 0, self::PRICE);
    }

    public function test_task_cost_is_unknown_when_any_attempt_has_unknown_usage(): void
    {
        $done = ['input' => 10000, 'cached_input' => 6000, 'output' => 1000];

        // 第一次超时、用量未知，第二次完成：不能只把第二次当作任务费用
        $this->assertNull(UsageCost::estimateTask([null, $done], self::PRICE));
        $this->assertEqualsWithDelta(0.0344, UsageCost::estimateTask([$done, $done], self::PRICE), 1e-12);
    }
}
