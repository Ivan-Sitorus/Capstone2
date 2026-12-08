<?php

namespace App\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Pangkas data operasional yang sudah melewati masa retensi (plan §3.3).
 *
 * Hanya tabel operasional di allowlist `OPERATIONAL_TABLES` yang pernah
 * disentuh. Tabel bisnis/finansial (orders, order_items, order_payments,
 * stock_*, ingredients, menus, users, dan seterusnya) tidak dirujuk sama
 * sekali, sehingga tidak ada cascade dan `receipt_token` pesanan lama tetap
 * valid. Penghapusan memakai batch kecil agar aman dijalankan harian di
 * SQLite/libSQL yang hanya punya satu penulis.
 *
 * Retensi default mengikuti plan §3.3:
 * - sessions/jobs/failed_jobs: 30 hari
 * - cache/cache_locks: `expiration` sudah lewat
 * - audit_events: 365 hari
 * - cashier_histories: 24 bulan
 * - password_recovery_codes: 180 hari
 * - password_reset_tokens: config auth.passwords.users.expire (60 menit)
 * - rate_limits/idempotency_keys: `expires_at` sudah lewat
 *
 * Command idempoten: run berikutnya hanya melihat baris yang masih memenuhi
 * kondisi, dan `--dry-run` tidak menulis apa pun.
 */
class OpsPrune extends Command
{
    public const OPERATIONAL_DAYS = 30;

    public const RECOVERY_DAYS = 180;

    public const AUDIT_DAYS = 365;

    public const CASHIER_MONTHS = 24;

    public const DEFAULT_BATCH = 500;

    /**
     * Allowlist keras tabel yang boleh dipangkas. Command menolak tabel lain
     * agar kesalahan konfigurasi tidak pernah menyentuh data bisnis.
     *
     * `cache_locks` adalah bagian dari subsistem cache (§3.3) dan hanya
     * dihapus setelah `expiration` lewat. `job_batches` sengaja tidak masuk
     * allowlist karena P1-15/§3.3 hanya menyebut `jobs`.
     *
     * @var list<string>
     */
    public const OPERATIONAL_TABLES = [
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'failed_jobs',
        'audit_events',
        'rate_limits',
        'idempotency_keys',
        'password_recovery_codes',
        'password_reset_tokens',
        'cashier_histories',
    ];

    protected $signature = 'ops:prune
        {--dry-run : Hitung baris yang akan dihapus tanpa menghapus}
        {--days= : Retensi hari sessions/jobs/failed_jobs (default 30)}
        {--recovery-days= : Retensi hari password_recovery_codes (default 180)}
        {--audit-days= : Retensi hari audit_events (default 365)}
        {--cashier-months= : Retensi bulan cashier_histories (default 24)}
        {--batch= : Jumlah baris per batch (default 500)}';

    protected $description = 'Hapus data operasional kedaluwarsa tanpa menyentuh tabel bisnis';

