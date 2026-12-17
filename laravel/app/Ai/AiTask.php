<?php

namespace App\Ai;

use Closure;

/**
 * 9-1 应用架构：业务代码交给调用层的一次任务。
 *
 * 业务代码只描述「做什么」：任务名、Prompt 版本、指令、材料、超时、能不能缓存、结果怎么检查、
 * 模型不可用时用什么顶替。怎么发请求、重试、换模型、记账，都在 ModelGateway 里。
 */
final class AiTask
{
    /**
     * @param string $name 任务名：额度、调用记录、审计都按它归类
     * @param string $promptVersion Prompt 版本（3-5）：进缓存键和调用记录
     * @param int $timeoutSeconds 单次请求的读取超时
     * @param int $deadlineSeconds 整个任务的总截止时间，重试、等待、换模型都算在内（9-3）
     * @param string|null $cacheScope null 不缓存；其余值写进缓存键，取值相同的调用共用结果（9-4）
     * @param (Closure(string): bool)|null $check 任务自己的结果检查，例如 3-2 的 fitsCard()
     * @param (Closure(): string)|null $degrade 不调用模型的顶替结果（9-9）；没有就抛异常
     * @param list<string> $sources 这次让模型看了哪些内容的标识（记录 ID、文档名），写进审计（9-8）
     * @param array|null $format 第 10 章加的：要结构化输出时传 text.format 的内容（第 4 章的写法）；不传时请求体与之前相同
     */
    public function __construct(
        public readonly string $name,
        public readonly string $promptVersion,
        public readonly string $instructions,
        public readonly string $input,
        public readonly int $timeoutSeconds = 30,
        public readonly int $deadlineSeconds = 60,
        public readonly int $maxOutputTokens = 2048,
        public readonly ?string $cacheScope = null,
        public readonly ?Closure $check = null,
        public readonly ?Closure $degrade = null,
        public readonly array $sources = [],
        public readonly ?array $format = null,
    ) {
    }
}
