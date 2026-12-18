<?php

namespace App\Configs\Content\Pipeline;

use App\Configs\Content\Models\PipelineRules;
use App\Models\User;

/**
 * Правила конвейера: умолчания тенанта (project_id = null) и правила проекта. Хранятся версиями; действует is_current.
 * Незаданный ключ берётся из DEFAULTS, поэтому в БД лежат только переопределения (как у политик, §7.5).
 */
final class Rules
{
    public const DEFAULTS = [
        // тенант: фильтр материалов
        'min_chars' => 100,
        'stop_words' => [],
        'stop_sources' => [],
        'ad_filter' => true,
        'cluster_window_h' => 72,
        'cluster_threshold' => 0.35,
        // проект: маршрутизация
        'include_words' => [],
        'exclude_words' => [],
        // Оценивать новые сюжеты проекта автоматически (расходует токены своей модели)
        'auto_score' => false,
    ];

    /** Реклама по маркерам, которые закон требует ставить (маркировка) и по очевидным «на правах рекламы». */
    public const AD_MARKERS = ['на правах рекламы', 'erid:', 'erid=', 'партнёрский материал', 'партнерский материал', 'рекламодатель', 'sponsored content', 'advertisement', 'promoted content'];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config) {}

    public static function forTenant(): self
    {
        return new self(self::current(null));
    }

    /** Правила проекта поверх правил тенанта. */
    public static function forProject(int $projectId): self
    {
        return new self(array_merge(self::current(null), self::current($projectId)));
    }

    /** @return array<string, mixed> только переопределённые ключи действующей версии */
    public static function current(?int $projectId): array
    {
        $row = PipelineRules::query()->where('project_id', $projectId)->where('is_current', true)->orderByDesc('version')->first();

        return $row?->config ?? [];
    }

    /** Новая версия: старая остаётся в истории. Ключи вне схемы отбрасываются, значения приводятся к типам. */
    public static function save(?int $projectId, array $input, ?string $reason, ?User $by): PipelineRules
    {
        $clean = self::sanitize($input);
        $last = PipelineRules::query()->where('project_id', $projectId)->max('version') ?? 0;
        PipelineRules::query()->where('project_id', $projectId)->update(['is_current' => false]);

        return PipelineRules::query()->create([
            'project_id' => $projectId, 'version' => $last + 1, 'config' => $clean, 'change_reason' => $reason ? mb_substr($reason, 0, 200) : null,
            'created_by' => $by?->id, 'is_current' => true, 'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function sanitize(array $in): array
    {
        $words = fn ($v) => array_values(array_unique(array_filter(array_map(fn ($w) => mb_substr(trim((string) $w), 0, 80), (array) $v), fn ($w) => $w !== '')));
        $out = [];
        foreach (['stop_words', 'include_words', 'exclude_words'] as $k) {
            if (array_key_exists($k, $in)) {
                $out[$k] = array_slice($words($in[$k]), 0, 200);
            }
        }
        if (array_key_exists('stop_sources', $in)) {
            $out['stop_sources'] = array_values(array_unique(array_map('intval', (array) $in['stop_sources'])));
        }
        if (array_key_exists('min_chars', $in)) {
            $out['min_chars'] = max(0, min(5000, (int) $in['min_chars']));
        }
        if (array_key_exists('ad_filter', $in)) {
            $out['ad_filter'] = (bool) $in['ad_filter'];
        }
        if (array_key_exists('auto_score', $in)) {
            $out['auto_score'] = (bool) $in['auto_score'];
        }
        if (array_key_exists('cluster_window_h', $in)) {
            $out['cluster_window_h'] = max(1, min(720, (int) $in['cluster_window_h']));
        }
        if (array_key_exists('cluster_threshold', $in)) {
            $out['cluster_threshold'] = max(0.1, min(0.9, (float) $in['cluster_threshold']));
        }

        return $out;
    }

    /** Все значения с учётом умолчаний — для экрана и для шагов. @return array<string, mixed> */
    public function all(): array
    {
        return array_merge(self::DEFAULTS, $this->config);
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }
}
