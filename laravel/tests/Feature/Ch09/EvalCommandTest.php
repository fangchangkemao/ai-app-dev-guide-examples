<?php

namespace Tests\Feature\Ch09;

use App\Console\Commands\AiEval;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Ch06\KbTestCase;

/**
 * 9-6 Evaluation：ai:eval 把 3-6 的测试集和第 6 章的检索评估接成一条命令，并与基线对比。
 *
 * CI 里跑的就是这个测试：模型和向量都是假的，验证的是命令的流程和「下降就失败」，
 * 得到的数值不代表任何真实模型的效果。
 */
class EvalCommandTest extends KbTestCase
{
    private string $baseline;

    private string $replyToE = '信息不足';

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseline = sys_get_temp_dir().'/ai-eval-baseline-'.uniqid().'.json';
        $this->fakeEmbeddings(['api.openai.com/v1/responses' => function (Request $request) {
            $body = json_decode($request['input'], true)['body'];

            return Http::response(['id' => 'resp_eval', 'status' => 'completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
                    'text' => $body === '同问，顶一下' ? $this->replyToE : '一句合格的摘要。']]]]]);
        }]);
        $this->indexSampleDocs();
    }

    protected function tearDown(): void
    {
        @unlink($this->baseline);
        parent::tearDown();
    }

    private function evaluate(array $options = [])
    {
        return $this->artisan('ai:eval', ['--user' => User::factory()->create()->id, '--baseline' => $this->baseline] + $options);
    }

    public function test_first_run_writes_the_baseline_and_an_equal_run_passes(): void
    {
        $this->evaluate()->expectsOutputToContain('已写入基线')->assertSuccessful();

        $this->assertSame(['prompt.template_ok', 'prompt.format_ok', 'prompt.exact_ok', 'retrieval.hit_rate'],
            array_keys(json_decode(file_get_contents($this->baseline), true)));
        $this->evaluate()->doesntExpectOutputToContain('下降')->assertSuccessful();
    }

    public function test_run_fails_when_a_metric_drops_below_the_baseline(): void
    {
        $this->evaluate()->assertSuccessful();

        $this->replyToE = '信息不足，帖子只有催促。'; // 3-6：输出了多余解释，只有逐字比对能发现
        $this->evaluate()->expectsOutputToContain('prompt.exact_ok 下降：1.000 → 0.000')->assertFailed();

        // --update 把这次结果认作新的基线
        $this->evaluate(['--update' => true])->assertSuccessful();
        $this->evaluate()->assertSuccessful();
    }

    public function test_output_lists_what_a_person_still_has_to_check(): void
    {
        $this->evaluate()->expectsOutputToContain('人工核对：保留重复发邮件，不能认定超时是原因')->assertSuccessful();
    }

    public function test_user_option_is_required(): void
    {
        $this->artisan('ai:eval', ['--baseline' => $this->baseline])->assertExitCode(2);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), '/v1/responses'));
    }

    public function test_comparison_rule(): void
    {
        $this->assertSame([], AiEval::dropped(['a' => 0.5, 'b' => 1], ['a' => 0.5, 'b' => 1.0, 'new' => 0.1]));
        $this->assertSame(['a' => [0.5, 0.4], 'gone' => [1.0, 0.0]], AiEval::dropped(['a' => 0.5, 'gone' => 1], ['a' => 0.4]));
    }
}
