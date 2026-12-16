<?php

namespace App\Agent;

use App\Models\User;

/**
 * 第 7 章 AI Agent：有副作用的工具实现这个接口。
 *
 * 没实现它的工具是只读的，Agent 直接执行；实现了的，在人确认之前不执行。
 * 一个工具属于哪一类写在代码里，不由模型或 Prompt 决定。
 */
interface RequiresConfirmation
{
    /**
     * 问人之前先查一遍：明显做不了的请求直接把原因交还模型，不打扰人。
     * 人确认之后执行时，handle() 还要再查一遍——两次之间状态可能变了。
     *
     * @return array|null 做不了时返回 ['error' => 原因]；可以去问人时返回 null
     */
    public function precheck(array $arguments, User $user): ?array;

    /** 给人看的说明：由应用根据已校验的参数生成，不直接展示模型自己的说法。 */
    public function summary(array $arguments): string;
}
