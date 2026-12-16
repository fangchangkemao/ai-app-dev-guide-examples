<?php

namespace App\Support;

use RuntimeException;

final class ResponseText
{
    public static function extract(array $response): string
    {
        if (($response['status'] ?? null) !== 'completed') {
            throw new RuntimeException('模型响应未完成');
        }

        $text = '';
        foreach ($response['output'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'refusal') {
                    throw new RuntimeException('模型拒绝了本次请求');
                }
                if (($part['type'] ?? null) === 'output_text') {
                    $text .= $part['text'] ?? '';
                }
            }
        }

        if (trim($text) === '') {
            throw new RuntimeException('模型未返回可展示的文本');
        }

        return $text;
    }
}
