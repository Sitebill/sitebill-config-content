<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Обработка материалов (docs/roadmap/CONTENT_PIPELINE.md §3–4): сюжеты (склейка материалов об одном событии),
 * их связь с материалами «многие ко многим» и версионируемые правила конвейера.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_stories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id');
            $table->string('title', 500);
            $table->text('summary')->nullable();
            $table->string('category', 60)->nullable();
            $table->string('city', 120)->nullable();
            $table->unsignedTinyInteger('score')->nullable();             // 0–100, ставит шаг score (следующий этап)
            $table->string('status', 12)->default('inbox');               // inbox | selected | drafting | review | published | dismissed | snoozed
            $table->string('dismiss_reason', 40)->nullable();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->boolean('has_updates')->default(false);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_item_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'status', 'score']);
            $table->index(['tenant_id', 'project_id', 'last_item_at']);
        });

        Schema::create('content_story_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('story_id');
            $table->unsignedBigInteger('item_id');
            $table->string('added_by', 8)->default('auto');               // auto | user
            $table->timestamp('created_at')->nullable();

            $table->unique(['story_id', 'item_id']);
            $table->index(['tenant_id', 'item_id']);
        });

        // Правила: project_id = null — умолчания тенанта (фильтры), иначе — правила проекта. Каждая правка — новая версия.
        Schema::create('content_pipelines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedInteger('version');
            $table->json('config');
            $table->string('change_reason', 200)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'project_id', 'is_current']);
        });
    }

    public function down(): void
    {
        foreach (['content_pipelines', 'content_story_items', 'content_stories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
