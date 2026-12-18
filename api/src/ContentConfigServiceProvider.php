<?php

namespace App\Configs\Content;

use App\Configs\Content\Console\NodesTickCommand;
use App\Configs\Content\Console\ProcessBacklogCommand;
use App\Configs\Content\Http\AuthenticateNode;
use App\Configs\Content\Http\AuthenticateSource;
use App\Configs\Content\Http\IngestController;
use App\Configs\Content\Http\NodeController;
use App\Configs\Content\Support\ContentAccess;
use App\Configs\Content\Models\Member;
use App\Configs\Content\Models\Project;
use App\Configs\Content\Models\Story;
use App\Configs\Content\Reports\ReportService;
use App\Messenger\GroupCommandRegistry;
use App\Entitlements\EntitlementCatalog;
use App\Mcp\McpToolRegistry;
use App\Models\Tenant;
use App\Support\ConfigMemberRoles;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Точка входа backend-части конфигурации `content` — контент-фабрика (docs/roadmap/CONTENT_FACTORY.md).
 * Регистрируется ядром через запись 'provider' в apps/api/config/configurations.php.
 */
class ContentConfigServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/content.php', 'content');
        $this->commands([NodesTickCommand::class, ProcessBacklogCommand::class, Console\AutopublishTickCommand::class]);
    }

    public function boot(): void
    {
        $this->registerEntitlements();
        // Трекер сюжета в Telegram: любое сохранение сюжета ставит правку сообщения в очередь (внутри сам отбор «нужно ли»).
        Story::saved(fn (Story $s) => ReportService::touch($s));
        // Команда /link, написанная боту в группе (ядро ботов передаёт групповые команды реестру).
        $this->app->make(GroupCommandRegistry::class)->register('link', fn (...$a) => app(ReportService::class)->handleLink(...$a));
        $this->registerIngestRoutes();
        $this->registerNodeRoutes();
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('content:nodes-tick')->everyMinute()->withoutOverlapping(5);
            $schedule->command('content:autopublish-tick')->everyMinute()->withoutOverlapping(5);
            $schedule->command('content:process-backlog')->everyFiveMinutes()->withoutOverlapping(10);
        });
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Участник команды без роли admin: фронт покажет ему меню конфигурации (config_role в ответе /user).
        ConfigMemberRoles::register(fn ($user) => app()->bound('currentTenant') && app('currentTenant')->app_type === 'content'
            ? ContentAccess::roleOf($user)
            : null);

        // MCP: tools контент-фабрики на общем /mcp платформы. Видимость каждого решает он сам: токен участника команды,
        // тенант с app_type content и право роли (Mcp\Concerns\ContentMcpAccess).
        McpToolRegistry::register(
            Mcp\Tools\ContentOverview::class, Mcp\Tools\ListPublications::class, Mcp\Tools\GetPublication::class,
            Mcp\Tools\ListMaterials::class, Mcp\Tools\GetMaterial::class, Mcp\Tools\PlanReview::class, Mcp\Tools\BuildPrompt::class,
            Mcp\Tools\SavePublication::class, Mcp\Tools\MovePublication::class, Mcp\Tools\SetPlacement::class,
            Mcp\Tools\AddComment::class, Mcp\Tools\DecidePublication::class, Mcp\Tools\SaveMaterial::class,
            Mcp\Tools\SaveProject::class, Mcp\Tools\SavePlatform::class,
        );

        // Способности для @can(ability: "content.*") в схеме: без model Lighthouse вызывает Gate::check(ability).
        foreach (ContentAccess::abilities() as $ability) {
            Gate::define($ability, fn ($user) => ContentAccess::can($user, $ability));
        }
    }

    /**
     * REST приёма материалов для поставщиков. Тенант — по ключу источника (AuthenticateSource), не по хосту.
     * Лимит считается по самому ключу и не зависит от порядка middleware.
     */
    private function registerIngestRoutes(): void
    {
        RateLimiter::for('content-ingest', static fn (Request $r) => Limit::perMinute(IngestController::REQUESTS_PER_MINUTE)
            ->by('content-ingest:' . sha1((string) ($r->bearerToken() ?: $r->ip()))));

        Route::prefix('api/v1/content/ingest')->middleware(['throttle:content-ingest', AuthenticateSource::class])->group(function () {
            Route::get('ping', [IngestController::class, 'ping']);
            Route::post('items', [IngestController::class, 'store']);
            Route::get('items/{externalId}', [IngestController::class, 'show'])->where('externalId', '.+');
            Route::delete('items/{externalId}', [IngestController::class, 'retract'])->where('externalId', '.+');
        });
    }

    /**
     * REST управляемых узлов сбора (docs/roadmap/CONTENT_NODE_PROTOCOL.md). Подключение (enroll) без ключа, но с лимитом по IP.
     */
    private function registerNodeRoutes(): void
    {
        RateLimiter::for('content-node', static fn (Request $r) => Limit::perMinute(NodeController::REQUESTS_PER_MINUTE)
            ->by('content-node:' . sha1((string) ($r->bearerToken() ?: $r->ip()))));
        RateLimiter::for('content-node-enroll', static fn (Request $r) => Limit::perMinute(10)->by('content-node-enroll:' . $r->ip()));

        Route::prefix('api/v1/content/node')->group(function () {
            Route::post('enroll', [NodeController::class, 'enroll'])->middleware('throttle:content-node-enroll');
            Route::middleware(['throttle:content-node', AuthenticateNode::class])->group(function () {
                Route::post('heartbeat', [NodeController::class, 'heartbeat']);
                Route::get('config', [NodeController::class, 'config']);
                Route::put('secrets/{name}', [NodeController::class, 'putSecret'])->where('name', '[A-Za-z0-9_.-]{1,120}');
                Route::post('leases', [NodeController::class, 'leases']);
                Route::post('runs/{run}/progress', [NodeController::class, 'progress'])->whereNumber('run');
                Route::post('runs/{run}/complete', [NodeController::class, 'complete'])->whereNumber('run');
                Route::post('ingest/items', [NodeController::class, 'ingest']);
            });
        });
    }

    /** Лимиты тарифа конфигурации: проекты и участники команды (проверяются в резолверах через assertCanCreate). */
    private function registerEntitlements(): void
    {
        foreach ([
            ['content_projects_max', 'Контент-фабрика: проекты', 'content_projects', Project::class],
            ['content_members_max', 'Контент-фабрика: участники команды', 'content_members', Member::class],
        ] as [$key, $label, $table, $model]) {
            EntitlementCatalog::register([
                'key' => $key,
                'type' => EntitlementCatalog::TYPE_LIMIT,
                'group' => 'Контент-фабрика',
                'module' => 'content',
                'label' => $label,
                'unit' => 'шт.',
                'usage' => fn (Tenant $t): int => Schema::hasTable($table) ? (int) $model::withoutGlobalScopes()->where('tenant_id', $t->id)->count() : 0,
            ]);
        }
    }
}
