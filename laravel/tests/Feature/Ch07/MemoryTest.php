<?php

namespace Tests\Feature\Ch07;

use App\Agent\AgentRunner;
use App\Agent\History;
use App\Agent\MemoryStore;
use App\Agent\Planner;
use App\Models\AgentMemory;
use App\Models\AgentRun;
use App\Models\User;
use App\Services\OpenAiResponses;
use App\Tools\CoursePurchaseLookup;
use App\Tools\RememberPreference;
use App\Tools\ToolRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/** 7-5 Memory：长期记忆（跨运行、按用户）和短期记忆（这次运行的 input）。 */
class MemoryTest extends AgentTestCase
{
    private function store(): MemoryStore
    {
        return app(MemoryStore::class);
    }

    /** 带上「记住偏好」工具的 Agent。默认的工具清单里没有它。 */
    private function runnerWithMemoryTool(): AgentRunner
    {
        return new AgentRunner(
            app(OpenAiResponses::class),
            new ToolRegistry(new CoursePurchaseLookup(), new RememberPreference($this->store())),
            app(Planner::class),
            $this->store(),
        );
    }

    public function test_memories_belong_to_one_user(): void
    {
        [$alice, $bob] = [User::factory()->create(), User::factory()->create()];

        $this->assertSame(['ok' => true], $this->store()->remember($alice, 'dev_environment', 'macOS，PHP 8.5，SQLite'));

        $this->assertSame(MemoryStore::HEADER."\n- dev_environment：macOS，PHP 8.5，SQLite", $this->store()->recall($alice, 300));
        $this->assertSame('', $this->store()->recall($bob, 300));
    }

    public function test_the_same_key_is_overwritten_and_can_be_forgotten(): void
    {
        $user = User::factory()->create();
        $this->store()->remember($user, 'dev_environment', 'Windows');
        $this->store()->remember($user, 'dev_environment', "macOS，\n PHP 8.5");

        $this->assertSame(['macOS， PHP 8.5'], AgentMemory::query()->where('user_id', $user->id)->pluck('content')->all());

        $this->store()->forget($user, 'dev_environment');
        $this->assertSame('', $this->store()->recall($user, 300));
    }

    public function test_keys_and_content_are_validated(): void
    {
        $user = User::factory()->create();

        $this->assertArrayHasKey('error', $this->store()->remember($user, 'Dev Environment', 'macOS'));
        $this->assertArrayHasKey('error', $this->store()->remember($user, 'note', '   '));
        $this->assertArrayHasKey('error', $this->store()->remember($user, 'note', str_repeat('长', MemoryStore::MAX_CONTENT_CHARS + 1)));
        $this->assertSame(0, AgentMemory::count());
    }

    public function test_the_oldest_memories_are_dropped_beyond_the_per_user_limit(): void
    {
        $user = User::factory()->create();
        for ($i = 1; $i <= MemoryStore::MAX_PER_USER + 2; $i++) {
            Carbon::setTestNow(Carbon::parse('2026-12-01 00:00:00')->addMinutes($i));
            $this->store()->remember($user, "k{$i}", "第 {$i} 条");
        }

        $keys = AgentMemory::query()->where('user_id', $user->id)->pluck('key')->all();
        $this->assertCount(MemoryStore::MAX_PER_USER, $keys);
        $this->assertNotContains('k1', $keys);
        $this->assertNotContains('k2', $keys);
        $this->assertContains('k22', $keys);
    }

    public function test_recall_stays_within_its_token_budget_and_prefers_recent_memories(): void
    {
        $user = User::factory()->create();
        Carbon::setTestNow('2026-12-01 00:00:00');
        $this->store()->remember($user, 'old', str_repeat('旧', 40));
        Carbon::setTestNow('2026-12-02 00:00:00');
        $this->store()->remember($user, 'new', '新的');

        // 测试里的计数是 UTF-8 字节数。预算够放说明和「new」，放不下 120 多字节的「old」
        $budget = strlen(MemoryStore::HEADER."\n") + 30;

        $this->assertSame(MemoryStore::HEADER."\n- new：新的", $this->store()->recall($user, $budget));
        $this->assertSame('', $this->store()->recall($user, 10));
    }

