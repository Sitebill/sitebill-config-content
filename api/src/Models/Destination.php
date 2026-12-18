<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Назначение доставки: новости сайта или универсальный webhook. Адрес и заголовки с секретами хранятся зашифрованными. */
class Destination extends Model
{
    use BelongsToTenant;

    public const TYPES = ['site_news', 'webhook'];

    protected $table = 'content_destinations';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return ['config' => 'encrypted:array', 'allow_auto_publish' => 'boolean', 'active' => 'boolean'];
    }
}
