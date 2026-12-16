<?php

namespace Tests\Feature\Ch03;

use Tests\TestCase;

/**
 * 3-6「Prompt 测试」：测试集在 ch03-prompt-engineering/testset.json。
 * 这里只做不请求模型的两步：模板检查、格式检查。事实检查要对照 pass_when 人工核实。
 */
class PromptTestSetTest extends TestCase
{
    private function cases(): array
    {
        return json_decode(file_get_contents(base_path('../ch03-prompt-engineering/testset.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_step_one_every_case_reaches_the_template_unchanged(): void
    {
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], array_column($this->cases(), 'id'));

        foreach ($this->cases() as $case) {
            $input = json_decode(buildSummaryPrompt($case['body'], $case['updates'])['input'], true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame($case['body'], $input['body'], "{$case['id']} 的首帖被改写");
            $this->assertSame($case['updates'], $input['updates'], "{$case['id']} 的补充丢失或被改写");
        }
    }

    public function test_step_two_format_check_catches_extra_explanation_on_case_e(): void
    {
        $e = collect($this->cases())->firstWhere('id', 'E');

        $this->assertTrue(fitsCard('信息不足') && '信息不足' === $e['expect_exact']);
        // 「输出了多余解释」：长度和换行都合格，只有逐字比对能发现
        $this->assertTrue(fitsCard('信息不足，帖子只有催促。'));
        $this->assertNotSame($e['expect_exact'], '信息不足，帖子只有催促。');
    }

    public function test_format_check_cannot_judge_facts(): void
    {
        // 3-1 开头那句误导读者的摘要：一行、60 字以内，格式检查照样通过
        $this->assertTrue(fitsCard('调低 Laravel 队列并发数，解决超时导致的邮件重复发送问题。'));
    }
}
