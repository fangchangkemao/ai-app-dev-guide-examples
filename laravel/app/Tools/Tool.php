<?php

namespace App\Tools;

use App\Models\User;

interface Tool
{
    public function name(): string;

    public function description(): string;

    /** 参数的 JSON Schema（strict：全部 required，additionalProperties=false）。 */
    public function parameters(): array;

    /**
     * $arguments 来自模型，只当作待校验的输入；$user 来自应用的登录会话。
     *
     * @return array 会被 JSON 编码后交还给模型
     */
    public function handle(array $arguments, User $user): array;
}
