<?php

namespace App\Ai;

/**
 * 2-4 流式接口的上游连接，抽成接口是为了让流式路径能用假实现测试（Http::fake() 拦不到 PHP cURL）。
 */
interface StreamTransport
{
    /**
     * 向 Responses API 发一次流式请求，上游每来一块数据调用一次 $onChunk。
     *
     * @param callable(int $status, string $chunk): bool $onChunk 返回 false 表示不再读取，连接随即中止
     * @return bool 是否读完了整个响应：连接或读取出错、被 $onChunk 中止时为 false
     */
    public function stream(string $key, string $payload, callable $onChunk): bool;
}
