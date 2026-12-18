<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class NodeCommand extends Model
{
    use BelongsToTenant;

    public const TYPES = ['pause', 'resume', 'drain', 'reload_config', 'shutdown', 'tg_login_start', 'tg_login_code', 'tg_login_password'];
    public const TG_TYPES = ['tg_login_start', 'tg_login_code', 'tg_login_password'];

    public $timestamps = false;

    protected $table = 'content_node_commands';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'issued_at' => 'datetime', 'acked_at' => 'datetime'];
    }
}
