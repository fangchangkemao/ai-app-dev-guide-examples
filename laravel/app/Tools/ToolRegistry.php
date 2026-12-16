<?php

namespace App\Tools;

use App\Models\User;
use JsonException;

final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(Tool ...$tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /** Responses API 的 tools 数组。 */
    public function definitions(): array
    {
        return array_values(array_map(static fn (Tool $tool): array => [
            'type' => 'function',
            'name' => $tool->name(),
            'description' => $tool->description(),
            'parameters' => $tool->parameters(),
            'strict' => true,
        ], $this->tools));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->tools);
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * 执行模型请求的一次工具调用。
     * 模型犯的错（未知工具、参数不合法）作为结果交还给模型，不抛异常；
     * 工具自身的故障（数据库异常等）照常抛出，由调用方统一处理。
     */
    public function run(string $name, string $argumentsJson, User $user): array
    {
        $parsed = $this->parse($name, $argumentsJson);

        return isset($parsed['error']) ? $parsed : $this->tools[$name]->handle($parsed['arguments'], $user);
    }

    /**
     * 只做检查，不执行：工具存在、参数是 JSON 对象、字段与定义一致。
     * 第 7 章的 Agent 在决定「直接执行还是先问人」之前先调用它。
     *
     * @return array{arguments: array}|array{error: string}
     */
    public function parse(string $name, string $argumentsJson): array
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return ['error' => '未知工具'];
        }

        try {
            $arguments = json_decode($argumentsJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['error' => '参数不是合法 JSON'];
        }
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return ['error' => '参数必须是 JSON 对象'];
        }

        $schema = $tool->parameters();
        $allowed = array_keys($schema['properties'] ?? []);
        if (array_diff(array_keys($arguments), $allowed) !== []) {
            return ['error' => '包含未定义的参数']; // 例如模型自己加上 user_id
        }
        if (array_diff($schema['required'] ?? [], array_keys($arguments)) !== []) {
            return ['error' => '缺少必填参数'];
        }

        return ['arguments' => $arguments];
    }
}
