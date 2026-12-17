<?php

namespace App\Console\Commands;

use App\Ai\Redactor;
use Illuminate\Console\Command;

/**
 * 10-10 Production Checklist：php artisan ai:checklist
 *
 * 只检查能从配置和源码里验证的东西：配置齐不齐、上限设没设、日志会不会落原文。
 * 有 fail 就以非 0 退出；warn 不影响退出码。清单的说明在 ch10-capstone/production-checklist.md。
 * 它不请求模型，也检查不了模型的效果、真实流量下的表现和服务器本身的配置。
 *
 * 两条运行方式的检查依据 Laravel 文档（2026-12-17 查阅）：
 * - https://laravel.com/docs/configuration#debug-mode ：生产环境 APP_DEBUG 应为 false，否则有向最终用户暴露敏感配置值的风险；
 * - https://laravel.com/docs/queues#introduction ：sync 驱动立即执行任务，供开发或测试使用。
 */
final class AiChecklist extends Command
{
    protected $signature = 'ai:checklist {--json : 输出 JSON}';

    protected $description = '上线前自检：配置、上限、日志脱敏';

    /** 日志上下文里不应该出现的键名：它们的值是用户输入、模型输出或 Prompt 的原文 */
    public const TEXT_KEYS = ['input', 'output', 'text', 'body', 'post', 'question', 'answer', 'message', 'content',
        'instructions', 'prompt', 'quote', 'summary', 'diff', 'feedback'];

    public function handle(): int
    {
        $results = self::run_checks();
        if ($this->option('json')) {
            $this->line(json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(['id', 'result', 'detail'], $results);
        }

        return in_array('fail', array_column($results, 'result'), true) ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array{id: string, result: 'pass'|'warn'|'fail', detail: string}> */
    public static function run_checks(): array
    {
        $set = static fn (mixed $v): bool => is_string($v) && $v !== '';
        $positive = static fn (mixed $v): bool => is_numeric($v) && $v > 0;
        $prices = (array) config('services.ai.price_per_million');
        $calls = (array) config('services.ai.daily_calls');
        $logKeys = self::logTextKeys(app_path());
        $sample = (new Redactor())->redact('key '.'sk-'.str_repeat('a1B2', 6).' mail dev@example.com')['found'];

        $checks = [
            // 配置是否齐
            ['config.api_key', $set(config('services.openai.key')) ? 'pass' : 'fail', 'OPENAI_API_KEY'],
            ['config.model', $set(config('services.openai.model')) ? 'pass' : 'fail', 'OPENAI_MODEL'],
            ['config.embedding_model', $set(config('services.openai.embedding_model')) ? 'pass' : 'warn', 'OPENAI_EMBEDDING_MODEL；只有知识库功能需要'],
            ['config.fallback_model', $set(config('services.ai.fallback_model')) ? 'pass' : 'warn', 'OPENAI_FALLBACK_MODEL；不配就没有备用模型（9-9）'],
            ['config.prices', count(array_filter($prices, 'is_numeric')) === 3 ? 'pass' : 'fail',
                'AGENT_PRICE_INPUT / CACHED_INPUT / OUTPUT；不配时调用层把费用记为未知、每日费用上限不起作用，Agent 拿到用量后抛配置错误'],
            // 上限是否设
            ['limit.max_attempts', $positive(config('services.ai.max_attempts')) ? 'pass' : 'fail', 'services.ai.max_attempts'],
            ['limit.daily_calls', $positive($calls['*'] ?? null) ? 'pass' : 'fail', "services.ai.daily_calls['*']（AI_DAILY_CALLS）"],
            ['limit.daily_cost', $positive(config('services.ai.daily_cost_usd')) ? 'pass' : 'warn', 'AI_DAILY_COST_USD；不配就没有按费用的每日上限'],
            ['limit.agent_steps', $positive(config('services.agent.max_steps')) ? 'pass' : 'fail', 'AGENT_MAX_STEPS'],
            ['limit.agent_cost', $positive(config('services.agent.max_cost_usd')) ? 'pass' : 'fail', 'AGENT_MAX_COST_USD'],
            ['limit.team_calls', $positive(config('services.agent.team_max_model_calls')) ? 'pass' : 'fail', 'services.agent.team_max_model_calls'],
            ['limit.active_tasks', $positive(config('services.ai.max_active_tasks')) ? 'pass' : 'fail', 'services.ai.max_active_tasks'],
            ['limit.chat_budget', (int) config('services.chat.context_tokens') > (int) config('services.chat.output_tokens') ? 'pass' : 'fail',
                'services.chat.context_tokens 要大于 output_tokens'],
            ['limit.rag_budget', $positive(config('services.rag.context_tokens')) ? 'pass' : 'fail', 'services.rag.context_tokens'],
            // 运行方式
            ['runtime.debug_off', config('app.debug') ? 'fail' : 'pass', 'APP_DEBUG=false；依据 https://laravel.com/docs/configuration#debug-mode'],
            ['runtime.queue', config('queue.default') === 'sync' ? 'fail' : 'pass', 'QUEUE_CONNECTION 不是 sync；sync 立即执行任务，见 https://laravel.com/docs/queues#introduction'],
            ['runtime.cache', in_array(config('cache.default'), ['array', 'null'], true) ? 'fail' : 'pass',
                'CACHE_STORE 不是 array / null；9-4 的结果缓存存在这里'],
            // 日志是否脱敏
            ['log.redactor', $sample === ['api_key' => 1, 'email' => 1] ? 'pass' : 'fail', 'Redactor 能换掉样例里的 Key 和邮箱'],
            ['log.no_text_keys', $logKeys === [] ? 'pass' : 'fail',
                $logKeys === [] ? 'app/ 下的 Log:: 调用没有使用原文类的键名' : '这些位置的日志带了原文类的键：'.implode('、', $logKeys)],
        ];

        return array_map(static fn (array $c): array => ['id' => $c[0], 'result' => $c[1], 'detail' => $c[2]], $checks);
    }

    /**
     * 在源码里找 Log::xxx(...) 调用，看它的上下文数组有没有用 TEXT_KEYS 里的键名。
     * 这是按键名的静态检查：值是变量、键名换了说法（例如 'q'）的情况发现不了。
     *
     * @return list<string> 「文件:行 键名」
     */
    public static function logTextKeys(string $directory): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            preg_match_all('/Log::\w+\((.*?)\);/s', $source, $calls, PREG_OFFSET_CAPTURE);
            foreach ($calls[1] as [$arguments, $offset]) {
                preg_match_all("/'(\w+)'\s*=>/", $arguments, $keys);
                foreach (array_intersect($keys[1], self::TEXT_KEYS) as $key) {
                    $found[] = str_replace($directory.'/', '', $file->getPathname()).':'.(substr_count($source, "\n", 0, $offset) + 1).' '.$key;
                }
            }
        }
        sort($found);

        return $found;
    }
}
