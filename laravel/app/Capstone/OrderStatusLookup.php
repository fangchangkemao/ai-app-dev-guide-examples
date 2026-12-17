<?php

namespace App\Capstone;

use App\Models\Order;
use App\Models\User;
use App\Tools\Tool;

/**
 * 10-4 Tool Calling 查询订单状态：只读工具，写法与第 5 章的 CoursePurchaseLookup 相同。
 *
 * 参数里没有 user_id：查谁的订单由登录会话决定。别人的订单号和不存在的订单号得到同样的结果。
 */
final class OrderStatusLookup implements Tool
{
    public function name(): string
    {
        return 'lookup_order_status';
    }

    public function description(): string
    {
        return '查询当前登录用户的订单状态。给了订单号就查那一单；order_no 为 null 时返回最近的 3 单。只能查当前用户自己的订单。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['order_no' => ['type' => ['string', 'null'], 'description' => '订单号，例如 EX20261201；用户没说就是 null']],
            'required' => ['order_no'],
            'additionalProperties' => false,
        ];
    }

    public function handle(array $arguments, User $user): array
    {
        $orderNo = $arguments['order_no'];
        $mine = Order::query()->where('user_id', $user->id);

        if ($orderNo === null) {
            return ['orders' => $mine->orderByDesc('paid_at')->limit(3)->get()->map(self::view(...))->all()];
        }
        if (! is_string($orderNo) || preg_match('/\AEX\d{8}\z/', $orderNo) !== 1) {
            return ['error' => 'order_no 格式不正确'];
        }
        $order = $mine->where('order_no', $orderNo)->first();

        return $order === null ? ['found' => false, 'order_no' => $orderNo] : ['found' => true] + self::view($order);
    }

    private static function view(Order $order): array
    {
        return [
            'order_no' => $order->order_no,
            'item' => $order->item,
            'status' => $order->status,
            'paid_at' => $order->paid_at->toDateString(),
            'shipped_at' => $order->shipped_at?->toDateString(),
            'tracking_no' => $order->tracking_no,
        ];
    }
}
