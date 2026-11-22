<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processed_events', function (Blueprint $table) {
            $table->string('status', 20)->default('received')->after('processed_at');
            $table->unsignedInteger('attempts')->default(0)->after('status');
            $table->timestamp('lease_expires_at')->nullable()->after('attempts');
            $table->text('last_error')->nullable()->after('lease_expires_at');
            $table->index(['status', 'lease_expires_at']);
        });

        DB::table('processed_events')->update([
            'status' => 'completed',
        ]);

        Schema::table('processed_events', function (Blueprint $table) {
            $table->timestamp('processed_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('processed_events', function (Blueprint $table) {
            $table->dropIndex(['status', 'lease_expires_at']);
            $table->dropColumn(['status', 'attempts', 'lease_expires_at', 'last_error']);
        });
    }
};
