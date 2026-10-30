<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Catatan audit keputusan kasir atas bukti QRIS, misalnya
            // "diterima tanpa bukti" ketika pelanggan melewati unggahan.
            $table->string('qris_note', 255)->nullable()->after('rejection_note');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('qris_note');
        });
    }
};
