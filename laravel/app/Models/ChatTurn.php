<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 10-2：对话里的一轮（用户一句、模型一句）。只有 complete 的轮次会作为历史发给模型。 */
class ChatTurn extends Model
{
    public const PENDING = 'pending';

    public const COMPLETE = 'complete';

    public const FAILED = 'failed';

    protected $fillable = ['chat_id', 'status', 'user_message', 'assistant_message'];
}
