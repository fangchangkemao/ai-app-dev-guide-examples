<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 第 7 章 AI Agent：一次运行的全部状态都在这一行里，进程中断后凭它继续。 */
class AgentRun extends Model
{
    public const RUNNING = 'running';

    public const WAITING = 'waiting_confirmation';

    public const COMPLETED = 'completed';

    public const STOPPED = 'stopped';

    protected $fillable = ['user_id', 'status', 'stop_reason', 'input', 'model_calls', 'input_tokens', 'output_tokens',
        'cost_usd', 'pending_call', 'answer', 'plan'];

    protected function casts(): array
    {
        return ['input' => 'array', 'pending_call' => 'array', 'plan' => 'array', 'cost_usd' => 'float',
            'model_calls' => 'integer', 'input_tokens' => 'integer', 'output_tokens' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AgentStep::class)->orderBy('id');
    }

    /** 每步一行的简写，例如 ["model", "tool:lookup_course_purchase", "wait:create_refund_request"]。 */
    public function events(): array
    {
        return $this->steps()->get()
            ->map(static fn (AgentStep $step): string => $step->type.($step->name === null ? '' : ':'.$step->name))
            ->all();
    }
}
