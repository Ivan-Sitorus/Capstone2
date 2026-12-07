<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P2-04: schema_version slot and the case-insensitive email contract.
 *
 * `app_settings.schema_version` stays NULL until the release command writes it;
 * this migration never inserts or updates a row. The unique expression index on
 * `users (LOWER(email))` closes the P1-05 contract. Existing case-insensitive
 * duplicates are NOT normalized here: the migration aborts with an actionable
 * message so an operator can merge them explicitly, then rerun.
 *
 * The expression is wrapped in parentheses so the same Blueprint definition
 * also compiles on MySQL/TiDB functional indexes. SQLite index creation
 * enforces the constraint immediately, so a failed run leaves no unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasIndex('users', 'users_email_lower_unique')) {
            $this->abortIfCaseInsensitiveEmailDuplicatesExist();
        }

        if (Schema::hasTable('app_settings') && ! Schema::hasColumn('app_settings', 'schema_version')) {
            Schema::table('app_settings', function (Blueprint $table): void {
                $table->integer('schema_version')->nullable();
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasIndex('users', 'users_email_lower_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique(
                    [new Expression('(LOWER(email))')],
                    'users_email_lower_unique',
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasIndex('users', 'users_email_lower_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('users_email_lower_unique');
            });
        }

        if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'schema_version')) {
            Schema::table('app_settings', function (Blueprint $table): void {
                $table->dropColumn('schema_version');
            });
        }
    }

    /**
     * Fail before creating the index, with the exact query the operator needs
     * to diagnose duplicates. This is a read-only guard: no row is normalized,
     * merged, inserted, updated, or deleted by this migration.
     */
    private function abortIfCaseInsensitiveEmailDuplicatesExist(): void
    {
        $duplicate = DB::table('users')
            ->selectRaw('LOWER(email) AS normalized_email')
            ->whereNotNull('email')
            ->groupByRaw('LOWER(email)')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate === null) {
            return;
        }

        $email = (string) ($duplicate->normalized_email ?? '(unknown)');

        throw new RuntimeException(
            'Cannot add unique index users_email_lower_unique: users contains case-insensitive '
            ."duplicate email '{$email}'. Run `SELECT LOWER(email), COUNT(*) FROM users "
            .'GROUP BY LOWER(email) HAVING COUNT(*) > 1`, merge or normalize those rows, '
            .'then rerun `php artisan migrate --force`.'
        );
    }
};
