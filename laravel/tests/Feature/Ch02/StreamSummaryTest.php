<?php

namespace Tests\Feature\Ch02;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2-4「Streaming：流式响应」。
 *
 * 这里测发出流之前的部分：登录、输入校验、配置检查，以及页面能渲染。
 * 流内的事件转换在 tests/Feature/Ch09/StreamTransportTest.php（第 9 章把上游连接抽到 StreamTransport 接口后面之后才能测）。
 */
class StreamSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_renders_for_logged_in_user(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/ai/summary')
            ->assertOk()
            ->assertSee('生成流式摘要')
            ->assertSee('/ai/summary/stream', false);
    }

    public function test_guest_is_rejected(): void
    {
        $this->postJson('/ai/summary/stream', ['post' => '测试'])->assertUnauthorized();
    }

    public function test_validation_happens_before_streaming(): void
    {
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary/stream', ['post' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('post');
    }

    public function test_missing_key_fails_before_stream_headers_are_sent(): void
    {
        config(['services.openai.key' => null, 'services.openai.model' => 'test-model']);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary/stream', ['post' => '测试'])
            ->assertStatus(500);
    }

    public function test_local_demo_login_is_hidden_outside_local_environment(): void
    {
        $this->get('/login')->assertNotFound();
    }
}
