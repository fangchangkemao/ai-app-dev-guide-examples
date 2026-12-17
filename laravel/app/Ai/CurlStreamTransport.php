<?php

namespace App\Ai;

/** 2-4 原文里的 cURL 调用，选项与原文相同：连接超时 5 秒、总超时 90 秒。测试不会执行这个类。 */
final class CurlStreamTransport implements StreamTransport
{
    public function stream(string $key, string $payload, callable $onChunk): bool
    {
        $curl = curl_init('https://api.openai.com/v1/responses');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$key,
                'Content-Type: application/json',
                'Accept: text/event-stream',
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 90,
            // 返回值与收到的字节数不等时 cURL 中止传输
            CURLOPT_WRITEFUNCTION => static fn ($handle, string $chunk): int => $onChunk(curl_getinfo($handle, CURLINFO_HTTP_CODE), $chunk) ? strlen($chunk) : 0,
        ]);

        return curl_exec($curl) !== false;
    }
}
