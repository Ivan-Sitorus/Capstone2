<?php

namespace App\Console\Commands;

use App\Enums\Capability;
use App\Profiles\Profile;
use App\Profiles\ProfileManager;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Pemeriksaan konsistensi konfigurasi profil deployment (P3-09).
 *
 * Command ini tidak mengubah konfigurasi dan tidak melakukan koneksi database.
 * Exit 0 hanya diberikan bila APP_PROFILE, matriks capability, route cut,
 * storage, database, session/cache/queue, dan scheduler saling konsisten.
 * Setiap mismatch dicetak dengan aksi perbaikan; exit 1 bila ada satu saja.
 *
 * `--profile` hanya untuk test/CI: route dan aturan profil target dievaluasi
 * di proses `route:list` terpisah supaya route benar-benar dimuat dengan
 * APP_PROFILE target, bukan sekadar mengganti config setelah boot.
 */
class ProfileCheck extends Command
{
    protected $signature = 'profile:check
        {--profile= : Override profil target (vps|vercel|android); hanya untuk test/CI}';

    protected $description = 'Validasi konsistensi profil: APP_PROFILE, capability, route cut, storage, database, queue/session, dan scheduler';

    /**
     * Route names milik permukaan pelanggan/struk. Semuanya wajib absen di
     * Android; di VPS/Vercel wajib ada selama capability dan kill switch aktif.
     *
     * @var list<string>
     */
    private const CUSTOMER_ROUTE_NAMES = [
        'customer.login',
        'customer.login.attempt',
        'customer.entry',
        'customer.identity',
        'customer.identity.submit',
        'customer.menu',
        'customer.cart',
        'customer.history',
        'customer.about',
        'customer.payment.choose',
        'customer.payment.qris',
        'customer.order.store',
        'customer.payment.cash',
        'customer.payment.qris-init',
        'customer.payment.qris-proof',
        'order.show',
    ];

    /**
     * @var list<string>
     */
    private const CUSTOMER_URI_PREFIXES = [
        'pelanggan',
        'pesanan',
        'api/pesanan',
    ];

    /**
     * Hanya tiga disk logis yang boleh dipakai aplikasi.
     *
     * @var list<string>
     */
    private const LOGICAL_DISKS = [
        'media',
        'private',
        'exports',
    ];

