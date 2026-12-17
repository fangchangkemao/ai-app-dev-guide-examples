<?php

namespace App\Console\Commands;

use App\Ai\AiTask;
use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Rag\RetrievalEval;
use App\Rag\Retriever;
use Illuminate\Console\Command;

/**
 * 9-6 Evaluation：把 3-6 的 Prompt 测试集和第 6 章的检索评估接成一条命令，结果与上一次保存的基线对比。
 *
 *   php artisan ai:eval --user=1            # 与基线对比，任何一项下降就以非 0 退出
 *   php artisan ai:eval --user=1 --update   # 把这次结果存成新的基线
 *
 * 会请求生成模型（每个 Prompt 用例一次）和 Embeddings 接口（每个检索用例一次），产生费用，
 * 调用记在 --user 指定的用户名下，受每日额度限制（9-10）。知识库要先用 kb:index 建好。
 *
 * 能自动判断的只有三项：材料有没有原样进模板、输出格式、要求逐字相等的用例。
 * testset.json 里的 pass_when（事实对不对）仍要人看，命令把这些输出列出来。
 */
final class AiEval extends Command
{
    protected $signature = 'ai:eval {--user= : 调用记在哪个用户名下（用户 ID）}
        {--baseline= : 基线文件，默认 storage/app/ai-eval-baseline.json}
        {--update : 不对比，把这次结果写成基线}';

    protected $description = '运行 Prompt 测试集与检索评估，并与基线对比';

    public function handle(ModelGateway $gateway, Retriever $retriever): int
    {
        if (! ctype_digit((string) $this->option('user'))) {
            $this->error('请用 --user 指定用户 ID');

            return self::INVALID;
        }
        $metrics = $this->promptMetrics($gateway, (int) $this->option('user')) + $this->retrievalMetrics($retriever);
        foreach ($metrics as $name => $value) {
            $this->line(sprintf('%-22s %.3f', $name, $value));
        }

        $path = $this->option('baseline') ?: storage_path('app/ai-eval-baseline.json');
        if ($this->option('update') || ! is_file($path)) {
            file_put_contents($path, json_encode($metrics, JSON_PRETTY_PRINT)."\n");
            $this->info('已写入基线：'.$path);

            return self::SUCCESS;
        }

        $dropped = self::dropped(json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), $metrics);
        foreach ($dropped as $name => [$before, $now]) {
            $this->error(sprintf('%s 下降：%.3f → %.3f', $name, $before, $now));
        }

        return $dropped === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * 基线里有、这次变低了或没有了的指标。指标都是 0～1 的比例，越高越好。
     *
     * @param array<string, float|int> $baseline
     * @param array<string, float> $current
     * @return array<string, array{float, float}>
     */
    public static function dropped(array $baseline, array $current): array
    {
        $dropped = [];
        foreach ($baseline as $name => $before) {
            $now = $current[$name] ?? 0.0;
            if ($now < (float) $before - 1e-9) {
                $dropped[$name] = [(float) $before, $now];
            }
        }

        return $dropped;
    }

    /** @return array<string, float> */
    private function promptMetrics(ModelGateway $gateway, int $userId): array
    {
        $cases = json_decode(file_get_contents(base_path('../ch03-prompt-engineering/testset.json')), true, 512, JSON_THROW_ON_ERROR);
        $limit = (int) config('services.summary.max_chars', 60);
        $template = $format = $exact = $exactTotal = 0;

        foreach ($cases as $case) {
            $prompt = buildSummaryPrompt($case['body'], $case['updates']);
            // 3-6 第一步：材料原样进了模板
            $material = json_decode($prompt['input'], true, 512, JSON_THROW_ON_ERROR);
            $template += (int) ($material['body'] === $case['body'] && $material['updates'] === $case['updates']);

            try {
                // 不设 cacheScope：评估要看的是这一次的输出
                $text = $gateway->run(new AiTask('eval-thread-summary', $prompt['version'], $prompt['instructions'], $prompt['input']), $userId)->text;
            } catch (AiUnavailable $e) {
                $this->warn("{$case['id']}：没有输出（{$e->reason}）");
                $exactTotal += (int) isset($case['expect_exact']);

                continue;
            }
            // 3-6 第二步：格式
            $format += (int) fitsCard($text, $limit);
            if (isset($case['expect_exact'])) {
                $exactTotal++;
                $exact += (int) ($text === $case['expect_exact']);
            }
            $this->line("{$case['id']}：{$text}\n   人工核对：{$case['pass_when']}");
        }
        $total = max(1, count($cases));

        return [
            'prompt.template_ok' => $template / $total,
            'prompt.format_ok' => $format / $total,
            'prompt.exact_ok' => $exactTotal === 0 ? 1.0 : $exact / $exactTotal,
        ];
    }

    /** @return array<string, float> */
    private function retrievalMetrics(Retriever $retriever): array
    {
        $cases = json_decode(file_get_contents(base_path('../ch06-rag/evalset.json')), true, 512, JSON_THROW_ON_ERROR);
        $result = RetrievalEval::run($retriever, $cases, (int) config('services.rag.top_k'), (float) config('services.rag.min_score'));
        foreach ($result['misses'] as $question) {
            $this->warn('检索未达预期：'.$question);
        }

        return ['retrieval.hit_rate' => $result['hit_rate']];
    }
}
