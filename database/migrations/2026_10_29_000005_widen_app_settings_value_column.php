<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deskripsi About dan setting panjang lain tidak lagi muat di VARCHAR(255).
 * Kolom tetap NOT NULL dan hanya dilebarkan ke TEXT agar baris yang ada
 * mempertahankan nilainya di setiap driver yang didukung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->text('value')->change();
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->string('value')->change();
        });
    }
};
