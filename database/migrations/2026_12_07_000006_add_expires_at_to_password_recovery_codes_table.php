<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P9-02: additive expiry column for offline recovery codes.
 *
 * The column is nullable and this migration performs no data writes. Existing
 * rows therefore stay readable (legacy codes without an expiry remain usable)
 * until the separate backfill command has assigned their expiry. New codes
 * always receive expires_at from RecoveryCodeService.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('password_recovery_codes', 'expires_at')) {
            return;
        }

        Schema::table('password_recovery_codes', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable();
            $table->index(['user_id', 'expires_at'], 'password_recovery_codes_user_id_expires_at_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('password_recovery_codes', 'expires_at')) {
            return;
        }

        Schema::table('password_recovery_codes', function (Blueprint $table): void {
            $table->dropIndex('password_recovery_codes_user_id_expires_at_index');
            $table->dropColumn('expires_at');
        });
    }
};
