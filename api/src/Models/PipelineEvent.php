<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Событие конвейера (append-only). Тексты материалов сюда не попадают: только id, счётчики и коды, чтобы журнал
 * можно было безопасно показывать в отчётах и интерфейсе (docs/roadmap/CONTENT_PIPELINE.md §8).
 */
class PipelineEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $table = 'content_pipeline_events';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }
}
