<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class NodeMetric extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'content_node_metrics';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['http' => 'array', 'robots' => 'array', 'items' => 'array', 'bucket_at' => 'datetime'];
    }
}
