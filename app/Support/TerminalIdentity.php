<?php

namespace App\Support;

use App\Profiles\Profile;
use App\Support\Database\SqliteRetry;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Identitas terminal dan kunci penulis tunggal.
 *
 * Terminal code dibaca dari config `profiles.terminal.code` (berasal dari
 * POS_TERMINAL_CODE) dengan default per profil: VPS-01, WEB, T01. device_id
 * Android dibuat sekali di `app_settings` dan stabil untuk instalasi tersebut;
 * profile server selalu mengembalikan null.
 *
 * Kunci penulis tunggal juga disimpan di `app_settings`, tanpa tabel baru.
 * Claim/heartbeat menolak terminal lain dengan HTTP 409 dan pesan yang bisa
 * ditindaklanjuti; bila `app_settings` tidak dapat diakses hasilnya HTTP 503
 * (fail closed). Kunci kedaluwarsa setelah lock_ttl_seconds agar terminal yang
 * mati mendadak tidak memblokir selamanya.
 *
 * Transaction: yes (claim/heartbeat/release dan pembuatan device_id).
 * Side effects: app_settings key `terminal.active_writer` dan `android.device_id`.
 * Caller: CashierHistoryService; tidak ada env langsung di luar config.
 */
final class TerminalIdentity
{
    /** Panjang maksimum terminal code sesuai kolom orders.terminal_code. */
    public const CODE_MAX_LENGTH = 16;

    /** Huruf besar, angka, tanda hubung, dan garis bawah; contoh VPS-01/T01/WEB. */
    public const CODE_PATTERN = '/\A[A-Z0-9][A-Z0-9_-]{0,15}\z/';

    /** UUID v4 kanonik; device_id hanya dibuat oleh Str::uuid(). */
    public const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i';

    /** Key app_settings tempat device_id Android disimpan. */
    public const DEVICE_ID_KEY = 'android.device_id';

    /** Fallback key kunci penulis tunggal bila config tidak memuat lock_key. */
    public const DEFAULT_LOCK_KEY = 'terminal.active_writer';

    private function __construct() {}

    /**
     * Terminal code efektif untuk profil aktif.
     *
     * POS_TERMINAL_CODE menimpa default profil. Nilai kosong memakai
     * `profiles.<nama>.terminal_code`; nilai tidak valid gagal dengan pesan
     * yang menyebut format yang diterima.
     */
    public static function code(): string
    {
        return self::resolveCode();
    }

    /**
     * device_id Android yang stabil, atau null untuk VPS/Vercel.
     *
     * Pemanggilan pertama pada profil Android membuat UUID v4 di app_settings;
     * pemanggilan berikutnya membaca nilai yang sama. Nilai tersimpan yang
     * bukan UUID ditolak, bukan diganti diam-diam.
     */
    public static function deviceId(): ?string
    {
        $profile = Profile::fromConfig();

        if ($profile !== Profile::Android) {
            return null;
        }

        return self::androidDeviceId();
    }

    /**
     * Identitas terminal dalam bentuk siap dipakai service/audit.
     *
     * @return array{terminal_code: string, device_id: string|null, profile: string}
     */
    public static function context(): array
    {
        $profile = Profile::fromConfig();

        return [
            'terminal_code' => self::resolveCode($profile),
            'device_id' => $profile === Profile::Android ? self::androidDeviceId() : null,
            'profile' => $profile->value,
        ];
    }

    /**
     * Ambil kunci penulis tunggal untuk terminal ini.
     *
     * Terminal yang sama boleh memperbarui kunci. Terminal lain ditolak 409
     * selama heartbeat pemegang kunci belum kedaluwarsa.
     *
     * @return array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null, claimed_at: string, last_seen_at: string}
     */
    public static function claim(?string $sessionId = null): array
    {
        return self::guard(self::context(), $sessionId, true);
    }

    /**
     * Perbarui heartbeat kunci tanpa memaksa penulisan bila masih baru.
     *
     * @return array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null, claimed_at: string, last_seen_at: string}
     */
    public static function heartbeat(?string $sessionId = null): array
    {
        return self::guard(self::context(), $sessionId, false);
    }