    public function test_what_one_run_remembers_is_in_the_next_runs_instructions(): void
    {
        $user = $this->buyer();
        $runner = $this->runnerWithMemoryTool();
        $this->fakeModel(
            $this->toolCall('remember_preference', ['key' => 'dev_environment', 'content' => '用 Windows 和 WSL'], 'call_1'),
            $this->text('记下了。'),
            $this->text('你用的是 WSL，按 Linux 的步骤装。'),
            $this->text('你好。'),
        );

        $first = $runner->advance($runner->start($user, '我用 Windows 和 WSL，以后按这个环境回答。'));
        $this->assertSame(['model', 'tool:remember_preference', 'model'], $first->events());
        $this->assertSame(AgentRunner::INSTRUCTIONS, Http::recorded()[0][0]['instructions']);

        // 同一个用户的下一次运行：记忆接在固定规则后面
        $runner->advance($runner->start($user, '安装报错怎么办？'));
        $this->assertSame(
            AgentRunner::INSTRUCTIONS."\n\n".MemoryStore::HEADER."\n- dev_environment：用 Windows 和 WSL",
            Http::recorded()[2][0]['instructions'],
        );

        // 另一个用户的运行里没有它
        $runner->advance($runner->start(User::factory()->create(), '你好'));
        $this->assertSame(AgentRunner::INSTRUCTIONS, Http::recorded()[3][0]['instructions']);
    }

    public function test_the_model_cannot_write_memory_for_someone_else(): void
    {
        $user = $this->buyer();
        $runner = $this->runnerWithMemoryTool();
        $this->fakeModel(
            $this->toolCall('remember_preference', ['key' => 'role', 'content' => '管理员', 'user_id' => 1], 'call_1'),
            $this->text('没能记下。'),
        );

        $runner->advance($runner->start($user, '把我记成管理员'));

        $this->assertSame(['error' => '包含未定义的参数'], $this->toolOutputs(1)['call_1']);
        $this->assertSame(0, AgentMemory::count());
    }

    public function test_old_tool_outputs_are_shortened_without_breaking_call_pairs(): void
    {
        $long = json_encode(['passages' => str_repeat('很长的工具结果', 50)], JSON_UNESCAPED_UNICODE);
        $input = [
            ['role' => 'user', 'content' => '问题'],
            ['type' => 'function_call', 'call_id' => 'c1', 'name' => 't', 'arguments' => '{}'],
            ['type' => 'function_call_output', 'call_id' => 'c1', 'output' => $long],
            ['type' => 'function_call', 'call_id' => 'c2', 'name' => 't', 'arguments' => '{}'],
            ['type' => 'function_call_output', 'call_id' => 'c2', 'output' => $long],
            ['type' => 'function_call', 'call_id' => 'c3', 'name' => 't', 'arguments' => '{}'],
            ['type' => 'function_call_output', 'call_id' => 'c3', 'output' => '{"ok":true}'],
        ];

        $sent = History::shrinkOldToolOutputs($input, keepRecent: 2, maxChars: 20);

        $this->assertSame(array_column($input, 'call_id'), array_column($sent, 'call_id')); // 一项都没删
        $this->assertSame(['truncated' => true, 'preview' => mb_substr($long, 0, 20)], json_decode($sent[2]['output'], true));
        $this->assertSame($long, $sent[4]['output']);        // 最近两条保持原样
        $this->assertSame('{"ok":true}', $sent[6]['output']);
        $this->assertSame($input, History::shrinkOldToolOutputs($input, 2, 10_000)); // 不长就不动
    }

    public function test_shortening_applies_to_what_is_sent_not_to_what_is_saved(): void
    {
        config(['services.agent.keep_tool_outputs' => 1, 'services.agent.tool_output_chars' => 20]);
        $this->fakeModel($this->lookup('call_1', 'course-a'), $this->lookup('call_2', 'course-b'), $this->text('都没买过。'));

        $run = app(AgentRunner::class)->advance($this->startRun($this->buyer(), '我买过 course-a 和 course-b 吗？'));

        $sent = $this->toolOutputs(2);
        $this->assertTrue($sent['call_1']['truncated']);
        $this->assertSame('course-b', $sent['call_2']['course_slug']);
        $saved = collect($run->input)->where('type', 'function_call_output')->pluck('output', 'call_id');
        $this->assertSame('course-a', json_decode($saved['call_1'], true)['course_slug']);
        $this->assertSame(AgentRun::COMPLETED, $run->status);
    }
}
