<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Источник материалов (поставщик): внешний сервис по ключу, ручной ввод или импорт файла.
 * Ключ показывается один раз при выдаче; в БД — хэш SHA-256 и префикс для опознания в списке.
 */
class Source extends Model
{
    use BelongsToTenant;

    public const CHANNELS = ['api', 'manual', 'file', 'node'];
    public const TRUSTS = ['official', 'media', 'social', 'unknown'];
    public const MODES = ['test', 'live'];
    public const KEY_PREFIX = 'cfk_';

    /** Имя служебного источника ручного ввода: создаётся сам, ключа не имеет. */
    public const MANUAL_NAME = 'Ручной ввод';

    protected $table = 'content_sources';

    protected $fillable = [
        'name', 'channel', 'trust', 'mode', 'active', 'default_project_id', 'expected_interval_min', 'settings',
        'adapter', 'url', 'adapter_config', 'fetch_interval_min', 'max_items_per_run', 'node_selector', 'secret_ref', 'secret_mode',
    ];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'settings' => 'array',
            'adapter_config' => 'array',
            'node_selector' => 'array',
            'cursor' => 'array',
            'next_run_at' => 'datetime',
            'last_item_at' => 'datetime',
            'key_rotated_at' => 'datetime',
        ];
    }

    public function items()
    {
        return $this->hasMany(Item::class, 'source_id');
    }

    /** Выдаёт новый ключ, старый перестаёт работать. Открытый ключ возвращается один раз и нигде не хранится. */
    public function issueKey(): string
    {
        $plain = self::KEY_PREFIX . Str::random(40);
        $this->key_hash = self::hashKey($plain);
        $this->key_prefix = substr($plain, 0, 8);
        $this->key_rotated_at = now();
        $this->save();

        return $plain;
    }

    public static function hashKey(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Ищет источник по открытому ключу среди всех тенантов: тенант определяется по ключу, а не по хосту. */
    public static function findByKey(string $plain): ?self
    {
        if (! str_starts_with($plain, self::KEY_PREFIX) || strlen($plain) > 100) {
            return null;
        }

        return self::query()->withoutGlobalScopes()->where('key_hash', self::hashKey($plain))->first();
    }
}
