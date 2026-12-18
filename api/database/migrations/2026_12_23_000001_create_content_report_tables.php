<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Отчёты контент-фабрики в Telegram-группу (docs/roadmap/CONTENT_PIPELINE.md §8): подключённые группы и трекеры сюжетов.
return new class extends Migration
{
    public function up(): void
    {
        // Строка = группа (или ожидающая привязки ссылка с одноразовым кодом: chat_id пуст, status = pending).
        Schema::create('content_report_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('bot_id');
            $table->string('chat_id', 40)->nullable();
            $table->string('title', 200)->nullable();
            $table->unsignedBigInteger('project_id')->nullable();   // null — все проекты
            $table->string('status', 10)->default('pending');       // pending | active | disabled
            $table->boolean('minimal')->default(false);             // без заголовков сюжетов: только номера
            $table->string('locale', 4)->default('ru');
            $table->string('code_hash', 64)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->unsignedSmallInteger('fail_count')->default(0);
            $table->string('last_error', 300)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('linked_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        // Одно сообщение-трекер на пару «сюжет — группа»: правится на месте по ходу стадий.
        Schema::create('content_story_trackers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('story_id');
            $table->unsignedBigInteger('channel_id');
            $table->string('message_id', 40);
            $table->string('state_hash', 40);
            $table->timestamps();

            $table->unique(['story_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_story_trackers');
        Schema::dropIfExists('content_report_channels');
    }
};
