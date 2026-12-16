<?php

namespace Tests\Unit\Ch04;

use App\Exceptions\StructuredOutputException;
use App\Support\InstallIssueSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 第 4 章：格式正确与业务正确是两层检查（1-4）。 */
class InstallIssueSchemaTest extends TestCase
{
    public const POST = '升级到 Laravel 13.2 后，Docker 里执行 php artisan migrate 报 SQLSTATE[HY000] [2002] Connection refused。本机直接跑没问题。';

    public static function valid(array $override = []): array
    {
        return $override + [
            'category' => 'database',
            'framework_version' => 'Laravel 13.2',
            'environment' => 'Docker',
            'error_text' => 'SQLSTATE[HY000] [2002] Connection refused',
            'repro_steps' => ['在 Docker 里执行 php artisan migrate'],
            'needs_more_info' => false,
        ];
    }

    public function test_schema_is_strict_mode_compatible(): void
    {
        $schema = InstallIssueSchema::jsonSchema();

        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(array_keys($schema['properties']), $schema['required'], 'strict 模式下每个字段都要列入 required');
    }

    public function test_shared_schema_file_is_in_sync(): void
    {
        $file = dirname(__DIR__, 4).'/ch04-structured-output/install_issue.schema.json';

        $this->assertSame(InstallIssueSchema::jsonSchema(), json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_decodes_a_valid_object(): void
    {
        $this->assertSame(self::valid(), InstallIssueSchema::decode(json_encode(self::valid())));
    }

    public static function malformed(): array
    {
        $drop = self::valid();
        unset($drop['environment']);

        return [
            '不是 JSON' => ['{"category": "database"', '不是合法 JSON'],
            '顶层是数组' => ['["database"]', '顶层不是 JSON 对象'],
            '缺字段' => [json_encode($drop), '缺少字段 environment'],
            '多字段' => [json_encode(self::valid() + ['confidence' => 0.9]), '多余字段 confidence'],
            '枚举外的值' => [json_encode(self::valid(['category' => 'network'])), 'category 不在允许值内'],
            '类型不对' => [json_encode(self::valid(['needs_more_info' => 'false'])), 'needs_more_info 必须是布尔值'],
            '数组元素类型不对' => [json_encode(self::valid(['repro_steps' => [1]])), 'repro_steps 必须是字符串数组'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_rejects_malformed_output_as_format_error(string $json, string $message): void
    {
        try {
            InstallIssueSchema::decode($json);
            $this->fail('应抛出异常');
        } catch (StructuredOutputException $e) {
            $this->assertSame('format', $e->reason);
            $this->assertContains($message, $e->errors);
        }
    }

    public function test_well_formed_output_can_still_fail_business_checks(): void
    {
        $this->assertSame([], InstallIssueSchema::businessErrors(self::valid(), self::POST));

        // 报错文本像模像样，但帖子里没有这句话
        $this->assertSame(
            ['error_text 不是原文中的文字'],
            InstallIssueSchema::businessErrors(self::valid(['error_text' => 'Access denied for user root']), self::POST),
        );
        // 帖子没写小版本，模型按「常见配置」补了一个
        $this->assertSame(
            ['framework_version 在原文中找不到'],
            InstallIssueSchema::businessErrors(self::valid(['framework_version' => 'Laravel 13.2.1']), self::POST),
        );
        // 字段关系：缺了关键信息却说不需要追问
        $this->assertSame(
            ['关键信息缺失时 needs_more_info 必须为 true'],
            InstallIssueSchema::businessErrors(self::valid(['environment' => null]), self::POST),
        );
        $this->assertSame([], InstallIssueSchema::businessErrors(self::valid(['environment' => null, 'needs_more_info' => true]), self::POST));
    }

    public function test_empty_strings_count_as_missing(): void
    {
        // 可空字段可能拿到 "" 而不是 null；空串是任何文本的子串，不能让它混过「原文里找得到」
        $empty = ['framework_version' => '', 'environment' => '  ', 'error_text' => ''];

        $this->assertSame(
            ['关键信息缺失时 needs_more_info 必须为 true'],
            InstallIssueSchema::businessErrors(self::valid($empty), self::POST),
        );
        $this->assertSame([], InstallIssueSchema::businessErrors(self::valid($empty + ['needs_more_info' => true]), self::POST));
    }
}
