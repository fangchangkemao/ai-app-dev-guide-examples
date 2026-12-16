<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** 第 6 章 RAG：Embeddings 接口调用层。超时、认证、throw() 的写法与 OpenAiResponses 相同。 */
final class OpenAiEmbeddings
{
    public function model(): string
    {
        $model = config('services.openai.embedding_model');
        if (!is_string($model) || $model === '') {
            throw new RuntimeException('请配置 OPENAI_EMBEDDING_MODEL');
        }

        return $model;
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>> 与 $texts 一一对应
     */
    public function embed(array $texts): array
    {
        if ($texts === []) {
            return [];
        }
        $key = config('services.openai.key');
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('请配置 OPENAI_API_KEY');
        }

        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(60)
            ->post('https://api.openai.com/v1/embeddings', [
                'model' => $this->model(),
                'input' => array_values($texts),
                'encoding_format' => 'float',
            ]);

        $response->throw();

        // 不假设返回顺序：按每项自带的 index 放回原位，数量对不上就拒绝
        $vectors = [];
        foreach ($response->json('data') ?? [] as $item) {
            if (is_int($item['index'] ?? null) && is_array($item['embedding'] ?? null) && $item['embedding'] !== []) {
                $vectors[$item['index']] = array_values($item['embedding']);
            }
        }
        ksort($vectors);
        if (array_keys($vectors) !== array_keys(array_values($texts))) {
            throw new RuntimeException('Embeddings 返回的向量数量与输入不一致');
        }

        return $vectors;
    }
}
