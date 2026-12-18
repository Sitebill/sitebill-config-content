<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Версия правил конвейера (docs/roadmap/CONTENT_PIPELINE.md §3, content_pipelines). Старые версии остаются для истории. */
class PipelineRules extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'content_pipelines';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['config' => 'array', 'is_current' => 'boolean', 'created_at' => 'datetime'];
    }
}
