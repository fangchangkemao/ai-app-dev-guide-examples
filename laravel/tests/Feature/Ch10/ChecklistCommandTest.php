<?php

namespace Tests\Feature\Ch10;

use App\Console\Commands\AiChecklist;

/** 10-10 Production Checklist：自检命令只检查配置、上限和日志里的键名。 */
class ChecklistCommandTest extends CapstoneTestCase
{
    private function production(): void
    {
        config([
            'services.openai.key' => 'test-key', 'services.openai.model' => 'm', 'services.openai.embedding_model' => 'e',
            'services.ai.fallback_model' => 'b', 'services.ai.price_per_million' => ['input' => 1, 'cached_input' => 0.1, 'output' => 4],
            'services.ai.daily_cost_usd' => 1.0, 'app.debug' => false, 'queue.default' => 'database', 'cache.default' => 'database',
        ]);
    }

    private function results(): array
    {
        return array_column(AiChecklist::run_checks(), 'result', 'id');
    }

    public function test_a_complete_configuration_passes_every_check(): void
    {
        $this->production();

        $this->assertSame(['pass'], array_values(array_unique($this->results())));
        $this->artisan('ai:checklist')->assertSuccessful();
    }

    public function test_missing_configuration_fails_and_optional_items_only_warn(): void
    {
        $this->production();
        config(['services.openai.key' => null, 'services.ai.fallback_model' => null, 'services.ai.daily_cost_usd' => null,
            'services.ai.price_per_million' => ['input' => 1, 'cached_input' => null, 'output' => 4]]);

        $results = $this->results();
        $this->assertSame(['fail', 'fail', 'warn', 'warn'],
            [$results['config.api_key'], $results['config.prices'], $results['config.fallback_model'], $results['limit.daily_cost']]);
        $this->artisan('ai:checklist')->assertFailed();

        // 只剩 warn 时不算失败
        config(['services.openai.key' => 'test-key', 'services.ai.price_per_million' => ['input' => 1, 'cached_input' => 0.1, 'output' => 4]]);
        $this->artisan('ai:checklist')->assertSuccessful();
    }

    public function test_unset_limits_and_unsafe_runtime_settings_fail(): void
    {
        $this->production();
        config(['services.ai.daily_calls' => [], 'services.agent.max_steps' => 0, 'services.chat.context_tokens' => 1024,
            'app.debug' => true, 'queue.default' => 'sync', 'cache.default' => 'array']);

        $failed = array_keys(array_filter($this->results(), static fn (string $r): bool => $r === 'fail'));
        $this->assertSame(['limit.daily_calls', 'limit.agent_steps', 'limit.chat_budget', 'runtime.debug_off', 'runtime.queue', 'runtime.cache'], $failed);
    }

    public function test_the_source_scan_finds_logs_that_carry_text(): void
    {
        $this->assertSame([], AiChecklist::logTextKeys(app_path())); // 仓库现有的日志调用都过得了

        $dir = sys_get_temp_dir().'/checklist-'.uniqid();
        mkdir($dir);
        file_put_contents($dir.'/Bad.php', "<?php\n\nLog::info('x', ['user' => \$id]);\nLog::warning('y', [\n    'question' => \$q,\n    'count' => 1,\n]);\n");
        try {
            $this->assertSame(['Bad.php:4 question'], AiChecklist::logTextKeys($dir));
        } finally {
            unlink($dir.'/Bad.php');
            rmdir($dir);
        }
    }

    public function test_checklist_document_lists_exactly_the_checks_the_command_runs(): void
    {
        preg_match_all('/^\| `([a-z_.]+)` \|/m', file_get_contents(base_path('../ch10-capstone/production-checklist.md')), $m);

        $this->assertSame(array_column(AiChecklist::run_checks(), 'id'), $m[1]);
    }

    public function test_json_output(): void
    {
        $this->production();
        $this->artisan('ai:checklist', ['--json' => true])->expectsOutputToContain('"id": "log.no_text_keys"')->assertSuccessful();
    }
}
