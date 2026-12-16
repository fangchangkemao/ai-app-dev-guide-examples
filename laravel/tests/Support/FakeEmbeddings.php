<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 测试用的假 Embeddings 接口：不发请求，按文本里的相邻两字（bigram）算一个固定维度的向量。
 * 同样的文本总得到同样的向量，用词重合多的文本相似度高——足够验证检索流程，
 * 但它不是语义向量，测出来的命中率不代表真实模型的效果。
 */
final class FakeEmbeddings
{
    public const DIMENSIONS = 256;

    public static function vector(string $text): array
    {
        $vector = array_fill(0, self::DIMENSIONS, 0.0);
        $chars = preg_split('//u', mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', $text)), -1, PREG_SPLIT_NO_EMPTY);
        for ($i = 0; $i < count($chars) - 1; $i++) {
            $vector[crc32($chars[$i].$chars[$i + 1]) % self::DIMENSIONS] += 1.0;
        }

        return $vector;
    }

    /** 接到 Http::fake() 上的响应：形状与 Embeddings 接口一致。 */
    public static function response(): \Closure
    {
        return static function (Request $request) {
            $data = [];
            foreach ($request['input'] as $index => $text) {
                $data[] = ['object' => 'embedding', 'index' => $index, 'embedding' => self::vector($text)];
            }

            return Http::response(['object' => 'list', 'data' => $data, 'model' => $request['model'],
                'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1]]);
        };
    }
}
