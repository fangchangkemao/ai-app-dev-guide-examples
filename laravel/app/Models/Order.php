<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 10-4：虚构的示例订单表。 */
class Order extends Model
{
    protected $fillable = ['user_id', 'order_no', 'item', 'status', 'tracking_no', 'paid_at', 'shipped_at'];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'shipped_at' => 'datetime'];
    }
}
