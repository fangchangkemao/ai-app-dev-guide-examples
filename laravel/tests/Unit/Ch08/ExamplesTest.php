<?php

namespace Tests\Unit\Ch08;

use PHPUnit\Framework\TestCase;

/** 第 8 章：样例文件不是应用代码，但它们引用的命令和路径必须是真的。 */
class ExamplesTest extends TestCase
{
    private static function root(string $path = ''): string
    {
        return dirname(__DIR__, 4).($path === '' ? '' : '/'.$path);
    }

    /** @return list<string> Makefile 里定义的目标 */
    private static function makeTargets(): array
    {
        preg_match_all('/^([a-z][a-z0-9-]*):/m', file_get_contents(self::root('Makefile')), $matches);

        return $matches[1];
    }

    public function test_rules_file_only_names_commands_and_paths_that_exist(): void
    {
        $rules = file_get_contents(self::root('ch08-ai-coding/AGENTS.example.md'));

        preg_match_all('/^make ([a-z-]+)$/m', $rules, $commands);
        $this->assertNotEmpty($commands[1]);
        foreach ($commands[1] as $target) {
            $this->assertContains($target, self::makeTargets(), "make {$target} 不存在");
        }

        // 反引号里看起来像路径的内容：ChNN 是占位，换成一个真实的章号再查
        preg_match_all('/`([A-Za-z0-9_.\/-]+(?:\/|\.(?:md|php|json|example)))`/', $rules, $paths);
        $this->assertGreaterThanOrEqual(8, count($paths[1]));
        foreach ($paths[1] as $path) {
            $this->assertFileExists(self::root(str_replace('ChNN', 'Ch06', $path)), "{$path} 不存在");
        }
        $this->assertFileExists(self::root('.env.example'));
    }

    public function test_review_checklist_json_and_markdown_are_in_sync(): void
    {
        $items = json_decode(file_get_contents(self::root('ch08-ai-coding/review-checklist.json')), true, 8, JSON_THROW_ON_ERROR);
        $markdown = file_get_contents(self::root('ch08-ai-coding/review-checklist.md'));

        $this->assertSame(count($items), count(array_unique(array_column($items, 'id'))), 'id 有重复');
        foreach ($items as $item) {
            $this->assertSame(['id', 'area', 'check', 'evidence'], array_keys($item));
            $this->assertMatchesRegularExpression('/\A[a-z]+-\d+\z/', $item['id']);
            foreach ($item as $value) {
                $this->assertIsString($value);
                $this->assertNotSame('', trim($value));
            }
            $this->assertStringContainsString("- [ ] `{$item['id']}` {$item['check']}（依据：{$item['evidence']}）", $markdown);
            $this->assertStringContainsString("## {$item['area']}\n", $markdown);
        }
        $this->assertSame(count($items), substr_count($markdown, '- [ ] '));
    }

    public function test_permission_example_is_well_formed_and_keeps_its_promises(): void
    {
        $settings = json_decode(
            file_get_contents(self::root('ch08-ai-coding/permissions/claude-code.settings.example.json')), true, 8, JSON_THROW_ON_ERROR);
        $permissions = $settings['permissions'];

        $this->assertSame(['allow', 'ask', 'deny'], array_keys($permissions));
        $all = [];
        foreach ($permissions as $list => $rules) {
            $this->assertTrue(array_is_list($rules));
            foreach ($rules as $rule) {
                $this->assertMatchesRegularExpression('/\A(Bash|Read|Edit)\([^()]+\)\z/', $rule, "{$list} 里的规则写法不对");
                $all[] = $rule;
            }
        }
        $this->assertSame(count($all), count(array_unique($all)), '同一条规则出现在了两个列表里');

        // README 里说的三件事
        $this->assertContains('Read(./.env)', $permissions['deny']);
        $this->assertContains('Read(./laravel/.env)', $permissions['deny']);
        foreach (['Bash(git push *)', 'Bash(git commit *)', 'Bash(composer require *)', 'Bash(rm *)'] as $rule) {
            $this->assertContains($rule, $permissions['ask']);
        }
        // 直接放行的只有读状态和跑测试；写入类命令不在其中
        foreach ($permissions['allow'] as $rule) {
            $this->assertMatchesRegularExpression('/\ABash\((make (test|scan)|php artisan test|python3 -m unittest|node --test|git (status|diff|log))( \*)?\)\z/', $rule);
            if (preg_match('/\ABash\(make ([a-z-]+)\)\z/', $rule, $m) === 1) {
                $this->assertContains($m[1], self::makeTargets());
            }
        }
        // 项目文件里不设权限模式：跳过确认的模式不该由仓库替每个人决定
        $this->assertArrayNotHasKey('defaultMode', $permissions);
    }
}
