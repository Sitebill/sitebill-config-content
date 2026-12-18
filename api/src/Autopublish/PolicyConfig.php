<?php

namespace App\Configs\Content\Autopublish;

use Illuminate\Validation\ValidationException;

/**
 * Схема настроек автопубликации: в коде нет «зашитых» порогов, всё — параметры отсюда (docs/roadmap/CONTENT_PIPELINE.md §7.5).
 * min/max — платформенные границы: настройка не может ослабить страховки сильнее, чем они позволяют.
 * tighten: в какую сторону параметр становится строже — редактор без прав владельца может двигать только так.
 */
final class PolicyConfig
{
    public const TRUSTS = ['official', 'media', 'social'];

    /** @return array<string, array{group: string, type: string, default: mixed, min?: float|int, max?: float|int, options?: list<string>, tighten?: string}> */
    public static function schema(): array
    {
        return [
            'mode' => ['group' => 'mode', 'type' => 'enum', 'default' => 'off', 'options' => ['off', 'shadow', 'limited', 'auto'], 'tighten' => 'down'],
            'verdict_min' => ['group' => 'decision', 'type' => 'int', 'default' => 85, 'min' => 70, 'max' => 100, 'tighten' => 'up'],
            'w_checks' => ['group' => 'decision', 'type' => 'float', 'default' => 0.4, 'min' => 0, 'max' => 1],
            'w_sources' => ['group' => 'decision', 'type' => 'float', 'default' => 0.3, 'min' => 0, 'max' => 1],
            'w_facts' => ['group' => 'decision', 'type' => 'float', 'default' => 0.2, 'min' => 0, 'max' => 1],
            'w_history' => ['group' => 'decision', 'type' => 'float', 'default' => 0.1, 'min' => 0, 'max' => 1],
            'min_independent_sources' => ['group' => 'decision', 'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 5, 'tighten' => 'up'],
            'single_source_trusts' => ['group' => 'decision', 'type' => 'set', 'default' => ['official'], 'options' => self::TRUSTS, 'tighten' => 'subset'],
            'blocked_categories' => ['group' => 'decision', 'type' => 'list', 'default' => ['законы и налоги', 'ВНЖ и визы', 'ипотека и финансы'], 'tighten' => 'superset'],
            'allowed_categories' => ['group' => 'decision', 'type' => 'list', 'default' => [], 'tighten' => 'allowlist'],
            'hold_minutes' => ['group' => 'schedule', 'type' => 'int', 'default' => 30, 'min' => 5, 'max' => 1440, 'tighten' => 'up'],
            'daily_limit' => ['group' => 'schedule', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 50, 'tighten' => 'down'],
            'min_gap_minutes' => ['group' => 'schedule', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 720, 'tighten' => 'up'],
            'breaker_unpublish_count' => ['group' => 'breaker', 'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 10, 'tighten' => 'down'],
            'breaker_check_fail_rate' => ['group' => 'breaker', 'type' => 'float', 'default' => 0.3, 'min' => 0.1, 'max' => 0.8, 'tighten' => 'down'],
            'breaker_delivery_errors' => ['group' => 'breaker', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 10, 'tighten' => 'down'],
            'breaker_fallback_mode' => ['group' => 'breaker', 'type' => 'enum', 'default' => 'shadow', 'options' => ['off', 'shadow']],
            'readiness_window_articles' => ['group' => 'readiness', 'type' => 'int', 'default' => 50, 'min' => 20, 'max' => 500, 'tighten' => 'up'],
            'readiness_min_as_is' => ['group' => 'readiness', 'type' => 'float', 'default' => 0.9, 'min' => 0.5, 'max' => 1, 'tighten' => 'up'],
            'readiness_max_edit' => ['group' => 'readiness', 'type' => 'float', 'default' => 0.05, 'min' => 0, 'max' => 0.3, 'tighten' => 'down'],
            'readiness_max_fact_errors' => ['group' => 'readiness', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 5, 'tighten' => 'down'],
            'readiness_max_unpublished' => ['group' => 'readiness', 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 5, 'tighten' => 'down'],
            'readiness_min_agreement' => ['group' => 'readiness', 'type' => 'float', 'default' => 0.95, 'min' => 0.5, 'max' => 1, 'tighten' => 'up'],
            'readiness_min_first_try' => ['group' => 'readiness', 'type' => 'float', 'default' => 0.8, 'min' => 0.3, 'max' => 1, 'tighten' => 'up'],
        ];
    }

    public static function defaults(): array
    {
        return array_map(fn ($d) => $d['default'], self::schema());
    }

    /** Готовые стартовые наборы: меняют только значения, не схему, и не обходят границы (§7.5). */
    public static function profiles(): array
    {
        return [
            'cautious' => ['verdict_min' => 92, 'min_independent_sources' => 2, 'hold_minutes' => 120, 'daily_limit' => 2],
            'standard' => ['verdict_min' => 85, 'min_independent_sources' => 2, 'hold_minutes' => 30, 'daily_limit' => 5],
            'bold' => ['verdict_min' => 80, 'min_independent_sources' => 1, 'single_source_trusts' => ['official', 'media'], 'hold_minutes' => 15, 'daily_limit' => 15],
        ];
    }

    /** Приводит и проверяет присланные значения. Неизвестный ключ или выход за границы — ошибка, а не молчаливая подгонка. */
    public static function normalize(array $input): array
    {
        $schema = self::schema();
        $out = [];
        $errors = [];
        foreach ($input as $key => $value) {
            $d = $schema[$key] ?? null;
            if (! $d) {
                $errors["config.$key"] = 'Unknown parameter.';
                continue;
            }
            try {
                $out[$key] = self::cast($d, $value);
            } catch (\InvalidArgumentException $e) {
                $errors["config.$key"] = $e->getMessage();
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    private static function cast(array $d, mixed $v): mixed
    {
        switch ($d['type']) {
            case 'int':
            case 'float':
                if (! is_numeric($v)) {
                    throw new \InvalidArgumentException('Number expected.');
                }
                $n = $d['type'] === 'int' ? (int) $v : (float) $v;
                if ($n < $d['min'] || $n > $d['max']) {
                    throw new \InvalidArgumentException("Allowed range: {$d['min']}–{$d['max']}.");
                }

                return $n;
            case 'enum':
                if (! in_array($v, $d['options'], true)) {
                    throw new \InvalidArgumentException('Allowed values: ' . implode(', ', $d['options']) . '.');
                }

                return $v;
            case 'set':
                $v = array_values(array_unique(array_map('strval', (array) $v)));
                if (array_diff($v, $d['options'])) {
                    throw new \InvalidArgumentException('Allowed values: ' . implode(', ', $d['options']) . '.');
                }

                return $v;
            default: // list
                return array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 60), (array) $v), fn ($x) => $x !== '')));
        }
    }

    /** Строже ли новое значение прежнего — для правки без прав владельца. */
    public static function isStricter(string $key, mixed $old, mixed $new): bool
    {
        $d = self::schema()[$key];

        return match ($d['tighten'] ?? null) {
            'up' => $new >= $old,
            'down' => $key === 'mode' ? array_search($new, $d['options'], true) <= array_search($old, $d['options'], true) : $new <= $old,
            'subset' => ! array_diff($new, $old),
            // Пустой список разрешённых категорий — «все»: любое непустое сужение строже, а расширять можно только владельцу.
            'allowlist' => $new && (! $old || ! array_diff($new, $old)),
            'superset' => ! array_diff($old, $new),
            default => $new == $old,
        };
    }
}
