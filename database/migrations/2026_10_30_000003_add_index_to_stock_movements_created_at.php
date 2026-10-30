<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index rentang waktu untuk laporan ekspor berbasis `stock_movements.created_at`.
 *
 * Laporan Pemakaian Bahan Baku memfilter satu bulan per worksheet
 * (`created_at >= ? AND created_at < ?`) sehingga index ini membuat query
 * streaming memakai index, bukan full scan. Index gabungan yang sudah ada
 * (`ingredient_id, created_at`) tidak bisa dipakai saat laporan mencakup
 * semua bahan baku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });
    }
};
