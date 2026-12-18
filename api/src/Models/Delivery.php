<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Delivery extends Model
{
    use BelongsToTenant;

    protected $table = 'content_deliveries';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'published_at' => 'datetime', 'retracted_at' => 'datetime'];
    }
}
