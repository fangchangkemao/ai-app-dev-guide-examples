<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 10-6、10-7、10-9：虚构的示例工单表。draft 是模型起草、人还没确认的；open 才是真正建了的工单。 */
class SupportTicket extends Model
{
    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const DISCARDED = 'discarded';

    public const CATEGORIES = ['order', 'refund', 'account', 'technical', 'other'];

    protected $fillable = ['user_id', 'status', 'source', 'category', 'title', 'body', 'order_no'];
}
