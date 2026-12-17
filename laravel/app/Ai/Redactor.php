<?php

namespace App\Ai;

/**
 * 9-7 Production Safety：发给模型之前，把凭据和个人信息换成占位符。
 *
 * 只认下面几种写法固定的内容，按正则匹配（password= 这类写法的值只认 ASCII 字符）；写法不在其中的（姓名、地址、没有前缀的随机串）识别不了。
 * 同一批规则也用来检查模型的输出（OutputGuard）。
 */
final class Redactor
{
    /** 顺序有意义：先换掉整段凭据，再找其中可能被误认成手机号的数字 */
    private const PATTERNS = [
        'api_key' => '/\bsk-[A-Za-z0-9_-]{20,}/',
        'bearer_token' => '/\bBearer\s+[A-Za-z0-9._~+\/-]{20,}=*/',
        'password' => '/\b(password|passwd|pwd|secret|token)\s*[=:]\s*[\x21-\x7E]+/i',
        'email' => '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
        'cn_mobile' => '/(?<!\d)1[3-9]\d{9}(?!\d)/',
    ];

    /** @return array{text: string, found: array<string, int>} found：每种内容换掉了几处 */
    public function redact(string $text): array
    {
        $found = [];
        foreach (self::PATTERNS as $type => $pattern) {
            $text = preg_replace($pattern, '['.$type.']', $text, -1, $count);
            if ($count > 0) {
                $found[$type] = $count;
            }
        }

        return ['text' => $text, 'found' => $found];
    }
}
