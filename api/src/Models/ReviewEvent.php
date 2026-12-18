<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Автопубликация (docs/roadmap/CONTENT_PIPELINE.md §7). */
class ReviewEvent extends Model
{
    use BelongsToTenant;

    protected $table = 'content_review_events';

    public $timestamps = false;

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['config' => 'array', 'reasons' => 'array', 'inputs' => 'array', 'first_try_ok' => 'boolean', 'human_at' => 'datetime', 'created_at' => 'datetime', 'edit_ratio' => 'float'];
    }
}
