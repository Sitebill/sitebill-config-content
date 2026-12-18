<?php

namespace App\Configs\Content\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Сюжет: материалы об одном событии для одного проекта. Один материал может лежать в сюжетах разных проектов.
 * Статусы: inbox → selected → drafting → review → published; в сторону — dismissed, snoozed.
 */
class Story extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['inbox', 'selected', 'drafting', 'review', 'published', 'dismissed', 'snoozed'];
    /** Сюжеты, к которым ещё можно приклеивать новые материалы. */
    /** Вкладка «В работе»: взято, пишется черновик или он уже на согласовании — сюжет не должен пропадать из списка после черновика. */
    public const TAKEN = ['selected', 'drafting', 'review'];

    public const OPEN = ['inbox', 'selected', 'drafting', 'review', 'snoozed'];
    public const DISMISS_REASONS = ['off_topic', 'advert', 'already_written', 'bad_source', 'retracted', 'other'];

    protected $table = 'content_stories';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['has_updates' => 'boolean', 'checks' => 'array', 'scored_at' => 'datetime', 'ai_started_at' => 'datetime', 'facts_at' => 'datetime', 'first_seen_at' => 'datetime', 'last_item_at' => 'datetime', 'snoozed_until' => 'datetime'];
    }

    public function items()
    {
        return $this->belongsToMany(Item::class, 'content_story_items', 'story_id', 'item_id')->withPivot('added_by');
    }

    public function project()
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
