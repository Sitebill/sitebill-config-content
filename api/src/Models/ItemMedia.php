<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ItemMedia extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'content_item_media';

    protected $guarded = ['id', 'tenant_id'];
}
