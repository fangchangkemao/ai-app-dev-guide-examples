<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 文章正文里展示的片段（chNN-xxx/snippets/）必须逐行出现在可运行的源码里。
 * 改了源码而片段没跟着改，这个测试就会失败——文章该更新了。
 */
class SnippetsMatchSourceTest extends TestCase
{
    public static function snippets(): array
    {
        return [
            '2-3 调用核心' => ['ch02-model-api/snippets/2-3.call-core.snippet.php', 'app/Services/PostSummary.php'],
            '2-3 配置' => ['ch02-model-api/snippets/2-3.config-services.snippet.php', 'config/services.php'],
            '2-3 提取文本' => ['ch02-model-api/snippets/2-3.extract-loop.snippet.php', 'app/Support/ResponseText.php'],
            '2-4 路由' => ['ch02-model-api/snippets/2-4.routes.example.php', 'routes/web.php'],
            '2-5 重试' => ['ch02-model-api/snippets/2-5.retry.snippet.php', 'app/Services/RetryingPostSummary.php'],
            '3-2 fitsCard' => ['ch03-prompt-engineering/snippets/3-2.fitsCard.snippet.php', 'app/Prompts/helpers.php'],
            '6 检索' => ['ch06-rag/snippets/6.retrieve.snippet.php', 'app/Rag/KbRetriever.php'],
            '6 引用检查' => ['ch06-rag/snippets/6.citations.snippet.php', 'app/Rag/Citations.php'],
            '6-6 名次融合' => ['ch06-rag/snippets/6-6.rank-fusion.snippet.php', 'app/Rag/RankFusion.php'],
            '6-7 重排序结果检查' => ['ch06-rag/snippets/6-7.rerank-order.snippet.php', 'app/Rag/LlmReranker.php'],
            '7-4 计划内的工具' => ['ch07-agent/snippets/7-4.plan-allowlist.snippet.php', 'app/Agent/AgentRunner.php'],
            '7-5 放回记忆' => ['ch07-agent/snippets/7-5.recall.snippet.php', 'app/Agent/MemoryStore.php'],
            '7-7 委派' => ['ch07-agent/snippets/7-7.delegate.snippet.php', 'app/Agent/Team/Coordinator.php'],
            '7 推进循环' => ['ch07-agent/snippets/7.advance.snippet.php', 'app/Agent/AgentRunner.php'],
            '7 等待确认' => ['ch07-agent/snippets/7.wait-for-confirmation.snippet.php', 'app/Agent/AgentRunner.php'],
            '3-5 buildSummaryPrompt' => ['ch03-prompt-engineering/snippets/3-5.buildSummaryPrompt.snippet.php', 'app/Prompts/helpers.php'],
        ];
    }

    #[DataProvider('snippets')]
    public function test_every_snippet_line_exists_in_source(string $snippet, string $source): void
    {
        $lines = static fn (string $path): array => array_values(array_filter(
            array_map('trim', file($path)),
            static fn (string $line): bool => $line !== '' && $line !== '<?php' && !str_starts_with($line, '//'),
        ));
        $sourceLines = $lines(base_path($source));

        foreach ($lines(base_path('../'.$snippet)) as $line) {
            $this->assertContains($line, $sourceLines, "{$snippet} 的这一行不在 {$source} 中：{$line}");
        }
    }

    public function test_request_body_example_has_the_same_fields_as_the_real_payload(): void
    {
        config(['services.openai.model' => 'test-model']);
        $example = json_decode(file_get_contents(base_path('../ch02-model-api/snippets/2-2.request-body.example.json')), true, 512, JSON_THROW_ON_ERROR);
        $payload = app(\App\Services\PostSummary::class)->payload('帖子');

        $this->assertSame(array_keys($example), array_keys($payload));
        $this->assertSame($example['max_output_tokens'], $payload['max_output_tokens']);
        $this->assertSame($example['store'], $payload['store']);
    }
}
