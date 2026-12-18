<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Вход в Telegram-аккаунт идёт командами узлу (docs/NODE_PROTOCOL.md §10): телефон, код и пароль живут в payload
// зашифрованными только до ответа узла, имя секрета (не секретное) — в ref, понятный ответ — в result_detail.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_node_commands', function (Blueprint $table) {
            $table->text('payload')->nullable();
            $table->string('ref', 120)->nullable();
            $table->string('result_detail', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_node_commands', fn (Blueprint $t) => $t->dropColumn(['payload', 'ref', 'result_detail']));
    }
};
