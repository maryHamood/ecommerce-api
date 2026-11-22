<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            $table->string('code', 255)->change();
        });

        DB::transaction(function () {
            $phones = DB::table('otps')
                ->select('phone')
                ->distinct()
                ->pluck('phone');

            foreach ($phones as $phone) {
                $rows = DB::table('otps')
                    ->where('phone', $phone)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->get();

                if ($rows->isEmpty()) {
                    continue;
                }

                $latest = $rows->first();

                foreach ($rows->skip(1) as $duplicate) {
                    DB::table('otps')->where('id', $duplicate->id)->delete();
                }

                $code = (string) $latest->code;

                if (str_starts_with($code, '$2y$')
                    || str_starts_with($code, '$argon2')) {
                    continue;
                }

                DB::table('otps')
                    ->where('id', $latest->id)
                    ->update(['code' => Hash::make($code)]);
            }
        });

        Schema::table('otps', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->string('phone')->unique()->change();
        });
    }

    public function down(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->index('phone');
        });
    }
};
