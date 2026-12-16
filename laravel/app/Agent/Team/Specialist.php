<?php

namespace App\Agent\Team;

use App\Agent\RequiresConfirmation;
use App\Models\User;
use App\Services\OpenAiResponses;
use App\Support\ResponseText;
use App\Tools\ToolRegistry;
use InvalidArgumentException;

/**
 * 7-7 多智能体协作：一个专员 = 一段自己的规则 + 一份自己的工具清单 + 一个有上限的小循环。
 *
 * 专员只看得到协调者写给它的那个问题，看不到用户的原话和别的专员的结果；
 * 它没有「再去找别人」的工具，所以委派只有一层；它的工具必须是只读的。
 */
final class Specialist
{
    public const MAX_ROUNDS = 3;

    public function __construct(
        public readonly string $name,
        public readonly string $description,
        private readonly string $instructions,
        private readonly ToolRegistry $tools,
        private readonly OpenAiResponses $client,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,30}\z/', $name) !== 1) {
            throw new InvalidArgumentException('专员名只能用小写字母、数字和下划线');
        }
        foreach ($tools->names() as $toolName) {
            if ($tools->get($toolName) instanceof RequiresConfirmation) {
                throw new InvalidArgumentException("专员不能持有需要人确认的工具：{$toolName}");
            }
        }
    }

    /**
     * @param list<array> $trace 每次模型调用和工具调用追加一行
     * @return array{answer: string}|array{error: string}
     */
    public function answer(string $question, User $user, CallBudget $budget, array &$trace): array
    {
        $input = [['role' => 'user', 'content' => $question]];

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            if (!$budget->take()) {
                return ['error' => '模型调用额度已用完'];
            }
            $data = $this->client->create([
                'model' => $this->client->model(),
                'instructions' => $this->instructions,
                'input' => $input,
                'tools' => $this->tools->definitions(),
                'max_output_tokens' => 1024,
                'store' => false,
                'include' => ['reasoning.encrypted_content'],
            ]);
            $trace[] = ['agent' => $this->name, 'type' => 'model'];
            if (($data['status'] ?? null) !== 'completed') {
                return ['error' => '专员的响应未完成'];
            }

            $output = $data['output'] ?? [];
            $calls = array_values(array_filter($output, static fn ($item): bool => ($item['type'] ?? null) === 'function_call'));
            if ($calls === []) {
                return ['answer' => ResponseText::extract($data)];
            }

            array_push($input, ...$output);
            foreach ($calls as $call) {
                $toolName = (string) ($call['name'] ?? '');
                $result = $this->tools->run($toolName, (string) ($call['arguments'] ?? ''), $user);
                $trace[] = ['agent' => $this->name, 'type' => 'tool', 'name' => $toolName, 'ok' => !isset($result['error'])];
                $input[] = [
                    'type' => 'function_call_output',
                    'call_id' => $call['call_id'] ?? '',
                    'output' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ];
            }
        }

        return ['error' => '专员的工具调用轮数超过上限'];
    }
}
