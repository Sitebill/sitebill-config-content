<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Telegram-группа для отчётов (или ожидающая привязки ссылка с кодом). */
class ReportChannel extends Model
{
    use BelongsToTenant;

    public const LOCALES = ['ru', 'en', 'sr', 'tg'];
    /** После стольких подряд неудачных отправок группа отключается (бота убрали, группа переехала). */
    public const MAX_FAILS = 5;

    protected $table = 'content_report_channels';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['minimal' => 'boolean', 'expires_at' => 'datetime', 'linked_at' => 'datetime'];
    }
}
