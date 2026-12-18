<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Доставка готовой публикации «наружу» (docs/roadmap/CONTENT_PIPELINE.md §3, §4 шаг 14): назначения и их журнал.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('project_id')->nullable();    // null — для всех проектов
            $table->string('name', 120);
            $table->string('type', 12);                              // site_news | webhook
            $table->string('mode', 10)->default('draft');            // режим по умолчанию: draft | published
            $table->boolean('allow_auto_publish')->default(false);   // разрешено ли автопубликации (нужно ещё и политике)
            $table->boolean('active')->default(true);
            $table->text('config');                                  // зашифрованный JSON: адрес, заголовки с секретами, шаблоны
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('content_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('publication_id');
            $table->unsignedBigInteger('destination_id');
            $table->string('mode', 10);                              // draft | published
            $table->string('status', 16)->default('pending');        // pending | sent | failed | retracted | retract_failed
            $table->string('external_ref', 200)->nullable();         // id/адрес у получателя — нужен для обновления и снятия
            $table->string('error', 300)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('body_hash', 40)->nullable();             // что именно отправили: повтор того же не шлём заново
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('retracted_at')->nullable();
            $table->string('retract_reason', 40)->nullable();
            $table->timestamps();

            // Повтор не создаёт дубль: одна публикация — одна доставка в назначение.
            $table->unique(['tenant_id', 'publication_id', 'destination_id'], 'cd_pub_dest_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_deliveries');
        Schema::dropIfExists('content_destinations');
    }
};
