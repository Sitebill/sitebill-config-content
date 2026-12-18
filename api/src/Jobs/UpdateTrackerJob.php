<?php

namespace App\Configs\Content\Jobs;

use App\Configs\Content\Models\Story;
use App\Configs\Content\Reports\ReportService;
use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Обновление сообщений-трекеров сюжета в Telegram. Состояние читается на момент выполнения, поэтому несколько подряд
 * изменений сводятся к одной правке; тенант биндится явно. Сбой отправки конвейер не затрагивает.
 */
class UpdateTrackerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private readonly int $tenantId, private readonly int $storyId) {}

    public function handle(ReportService $reports): void
    {
        // Telegram: около 1 сообщения в секунду на группу; не уложились — вернёмся через пару секунд (в sync-очереди просто пропускаем).
        $gap = (int) config('content.reports.min_interval_s', 2);
        if ($gap > 0 && ! Cache::add("content-tracker-rl:{$this->tenantId}:{$this->storyId}", 1, $gap)) {
            if ($this->job) {
                $this->release(3);
            }

            return;
        }
        $tenant = Tenant::withoutGlobalScopes()->find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $previous = app()->bound('currentTenant') ? app('currentTenant') : null;
        app()->instance('currentTenant', $tenant);
        try {
            if ($story = Story::query()->find($this->storyId)) {
                $reports->syncStory($story);
            }
        } finally {
            $previous ? app()->instance('currentTenant', $previous) : app()->forgetInstance('currentTenant');
        }
    }

    public function failed(\Throwable $e): void
    {
        report($e);
    }
}