    public function handle(): int
    {
        $days = $this->positiveIntOption('days', self::OPERATIONAL_DAYS);
        $recoveryDays = $this->positiveIntOption('recovery-days', self::RECOVERY_DAYS);
        $auditDays = $this->positiveIntOption('audit-days', self::AUDIT_DAYS);
        $cashierMonths = $this->positiveIntOption('cashier-months', self::CASHIER_MONTHS);
        $batch = $this->positiveIntOption('batch', self::DEFAULT_BATCH);
        $dryRun = (bool) $this->option('dry-run');

        $now = Carbon::now();
        $operationalCutoff = $now->copy()->subDays($days);
        $recoveryCutoff = $now->copy()->subDays($recoveryDays);
        $auditCutoff = $now->copy()->subDays($auditDays);
        $cashierCutoff = $now->copy()->subMonths($cashierMonths);
        $resetCutoff = $now->copy()->subMinutes($this->resetTokenLifetimeMinutes());

        $targets = [
            [
                'table' => 'sessions',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('last_activity', '<', $operationalCutoff->getTimestamp()),
            ],
            [
                'table' => 'cache',
                'key' => 'key',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('expiration', '<=', $now->getTimestamp()),
            ],
            [
                'table' => 'cache_locks',
                'key' => 'key',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('expiration', '<=', $now->getTimestamp()),
            ],
            [
                'table' => 'jobs',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('created_at', '<', $operationalCutoff->getTimestamp()),
            ],
            [
                'table' => 'failed_jobs',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('failed_at', '<', $operationalCutoff),
            ],
            [
                'table' => 'audit_events',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('occurred_at', '<', $auditCutoff),
            ],
            [
                'table' => 'rate_limits',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('expires_at', '<=', $now),
            ],
            [
                'table' => 'idempotency_keys',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('expires_at', '<=', $now),
            ],
            [
                'table' => 'password_recovery_codes',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('created_at', '<', $recoveryCutoff),
            ],
            [
                'table' => 'password_reset_tokens',
                'key' => 'email',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('created_at', '<', $resetCutoff),
            ],
            [
                'table' => 'cashier_histories',
                'key' => 'id',
                'constraint' => fn (Builder $query): Builder => $query
                    ->where('last_activity_at', '<', $cashierCutoff),
            ],
        ];

        $this->info($dryRun
            ? 'Dry run ops:prune: tidak ada baris yang dihapus.'
            : 'ops:prune: memangkas data operasional kedaluwarsa.');

        $total = 0;

        foreach ($targets as $target) {
            $table = $target['table'];

            if (! Schema::hasTable($table)) {
                $this->line("{$table}: tabel tidak ada (dilewati)");

                continue;
            }

            $deleted = $this->pruneTable(
                table: $table,
                key: $target['key'],
                constraint: $target['constraint'],
                batch: $batch,
                dryRun: $dryRun,
            );

            $total += $deleted;
            $this->line("{$table}: {$deleted}");
        }

        $this->info(($dryRun ? 'Akan dihapus: ' : 'Dihapus: ')."{$total} baris.");
        $this->line($dryRun
            ? 'Tidak ada tabel bisnis yang disentuh.'
            : 'Selesai; hanya tabel operasional yang diproses.');

        return self::SUCCESS;
    }

    /**
     * Hitung (dry-run) atau hapus baris yang memenuhi constraint dalam batch.
     *
     * Query constraint selalu dibuat ulang per batch. Penghapusan memakai
     * primary/unique key tabel agar tidak bergantung pada `DELETE ... LIMIT`
     * yang tidak portabel antara SQLite dan libSQL.
     *
     * @param  Closure(Builder): Builder  $constraint
     */
    private function pruneTable(
        string $table,
        string $key,
        Closure $constraint,
        int $batch,
        bool $dryRun,
    ): int {
        $this->assertOperationalTable($table);

        if ($dryRun) {
            $query = DB::table($table);
            $constraint($query);

            return (int) $query->count();
        }

        $deleted = 0;

        do {
            $query = DB::table($table);
            $constraint($query);

            $keys = $query
                ->orderBy($key)
                ->limit($batch)
                ->pluck($key)
                ->all();

            if ($keys === []) {
                break;
            }

            // Ulangi predicate retensi saat DELETE: baris yang berubah
            // menjadi masih-valid di antara SELECT dan DELETE (mis. heartbeat
            // session) tidak boleh ikut terhapus.
            $delete = DB::table($table);
            $constraint($delete);
            $removed = $delete->whereIn($key, $keys)->delete();
            $deleted += $removed;

            // Jangan pernah berputar tanpa progres bila baris berubah di
            // antara SELECT dan DELETE (mis. proses lain menulis ulang).
            if ($removed === 0) {
                break;
            }
        } while (count($keys) === $batch);

        return $deleted;
    }

    private function assertOperationalTable(string $table): void
    {
        if (! in_array($table, self::OPERATIONAL_TABLES, true)) {
            throw new LogicException("Refusing to prune non-operational table [{$table}].");
        }
    }

    private function positiveIntOption(string $name, int $default): int
    {
        $value = $this->option($name);

        return $value === null ? $default : max(1, (int) $value);
    }

    private function resetTokenLifetimeMinutes(): int
    {
        return max(1, (int) config('auth.passwords.users.expire', 60));
    }
}
