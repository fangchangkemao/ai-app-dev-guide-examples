<?php

namespace Tests\Unit\Ch06;

use App\Rag\Citations;
use App\Rag\Vector;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VectorAndCitationsTest extends TestCase
{
    public function test_cosine_similarity(): void
    {
        $this->assertEqualsWithDelta(1.0, Vector::cosine([1, 2, 3], [2, 4, 6]), 1e-9);
        $this->assertEqualsWithDelta(0.0, Vector::cosine([1, 0], [0, 1]), 1e-9);
        $this->assertEqualsWithDelta(-1.0, Vector::cosine([1, 0], [-1, 0]), 1e-9);
        $this->assertSame(0.0, Vector::cosine([0, 0], [1, 1]));
    }

    public function test_vectors_of_different_dimensions_cannot_be_compared(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Vector::cosine([1, 2, 3], [1, 2]);
    }

    public function test_valid_answers_pass(): void
    {
        $this->assertSame([], Citations::errors(['answerable' => true, 'answer' => '7 天内可以退款 [2]。', 'citations' => [2]], [1, 2]));
        $this->assertSame([], Citations::errors(['answerable' => false, 'answer' => '资料里没有提到。', 'citations' => []], [1, 2]));
    }

    public static function rejected(): array
    {
        return [
            '编号不在本次资料里' => [['answerable' => true, 'answer' => '可以 [3]。', 'citations' => [3]], '引用了不存在的片段编号'],
            '正文里编了一个编号' => [['answerable' => true, 'answer' => '可以 [1]，另见 [9]。', 'citations' => [1]], '正文里出现了不存在的片段编号'],
            '正文编号没列入数组' => [['answerable' => true, 'answer' => '可以 [1][2]。', 'citations' => [1]], '正文里的编号没有列入 citations'],
            '回答了却没有引用' => [['answerable' => true, 'answer' => '可以。', 'citations' => []], '给出了回答却没有任何引用'],
            '说答不了却带引用' => [['answerable' => false, 'answer' => '不知道。', 'citations' => [1]], '声明无法回答却带了引用'],
            '编号不是整数' => [['answerable' => true, 'answer' => '可以。', 'citations' => ['1']], '引用了不存在的片段编号'],
            '形状不对' => [['answer' => '可以。'], Citations::BAD_SHAPE],
            '不是 JSON 对象' => [null, Citations::BAD_SHAPE],
        ];
    }

    #[DataProvider('rejected')]
    public function test_answers_whose_citations_cannot_be_traced_are_rejected(mixed $answer, string $error): void
    {
        $this->assertContains($error, Citations::errors($answer, [1, 2]));
    }
}
