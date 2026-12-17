<?php

namespace Tests\Support;

use App\Ai\StreamTransport;

/** 测试用的假上游：把准备好的数据块依次交给回调，不发请求。 */
final class FakeStreamTransport implements StreamTransport
{
    public ?string $key = null;

    public ?array $payload = null;

    /**
     * @param list<string> $chunks 上游数据，按到达顺序分块
     * @param bool $completes 数据给完后连接是否正常结束；false 模拟读到一半断开
     */
    public function __construct(private readonly array $chunks, private readonly int $status = 200, private readonly bool $completes = true)
    {
    }

    public function stream(string $key, string $payload, callable $onChunk): bool
    {
        $this->key = $key;
        $this->payload = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        foreach ($this->chunks as $chunk) {
            if (! $onChunk($this->status, $chunk)) {
                return false;
            }
        }

        return $this->completes;
    }
}
