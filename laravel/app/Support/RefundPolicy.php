<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** 第 7 章示例的业务规则：购买后 7 天内可以申请退款。固定流程和 Agent 的工具共用这一条。 */
final class RefundPolicy
{
    public const WINDOW_DAYS = 7;

    public static function withinWindow(CarbonInterface $purchasedAt, CarbonInterface $now): bool
    {
        // 按日期算，不按小时：第 7 天当天仍可申请
        $days = (int) $purchasedAt->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());

        return $days >= 0 && $days <= self::WINDOW_DAYS;
    }
}
