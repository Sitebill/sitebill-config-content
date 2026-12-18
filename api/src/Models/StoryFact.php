<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Факт сюжета: утверждение + дословная цитата из материала-источника. В черновик попадают только включённые факты. */
class StoryFact extends Model
{
    use BelongsToTenant;

    protected $table = 'content_story_facts';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['verified' => 'boolean', 'included' => 'boolean', 'edited' => 'boolean'];
    }
}
