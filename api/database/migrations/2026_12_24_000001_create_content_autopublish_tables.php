<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Автопубликация, основа (docs/roadmap/CONTENT_PIPELINE.md §7): версии политики, решения системы «публиковала бы сама»
// и действия редактора — из них считается готовность. Сама публикация без человека здесь ещё не включается.
return new class extends Migration
{
    public function up(): void
    {
        // Версии настроек: project_id null — умолчания тенанта; у проекта хранятся только переопределённые ключи.
        Schema::create('content_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedInteger('version');
            $table->json('config');
            $table->string('reason', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'project_id', 'version']);
        });

        Schema::create('content_publish_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('story_id')->nullable();
            $table->unsignedBigInteger('publication_id');
            $table->unsignedInteger('policy_version')->default(0);   // 0 — действовали умолчания, версий ещё не было
            $table->string('mode', 10);
            $table->string('decision', 10);                          // publish | human
            $table->unsignedTinyInteger('verdict');
            $table->json('reasons')->nullable();                     // коды стоп-факторов
            $table->json('inputs')->nullable();                      // снимок: почему оценка именно такая
            $table->longText('draft_body')->nullable();              // черновик на момент решения — база для доли правок
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->boolean('first_try_ok')->default(false);         // проверки прошли с первой попытки
            $table->string('human_action', 20)->nullable();          // approved_as_is | approved_edited | rejected
            $table->timestamp('human_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'created_at']);
            $table->index(['tenant_id', 'publication_id']);
        });

        Schema::create('content_review_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('publication_id');
            $table->unsignedBigInteger('story_id')->nullable();
            $table->string('action', 20);                            // approved_as_is | approved_edited | rejected | unpublished
            $table->decimal('edit_ratio', 5, 4)->nullable();         // доля изменённого текста относительно черновика системы
            $table->string('reason', 30)->nullable();                // fact_error | style | other
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['content_review_events', 'content_publish_decisions', 'content_policies'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
