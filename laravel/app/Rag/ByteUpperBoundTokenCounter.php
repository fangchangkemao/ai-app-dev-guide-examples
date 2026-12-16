<?php

namespace App\Rag;

/**
 * 默认实现：用 UTF-8 字节数作为 Token 数的上界。
 *
 * 这不是估算。按字节合并的 BPE 分词器里，每个 Token 至少覆盖一个字节，
 * 所以 Token 数不会超过字节数；按它装箱只会装少、不会超预算（中文大约浪费一半以上）。
 * 要装得更满，换成所选模型的分词器或计数接口，并在容器里重新绑定 TokenCounter。
 */
final class ByteUpperBoundTokenCounter implements TokenCounter
{
    public function count(string $text): int
    {
        return strlen($text);
    }
}
