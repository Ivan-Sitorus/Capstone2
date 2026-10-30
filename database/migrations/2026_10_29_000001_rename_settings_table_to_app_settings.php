<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Instalasi yang dibuat sebelum rename masih menyimpan setting di tabel lama.
 * Instalasi baru sudah membuat `app_settings` di migrasi
 * 2026_06_28_000016, sehingga rename bersifat kondisional dan aman dijalankan pada
 * semua driver yang didukung (PostgreSQL, SQLite, MySQL/MariaDB).
 *
 * `down()` sengaja tidak melakukan apa pun: 000016 sekarang memiliki tabel
 * `app_settings`, jadi rollback-nya itulah yang menghapus tabel.
 */
return new class extends Migration
{
    private const LEGACY_TABLE = 'receipt_and_whatsapp_settings';

    public function up(): void
    {
        if (Schema::hasTable(self::LEGACY_TABLE) && ! Schema::hasTable('app_settings')) {
            Schema::rename(self::LEGACY_TABLE, 'app_settings');
        }
    }

    public function down(): void
    {
        //
    }
};
