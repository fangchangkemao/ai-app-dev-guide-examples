<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 9-2 异步处理：一次排队的摘要任务。接口只返回任务 ID，结果靠查这张表。 */
class SummaryTask extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $fillable = ['user_id', 'status', 'body', 'updates', 'summary', 'source', 'error'];

    protected function casts(): array
    {
        return ['updates' => 'array'];
    }
}
