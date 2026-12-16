<?php

namespace Tests\Feature\Ch06;

use App\Console\Commands\KbIndex;
use App\Rag\KbIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeEmbeddings;
use Tests\TestCase;

abstract class KbTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.openai.key' => 'test-key',
            'services.openai.model' => 'test-model',
            'services.openai.embedding_model' => 'test-embedding',
        ]);
    }

    protected function fakeEmbeddings(array $more = []): void
    {
        Http::fake(['api.openai.com/v1/embeddings' => FakeEmbeddings::response()] + $more);
    }

    /** 把 ch06-rag/docs 下的示例文档入库（向量来自假接口）。 */
    protected function indexSampleDocs(): void
    {
        foreach (glob(base_path('../ch06-rag/docs/*.md')) as $file) {
            $doc = KbIndex::parse(file_get_contents($file));
            app(KbIndexer::class)->index(basename($file), $doc['title'], $doc['audience'], $doc['body']);
        }
    }
}
