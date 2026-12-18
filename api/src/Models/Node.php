<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Узел сбора: контейнер владельца фабрики, который сам звонит в фабрику (docs/roadmap/CONTENT_NODE_PROTOCOL.md).
 * Ключ узла показывается один раз; в БД — sha256. Одноразовый код подключения живёт 30 минут и тоже хранится хэшем.
 */
class Node extends Model
{
    use BelongsToTenant;

    public const KEY_PREFIX = 'cnk_';
    public const CODE_TTL_MINUTES = 30;
    public const HEARTBEAT_EVERY = 30;
    public const COMMANDS = ['pause', 'resume', 'drain', 'reload_config', 'shutdown'];
    public const ADAPTERS = ['rss', 'sitemap', 'html', 'api', 'jsonfeed', 'telegram'];

    protected $table = 'content_nodes';

    protected $guarded = ['id', 'tenant_id', 'key_hash', 'enroll_code_hash'];

    protected $hidden = ['key_hash', 'enroll_code_hash'];

    protected function casts(): array
    {
        return [
            'capabilities' => 'array', 'adapters' => 'array', 'labels' => 'array', 'local_secret_names' => 'array', 'last_metrics' => 'array',
            'enabled' => 'boolean', 'enroll_expires_at' => 'datetime', 'last_heartbeat_at' => 'datetime', 'revoked_at' => 'datetime',
        ];
    }

    public function runs()
    {
        return $this->hasMany(SourceRun::class, 'node_id');
    }

    /** Новый одноразовый код: возвращается открытым один раз. Формат XXXX-XXXX без похожих символов. */
    public function issueCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $this->forceFill(['enroll_code_hash' => self::hash($raw), 'enroll_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)])->save();

        return substr($raw, 0, 4) . '-' . substr($raw, 4);
    }

    /** Меняет код на постоянный ключ. Код после этого недействителен. */
    public function issueKey(): string
    {
        $plain = self::KEY_PREFIX . Str::random(40);
        $this->forceFill([
            'key_hash' => self::hash($plain), 'key_prefix' => substr($plain, 0, 8),
            'enroll_code_hash' => null, 'enroll_expires_at' => null,
        ])->save();

        return $plain;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function findByKey(string $plain): ?self
    {
        if (! str_starts_with($plain, self::KEY_PREFIX) || strlen($plain) > 100) {
            return null;
        }

        return self::query()->withoutGlobalScopes()->where('key_hash', self::hash($plain))->first();
    }

    public static function findByCode(string $code): ?self
    {
        $raw = strtoupper(str_replace(['-', ' '], '', $code));
        if (! preg_match('/^[A-Z0-9]{8}$/', $raw)) {
            return null;
        }

        return self::query()->withoutGlobalScopes()->where('status', 'pending')->where('enroll_code_hash', self::hash($raw))
            ->where('enroll_expires_at', '>', now())->first();
    }
}
