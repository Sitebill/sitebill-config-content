<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Принятый материал поставщика: как есть, после очистки. Единица приёма, не единица работы редактора (это сюжет, фаза 2). */
class Item extends Model
{
    use BelongsToTenant;

    public const KINDS = ['article', 'post', 'document', 'note'];
    public const METHODS = ['api', 'bot', 'feed', 'web', 'manual'];
    public const STATES = ['received', 'skipped', 'duplicate', 'routed', 'unrouted', 'retracted', 'error'];

    protected $table = 'content_items';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_test' => 'boolean',
            'published_at' => 'datetime',
            'supplier_updated_at' => 'datetime',
            'received_at' => 'datetime',
            'retracted_at' => 'datetime',
        ];
    }

    public function source()
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    public function media()
    {
        return $this->hasMany(ItemMedia::class, 'item_id')->orderBy('position');
    }
}
