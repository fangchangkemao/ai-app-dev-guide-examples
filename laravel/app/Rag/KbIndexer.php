<?php

namespace App\Rag;

use App\Models\KbChunk;
use App\Services\OpenAiEmbeddings;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** 第 6 章 RAG：入库。切块 → 向量化 → 整篇替换。 */
final class KbIndexer
{
    public const AUDIENCES = ['public', 'moderators'];

    public const MAX_CHARS = 400;

    public function __construct(private readonly OpenAiEmbeddings $embeddings)
    {
    }

    /** @return int 写入的片段数 */
    public function index(string $document, string $title, string $audience, string $markdown): int
    {
        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException("未知的受众：{$audience}");
        }

        $chunks = MarkdownChunker::split($markdown, self::MAX_CHARS);
        // 向量化的文本带上标题路径：片段正文里常常不出现它所属的主题词
        $vectors = $this->embeddings->embed(array_map(
            static fn (array $chunk): string => self::embeddingText($title, $chunk['heading'], $chunk['text']),
            $chunks,
        ));
        $model = $this->embeddings->model();

        // 先拿到全部向量再动数据库：向量化失败时旧片段原样保留
        DB::transaction(static function () use ($document, $title, $audience, $chunks, $vectors, $model): void {
            KbChunk::query()->where('document', $document)->delete();
            foreach ($chunks as $i => $chunk) {
                KbChunk::create([
                    'document' => $document,
                    'title' => $title,
                    'audience' => $audience,
                    'heading' => $chunk['heading'],
                    'start_line' => $chunk['start_line'],
                    'end_line' => $chunk['end_line'],
                    'content' => $chunk['text'],
                    'embedding' => $vectors[$i],
                    'embedding_model' => $model,
                ]);
            }
        });

        return count($chunks);
    }

    public static function embeddingText(string $title, string $heading, string $text): string
    {
        return trim($title."\n".$heading)."\n\n".$text;
    }
}
