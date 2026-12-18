<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Итог одного запроса приёма: счётчики и ошибки, без текстов материалов. */
class IngestBatch extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'content_ingest_batches';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['errors' => 'array', 'received_at' => 'datetime'];
    }
}
