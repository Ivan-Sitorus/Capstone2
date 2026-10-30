<?php

use App\Support\ShortCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->string('short_code', 8)->nullable()->after('table_number');
        });

        // Backfill tabel lama dengan kode base62 8 karakter yang unik.
        DB::table('cafe_tables')
            ->select(['id'])
            ->orderBy('id')
            ->each(function (object $row): void {
                do {
                    $code = ShortCode::generate();
                } while (DB::table('cafe_tables')->where('short_code', $code)->exists());

                DB::table('cafe_tables')->where('id', $row->id)->update(['short_code' => $code]);
            });

        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->unique('short_code');
            $table->dropUnique(['qr_token']);
            $table->dropColumn('qr_token');
        });
    }

    public function down(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->uuid('qr_token')->nullable()->unique()->after('table_number');
            $table->dropUnique(['short_code']);
            $table->dropColumn('short_code');
        });
    }
};
