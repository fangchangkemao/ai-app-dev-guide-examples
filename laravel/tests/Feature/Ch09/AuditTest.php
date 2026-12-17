<?php

namespace Tests\Feature\Ch09;

use App\Ai\ModelGateway;
use App\Models\AiAuditLog;
use App\Models\AiCall;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;

/** 9-8 权限与审计。 */
class AuditTest extends GatewayTestCase
{
    private function runOnce(?User $user = null, array $override = []): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);
        app(ModelGateway::class)->run($this->task($override), ($user ?? $this->user)->id);
    }

    public function test_every_run_leaves_one_audit_row_linked_to_its_call_record(): void
    {
        $this->runOnce(override: ['sources' => ['post:12', 'reply:31', 'reply:35'], 'cacheScope' => 'public']);
        $this->runOnce(override: ['sources' => ['post:12', 'reply:31', 'reply:35'], 'cacheScope' => 'public']);

        $logs = AiAuditLog::query()->orderBy('id')->get();
        $this->assertSame(['ok', 'cache'], $logs->pluck('outcome')->all());
        $this->assertSame(AiCall::query()->orderBy('id')->pluck('id')->all(), $logs->pluck('ai_call_id')->all());
        $first = $logs->first();
        $this->assertSame([$this->user->id, 'demo', 'main-model', 'demo-v1', ['post:12', 'reply:31', 'reply:35']],
            [$first->user_id, $first->task, $first->model, $first->prompt_version, $first->sources]);
        $this->assertSame('2026-12-17 10:00:00', $first->created_at->toDateTimeString());
    }

    public function test_audit_row_holds_identifiers_not_text(): void
    {
        $this->runOnce();

        $row = json_encode(DB::table('ai_audit_logs')->first(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('订单支付后', $row);
        $this->assertStringNotContainsString('一句话', $row);
    }

    public function test_audit_rows_cannot_be_changed_or_deleted_through_the_model(): void
    {
        $this->runOnce();
        $log = AiAuditLog::query()->sole();

        foreach ([fn () => $log->update(['outcome' => 'ok2']), fn () => $log->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('应当抛出 LogicException');
            } catch (LogicException) {
            }
        }
        $this->assertSame('ok', AiAuditLog::query()->sole()->outcome);
    }

    public function test_nothing_the_model_can_trigger_writes_audit_rows(): void
    {
        // 模型能触发的代码是工具（第 5、7 章）。工具和 Agent 的源码里都没有碰审计表
        $files = array_merge(glob(app_path('Tools/*.php')), glob(app_path('Agent/*.php')), glob(app_path('Agent/Team/*.php')));
        $this->assertGreaterThan(8, count($files));
        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/AiAuditLog|ai_audit_logs/', file_get_contents($file), $file);
        }
    }

    public function test_user_sees_only_their_own_audit_rows(): void
    {
        $other = User::factory()->create();
        $this->runOnce();
        $this->runOnce($other);

        $this->actingAs($this->user)->getJson('/ai/audit')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.user_id', $this->user->id)
            ->assertJsonPath('data.0.outcome', 'ok');
        $this->actingAs($this->user)->getJson('/ai/audit?user_id='.$other->id)->assertForbidden();
    }

    public function test_auditor_can_query_other_users_and_filter(): void
    {
        $other = User::factory()->create();
        $this->runOnce($other);
        $this->runOnce($other, ['name' => 'another-task']);
        config(['services.ai.auditor_user_ids' => [$this->user->id]]);

        $this->actingAs($this->user)->getJson('/ai/audit?user_id='.$other->id)->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($this->user)->getJson("/ai/audit?user_id={$other->id}&task=another-task&date=2026-12-17")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.task', 'another-task');
        $this->actingAs($this->user)->getJson("/ai/audit?user_id={$other->id}&date=2026-12-16")->assertJsonCount(0, 'data');
    }

    public function test_audit_endpoint_requires_login_and_has_no_write_route(): void
    {
        $this->getJson('/ai/audit')->assertUnauthorized();
        $this->actingAs($this->user)->postJson('/ai/audit', ['outcome' => 'ok'])->assertStatus(405);
        $this->actingAs($this->user)->deleteJson('/ai/audit')->assertStatus(405);
    }
}
