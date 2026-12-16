<?php

namespace App\Tools;

use App\Agent\RequiresConfirmation;
use App\Models\CoursePurchase;
use App\Models\RefundRequest;
use App\Models\User;
use App\Support\RefundPolicy;

/**
 * 第 7 章 AI Agent：为当前登录用户提交退款申请——示例里唯一有副作用的工具。
 *
 * 能不能退由这里的代码判断（购买记录、7 天期限、是否已有申请），不看模型怎么说。
 */
final class CreateRefundRequest implements RequiresConfirmation, Tool
{
    public function name(): string
    {
        return 'create_refund_request';
    }

    public function description(): string
    {
        return '为当前登录用户提交指定课程的退款申请。会写入数据，执行前需要用户本人确认。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'course_slug' => ['type' => 'string', 'description' => '课程标识，例如 ai-app-dev-guide-for-engineers'],
                'reason' => ['type' => 'string', 'description' => '用户说明的退款原因，照用户的原话概括，不超过 200 字'],
            ],
            'required' => ['course_slug', 'reason'],
            'additionalProperties' => false,
        ];
    }

    public function precheck(array $arguments, User $user): ?array
    {
        $error = $this->problem($arguments, $user);

        return $error === null ? null : ['error' => $error];
    }

    public function summary(array $arguments): string
    {
        return "为课程 {$arguments['course_slug']} 提交退款申请，原因：{$arguments['reason']}";
    }

    public function handle(array $arguments, User $user): array
    {
        $error = $this->problem($arguments, $user);
        if ($error !== null) {
            return ['error' => $error];
        }

        $request = RefundRequest::create([
            'user_id' => $user->id,
            'course_slug' => $arguments['course_slug'],
            'reason' => $arguments['reason'],
        ]);

        return ['request_id' => $request->id, 'course_slug' => $request->course_slug, 'status' => 'pending_review'];
    }

    /** 不能提交时返回原因。 */
    private function problem(array $arguments, User $user): ?string
    {
        $slug = $arguments['course_slug'];
        $reason = $arguments['reason'];
        if (!is_string($slug) || preg_match('/\A[a-z0-9-]{1,100}\z/', $slug) !== 1) {
            return 'course_slug 格式不正确';
        }
        if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 200) {
            return '退款原因需要 1 到 200 个字';
        }

        $purchase = CoursePurchase::query()->where('user_id', $user->id)->where('course_slug', $slug)->first();
        if ($purchase === null) {
            return '没有这门课程的购买记录';
        }
        if (!RefundPolicy::withinWindow($purchase->purchased_at, now())) {
            return '购买已超过 7 天，不能申请退款';
        }
        if (RefundRequest::query()->where('user_id', $user->id)->where('course_slug', $slug)->exists()) {
            return '这门课程已经有退款申请';
        }

        return null;
    }
}
