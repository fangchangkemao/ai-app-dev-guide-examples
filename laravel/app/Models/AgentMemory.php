<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 7-5 Memory：一条跨运行保留的用户信息。每个用户每个 key 一行。 */
class AgentMemory extends Model
{
    protected $fillable = ['user_id', 'key', 'content', 'agent_run_id'];
}
