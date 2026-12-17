<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 9-8 权限与审计：谁在什么时候让模型看了什么、结果怎样。只能新增，不能改、不能删。
 *
 * 这里拦的是经过这个模型类的修改和删除；绕过它直接写 SQL、或数据库账号本身的权限，不在这个类能管的范围。
 */
class AiAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'ai_call_id', 'task', 'outcome', 'model', 'prompt_version', 'input_hash', 'sources', 'redactions', 'violations'];

    protected function casts(): array
    {
        return ['sources' => 'array', 'redactions' => 'array', 'violations' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('审计记录不能修改'));
        static::deleting(static fn () => throw new LogicException('审计记录不能删除'));
    }
}
