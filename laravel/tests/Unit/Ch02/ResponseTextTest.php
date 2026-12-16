<?php

namespace Tests\Unit\Ch02;

use App\Support\ResponseText;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ResponseTextTest extends TestCase
{
    private function message(array $content): array
    {
        return ['type' => 'message', 'content' => $content];
    }

    public function test_joins_output_text_parts_and_skips_non_message_items(): void
    {
        $text = ResponseText::extract([
            'status' => 'completed',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                $this->message([
                    ['type' => 'output_text', 'text' => '要点一。'],
                    ['type' => 'output_text', 'text' => '要点二。'],
                ]),
            ],
        ]);

        $this->assertSame('要点一。要点二。', $text);
    }

    public function test_rejects_response_that_is_not_completed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('模型响应未完成');

        ResponseText::extract(['status' => 'incomplete', 'output' => []]);
    }

    public function test_rejects_refusal(): void
    {
        $this->expectExceptionMessage('模型拒绝了本次请求');

        ResponseText::extract([
            'status' => 'completed',
            'output' => [$this->message([['type' => 'refusal', 'refusal' => '无法协助']])],
        ]);
    }

    public function test_rejects_empty_text(): void
    {
        $this->expectExceptionMessage('模型未返回可展示的文本');

        ResponseText::extract([
            'status' => 'completed',
            'output' => [$this->message([['type' => 'output_text', 'text' => "  \n"]])],
        ]);
    }
}
