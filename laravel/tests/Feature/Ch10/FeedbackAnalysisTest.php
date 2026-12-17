<?php

namespace Tests\Feature\Ch10;

use App\Capstone\FeedbackAnalyzer;
use App\Exceptions\StructuredOutputException;
use App\Models\AiCall;
use PHPUnit\Framework\Attributes\DataProvider;

/** 10-3 Structured Output 用户反馈分析。 */
class FeedbackAnalysisTest extends CapstoneTestCase
{
    private const FEEDBACK = ['导出 CSV 只有表头，急。', '希望支持暗色模式', '新版搜索快多了，赞'];

    private static function items(array $override = []): array
    {
        return array_replace_recursive([
            ['index' => 0, 'category' => 'bug', 'sentiment' => 'negative', 'summary' => '导出的 CSV 只有表头', 'quote' => '导出 CSV 只有表头'],
            ['index' => 1, 'category' => 'feature_request', 'sentiment' => 'neutral', 'summary' => '想要暗色模式', 'quote' => '支持暗色模式'],
            ['index' => 2, 'category' => 'praise', 'sentiment' => 'positive', 'summary' => '新版搜索更快', 'quote' => '新版搜索快多了'],
        ], $override);
    }

    private function analyze(array $feedback = self::FEEDBACK)
    {
        return $this->actingAs($this->user)->postJson('/ai/feedback/analyze', ['feedback' => $feedback]);
    }

    public function test_batch_is_analysed_and_summarised(): void
    {
        $this->fakeModel($this->jsonText(['items' => array_reverse(self::items())])); // 模型给的顺序不重要

        $this->analyze()->assertOk()->assertJsonPath('items', self::items())->assertExactJson(['items' => self::items(), 'report' => [
            'total' => 3,
            'by_category' => ['bug' => 1, 'feature_request' => 1, 'usability' => 0, 'pricing' => 0, 'praise' => 1, 'other' => 0],
            'by_sentiment' => ['positive' => 1, 'neutral' => 1, 'negative' => 1],
            'negative' => [['index' => 0, 'category' => 'bug', 'summary' => '导出的 CSV 只有表头']],
        ]]);

        $request = $this->modelRequest();
        $this->assertSame(['type' => 'json_schema', 'name' => 'feedback_analysis', 'strict' => true, 'schema' => FeedbackAnalyzer::schema()],
            $request['text']['format']);
        $this->assertSame([['index' => 0, 'text' => self::FEEDBACK[0]], ['index' => 1, 'text' => self::FEEDBACK[1]], ['index' => 2, 'text' => self::FEEDBACK[2]]],
            json_decode($request['input'], true));
        $this->assertSame('feedback-analysis', AiCall::query()->sole()->task);
    }

    public static function badResults(): array
    {
        return [
            '不是 JSON' => ['这三条反馈分别是……'],
            '缺少 items' => [json_encode(['result' => []])],
            '分类不在允许值内' => [json_encode(['items' => self::items([0 => ['category' => 'complaint']])])],
            '漏了一条' => [json_encode(['items' => array_slice(self::items(), 0, 2)])],
            'index 重复' => [json_encode(['items' => self::items([2 => ['index' => 1]])])],
            'quote 不是原文' => [json_encode(['items' => self::items([0 => ['quote' => '导出功能完全不可用']])], JSON_UNESCAPED_UNICODE)],
            'quote 出自别的条目' => [json_encode(['items' => self::items([0 => ['quote' => '支持暗色模式']])], JSON_UNESCAPED_UNICODE)],
            'summary 过长' => [json_encode(['items' => self::items([1 => ['summary' => str_repeat('长', 61)]])], JSON_UNESCAPED_UNICODE)],
        ];
    }

    #[DataProvider('badResults')]
    public function test_results_that_fail_either_check_are_not_returned(string $modelText): void
    {
        $this->fakeModel($this->text($modelText));

        $this->analyze()->assertStatus(502)->assertExactJson(['error' => '暂时无法分析这批反馈，请稍后重试。']);
    }

    public function test_the_two_layers_report_different_reasons(): void
    {
        try {
            FeedbackAnalyzer::decode('{"items": "x"}');
            $this->fail('应当抛出异常');
        } catch (StructuredOutputException $e) {
            $this->assertSame('format', $e->reason);
        }
        $this->assertSame(['第 0 条的 quote 不是该条原文里的内容'],
            FeedbackAnalyzer::businessErrors(self::items([0 => ['quote' => '编的']]), self::FEEDBACK));
    }

    public function test_quote_is_checked_against_the_redacted_text_the_model_saw(): void
    {
        $this->fakeModel($this->jsonText(['items' => [
            ['index' => 0, 'category' => 'other', 'sentiment' => 'neutral', 'summary' => '留了联系方式', 'quote' => '联系我 [email]'],
        ]]));

        $this->analyze(['联系我 dev@example.com'])->assertOk()->assertJsonPath('items.0.quote', '联系我 [email]');
        $this->assertSame([['index' => 0, 'text' => '联系我 [email]']], json_decode($this->modelRequest()['input'], true));
    }

    public function test_input_limits(): void
    {
        $this->analyze([])->assertStatus(422);
        $this->analyze(array_fill(0, 21, '反馈'))->assertStatus(422);
    }
}
