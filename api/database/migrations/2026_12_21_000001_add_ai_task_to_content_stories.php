<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ИИ-шаги сюжета идут в фоне: пока шаг выполняется, в сюжете лежит его имя, при сбое — понятный текст ошибки для редактора.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_stories', function (Blueprint $table) {
            $table->string('ai_task', 12)->nullable();
            $table->dateTime('ai_started_at')->nullable();
            $table->string('ai_error', 400)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_stories', fn (Blueprint $t) => $t->dropColumn(['ai_task', 'ai_started_at', 'ai_error']));
    }
};
