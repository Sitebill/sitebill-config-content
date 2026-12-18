<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Автопубликация: окно отмены и итог по решению системы (docs/roadmap/CONTENT_PIPELINE.md §7.2).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_publish_decisions', function (Blueprint $table) {
            $table->string('auto_state', 12)->nullable()->after('human_at');   // held | published | cancelled | blocked
            $table->timestamp('hold_until')->nullable()->after('auto_state');
            $table->string('auto_reason', 40)->nullable()->after('hold_until');
            $table->timestamp('auto_published_at')->nullable()->after('auto_reason');
            $table->index(['auto_state', 'hold_until']);
        });
    }

    public function down(): void
    {
        Schema::table('content_publish_decisions', function (Blueprint $table) {
            $table->dropIndex(['auto_state', 'hold_until']);
            $table->dropColumn(['auto_state', 'hold_until', 'auto_reason', 'auto_published_at']);
        });
    }
};
