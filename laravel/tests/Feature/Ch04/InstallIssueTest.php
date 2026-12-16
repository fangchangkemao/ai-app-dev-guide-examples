<?php

namespace Tests\Feature\Ch04;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Unit\Ch04\InstallIssueSchemaTest as Fixture;

/** 第 4 章 Structured Output：POST /ai/install-issue。 */
class InstallIssueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
    }

    private function completed(string $text): array
    {
        return ['id' => 'resp_test', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    private function submit(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->create())->postJson('/ai/install-issue', ['post' => Fixture::POST]);
    }

    public function test_returns_checked_object_and_requests_strict_json_schema(): void
    {
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->completed(json_encode(Fixture::valid(), JSON_UNESCAPED_UNICODE)))]);

        $this->submit()->assertOk()->assertExactJson(['issue' => Fixture::valid()]);

        Http::assertSent(function (Request $request): bool {
            $format = $request['text']['format'];

            return $format['type'] === 'json_schema'
                && $format['name'] === 'install_issue'
                && $format['strict'] === true
                && $format['schema']['additionalProperties'] === false
                && $request['input'] === Fixture::POST
                && $request['store'] === false;
        });
    }

    public function test_output_that_is_not_the_agreed_shape_is_rejected(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('好的，下面是整理结果：{"category":"database"}'))]);

        $this->submit()->assertStatus(502)->assertExactJson(['error' => '暂时无法整理这篇帖子，请稍后重试。']);
    }

    public function test_well_formed_but_fabricated_content_is_rejected(): void
    {
        $fabricated = Fixture::valid(['error_text' => 'Access denied for user root']);
        Http::fake(['api.openai.com/*' => Http::response($this->completed(json_encode($fabricated)))]);

        $this->submit()->assertStatus(502);
    }

    public function test_refusal_is_not_parsed_as_data(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => '无法协助']]]]])]);

        $this->submit()->assertStatus(502);
    }

    public function test_truncated_response_is_not_parsed_as_data(): void
    {
        // 输出预算用完：JSON 可能只有半截，status 是 incomplete
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"category":"data']]]]])]);

        $this->submit()->assertStatus(502);
    }

    public function test_guest_and_empty_input_never_reach_upstream(): void
    {
        Http::fake();

        $this->postJson('/ai/install-issue', ['post' => Fixture::POST])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson('/ai/install-issue', ['post' => ''])->assertStatus(422);
        Http::assertNothingSent();
    }
}
