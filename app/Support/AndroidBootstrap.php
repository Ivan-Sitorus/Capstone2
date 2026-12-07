<?php

namespace App\Support;

use App\Profiles\Profile;
use Closure;
use Database\Seeders\AndroidSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * First-boot bootstrap for the Android profile.
 *
 * NativePHP runs `migrate --force` from the native shell before the first
 * request, but it does not seed business data. The cashier dashboard needs a
 * device owner, the persisted settings used by the cashier shell, and a local
 * terminal identity. This class creates those three things once and records a
 * marker in `app_settings` so later launches are a single indexed read.
 *
 * Called from the Android landing route and from the cashier dashboard route
 * middleware. Idempotent: the seeders upsert by email/key and the terminal
 * claim reuses the same device_id.
 */
final class AndroidBootstrap
{
    /** Marker value bumped when the Android first-boot contract changes. */
    public const MARKER_KEY = 'android.bootstrap.version';

    public const MARKER_VERSION = '1';

    /**
     * Ensure the Android first-boot data exists.
     *
     * Returns true when the profile is Android and the bootstrap is complete.
     * Non-Android profiles are a no-op. Failures are logged and reported as
     * false; the caller must not assume the database is seeded in that case.
     */
    public static function ensure(): bool
    {
        if (Profile::fromConfig() !== Profile::Android) {
            return false;
        }

        try {
            if (! Schema::hasTable('app_settings')) {
                return false;
            }

            if (self::isComplete()) {
                return true;
            }

            $seeder = app(AndroidSeeder::class);
            $seeder->setContainer(app());
            $seeder->__invoke();

            // Writes android.device_id and terminal.active_writer
            // (terminal_code T01 for the android profile). Same device/terminal
            // refreshes the existing row instead of creating a second one.
            TerminalIdentity::claim();

            self::markComplete();

            return true;
        } catch (QueryException $exception) {
            Log::warning('android.bootstrap.database_unavailable', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        } catch (Throwable $exception) {
            Log::error('android.bootstrap.failed', [
                'error' => $exception->getMessage(),
                'type' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Route middleware used by the Android cashier dashboard.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        self::ensure();

        return $next($request);
    }

    private static function isComplete(): bool
    {
        return DB::table('app_settings')
            ->where('key', self::MARKER_KEY)
            ->value('value') === self::MARKER_VERSION;
    }

    private static function markComplete(): void
    {
        $now = now();

        DB::table('app_settings')->updateOrInsert(
            ['key' => self::MARKER_KEY],
            [
                'value' => self::MARKER_VERSION,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }
}
