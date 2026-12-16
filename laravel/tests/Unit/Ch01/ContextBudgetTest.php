<?php

namespace Tests\Unit\Ch01;

use App\Support\ContextBudget;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** 1-2：指令 + 历史 + 资料 + 工具相关内容 + 输出预留 ≤ 可用预算。 */
class ContextBudgetTest extends TestCase
{
    public function test_sums_all_parts_against_the_limit(): void
    {
        $budget = new ContextBudget(8000);
        $parts = ['instructions' => 300, 'history' => 1200, 'materials' => 4000, 'tools' => 500, 'output_reserve' => 2000];

        $this->assertSame(8000, $budget->used($parts));
        $this->assertTrue($budget->fits($parts));
        $this->assertFalse($budget->fits(['materials' => 4001] + $parts));
    }

    public function test_remaining_tells_how_much_material_still_fits(): void
    {
        $budget = new ContextBudget(8000);

        $this->assertSame(5500, $budget->remaining(['instructions' => 500, 'output_reserve' => 2000]));
        $this->assertSame(-1, $budget->remaining(['materials' => 8001]));
    }

    public function test_rejects_unknown_part_and_negative_count(): void
    {
        $budget = new ContextBudget(100);

        try {
            $budget->used(['prompt' => 1]);
            $this->fail('未知预算项应被拒绝');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('未知的预算项', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $budget->used(['history' => -1]);
    }
}
