<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 第 6 章 RAG：知识库片段。embedding 以 JSON 数组保存，检索时在 PHP 里算相似度。 */
class KbChunk extends Model
{
    protected $fillable = [
        'document', 'title', 'audience', 'heading', 'start_line', 'end_line', 'content', 'embedding', 'embedding_model',
    ];

    protected function casts(): array
    {
        return ['embedding' => 'array', 'start_line' => 'integer', 'end_line' => 'integer'];
    }
}