    /**
     * Alias eksplisit untuk pemakaian di jalur request yang harus menolak
     * terminal kedua.
     *
     * @return array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null, claimed_at: string, last_seen_at: string}
     */
    public static function assertActiveWriter(?string $sessionId = null): array
    {
        return self::heartbeat($sessionId);
    }

    /**
     * Lepaskan kunci hanya bila masih dipegang identitas terminal ini.
     *
     * Kegagalan pelepasan tidak boleh menggagalkan logout; kunci akan
     * kedaluwarsa lewat TTL.
     */
    public static function release(?string $sessionId = null): void
    {
        try {
            $identity = self::context();
            $lockKey = self::lockKey();

            SqliteRetry::run(function () use ($identity, $lockKey): void {
                DB::transaction(function () use ($identity, $lockKey): void {
                    $row = DB::table('app_settings')->where('key', $lockKey)->first();

                    if ($row === null) {
                        return;
                    }

                    $existing = self::decodeLock((string) $row->value);

                    if ($existing === null || ! self::sameWriter($existing, $identity)) {
                        return;
                    }

                    DB::table('app_settings')->where('key', $lockKey)->delete();
                });
            });
        } catch (Throwable $exception) {
            Log::warning('terminal.writer_lock.release_failed', [
                'session_id' => $sessionId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Pemegang kunci saat ini untuk diagnostik; null bila belum ada, rusak,
     * atau app_settings belum tersedia.
     *
     * @return array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null, stale: bool}|null
     */
    public static function currentWriter(): ?array
    {
        try {
            $value = DB::table('app_settings')->where('key', self::lockKey())->value('value');
        } catch (QueryException) {
            return null;
        }

        if (! is_string($value)) {
            return null;
        }

        $lock = self::decodeLock($value);

        if ($lock === null) {
            return null;
        }

        $lock['stale'] = self::isStale($lock, now(), self::lockTtlSeconds());

        return $lock;
    }

    public static function isValidCode(?string $code): bool
    {
        return is_string($code)
            && strlen($code) <= self::CODE_MAX_LENGTH
            && preg_match(self::CODE_PATTERN, $code) === 1;
    }

    public static function isValidDeviceId(?string $deviceId): bool
    {
        return is_string($deviceId)
            && strlen($deviceId) <= 64
            && preg_match(self::UUID_PATTERN, $deviceId) === 1;
    }

    private static function resolveCode(?Profile $profile = null): string
    {
        $override = config('profiles.terminal.code');

        if (is_string($override) && trim($override) !== '') {
            return self::normalizeCode($override);
        }

        $profile ??= Profile::fromConfig();
        $default = config("profiles.profiles.{$profile->value}.terminal_code");

        if (! is_string($default) || trim($default) === '') {
            throw new RuntimeException(sprintf(
                'Profile [%s] tidak memiliki terminal_code default. Isi POS_TERMINAL_CODE atau config profiles.%s.terminal_code.',
                $profile->value,
                $profile->value,
            ));
        }

        return self::normalizeCode($default);
    }

    private static function normalizeCode(string $value): string
    {
        $code = trim($value);

        if (! self::isValidCode($code)) {
            throw new InvalidArgumentException(sprintf(
                'Terminal code [%s] tidak valid. POS_TERMINAL_CODE harus 1-%d karakter huruf besar, angka, tanda hubung, atau garis bawah (contoh: T01, VPS-01, WEB).',
                Str::limit($value, 32, '...'),
                self::CODE_MAX_LENGTH,
            ));
        }

        return $code;
    }

    private static function androidDeviceId(): string
    {
        try {
            return SqliteRetry::run(function (): string {
                return DB::transaction(function (): string {
                    $row = DB::table('app_settings')
                        ->where('key', self::DEVICE_ID_KEY)
                        ->lockForUpdate()
                        ->first();

                    $now = now();

                    if ($row !== null) {
                        $value = trim((string) $row->value);

                        if ($value !== '') {
                            return self::normalizeDeviceId($value);
                        }

                        $uuid = self::newDeviceId();

                        DB::table('app_settings')
                            ->where('key', self::DEVICE_ID_KEY)
                            ->update([
                                'value' => $uuid,
                                'updated_at' => $now,
                            ]);

                        return $uuid;
                    }

                    $uuid = self::newDeviceId();

                    DB::table('app_settings')->insert([
                        'key' => self::DEVICE_ID_KEY,
                        'value' => $uuid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return $uuid;
                });
            });
        } catch (UniqueConstraintViolationException $exception) {
            try {
                $value = DB::table('app_settings')
                    ->where('key', self::DEVICE_ID_KEY)
                    ->value('value');
            } catch (QueryException $queryException) {
                throw self::identityStorageUnavailable($queryException);
            }

            if (is_string($value) && trim($value) !== '') {
                return self::normalizeDeviceId($value);
            }

            throw new ServiceUnavailableHttpException(
                null,
                'device_id Android gagal dibuat karena app_settings berubah bersamaan. Coba lagi.',
                $exception,
            );
        } catch (QueryException $exception) {
            throw self::identityStorageUnavailable($exception);
        }
    }

    private static function newDeviceId(): string
    {
        return strtolower((string) Str::uuid());
    }

    private static function normalizeDeviceId(string $value): string
    {
        $deviceId = trim($value);

        if (! self::isValidDeviceId($deviceId)) {
            throw new InvalidArgumentException(sprintf(
                'device_id Android [%s] di app_settings bukan UUID v4 yang valid. Perbaiki atau hapus key %s agar UUID baru dibuat.',
                Str::limit($value, 64, '...'),
                self::DEVICE_ID_KEY,
            ));
        }

        return strtolower($deviceId);
    }

    private static function identityStorageUnavailable(QueryException $exception): ServiceUnavailableHttpException
    {
        return new ServiceUnavailableHttpException(
            null,
            'device_id Android tidak dapat dibaca/dibuat di app_settings. Jalankan migrasi dan pastikan database dapat ditulis, lalu coba lagi.',
            $exception,
        );
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string}  $identity
     * @return array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null, claimed_at: string, last_seen_at: string}
     */
    private static function guard(array $identity, ?string $sessionId, bool $force): array
    {
        $context = $identity;
        $context['session_id'] = $sessionId === null ? null : Str::limit($sessionId, 255, '');
        $lockKey = self::lockKey();
        $ttl = self::lockTtlSeconds();
        $heartbeat = self::heartbeatSeconds();

        try {
            return SqliteRetry::run(function () use ($context, $lockKey, $ttl, $heartbeat, $force): array {
                return DB::transaction(function () use ($context, $lockKey, $ttl, $heartbeat, $force): array {
                    $now = now();
                    $row = DB::table('app_settings')->where('key', $lockKey)->first();

                    if ($row === null) {
                        return self::writeLock($lockKey, $context, $now, null, false);
                    }

                    $existing = self::decodeLock((string) $row->value);

                    if ($existing === null) {
                        return self::writeLock($lockKey, $context, $now, null, true);
                    }

                    if (self::sameWriter($existing, $context)) {
                        if (! $force && self::seenRecently($existing, $now, $heartbeat)) {
                            return self::withSession($existing, $context['session_id']);
                        }

                        return self::writeLock($lockKey, $context, $now, $existing['claimed_at'], true);
                    }

                    if (! self::isStale($existing, $now, $ttl)) {
                        throw self::conflict($existing, $context, $ttl);
                    }

                    return self::writeLock($lockKey, $context, $now, null, true);
                });
            });
        } catch (QueryException $exception) {
            throw self::writerStorageUnavailable($exception);
        }
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null}  $context
     * @return array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null, claimed_at: string, last_seen_at: string}
     */
    private static function writeLock(
        string $lockKey,
        array $context,
        Carbon $now,
        ?string $claimedAt,
        bool $exists,
    ): array {
        $payload = [
            'terminal_code' => $context['terminal_code'],
            'device_id' => $context['device_id'],
            'profile' => $context['profile'],
            'session_id' => $context['session_id'] ?? null,
            'claimed_at' => $claimedAt ?? $now->toIso8601String(),
            'last_seen_at' => $now->toIso8601String(),
        ];

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        if ($exists) {
            DB::table('app_settings')
                ->where('key', $lockKey)
                ->update([
                    'value' => $encoded,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('app_settings')->insert([
                'key' => $lockKey,
                'value' => $encoded,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $payload;
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}  $lock
     * @return array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}
     */
    private static function withSession(array $lock, ?string $sessionId): array
    {
        $lock['session_id'] = $sessionId ?? $lock['session_id'];

        return $lock;
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}  $lock
     * @param  array{terminal_code: string, device_id: string|null, profile: string}  $identity
     */
    private static function sameWriter(array $lock, array $identity): bool
    {
        return $lock['terminal_code'] === $identity['terminal_code']
            && $lock['device_id'] === $identity['device_id'];
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}  $lock
     */
    private static function seenRecently(array $lock, Carbon $now, int $heartbeatSeconds): bool
    {
        $lastSeen = self::parseTimestamp($lock['last_seen_at'] ?? $lock['claimed_at']);

        if ($lastSeen === null) {
            return false;
        }

        return $lastSeen->copy()->addSeconds($heartbeatSeconds)->isAfter($now);
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}  $lock
     */
    private static function isStale(array $lock, Carbon $now, int $ttlSeconds): bool
    {
        $lastSeen = self::parseTimestamp($lock['last_seen_at'] ?? $lock['claimed_at']);

        if ($lastSeen === null) {
            return true;
        }

        return $lastSeen->copy()->addSeconds($ttlSeconds)->lessThanOrEqualTo($now);
    }

    private static function parseTimestamp(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}  $writer
     * @param  array{terminal_code: string, device_id: string|null, profile: string, session_id: string|null}  $current
     */
    private static function conflict(array $writer, array $current, int $ttlSeconds): ConflictHttpException
    {
        $device = $writer['device_id'] === null ? '' : sprintf(' (perangkat %s)', $writer['device_id']);
        $heartbeat = $writer['last_seen_at'] ?? $writer['claimed_at'] ?? 'tidak diketahui';
        $minutes = max(1, (int) ceil($ttlSeconds / 60));

        return new ConflictHttpException(sprintf(
            'Terminal [%s] ditolak: terminal [%s]%s masih memegang kunci penulis tunggal (heartbeat terakhir %s). Akhiri sesi atau logout di terminal tersebut, lalu coba lagi; kunci di app_settings kedaluwarsa setelah %d menit.',
            $current['terminal_code'],
            $writer['terminal_code'],
            $device,
            $heartbeat,
            $minutes,
        ));
    }

    private static function writerStorageUnavailable(QueryException $exception): ServiceUnavailableHttpException
    {
        return new ServiceUnavailableHttpException(
            null,
            'Kunci penulis tunggal tidak dapat dibaca/ditulis di app_settings. Jalankan migrasi dan pastikan database dapat ditulis, lalu coba lagi.',
            $exception,
        );
    }

    /**
     * @return array{terminal_code: string, device_id: string|null, profile: string|null, session_id: string|null, claimed_at: string|null, last_seen_at: string|null}|null
     */
    private static function decodeLock(string $value): ?array
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $code = $decoded['terminal_code'] ?? null;
        $deviceId = $decoded['device_id'] ?? null;

        if (! self::isValidCode(is_string($code) ? $code : null)) {
            return null;
        }

        if ($deviceId !== null && ! self::isValidDeviceId(is_string($deviceId) ? $deviceId : null)) {
            return null;
        }

        return [
            'terminal_code' => $code,
            'device_id' => is_string($deviceId) ? strtolower($deviceId) : null,
            'profile' => is_string($decoded['profile'] ?? null) ? $decoded['profile'] : null,
            'session_id' => is_string($decoded['session_id'] ?? null) ? $decoded['session_id'] : null,
            'claimed_at' => is_string($decoded['claimed_at'] ?? null) ? $decoded['claimed_at'] : null,
            'last_seen_at' => is_string($decoded['last_seen_at'] ?? null) ? $decoded['last_seen_at'] : null,
        ];
    }

    private static function lockKey(): string
    {
        $key = config('profiles.terminal.lock_key', self::DEFAULT_LOCK_KEY);

        return is_string($key) && trim($key) !== '' ? trim($key) : self::DEFAULT_LOCK_KEY;
    }

    private static function lockTtlSeconds(): int
    {
        $value = config('profiles.terminal.lock_ttl_seconds', 900);

        return is_numeric($value) ? max(1, (int) $value) : 900;
    }

    private static function heartbeatSeconds(): int
    {
        $value = config('profiles.terminal.heartbeat_seconds', 30);

        return is_numeric($value) ? max(1, (int) $value) : 30;
    }
}
