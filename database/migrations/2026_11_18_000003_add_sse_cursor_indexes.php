<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('realtime_events', function (Blueprint $table) {
            $table->index(['user_id', 'event_type', 'id'], 'realtime_events_user_type_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('realtime_events', function (Blueprint $table) {
            $table->dropIndex('realtime_events_user_type_id_index');
        });
    }
};
