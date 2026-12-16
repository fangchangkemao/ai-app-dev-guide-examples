<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentStep extends Model
{
    protected $fillable = ['agent_run_id', 'type', 'name', 'detail'];

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }
}
