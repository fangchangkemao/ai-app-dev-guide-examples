<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 10-2 Streaming Chat：一次多轮对话。 */
class Chat extends Model
{
    protected $fillable = ['user_id'];

    public function turns(): HasMany
    {
        return $this->hasMany(ChatTurn::class)->orderBy('id');
    }
}
