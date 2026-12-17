<?php

namespace App\Agent;

/**
 * 7-5 Memory：短期记忆就是这次运行的 input（已经落库，见 AgentRun）。
 * 它每一步都在变长；这里处理的是其中的工具结果。
 */
final class History
{
    /**
     * 发给模型之前，把较早的、过长的工具结果换成截断版；最近 $keepRecent 条保持原样。
     *
     * 只改 function_call_output 的 output，不删除任何一项：function_call 与它的结果、
     * 推理项与后面的项都保持成对，请求的结构不变。落库的 input 不动，这里只影响这一次发送。
     */
    public static function shrinkOldToolOutputs(array $input, int $keepRecent, int $maxChars): array
    {
        $positions = array_keys(array_filter($input, static fn ($item): bool => ($item['type'] ?? null) === 'function_call_output'));
        $old = $keepRecent > 0 ? array_slice($positions, 0, -$keepRecent) : $positions;

        foreach ($old as $position) {
            $output = (string) ($input[$position]['output'] ?? '');
            if (mb_strlen($output) > $maxChars) {
                $input[$position]['output'] = json_encode(
                    ['truncated' => true, 'preview' => mb_substr($output, 0, $maxChars)],
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                );
            }
        }

        return $input;
    }
}
