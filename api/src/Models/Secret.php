<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Секрет источника (токен, ключ, пароль, строка сессии). Значение шифруется ключом приложения и не отдаётся ни в одном
 * запросе админки; узел получает его только вместе с заданием (docs/roadmap/CONTENT_NODE_PROTOCOL.md §6).
 */
class Secret extends Model
{
    use BelongsToTenant;

    public const TYPES = ['token', 'password', 'api_key', 'session'];

    protected $table = 'content_secrets';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted', 'rotated_at' => 'datetime'];
    }

    public function setValue(string $plain, ?int $userId = null): void
    {
        $this->forceFill([
            'value' => $plain, 'last4' => mb_substr($plain, -4), 'version' => $this->exists ? $this->version + 1 : 1,
            'rotated_by' => $userId, 'rotated_at' => now(),
        ]);
    }
}
