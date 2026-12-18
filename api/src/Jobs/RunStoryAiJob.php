<?php

namespace App\Configs\Content\Jobs;

use App\Ai\AiException;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Pipeline\StoryAi;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Validation\ValidationException;

/**
 * ИИ-шаг над сюжетом в фоне (оценка, факты, черновик). Тенант биндится явно (очередь живёт без app('currentTenant')).
 * Повторов нет: каждый вызов модели стоит токенов, редактор сам нажмёт ещё раз. Ошибка остаётся в сюжете текстом
 * (тексты AiException безопасны для показа — шлюз не раскрывает ключи), остальное — только в лог.
 */
class RunStoryAiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(
        private readonly int $tenantId,
        private readonly int $storyId,
        private readonly string $step,
        private readonly string $locale = 'ru',
        private readonly ?int $userId = null,
        private readonly bool $silent = false,
    ) {}

    public function handle(StoryAi $ai): void
    {
        $tenant = Tenant::withoutGlobalScopes()->find($this->tenantId);
        if (! $tenant) {
            return;
        }
        $previous = app()->bound('currentTenant') ? app('currentTenant') : null;
        app()->instance('currentTenant', $tenant);
        try {
            $story = Story::query()->find($this->storyId);
            if (! $story) {
                return;
            }
            $user = $this->userId ? User::withoutGlobalScopes()->find($this->userId) : null;
            try {
                match ($this->step) {
                    'score' => $ai->score($story, $user),
                    'facts' => $ai->extractFacts($story, $user),
                    'draft' => $ai->draft($story, $this->locale, $user),
                };
                $error = null;
            } catch (AiException $e) {
                $error = $e->getMessage();
            } catch (ValidationException $e) {
                $error = (string) collect($e->errors())->flatten()->first();
            } catch (\Throwable $e) {
                report($e);
                $error = 'Не удалось выполнить шаг. Попробуйте ещё раз.';
            }
            // Автооценка молчит об ошибках (нет ключа, лимит): редактору они не нужны, пока он сам не нажал кнопку.
            $story->refresh()->forceFill(['ai_task' => null, 'ai_started_at' => null, 'ai_error' => $this->silent ? null : ($error ? mb_substr($error, 0, 400) : null)])->save();
        } finally {
            $previous ? app()->instance('currentTenant', $previous) : app()->forgetInstance('currentTenant');
        }
    }

    public function failed(\Throwable $e): void
    {
        // Убили по таймауту: снимаем «выполняется», иначе кнопки заблокированы до устаревания метки.
        report($e);
        Tenant::withoutGlobalScopes()->find($this->tenantId) && Story::withoutGlobalScopes()->where('id', $this->storyId)->where('tenant_id', $this->tenantId)
            ->update(['ai_task' => null, 'ai_started_at' => null, 'ai_error' => $this->silent ? null : 'Шаг не уложился во время. Попробуйте ещё раз.']);
    }
}
