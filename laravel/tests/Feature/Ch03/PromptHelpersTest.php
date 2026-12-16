<?php

namespace Tests\Feature\Ch03;

use InvalidArgumentException;
use Tests\TestCase;

/**
 * 第 3 章：fitsCard()（3-2）、buildSummaryPrompt()（3-5）、Prompt 测试第一步（3-6）。
 * 都不请求模型。
 */
class PromptHelpersTest extends TestCase
{
    public function test_fits_card(): void
    {
        $this->assertTrue(fitsCard('支付回调地址改正后新订单正常，旧订单待处理'));
        $this->assertTrue(fitsCard(str_repeat('字', 60)));
        $this->assertFalse(fitsCard(str_repeat('字', 61)), '超过 60 个字符');
        $this->assertFalse(fitsCard("第一行\n第二行"), '含换行');
        $this->assertFalse(fitsCard("   \t"), '只有空白');
        $this->assertFalse(fitsCard(''), '空字符串');
        $this->assertTrue(fitsCard('abc', 3));
        $this->assertFalse(fitsCard('abcd', 3));
    }

    public function test_build_summary_prompt_matches_article_output(): void
    {
        $prompt = buildSummaryPrompt(
            '订单支付后仍显示待支付。',
            ['清缓存没用。', '改完回调地址，新订单正常，旧订单还没处理。']
        );

        // 原文「应该看到」的输出：ch03-prompt-engineering/snippets/3-5.expected-input.json
        $expected = trim(file_get_contents(base_path('../ch03-prompt-engineering/snippets/3-5.expected-input.json')));
        $this->assertSame($expected, $prompt['input']);
        $this->assertSame('post-summary-v1', $prompt['version']);
        $this->assertStringContainsString('最多 60 个字符', $prompt['instructions']);
    }

    public function test_limit_comes_from_config_and_is_shared_with_fits_card(): void
    {
        config(['services.summary.max_chars' => 40]);

        $this->assertStringContainsString('最多 40 个字符', buildSummaryPrompt('首帖')['instructions']);
        $this->assertFalse(fitsCard(str_repeat('字', 41), config('services.summary.max_chars', 60)));
    }

    public function test_trims_body_and_drops_blank_updates(): void
    {
        $data = json_decode(buildSummaryPrompt("  首帖 \n", ['  ', ' 补充一 ', ''])['input'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['body' => '首帖', 'updates' => ['补充一']], $data);
    }

    public function test_rejects_empty_body(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('首帖不能为空');

        buildSummaryPrompt("  \n");
    }

    public function test_rejects_non_string_update(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('补充内容必须是文本');

        buildSummaryPrompt('首帖', [['嵌套']]);
    }

    public function test_prompt_test_case_d_keeps_updates(): void
    {
        // 3-6 第一步的检查，原文见 ch03-prompt-engineering/snippets/3-6.prompt-test-check.snippet.php
        $p = buildSummaryPrompt('无法登录', ['手机已恢复，桌面仍失败']);
        $data = json_decode($p['input'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['手机已恢复，桌面仍失败'], $data['updates']);
    }

    public function test_exercise_quotes_and_newlines_survive_encoding(): void
    {
        // 3-5 本节练习：没有补充时 updates 是空数组；带双引号和换行的正文编码后再解码能还原
        $body = "他说\"连不上\"\n第二行";
        $data = json_decode(buildSummaryPrompt("  {$body}  ")['input'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['body' => $body, 'updates' => []], $data);
    }

    public function test_article_3_4_material_is_exactly_what_the_template_sends(): void
    {
        $expected = trim(file_get_contents(base_path('../ch03-prompt-engineering/snippets/3-4.material.example.json')));
        $prompt = buildSummaryPrompt('订单支付成功，后台却一直显示待支付。', ['清缓存没用。查到回调地址写错了，改完后新订单正常，旧订单还没处理。']);

        $this->assertSame($expected, $prompt['input']);
    }
}
