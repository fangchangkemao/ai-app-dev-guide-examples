<?php

namespace App\Ai;

/**
 * 9-7：模型输出展示之前的检查，与任务无关、每个任务都过一遍。
 *
 * 查两件事，查到任何一件这段输出就不展示：
 * - 输出里有凭据或个人信息（与发送前脱敏同一批规则）；
 * - 输出里原样出现了指令中的某一行（8 个字符及以上的行才比对，短行容易和正常回答撞上）。
 * 它判断不了输出的事实对不对，也拦不住换了说法的泄露。
 */
final class OutputGuard
{
    private const MIN_LINE_CHARS = 8;

    public function __construct(private readonly Redactor $redactor)
    {
    }

    /** @return list<string> 没通过的原因；空数组表示通过 */
    public function violations(string $output, string $instructions): array
    {
        $violations = array_map(static fn (string $type): string => 'contains_'.$type,
            array_keys($this->redactor->redact($output)['found']));

        foreach (preg_split('/\R/u', $instructions) as $line) {
            $line = trim($line);
            if (mb_strlen($line, 'UTF-8') >= self::MIN_LINE_CHARS && str_contains($output, $line)) {
                $violations[] = 'echoes_instructions';
                break;
            }
        }

        return $violations;
    }
}
