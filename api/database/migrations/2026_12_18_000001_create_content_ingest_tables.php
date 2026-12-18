<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Фаза 1 конвейера внешних материалов (docs/roadmap/CONTENT_PIPELINE.md §3): источники, пачки приёма, материалы,
 * их медиа и журнал событий. Остальные таблицы конвейера (сюжеты, факты, политики…) добавляют следующие фазы.
 * Все таблицы — с tenant_id, все индексы начинаются с него.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Источник = поставщик. Ключ приёма — на источник; в БД только хэш и префикс для показа.
        Schema::create('content_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('channel', 20)->default('api');          // api | manual | file
            $table->string('trust', 20)->default('unknown');        // official | media | social | unknown
            $table->string('mode', 10)->default('test');            // test | live
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('default_project_id')->nullable();
            $table->unsignedInteger('expected_interval_min')->nullable();
            $table->timestamp('last_item_at')->nullable();
            $table->string('key_prefix', 16)->nullable();
            $table->string('key_hash', 64)->nullable()->unique();
            $table->timestamp('key_rotated_at')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('content_ingest_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('source_id');
            $table->string('request_id', 40);
            $table->unsignedInteger('accepted')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('duplicate')->default(0);
            $table->unsignedInteger('stale')->default(0);
            $table->unsignedInteger('rejected')->default(0);
            $table->json('errors')->nullable();
            $table->timestamp('received_at');

            $table->index(['tenant_id', 'source_id', 'received_at']);
        });

        Schema::create('content_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('source_id');
            $table->string('external_id', 191);
            $table->string('kind', 20);
            $table->string('title', 500)->nullable();
            $table->mediumText('body');
            $table->string('language', 20)->nullable();
            $table->string('url', 2000)->nullable();
            $table->char('url_hash', 40)->nullable();
            $table->char('content_hash', 40);   // нормализованный текст: основа поиска дублей (фаза 2)
            $table->char('change_hash', 40);    // все значимые поля: отличает «updated» от «duplicate»
            $table->string('origin_name', 200);
            $table->string('origin_type', 20)->nullable();
            $table->string('collection_method', 20);
            $table->timestamp('published_at')->nullable();
            $table->timestamp('supplier_updated_at')->nullable();
            $table->timestamp('received_at');
            $table->json('payload')->nullable();               // как пришло: forwarded_from, links, geo, tags, meta
            $table->unsignedBigInteger('duplicate_of_id')->nullable();
            $table->string('state', 20)->default('received');  // received | skipped | duplicate | routed | unrouted | retracted | error
            $table->string('skip_reason', 100)->nullable();
            $table->boolean('is_test')->default(false);        // принят от источника в режиме test: не обрабатывается
            $table->timestamp('retracted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'source_id', 'external_id']);
            $table->index(['tenant_id', 'url_hash']);
            $table->index(['tenant_id', 'content_hash']);
            $table->index(['tenant_id', 'state', 'received_at']);
        });

        Schema::create('content_item_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('item_id');
            $table->string('type', 10);                        // image | video | file
            $table->string('url', 2000);
            $table->string('caption', 500)->nullable();
            $table->string('license', 200)->nullable();
            $table->unsignedSmallInteger('position')->default(0);

            $table->index(['tenant_id', 'item_id']);
        });

        // Журнал событий: append-only, без текстов материалов (только id, счётчики, коды). Из него строятся отчёты и метрики.
        Schema::create('content_pipeline_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('event', 60);
            $table->string('level', 10)->default('info');      // info | progress | warn | critical
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'project_id', 'level', 'created_at'], 'cpe_tenant_project_level_idx');
            $table->index(['tenant_id', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['content_pipeline_events', 'content_item_media', 'content_items', 'content_ingest_batches', 'content_sources'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
