<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class NodeCommand extends Model
{
    use BelongsToTenant;

    public const TYPES = ['pause', 'resume', 'drain', 'reload_config', 'shutdown'];

    public $timestamps = false;

    protected $table = 'content_node_commands';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'acked_at' => 'datetime'];
    }
}
