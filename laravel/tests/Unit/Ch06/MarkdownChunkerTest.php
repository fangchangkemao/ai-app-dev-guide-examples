<?php

namespace Tests\Unit\Ch06;

use App\Console\Commands\KbIndex;
use App\Rag\MarkdownChunker;
use PHPUnit\Framework\TestCase;

/** 第 6 章 RAG：按标题和长度切块，保留来源位置。 */
class MarkdownChunkerTest extends TestCase
{
    public function test_matches_the_fixture_shared_with_python_and_node(): void
    {
        $root = dirname(__DIR__, 4).'/ch06-rag/';
        $expected = json_decode(file_get_contents($root.'chunks.expected.json'), true, 512, JSON_THROW_ON_ERROR);
        $body = KbIndex::parse(file_get_contents($root.$expected['document']))['body'];

        $this->assertSame($expected['chunks'], MarkdownChunker::split($body, $expected['max_chars']));
    }

    public function test_each_chunk_remembers_its_heading_path_and_lines(): void
    {
        $chunks = MarkdownChunker::split("# 安装\n\n先看要求。\n\n## 数据库\n\n用 SQLite。\n\n# 部署\n\n略。", 100);

        $this->assertSame([
            ['heading' => '安装', 'start_line' => 3, 'end_line' => 3, 'text' => '先看要求。'],
            ['heading' => '安装 > 数据库', 'start_line' => 7, 'end_line' => 7, 'text' => '用 SQLite。'],
            ['heading' => '部署', 'start_line' => 11, 'end_line' => 11, 'text' => '略。'],
        ], $chunks);
    }

    public function test_paragraphs_under_one_heading_are_packed_up_to_the_limit(): void
    {
        $chunks = MarkdownChunker::split("# 标题\n\n一二三四五\n\n六七八九十\n\n甲乙丙丁戊", 12);

        // 5 + 2 + 5 = 12 刚好装下；第三段另起一片
        $this->assertSame(["一二三四五\n\n六七八九十", '甲乙丙丁戊'], array_column($chunks, 'text'));
        $this->assertSame([[3, 5], [7, 7]], array_map(fn ($c) => [$c['start_line'], $c['end_line']], $chunks));
    }

    public function test_an_overlong_paragraph_is_split_by_lines_and_a_single_long_line_is_kept_whole(): void
    {
        $chunks = MarkdownChunker::split("第一行\n第二行\n这一行本身就超过了上限\n第四行", 7);

        $this->assertSame(["第一行\n第二行", '这一行本身就超过了上限', '第四行'], array_column($chunks, 'text'));
        $this->assertSame([1, 3, 4], array_column($chunks, 'start_line'));
    }

    public function test_hash_lines_inside_a_code_fence_are_not_headings(): void
    {
        $chunks = MarkdownChunker::split("# 命令\n\n```bash\n# 注释\n\nls\n```", 100);

        $this->assertCount(1, $chunks);
        $this->assertSame('命令', $chunks[0]['heading']);
        $this->assertSame("```bash\n# 注释\n\nls\n```", $chunks[0]['text']);
    }

    public function test_text_before_the_first_heading_has_an_empty_heading(): void
    {
        $this->assertSame('', MarkdownChunker::split("开场白\n\n# 标题\n\n正文", 100)[0]['heading']);
    }

    public function test_front_matter_is_read_and_blanked_so_line_numbers_still_match_the_file(): void
    {
        $doc = KbIndex::parse("---\ntitle: 手册\naudience: moderators\n---\n\n# 手册\n\n正文");

        $this->assertSame(['手册', 'moderators'], [$doc['title'], $doc['audience']]);
        $this->assertSame(8, MarkdownChunker::split($doc['body'], 100)[0]['start_line']);
    }
}
