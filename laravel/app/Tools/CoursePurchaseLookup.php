<?php

namespace App\Tools;

use App\Models\CoursePurchase;
use App\Models\User;

/**
 * 1-5 的例子「我买过这门课吗？」：查询当前登录用户是否购买了某门课程。
 * 参数里没有 user_id——查谁的订单由会话决定，不由模型决定。
 */
final class CoursePurchaseLookup implements Tool
{
    public function name(): string
    {
        return 'lookup_course_purchase';
    }

    public function description(): string
    {
        return '查询当前登录用户是否购买了指定课程。只能查询当前用户自己的购买记录。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'course_slug' => ['type' => 'string', 'description' => '课程标识，例如 ai-app-dev-guide-for-engineers'],
            ],
            'required' => ['course_slug'],
            'additionalProperties' => false,
        ];
    }

    public function handle(array $arguments, User $user): array
    {
        $slug = $arguments['course_slug'];
        if (!is_string($slug) || preg_match('/\A[a-z0-9-]{1,100}\z/', $slug) !== 1) {
            return ['error' => 'course_slug 格式不正确'];
        }

        $purchase = CoursePurchase::query()
            ->where('user_id', $user->id)
            ->where('course_slug', $slug)
            ->first();

        return [
            'course_slug' => $slug,
            'purchased' => $purchase !== null,
            'purchased_at' => $purchase?->purchased_at?->toDateString(),
        ];
    }
}
