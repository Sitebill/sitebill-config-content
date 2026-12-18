<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Задание на сбор одного источника: создаётся планировщиком, берётся узлом в аренду (docs/roadmap/CONTENT_NODE_PROTOCOL.md §4). */
class SourceRun extends Model
{
    use BelongsToTenant;

    public const ACTIVE = ['queued', 'leased', 'running'];

    public $timestamps = false;

    protected $table = 'content_source_runs';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'cursor_in' => 'array', 'cursor_out' => 'array', 'stats' => 'array', 'robots' => 'array', 'manual' => 'boolean',
            'scheduled_at' => 'datetime', 'leased_at' => 'datetime', 'lease_until' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    public function source()
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    public function node()
    {
        return $this->belongsTo(Node::class, 'node_id');
    }
}
