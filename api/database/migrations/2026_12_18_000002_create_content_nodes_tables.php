<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Фаза 2 конвейера: управляемые узлы сбора (docs/roadmap/CONTENT_NODE_PROTOCOL.md, CONTENT_PIPELINE.md §9):
 * узлы, задания на сбор, команды узлам, метрики, секреты источников и настройки тенанта. Источнику добавляются поля сбора.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('status', 12)->default('pending');   // pending | online | degraded | offline | paused | draining | revoked
            $table->char('enroll_code_hash', 64)->nullable();
            $table->timestamp('enroll_expires_at')->nullable();
            $table->char('key_hash', 64)->nullable()->unique();
            $table->string('key_prefix', 16)->nullable();
            $table->string('version', 40)->nullable();
            $table->unsignedSmallInteger('protocol')->default(1);
            $table->json('capabilities')->nullable();          // что умеет узел (адаптеры), со слов узла
            $table->json('adapters')->nullable();              // что разрешено ему администратором
            $table->json('labels')->nullable();
            $table->json('local_secret_names')->nullable();    // только имена секретов, оставшихся на узле
            $table->unsignedSmallInteger('concurrency')->default(2);
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->json('last_metrics')->nullable();
            $table->unsignedSmallInteger('fail_streak')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'status', 'last_heartbeat_at']);
        });

        Schema::table('content_sources', function (Blueprint $table) {
            $table->string('adapter', 20)->nullable();
            $table->string('url', 2000)->nullable();
            $table->json('adapter_config')->nullable();
            $table->unsignedInteger('fetch_interval_min')->default(60);
            $table->unsignedSmallInteger('max_items_per_run')->default(50);
            $table->json('node_selector')->nullable();
            $table->string('secret_ref', 120)->nullable();
            $table->string('secret_mode', 10)->default('factory'); // factory | node
            $table->json('cursor')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->string('paused_reason', 40)->nullable();
            $table->unsignedSmallInteger('fail_streak')->default(0);
        });

        Schema::create('content_source_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('node_id')->nullable();
            $table->string('status', 10)->default('queued');   // queued | leased | running | done | partial | failed | denied | lost | cancelled
            $table->timestamp('scheduled_at');
            $table->timestamp('leased_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('cursor_in')->nullable();
            $table->json('cursor_out')->nullable();
            $table->json('stats')->nullable();
            $table->json('robots')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->boolean('manual')->default(false);

            $table->index(['tenant_id', 'status', 'scheduled_at']);
            $table->index(['tenant_id', 'source_id', 'scheduled_at']);
            $table->index(['tenant_id', 'node_id', 'status']);
        });

        Schema::create('content_node_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('node_id');
            $table->string('type', 20);                        // pause | resume | drain | reload_config | shutdown
            $table->unsignedBigInteger('issued_by')->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('acked_at')->nullable();
            $table->string('result', 40)->nullable();

            $table->index(['tenant_id', 'node_id', 'acked_at']);
        });

        Schema::create('content_node_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('node_id');
            $table->timestamp('bucket_at');
            $table->unsignedInteger('runs_done')->default(0);
            $table->unsignedInteger('runs_failed')->default(0);
            $table->json('http')->nullable();
            $table->json('robots')->nullable();
            $table->json('items')->nullable();
            $table->unsignedInteger('latency_p50')->nullable();
            $table->unsignedInteger('latency_p95')->nullable();
            $table->unsignedSmallInteger('cpu_pct')->nullable();
            $table->unsignedInteger('mem_mb')->nullable();

            $table->unique(['node_id', 'bucket_at']);
            $table->index(['tenant_id', 'bucket_at']);
        });

        // Значение шифруется (cast encrypted) и наружу не отдаётся: видны имя, тип и последние 4 символа.
        Schema::create('content_secrets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 12)->default('token');      // token | password | api_key | session
            $table->text('value');
            $table->string('last4', 8)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('rotated_by')->nullable();
            $table->timestamp('rotated_at')->nullable();
            $table->string('note', 200)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('content_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->json('value')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        foreach (['content_settings', 'content_secrets', 'content_node_metrics', 'content_node_commands', 'content_source_runs', 'content_nodes'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('content_sources', function (Blueprint $table) {
            $table->dropColumn(['adapter', 'url', 'adapter_config', 'fetch_interval_min', 'max_items_per_run', 'node_selector', 'secret_ref', 'secret_mode', 'cursor', 'next_run_at', 'paused_reason', 'fail_streak']);
        });
    }
};
