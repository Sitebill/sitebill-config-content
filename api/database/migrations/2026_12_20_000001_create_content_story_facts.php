<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ИИ-шаги конвейера: оценка сюжета, факты с цитатами, черновик и проверки (docs/roadmap/CONTENT_PIPELINE.md §4, шаги 6–9).
return new class extends Migration
{
    public function up(): void
    {
        // Факт — единица, из которой пишется черновик: редактор видит, откуда он, и может выключить или поправить.
        Schema::create('content_story_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('story_id')->index();
            $table->unsignedBigInteger('item_id')->nullable();
            $table->string('text', 600);
            // Дословная цитата из материала; по ней проверяется, что факт не выдуман.
            $table->string('quote', 600)->nullable();
            $table->boolean('verified')->default(true);
            $table->boolean('included')->default(true);
            $table->boolean('edited')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('content_stories', function (Blueprint $table) {
            $table->string('score_reason', 400)->nullable()->after('score');
            $table->dateTime('scored_at')->nullable();
            $table->dateTime('facts_at')->nullable();
            $table->json('checks')->nullable();
            $table->unsignedBigInteger('publication_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_stories', fn (Blueprint $t) => $t->dropColumn(['score_reason', 'scored_at', 'facts_at', 'checks', 'publication_id']));
        Schema::dropIfExists('content_story_facts');
    }
};
