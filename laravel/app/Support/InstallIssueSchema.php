<?php

namespace App\Support;

use App\Exceptions\StructuredOutputException;
use JsonException;

/**
 * 第 4 章 Structured Output：安装排错信息的 Schema 与两层检查。
 *
 * 任务来自 1-5 的示例：「识别框架版本、运行环境、报错文本和复现步骤；
 * 原文未提供的信息留空，不根据常见配置猜测。」
 * Schema 同时保存在 ch04-structured-output/install_issue.schema.json，供 Python / Node 示例使用；
 * 测试会比对两边一致。
 */
final class InstallIssueSchema
{
    public const NAME = 'install_issue';

    public const CATEGORIES = ['installation', 'database', 'queue', 'deployment', 'other'];

    private const NULLABLE_STRINGS = ['framework_version', 'environment', 'error_text'];

    /** strict 模式要求：所有字段都列入 required，additionalProperties 为 false；可空用类型联合表示。 */
    public static function jsonSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category' => ['type' => 'string', 'enum' => self::CATEGORIES],
                'framework_version' => ['type' => ['string', 'null'], 'description' => '原文写明的框架版本；没写就是 null'],
                'environment' => ['type' => ['string', 'null'], 'description' => '原文写明的运行环境；没写就是 null'],
                'error_text' => ['type' => ['string', 'null'], 'description' => '从原文逐字摘出的报错文本；没有就是 null'],
                'repro_steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                'needs_more_info' => ['type' => 'boolean'],
            ],
            'required' => ['category', 'framework_version', 'environment', 'error_text', 'repro_steps', 'needs_more_info'],
            'additionalProperties' => false,
        ];
    }

    /** 第一层：格式。即使开了 strict，也不假设上游一定返回合法结果。 */
    public static function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new StructuredOutputException('format', ['不是合法 JSON']);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new StructuredOutputException('format', ['顶层不是 JSON 对象']);
        }

        $errors = [];
        $required = self::jsonSchema()['required'];
        foreach (array_diff($required, array_keys($data)) as $missing) {
            $errors[] = "缺少字段 {$missing}";
        }
        foreach (array_diff(array_keys($data), $required) as $extra) {
            $errors[] = "多余字段 {$extra}";
        }
        if ($errors !== []) {
            throw new StructuredOutputException('format', $errors);
        }

        if (!in_array($data['category'], self::CATEGORIES, true)) {
            $errors[] = 'category 不在允许值内';
        }
        foreach (self::NULLABLE_STRINGS as $field) {
            if ($data[$field] !== null && !is_string($data[$field])) {
                $errors[] = "{$field} 必须是字符串或 null";
            }
        }
        if (!is_array($data['repro_steps']) || !array_is_list($data['repro_steps'])
            || array_filter($data['repro_steps'], static fn ($step): bool => !is_string($step)) !== []) {
            $errors[] = 'repro_steps 必须是字符串数组';
        }
        if (!is_bool($data['needs_more_info'])) {
            $errors[] = 'needs_more_info 必须是布尔值';
        }
        if ($errors !== []) {
            throw new StructuredOutputException('format', $errors);
        }

        return $data;
    }

    /**
     * 第二层：业务。Schema 管不到「内容是否来自这篇帖子」和「字段之间是否自洽」。
     * 可空字段除了 null 还可能拿到空字符串，这里把两者都当作「没有」。
     *
     * @return list<string> 空数组表示通过
     */
    public static function businessErrors(array $data, string $post): array
    {
        $errors = [];
        $haystack = self::squash($post);

        if (!self::blank($data['error_text']) && !str_contains($haystack, self::squash($data['error_text']))) {
            $errors[] = 'error_text 不是原文中的文字';
        }
        if (!self::blank($data['framework_version']) && !str_contains($haystack, self::squash($data['framework_version']))) {
            $errors[] = 'framework_version 在原文中找不到';
        }
        $missing = self::blank($data['framework_version']) || self::blank($data['environment']) || self::blank($data['error_text']);
        if ($missing && $data['needs_more_info'] === false) {
            $errors[] = '关键信息缺失时 needs_more_info 必须为 true';
        }

        return $errors;
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }

    private static function squash(string $text): string
    {
        return preg_replace('/\s+/u', ' ', trim($text));
    }
}