    /**
     * Matriks capability kontrak P0-03 (13 key) dan ekspektasi runtime per
     * profil. Nilai di sini sengaja eksplisit: command membandingkan config
     * aktual terhadap kontrak, bukan terhadap dirinya sendiri.
     *
     * @var array<string, array{
     *     capabilities: array<string, bool>,
     *     database: string,
     *     session: string,
     *     cache: string,
     *     queue: string,
     *     queue_driver: string,
     *     filesystem: string,
     *     export_disk: string
     * }>
     */
    private const EXPECTED = [
        'vps' => [
            'capabilities' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => true,
                'datamining_run' => true,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => true,
                'scheduler' => true,
                'auth' => true,
                'admin_lite' => false,
            ],
            'database' => 'sqlite',
            'session' => 'database',
            'cache' => 'database',
            'queue' => 'database',
            'queue_driver' => 'database',
            'filesystem' => 'local',
            'export_disk' => 'exports',
        ],
        'vercel' => [
            'capabilities' => [
                'customer_web' => true,
                'customer_api' => true,
                'receipt' => true,
                'qris_proof' => true,
                'image_upload' => true,
                'exports' => true,
                'datamining_run' => true,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => false,
                'scheduler' => false,
                'auth' => true,
                'admin_lite' => false,
            ],
            'database' => 'libsql',
            'session' => 'cookie',
            'cache' => 'array',
            'queue' => 'database',
            'queue_driver' => 'database',
            'filesystem' => 's3',
            'export_disk' => 's3',
        ],
        'android' => [
            'capabilities' => [
                'customer_web' => false,
                'customer_api' => false,
                'receipt' => false,
                'qris_proof' => false,
                'image_upload' => false,
                'exports' => false,
                'datamining_run' => false,
                'datamining_snapshot' => true,
                'filament' => true,
                'queue' => false,
                'scheduler' => false,
                'auth' => false,
                'admin_lite' => false,
            ],
            'database' => 'sqlite',
            'session' => 'database',
            'cache' => 'database',
            'queue' => 'sync',
            'queue_driver' => 'sync',
            'filesystem' => 'local',
            'export_disk' => 'exports',
        ],
    ];

    /**
     * @var list<array{message: string, action: string}>
     */
    private array $failures = [];

    /**
     * @var list<array{message: string, action: string}>
     */
    private array $warnings = [];

    private int $passed = 0;

    public function handle(): int
    {
        $this->line('MinePOS profile check');
        $this->line('');

        $target = $this->resolveTargetProfile();

        if ($target instanceof Profile) {
            $manager = $this->bootProfileManager($target);

            if ($manager instanceof ProfileManager) {
                $this->checkCapabilities($target, $manager);
            }

            $this->checkRoutes($target);
            $this->checkStorage($target);
            $this->checkDatabase($target);
            $this->checkSessionCacheQueue($target);
            $this->checkScheduler($target);
        }

        $this->renderSummary();

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Memvalidasi APP_PROFILE, config('profiles.active'), dan override target.
     */
    private function resolveTargetProfile(): ?Profile
    {
        $configured = config('profiles.active');
        $fromEnv = env('APP_PROFILE');

        if ($configured !== null && $configured !== '' && ! is_string($configured)) {
            $this->recordFailure(
                sprintf('config(profiles.active) harus string atau kosong, %s diberikan.', get_debug_type($configured)),
                'Perbaiki config/profiles.php atau hapus config cache yang rusak.',
            );

            return null;
        }

        if (is_string($fromEnv) && $fromEnv !== '' && is_string($configured) && $configured !== ''
            && $fromEnv !== $configured) {
            $this->recordFailure(
                sprintf('APP_PROFILE [%s] tidak sama dengan config(profiles.active) [%s].', $fromEnv, $configured),
                'Jalankan `php artisan config:clear` (atau `config:cache`) ulang agar APP_PROFILE dan config aktif kembali sinkron.',
            );
        }

        $configuredProfile = null;

        if ($configured === null || $configured === '') {
            if (in_array($this->laravel->environment(), ['local', 'testing'], true)) {
                $configuredProfile = Profile::Vps;
                $this->note('APP_PROFILE kosong; default vps hanya berlaku di local/testing.');
            } else {
                $this->recordFailure(
                    sprintf('APP_PROFILE wajib diisi di environment [%s].', $this->laravel->environment()),
                    'Set APP_PROFILE ke salah satu nilai: '.implode(', ', Profile::values()).'.',
                );

                return null;
            }
        } elseif (($resolved = Profile::tryFrom($configured)) instanceof Profile) {
            $configuredProfile = $resolved;
        } else {
            $this->recordFailure(
                sprintf('Nilai APP_PROFILE [%s] tidak valid.', $configured),
                'Gunakan nilai exact: '.implode(', ', Profile::values()).'.',
            );

            return null;
        }

        $override = $this->option('profile');

        if ($override === null || $override === '') {
            $target = $configuredProfile;
        } else {
            $target = is_string($override) ? Profile::tryFrom($override) : null;

            if (! $target instanceof Profile) {
                $this->recordFailure(
                    sprintf('Nilai --profile [%s] tidak valid.', is_scalar($override) ? (string) $override : get_debug_type($override)),
                    'Gunakan --profile=vps, --profile=vercel, atau --profile=android.',
                );

                return null;
            }
        }

        $this->line('APP_PROFILE  : '.($configured === null || $configured === '' ? '(kosong)' : (string) $configured));
        $this->line('Profil aktif : '.$configuredProfile->value);
        $this->line('Profil target: '.$target->value.($target !== $configuredProfile ? ' (override --profile)' : ''));
        $this->line('Environment  : '.$this->laravel->environment());
        $this->line('');

        if (is_string($fromEnv) && $fromEnv !== '' && ($configured === null || $configured === '')) {
            $this->recordWarning(
                sprintf('APP_PROFILE [%s] terlihat di environment tetapi config(profiles.active) kosong; kemungkinan config cache tidak sinkron.', $fromEnv),
                'Jalankan `php artisan config:clear` lalu ulangi profile:check.',
            );
        }

        return $target;
    }

    /**
     * ProfileManager memvalidasi ketiga profil dan seluruh 13 capability.
     */
    private function bootProfileManager(Profile $target): ?ProfileManager
    {
        try {
            $manager = new ProfileManager($target, config('profiles.profiles', []));
        } catch (RuntimeException $exception) {
            $this->recordFailure(
                'ProfileManager gagal boot: '.$exception->getMessage(),
                'Perbaiki config/profiles.php: tiga profil wajib ada, setiap profil wajib memuat tepat 13 capability key boolean, dan filament/admin_lite tidak boleh sama-sama true.',
            );

            return null;
        }

        if (count(Capability::cases()) !== 13 || count(array_unique(Capability::values())) !== 13) {
            $this->recordFailure(
                'Registry capability tidak berisi 13 key unik: '.implode(', ', Capability::values()).'.',
                'Samakan App\\Enums\\Capability dengan kontrak P0-03 (13 key exact).',
            );

            return null;
        }

        $this->recordPass(sprintf(
            'ProfileManager boot: %d profil x %d capability valid dan immutable.',
            count(Profile::cases()),
            count(Capability::cases()),
        ));

        return $manager;
    }

    private function checkCapabilities(Profile $target, ProfileManager $manager): void
    {
        $mismatches = 0;

        foreach (self::EXPECTED[$target->value]['capabilities'] as $capability => $expected) {
            $actual = $manager->capability($capability);

            if ($actual !== $expected) {
                $mismatches++;
                $this->recordFailure(
                    sprintf('Capability [%s.%s] = %s, seharusnya %s.', $target->value, $capability, $this->boolLabel($actual), $this->boolLabel($expected)),
                    sprintf('Perbaiki config/profiles.php bagian profiles.%s.capabilities.%s.', $target->value, $capability),
                );
            }
        }

        if ($mismatches === 0) {
            $this->recordPass(sprintf('Capability: 13 key boolean sesuai matriks [%s].', $target->value));
        }
    }

    /**
     * Memuat route di proses terpisah dengan APP_PROFILE target.
     */
    private function checkRoutes(Profile $target): void
    {
        $routes = $this->routeList($target);

        if ($routes === null) {
            return;
        }

        $count = count($routes);

        if ($count === 0) {
            $this->recordFailure(
                'route:list mengembalikan 0 route.',
                'Periksa bootstrap/app.php dan file routes/*.php; aplikasi tidak mendaftarkan route apa pun.',
            );

            return;
        }

        $names = [];
        $uris = [];

        foreach ($routes as $route) {
            if (is_string($route['name'] ?? null)) {
                $names[] = $route['name'];
            }

            if (is_string($route['uri'] ?? null)) {
                $uris[] = ltrim($route['uri'], '/');
            }
        }

        if (! in_array('kasir.dashboard', $names, true)) {
            $this->recordFailure(
                'Route dasar [kasir.dashboard] tidak terdaftar.',
                'Periksa routes/web.php dan bootstrap/app.php; route kasir wajib tersedia di semua profil.',
            );
        }

        if ($target === Profile::Android) {
            $this->checkAndroidRouteCut($names, $uris);
        } else {
            $this->checkServerCustomerRoutes($target, $names);
        }

        $this->recordPass(sprintf('Route %s: %d route terdaftar.', $target->value, $count));
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $uris
     */
    private function checkAndroidRouteCut(array $names, array $uris): void
    {
        $forbiddenNames = array_values(array_intersect(self::CUSTOMER_ROUTE_NAMES, $names));
        $forbiddenUris = [];

        foreach ($uris as $uri) {
            foreach (self::CUSTOMER_URI_PREFIXES as $prefix) {
                if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                    $forbiddenUris[] = $uri;
                    break;
                }
            }
        }

        if ($forbiddenNames === []) {
            $this->recordPass(sprintf(
                'Route cut Android: 0 dari %d nama route pelanggan/struk/api terdaftar.',
                count(self::CUSTOMER_ROUTE_NAMES),
            ));
        } else {
            $this->recordFailure(
                'Route cut Android: nama route terlarang masih terdaftar: '.implode(', ', $forbiddenNames).'.',
                'Pastikan capability customer_web, customer_api, dan receipt false di Android sehingga routes/customer-*.php tidak dimuat.',
            );
        }

        if ($forbiddenUris === []) {
            $this->recordPass('Route cut Android: 0 URI /pelanggan, /pesanan, atau /api/pesanan.');
        } else {
            $this->recordFailure(
                'Route cut Android: URI terlarang masih terdaftar: '.implode(', ', array_values(array_unique($forbiddenUris))).'.',
                'Hapus registrasi route pelanggan/struk/api untuk profil Android; route tersebut harus 404.',
            );
        }
    }

    /**
     * @param  list<string>  $names
     */
    private function checkServerCustomerRoutes(Profile $target, array $names): void
    {
        $expected = self::EXPECTED[$target->value]['capabilities'];

        if ($expected['customer_web'] && $this->rawFeatureEnabled('customer_web')
            && ! in_array('customer.entry', $names, true)) {
            $this->recordFailure(
                sprintf('Route customer web tidak terdaftar padahal capability/feature customer_web aktif di [%s].', $target->value),
                'Periksa routes/customer-web.php dan bootstrap/app.php; route /pelanggan/* wajib dimuat untuk profil server.',
            );
        }

        if ($expected['customer_api'] && $this->rawFeatureEnabled('customer_api')
            && ! in_array('customer.order.store', $names, true)) {
            $this->recordFailure(
                sprintf('Route customer API tidak terdaftar padahal capability/feature customer_api aktif di [%s].', $target->value),
                'Periksa routes/customer-api.php dan bootstrap/app.php; route /api/pesanan* wajib dimuat untuk profil server.',
            );
        }

        if ($expected['receipt'] && ! in_array('order.show', $names, true)) {
            $this->recordFailure(
                sprintf('Route struk publik tidak terdaftar padahal capability receipt aktif di [%s].', $target->value),
                'Periksa route order.show di routes/customer-web.php dan loader route di bootstrap/app.php.',
            );
        }
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function routeList(Profile $target): ?array
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'route:list', '--json', '--no-ansi'],
            base_path(),
            $this->routeEnvironment($target),
            null,
            120,
        );

        try {
            $process->run();
        } catch (Throwable $exception) {
            $this->recordFailure(
                'route:list tidak dapat dijalankan: '.$exception->getMessage(),
                'Pastikan PHP CLI dan artisan dapat dieksekusi dari root repo.',
            );

            return null;
        }

        $output = $process->getOutput();
        $error = trim($process->getErrorOutput());

        if (! $process->isSuccessful()) {
            $this->recordFailure(
                sprintf('route:list gagal dengan exit %d: %s', (int) $process->getExitCode(), $this->excerpt($error !== '' ? $error : $output)),
                'Perbaiki error boot/routing di atas lalu ulangi profile:check.',
            );

            return null;
        }

        $json = $this->extractJsonArray($output);

        if ($json === null) {
            $this->recordFailure(
                'Output route:list bukan JSON array yang valid: '.$this->excerpt($output),
                'Jalankan `php artisan route:list --json` secara manual untuk melihat error lengkap.',
            );

            return null;
        }

        $routes = json_decode($json, true);

        if (! is_array($routes) || ! array_is_list($routes)) {
            $this->recordFailure(
                'Output route:list tidak berisi daftar route yang valid.',
                'Jalankan `php artisan route:list --json` secara manual untuk melihat error lengkap.',
            );

            return null;
        }

        return $routes;
    }

    /**
     * @return array<string, string>
     */
    private function routeEnvironment(Profile $target): array
    {
        $connectionName = (string) config('database.default');
        $connection = config("database.connections.{$connectionName}", []);

        $environment = [
            'APP_ENV' => $this->laravel->environment(),
            'APP_PROFILE' => $target->value,
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => $connectionName,
            'SESSION_DRIVER' => (string) config('session.driver'),
            'CACHE_STORE' => (string) config('cache.default'),
            'QUEUE_CONNECTION' => (string) config('queue.default'),
            'FILESYSTEM_DISK' => (string) config('filesystems.default'),
            'EXPORT_DISK' => (string) config('filesystems.export_disk'),
            'FEATURE_CUSTOMER_WEB' => $this->boolEnv('features.customer_web'),
            'FEATURE_CUSTOMER_API' => $this->boolEnv('features.customer_api'),
            'FEATURE_QRIS_PROOF' => $this->boolEnv('features.qris_proof'),
            'FEATURE_RECEIPT_WHATSAPP' => $this->boolEnv('features.receipt_whatsapp'),
            'FEATURE_DATAMINING' => $this->boolEnv('features.datamining'),
            'FEATURE_EXPORTS' => $this->boolEnv('features.exports'),
        ];

        if (is_array($connection)) {
            if (isset($connection['database']) && is_scalar($connection['database'])) {
                $environment['DB_DATABASE'] = (string) $connection['database'];
            }

            if (isset($connection['url']) && is_scalar($connection['url'])) {
                $environment['TURSO_DATABASE_URL'] = (string) $connection['url'];
            }

            if (isset($connection['authToken']) && is_scalar($connection['authToken'])) {
                $environment['TURSO_AUTH_TOKEN'] = (string) $connection['authToken'];
            }
        }

        return array_filter(
            $environment,
            static fn (string $value): bool => $value !== '',
        );
    }

    private function checkStorage(Profile $target): void
    {
        $expected = self::EXPECTED[$target->value];
        $disks = config('filesystems.disks', []);

        if (! is_array($disks)) {
            $this->recordFailure(
                'config(filesystems.disks) bukan array.',
                'Perbaiki config/filesystems.php.',
            );

            return;
        }

        if (isset($disks['datamining'])) {
            $this->recordFailure(
                'Disk [datamining] tidak boleh ada; chart mining disimpan sebagai spec JSON, bukan file.',
                'Hapus disk datamining dari config/filesystems.php dan pindahkan artefak yang sah ke disk media/private/exports.',
            );
        } else {
            $this->recordPass('Storage: tidak ada disk [datamining].');
        }

        $logicalMap = config("filesystems.logical_disks.{$target->value}");

        if (is_array($logicalMap)) {
            $unknownLogical = array_diff(array_keys($logicalMap), self::LOGICAL_DISKS);
            $missingLogical = array_diff(self::LOGICAL_DISKS, array_keys($logicalMap));
            $undefinedPhysical = [];

            foreach ($logicalMap as $physical) {
                if (! is_string($physical) || $physical === '' || ! isset($disks[$physical])) {
                    $undefinedPhysical[] = is_scalar($physical) ? (string) $physical : get_debug_type($physical);
                }
            }

            if ($unknownLogical !== [] || $missingLogical !== []) {
                $this->recordFailure(
                    sprintf('Storage logical_disks [%s] harus tepat media/private/exports; unknown: [%s], missing: [%s].', $target->value, implode(', ', $unknownLogical), implode(', ', $missingLogical)),
                    'Perbaiki filesystems.logical_disks.'.$target->value.'.',
                );
            } elseif ($undefinedPhysical !== []) {
                $this->recordFailure(
                    'Storage logical_disks ['.$target->value.'] menunjuk disk fisik yang tidak ada: '.implode(', ', array_unique($undefinedPhysical)).'.',
                    'Definisikan disk fisik tersebut di config/filesystems.php atau koreksi pemetaan logical_disks.',
                );
            } else {
                $this->recordPass(sprintf(
                    'Storage: logical_disks [%s] = media:%s, private:%s, exports:%s.',
                    $target->value,
                    (string) $logicalMap['media'],
                    (string) $logicalMap['private'],
                    (string) $logicalMap['exports'],
                ));
            }
        } else {
            $logical = array_values(array_filter(
                self::LOGICAL_DISKS,
                static fn (string $disk): bool => isset($disks[$disk]),
            ));

            if (count($logical) === count(self::LOGICAL_DISKS)) {
                $this->recordPass('Storage: disk logis media/private/exports tersedia (tanpa pemetaan logical_disks).');
            } elseif ($logical === []) {
                $this->recordWarning(
                    'Storage: disk logis media/private/exports belum ada; P4-01 belum diterapkan.',
                    'P4-01 wajib menambahkan tiga disk logis tersebut sebelum upload/export dipakai di produksi.',
                );
            } else {
                $missing = array_values(array_diff(self::LOGICAL_DISKS, $logical));
                $this->recordWarning(
                    'Storage: disk logis parsial; tersedia ['.implode(', ', $logical).'], belum ada ['.implode(', ', $missing).']; P4-01 belum selesai.',
                    'Lengkapi tiga disk logis media/private/exports pada P4-01/P4-02.',
                );
            }
        }

        $default = config('filesystems.default');

        if (! is_string($default) || $default !== $expected['filesystem']) {
            $this->recordFailure(
                sprintf('Default filesystem disk = [%s], seharusnya [%s] untuk profil [%s].', is_scalar($default) ? (string) $default : get_debug_type($default), $expected['filesystem'], $target->value),
                'Set FILESYSTEM_DISK='.$expected['filesystem'].'.',
            );
        } elseif (! isset($disks[$default])) {
            $this->recordFailure(
                sprintf('Default filesystem disk [%s] tidak terdefinisi di config/filesystems.php.', $default),
                'Definisikan disk tersebut atau koreksi FILESYSTEM_DISK.',
            );
        } else {
            $this->recordPass(sprintf('Storage: default disk [%s] sesuai profil [%s].', $default, $target->value));
        }

        $exportDisk = config('filesystems.export_disk');

        if (! is_string($exportDisk) || $exportDisk !== $expected['export_disk']) {
            $this->recordFailure(
                sprintf('Export disk = [%s], seharusnya [%s] untuk profil [%s].', is_scalar($exportDisk) ? (string) $exportDisk : get_debug_type($exportDisk), $expected['export_disk'], $target->value),
                'Set EXPORT_DISK='.$expected['export_disk'].'.',
            );
        } elseif (! isset($disks[$exportDisk])) {
            $this->recordFailure(
                sprintf('Export disk [%s] tidak terdefinisi di config/filesystems.php.', $exportDisk),
                'Definisikan disk tersebut atau koreksi EXPORT_DISK.',
            );
        } else {
            $this->recordPass(sprintf('Storage: export disk [%s] sesuai profil [%s].', $exportDisk, $target->value));
        }
    }

    private function checkDatabase(Profile $target): void
    {
        $expected = self::EXPECTED[$target->value];
        $connectionName = config('database.default');

        if (! is_string($connectionName) || $connectionName !== $expected['database']) {
            $this->recordFailure(
                sprintf('DB_CONNECTION = [%s], seharusnya [%s] untuk profil [%s].', is_scalar($connectionName) ? (string) $connectionName : get_debug_type($connectionName), $expected['database'], $target->value),
                'Set DB_CONNECTION='.$expected['database'].'.',
            );

            return;
        }

        $connection = config("database.connections.{$connectionName}");

        if (! is_array($connection)) {
            $this->recordFailure(
                sprintf('Koneksi database [%s] tidak terdefinisi.', $connectionName),
                'Definisikan koneksi tersebut di config/database.php.',
            );

            return;
        }

        $driver = $connection['driver'] ?? null;

        if ($driver !== $expected['database']) {
            $this->recordFailure(
                sprintf('Driver koneksi [%s] = [%s], seharusnya [%s].', $connectionName, is_scalar($driver) ? (string) $driver : get_debug_type($driver), $expected['database']),
                'Perbaiki driver koneksi di config/database.php.',
            );
        }

        $valid = true;

        if ($expected['database'] === 'libsql') {
            $url = $connection['url'] ?? null;
            $token = $connection['authToken'] ?? null;

            if (! is_string($url) || trim($url) === '') {
                $valid = false;
                $this->recordFailure(
                    'Vercel/Turso tanpa TURSO_DATABASE_URL.',
                    'Set TURSO_DATABASE_URL=libsql://... pada environment Vercel.',
                );
            }

            if (! is_string($token) || trim($token) === '') {
                $valid = false;
                $this->recordFailure(
                    'Vercel/Turso tanpa TURSO_AUTH_TOKEN.',
                    'Set TURSO_AUTH_TOKEN pada environment Vercel (secret, jangan commit).',
                );
            }
        } else {
            $database = $connection['database'] ?? null;

            if (! is_string($database) || trim($database) === '') {
                $valid = false;
                $this->recordFailure(
                    sprintf('Profil [%s] tanpa path SQLite (DB_DATABASE kosong).', $target->value),
                    'Set DB_DATABASE ke file SQLite persisten yang dapat ditulis.',
                );
            }
        }

        if ($valid && $driver === $expected['database']) {
            $this->recordPass(sprintf('Database: connection [%s] driver [%s].', $connectionName, $expected['database']));
        }
    }

    private function checkSessionCacheQueue(Profile $target): void
    {
        $expected = self::EXPECTED[$target->value];

        $this->checkValue(
            'Session',
            config('session.driver'),
            $expected['session'],
            'SESSION_DRIVER='.$expected['session'].'.',
        );

        $this->checkValue(
            'Cache',
            config('cache.default'),
            $expected['cache'],
            'CACHE_STORE='.$expected['cache'].'.',
        );

        $cacheStore = config('cache.default');
        $cacheDriver = is_string($cacheStore) ? config("cache.stores.{$cacheStore}.driver") : null;

        if ($cacheDriver !== $expected['cache']) {
            $this->recordFailure(
                sprintf('Driver cache store [%s] = [%s], seharusnya [%s].', is_scalar($cacheStore) ? (string) $cacheStore : get_debug_type($cacheStore), is_scalar($cacheDriver) ? (string) $cacheDriver : get_debug_type($cacheDriver), $expected['cache']),
                'Perbaiki config/cache.php atau CACHE_STORE.',
            );
        }

        $this->checkValue(
            'Queue',
            config('queue.default'),
            $expected['queue'],
            'QUEUE_CONNECTION='.$expected['queue'].'.',
        );

        $queueConnection = config('queue.default');
        $queueDriver = is_string($queueConnection) ? config("queue.connections.{$queueConnection}.driver") : null;

        if ($queueDriver !== $expected['queue_driver']) {
            $this->recordFailure(
                sprintf('Driver queue [%s] = [%s], seharusnya [%s].', is_scalar($queueConnection) ? (string) $queueConnection : get_debug_type($queueConnection), is_scalar($queueDriver) ? (string) $queueDriver : get_debug_type($queueDriver), $expected['queue_driver']),
                'Perbaiki config/queue.php atau QUEUE_CONNECTION.',
            );
        }
    }

    private function checkScheduler(Profile $target): void
    {
        $schedulerEnabled = self::EXPECTED[$target->value]['capabilities']['scheduler'];

        if (! $schedulerEnabled) {
            $this->recordPass(sprintf(
                'Scheduler: capability false untuk [%s]; tidak ada schedule:work/cron yang diasumsikan.',
                $target->value,
            ));

            return;
        }

        try {
            $events = app(Schedule::class)->events();
        } catch (Throwable $exception) {
            $this->recordFailure(
                'Scheduler tidak dapat dibaca: '.$exception->getMessage(),
                'Periksa routes/console.php dan service provider scheduler.',
            );

            return;
        }

        $count = count($events);

        if ($count === 0) {
            $this->recordFailure(
                sprintf('Scheduler aktif untuk [%s] tetapi tidak ada jadwal terdaftar.', $target->value),
                'Daftarkan jadwal di routes/console.php (P3-12) atau matikan capability scheduler.',
            );

            return;
        }

        $this->recordPass(sprintf('Scheduler: capability aktif; %d jadwal terdaftar.', $count));

        if ($count < 6) {
            $this->recordWarning(
                sprintf('Scheduler: baru %d dari 6 entri target P3-12.', $count),
                'P3-12 menambahkan datamining:prune, ops:prune, qris:prune, dan backup:verify; belum gagal selama command owner belum selesai.',
            );
        }
    }

    private function checkValue(string $label, mixed $actual, string $expected, string $action): void
    {
        if (! is_string($actual) || $actual !== $expected) {
            $this->recordFailure(
                sprintf('%s = [%s], seharusnya [%s].', $label, is_scalar($actual) ? (string) $actual : get_debug_type($actual), $expected),
                $action,
            );

            return;
        }

        $this->recordPass(sprintf('%s: [%s].', $label, $actual));
    }

    private function rawFeatureEnabled(string $flag): bool
    {
        $value = config("features.{$flag}", true);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
        }

        return true;
    }

    private function boolEnv(string $configKey): string
    {
        return $this->rawFeatureEnabled($configKey) ? 'true' : 'false';
    }

    private function extractJsonArray(string $output): ?string
    {
        $start = strpos($output, '[');
        $end = strrpos($output, ']');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        return substr($output, $start, $end - $start + 1);
    }

    private function excerpt(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);

        return strlen($value) > 500 ? substr($value, 0, 500).'…' : $value;
    }

    private function boolLabel(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private function recordPass(string $message): void
    {
        $this->passed++;
        $this->line('  [OK] '.$message);
    }

    private function recordWarning(string $message, string $action): void
    {
        $this->warnings[] = ['message' => $message, 'action' => $action];
        $this->line('  [WARN] '.$message);
    }

    private function recordFailure(string $message, string $action): void
    {
        $this->failures[] = ['message' => $message, 'action' => $action];
        $this->line('  [GAGAL] '.$message);
    }

    private function note(string $message): void
    {
        $this->line('  [INFO] '.$message);
    }

    private function renderSummary(): void
    {
        $this->line('');

        if ($this->warnings !== []) {
            $this->line('Peringatan:');

            foreach ($this->warnings as $index => $warning) {
                $this->line(sprintf('  %d. %s', $index + 1, $warning['message']));
                $this->line('     aksi: '.$warning['action']);
            }

            $this->line('');
        }

        if ($this->failures === []) {
            $this->line(sprintf('Hasil: KONSISTEN (%d pemeriksaan lulus, %d peringatan).', $this->passed, count($this->warnings)));

            return;
        }

        $this->line(sprintf('Hasil: TIDAK KONSISTEN (%d mismatch, %d peringatan).', count($this->failures), count($this->warnings)));
        $this->line('Daftar mismatch dan aksi:');

        foreach ($this->failures as $index => $failure) {
            $this->line(sprintf('  %d. %s', $index + 1, $failure['message']));
            $this->line('     aksi: '.$failure['action']);
        }

        $this->line('');
        $this->line('Perbaiki seluruh mismatch di atas sebelum menjalankan profil ini.');
    }
}
