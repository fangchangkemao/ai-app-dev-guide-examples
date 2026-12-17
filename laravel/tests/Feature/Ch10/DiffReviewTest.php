<?php

namespace Tests\Feature\Ch10;

use App\Capstone\DiffParser;
use App\Capstone\DiffReviewer;
use App\Models\AiAuditLog;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/** 10-8 AI 代码 Review：对 diff 按 8-5 的清单给结构化意见，只评论不改代码。 */
class DiffReviewTest extends CapstoneTestCase
{
    private const COMMENT = ['file' => 'app/Services/Export.php', 'line' => 13, 'checklist_id' => 'security-2',
        'problem' => '日志里记录了整批导出数据', 'evidence' => "['rows' => \$rows]"];

    private static function diff(): string
    {
        return file_get_contents(__DIR__.'/../../../../ch10-capstone/sample.diff');
    }

    public function test_parser_maps_added_lines_to_new_file_line_numbers(): void
    {
        $added = DiffParser::addedLines(self::diff());

        $this->assertSame(['app/Services/Export.php', 'composer.json'], array_keys($added));
        $this->assertSame([13, 14, 15], array_keys($added['app/Services/Export.php']));
        $this->assertSame("        Log::info('export.started', ['rows' => \$rows]);", $added['app/Services/Export.php'][13]);
        // 被替换的那一行：旧行不算，新行的行号接着数
        $this->assertSame([10 => '        "laravel/framework": "^13.0",', 11 => '        "example/csv-writer": "^2.0"'], $added['composer.json']);
    }

    public function test_review_returns_comments_that_point_at_real_added_lines(): void
    {
        $second = ['file' => 'composer.json', 'line' => 11, 'checklist_id' => 'scope-2', 'problem' => '新增了依赖，说明里没有写原因', 'evidence' => 'example/csv-writer'];
        $this->fakeModel($this->jsonText(['comments' => [self::COMMENT, $second]]));

        $comments = app(DiffReviewer::class)->review(self::diff(), $this->user->id);

        $this->assertSame([self::COMMENT, $second], $comments);
        $request = $this->modelRequest();
        $this->assertStringContainsString('"id":"security-2"', $request['input']);  // 清单进了输入
        $this->assertStringEndsWith(self::diff(), $request['input']);
        $this->assertSame(array_column(DiffReviewer::checklist(), 'id'),
            $request['text']['format']['schema']['properties']['comments']['items']['properties']['checklist_id']['enum']);
        $this->assertArrayNotHasKey('tools', $request->data()); // 没有给模型任何工具：它改不了代码
        $this->assertSame(['file:app/Services/Export.php', 'file:composer.json'], AiAuditLog::query()->sole()->sources);
    }

    public static function badComments(): array
    {
        return [
            '文件不在 diff 里' => [['file' => 'app/Other.php'] + self::COMMENT, '第 0 条指向的不是 diff 里新增的行'],
            '行不是新增的行' => [['line' => 12] + self::COMMENT, '第 0 条指向的不是 diff 里新增的行'],
            '依据不在那一行' => [['evidence' => 'password_hash'] + self::COMMENT, '第 0 条的 evidence 不在它指向的那一行里'],
            '依据出自别的行' => [['evidence' => 'Http::get'] + self::COMMENT, '第 0 条的 evidence 不在它指向的那一行里'],
            '问题为空' => [['problem' => ' '] + self::COMMENT, '第 0 条的 problem 为空或超过 200 字'],
        ];
    }

    #[DataProvider('badComments')]
    public function test_comments_that_do_not_match_the_diff_are_rejected(array $comment, string $error): void
    {
        $this->assertSame([$error], DiffReviewer::businessErrors([$comment], DiffParser::addedLines(self::diff())));

        $this->fakeModel($this->jsonText(['comments' => [$comment]]));
        $path = $this->diffFile(self::diff());
        $this->artisan('ai:review', ['diff' => $path, '--user' => $this->user->id])->expectsOutputToContain('已全部丢弃')->assertFailed();
    }

    public function test_checklist_id_outside_the_checklist_is_a_format_error(): void
    {
        $this->fakeModel($this->jsonText(['comments' => [['checklist_id' => 'style-9'] + self::COMMENT]]));

        $this->artisan('ai:review', ['diff' => $this->diffFile(self::diff()), '--user' => $this->user->id])->assertFailed();
    }

    public function test_command_prints_comments_and_changes_no_file(): void
    {
        $this->fakeModel($this->jsonText(['comments' => [self::COMMENT]]), $this->jsonText(['comments' => []]));
        $path = $this->diffFile(self::diff());
        $before = hash_file('sha256', $path);

        $this->artisan('ai:review', ['diff' => $path, '--user' => $this->user->id, '--json' => true])
            ->expectsOutputToContain('"checklist_id": "security-2"')->assertSuccessful();
        $this->artisan('ai:review', ['diff' => $path, '--user' => $this->user->id])->expectsOutputToContain('没有意见')->assertSuccessful();

        $this->assertSame($before, hash_file('sha256', $path));
        $this->artisan('ai:review', ['diff' => $path])->assertExitCode(2);
        $this->artisan('ai:review', ['diff' => '/no/such/file', '--user' => $this->user->id])->assertExitCode(2);
    }

    public function test_diff_without_added_lines_calls_no_model(): void
    {
        Http::fake();

        $this->assertSame([], app(DiffReviewer::class)->review("--- a/x.php\n+++ b/x.php\n@@ -1,2 +1,1 @@\n keep\n-removed\n", $this->user->id));
        Http::assertNothingSent();
    }

    public function test_secrets_in_the_diff_are_redacted_before_sending(): void
    {
        $this->fakeModel($this->jsonText(['comments' => []]));
        $key = 'sk-'.str_repeat('a1B2', 6);

        app(DiffReviewer::class)->review("--- a/x.php\n+++ b/x.php\n@@ -1,1 +1,2 @@\n keep\n+\$key = '{$key}';\n", $this->user->id);

        $this->assertStringContainsString("+\$key = '[api_key]';", $this->modelRequest()['input']);
        $this->assertStringNotContainsString($key, $this->modelRequest()['input']);
    }

    private function diffFile(string $content): string
    {
        $path = sys_get_temp_dir().'/review-'.uniqid().'.diff';
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return $path;
    }
}
