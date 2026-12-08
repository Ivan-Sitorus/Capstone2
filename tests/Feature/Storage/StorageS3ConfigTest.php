<?php

namespace Tests\Feature\Storage;

use App\Support\StorageUrl;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageS3ConfigTest extends TestCase
{
    /** @var list<string> */
    private const CLOUD_DISKS = ['media-s3', 'private-s3', 'exports-s3'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['profiles.active' => 'vps']);
    }

    public function test_each_profile_maps_exactly_the_three_logical_disks(): void
    {
        $expected = [
            'vps' => [
                'media' => 'media',
                'private' => 'private',
                'exports' => 'exports',
            ],
            'vercel' => [
                'media' => 'media-s3',
                'private' => 'private-s3',
                'exports' => 'exports-s3',
            ],
            'android' => [
                'media' => 'media',
                'private' => 'private',
                'exports' => 'exports',
            ],
        ];

        foreach ($expected as $profile => $mapping) {
            $this->assertSame(
                $mapping,
                config('filesystems.logical_disks.'.$profile),
                'Mapping logical disk tidak sesuai untuk profil '.$profile.'.',
            );
        }
    }

    public function test_local_profiles_resolve_to_local_disks(): void
    {
        foreach (['vps', 'android'] as $profile) {
            config(['profiles.active' => $profile]);

            foreach (['media', 'private', 'exports'] as $logical) {
                $disk = StorageUrl::disk($logical);

                $this->assertSame($logical, $disk, $profile.'.'.$logical);
                $this->assertSame('local', config('filesystems.disks.'.$disk.'.driver'), $profile.'.'.$logical);
                $this->assertFalse(config('filesystems.disks.'.$disk.'.throw'), $profile.'.'.$logical);
            }
        }
    }

    public function test_vercel_profile_resolves_to_s3_disks(): void
    {
        config(['profiles.active' => 'vercel']);

        $this->assertSame('media-s3', StorageUrl::disk('media'));
        $this->assertSame('private-s3', StorageUrl::disk('private'));
        $this->assertSame('exports-s3', StorageUrl::disk('exports'));

        foreach (self::CLOUD_DISKS as $disk) {
            $this->assertSame('s3', config('filesystems.disks.'.$disk.'.driver'), $disk);
        }

        $this->assertSame('public', config('filesystems.disks.media-s3.visibility'));
        $this->assertSame('private', config('filesystems.disks.private-s3.visibility'));
        $this->assertSame('private', config('filesystems.disks.exports-s3.visibility'));
    }

    public function test_cloud_disks_expose_s3_compatible_env_placeholders(): void
    {
        $region = env('R2_REGION', env('AWS_DEFAULT_REGION', 'us-east-1'));
        $endpoint = env('R2_ENDPOINT', env('AWS_ENDPOINT'));
        $pathStyle = env('R2_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false));
        $key = env('R2_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID'));
        $secret = env('R2_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY'));

        $expected = [
            'media-s3' => [
                'bucket' => env('R2_MEDIA_BUCKET', env('AWS_MEDIA_BUCKET', env('AWS_BUCKET'))),
                'url' => env('R2_MEDIA_URL', env('AWS_MEDIA_URL', env('AWS_URL'))),
                'visibility' => 'public',
            ],
            'private-s3' => [
                'bucket' => env('R2_PRIVATE_BUCKET', env('AWS_PRIVATE_BUCKET', env('AWS_BUCKET'))),
                'visibility' => 'private',
            ],
            'exports-s3' => [
                'bucket' => env('R2_EXPORTS_BUCKET', env('AWS_EXPORTS_BUCKET', env('AWS_BUCKET'))),
                'visibility' => 'private',
            ],
        ];

        foreach ($expected as $disk => $values) {
            $diskConfig = config('filesystems.disks.'.$disk);

            $this->assertIsArray($diskConfig, $disk);

            foreach ([
                'driver',
                'key',
                'secret',
                'region',
                'endpoint',
                'bucket',
                'visibility',
                'use_path_style_endpoint',
                'throw',
                'report',
            ] as $requiredKey) {
                $this->assertArrayHasKey($requiredKey, $diskConfig, $disk.'.'.$requiredKey);
            }

            $this->assertSame('s3', $diskConfig['driver'], $disk);
            $this->assertSame($key, $diskConfig['key'], $disk.'.key');
            $this->assertSame($secret, $diskConfig['secret'], $disk.'.secret');
            $this->assertSame($region, $diskConfig['region'], $disk.'.region');
            $this->assertSame($endpoint, $diskConfig['endpoint'], $disk.'.endpoint');
            $this->assertSame($pathStyle, $diskConfig['use_path_style_endpoint'], $disk.'.use_path_style_endpoint');
            $this->assertSame($values['bucket'], $diskConfig['bucket'], $disk.'.bucket');
            $this->assertSame($values['visibility'], $diskConfig['visibility'], $disk.'.visibility');
            $this->assertTrue($diskConfig['throw'], $disk.'.throw');
            $this->assertFalse($diskConfig['report'], $disk.'.report');

            if (! array_key_exists('url', $values)) {
                $this->assertArrayNotHasKey('url', $diskConfig, $disk.'.url harus kosong untuk disk privat.');
            } else {
                $this->assertArrayHasKey('url', $diskConfig, $disk.'.url');
                $this->assertSame($values['url'], $diskConfig['url'], $disk.'.url');
            }
        }
    }

    public function test_r2_env_placeholders_populate_cloud_disks(): void
    {
        $backup = $this->pushEnv([
            'R2_ACCESS_KEY_ID' => 'r2-test-key',
            'R2_SECRET_ACCESS_KEY' => 'r2-test-secret',
            'R2_REGION' => 'auto',
            'R2_ENDPOINT' => 'https://r2.example.test',
            'R2_USE_PATH_STYLE_ENDPOINT' => 'true',
            'R2_MEDIA_BUCKET' => 'minepos-media',
            'R2_PRIVATE_BUCKET' => 'minepos-private',
            'R2_EXPORTS_BUCKET' => 'minepos-exports',
            'R2_MEDIA_URL' => 'https://cdn.example.test',
        ]);

        try {
            $config = require base_path('config/filesystems.php');

            $this->assertSame('r2-test-key', $config['disks']['media-s3']['key']);
            $this->assertSame('r2-test-secret', $config['disks']['private-s3']['secret']);
            $this->assertSame('auto', $config['disks']['exports-s3']['region']);
            $this->assertSame('https://r2.example.test', $config['disks']['media-s3']['endpoint']);
            $this->assertTrue($config['disks']['media-s3']['use_path_style_endpoint']);
            $this->assertSame('minepos-media', $config['disks']['media-s3']['bucket']);
            $this->assertSame('minepos-private', $config['disks']['private-s3']['bucket']);
            $this->assertSame('minepos-exports', $config['disks']['exports-s3']['bucket']);
            $this->assertSame('https://cdn.example.test', $config['disks']['media-s3']['url']);
            $this->assertArrayNotHasKey('url', $config['disks']['private-s3']);
            $this->assertArrayNotHasKey('url', $config['disks']['exports-s3']);
            $this->assertTrue($config['disks']['media-s3']['throw']);
        } finally {
            $this->popEnv($backup);
        }
    }

    public function test_private_and_exports_signed_urls_honor_the_configured_ttl(): void
    {
        config(['profiles.active' => 'vercel']);

        Storage::fake('private-s3');
        Storage::fake('exports-s3');

        $privateTtl = config('filesystems.signed_url_ttl.private');
        $exportsTtl = config('filesystems.signed_url_ttl.exports');

        $this->assertIsInt($privateTtl);
        $this->assertIsInt($exportsTtl);
        $this->assertGreaterThanOrEqual(5, $privateTtl);
        $this->assertLessThanOrEqual(15, $privateTtl);
        $this->assertGreaterThanOrEqual(5, $exportsTtl);
        $this->assertLessThanOrEqual(15, $exportsTtl);
        $this->assertGreaterThanOrEqual(5, StorageUrl::DEFAULT_TTL_MINUTES);
        $this->assertLessThanOrEqual(15, StorageUrl::DEFAULT_TTL_MINUTES);

        $this->assertTemporaryUrlTtl(
            fn (): ?string => StorageUrl::temporary('qris-proofs/bukti.png', $privateTtl),
            $privateTtl,
            'qris-proofs/bukti.png',
            'private',
        );

        $this->assertTemporaryUrlTtl(
            fn (): ?string => StorageUrl::temporary('reports/laporan.xlsx', $exportsTtl, 'exports'),
            $exportsTtl,
            'reports/laporan.xlsx',
            'exports',
        );
    }

    public function test_local_private_and_exports_signed_urls_honor_the_configured_ttl(): void
    {
        config(['profiles.active' => 'vps']);

        Storage::fake('exports');

        $privateTtl = config('filesystems.signed_url_ttl.private');
        $exportsTtl = config('filesystems.signed_url_ttl.exports');

        $this->assertIsInt($privateTtl);
        $this->assertIsInt($exportsTtl);

        $this->assertTemporaryUrlTtl(
            fn (): ?string => StorageUrl::temporary('qris-proofs/bukti.png', $privateTtl),
            $privateTtl,
            'qris-proofs/bukti.png',
            'private',
            signed: true,
        );

        $this->assertTemporaryUrlTtl(
            fn (): ?string => StorageUrl::temporary('reports/laporan.xlsx', $exportsTtl, 'exports'),
            $exportsTtl,
            'reports/laporan.xlsx',
            'exports',
        );
    }

    public function test_no_chart_or_data_mining_disk_is_configured(): void
    {
        $forbidden = 'data'.'mining';

        $disks = (array) config('filesystems.disks');

        foreach (array_keys($disks) as $disk) {
            $this->assertStringNotContainsString($forbidden, (string) $disk, 'Disk chart tidak boleh ada.');
        }

        foreach (['vps', 'vercel', 'android'] as $profile) {
            $mapping = (array) config('filesystems.logical_disks.'.$profile);

            $this->assertArrayNotHasKey($forbidden, $mapping, $profile);

            foreach ($mapping as $physicalDisk) {
                $this->assertStringNotContainsString($forbidden, (string) $physicalDisk, $profile);
            }
        }

        $contents = (string) file_get_contents(config_path('filesystems.php'));

        $this->assertStringNotContainsString($forbidden, strtolower($contents));
    }

    public function test_config_documents_cors_lifecycle_and_credential_policy(): void
    {
        $contents = (string) file_get_contents(config_path('filesystems.php'));

        $this->assertStringContainsStringIgnoringCase('CORS', $contents);
        $this->assertStringContainsStringIgnoringCase('lifecycle', $contents);
        $this->assertStringContainsString('FILESYSTEM_S3_THROW', $contents);
        $this->assertStringContainsString('signed_url_ttl', $contents);

        // Key/secret cloud hanya boleh berasal dari env(), bukan literal.
        $assignments = preg_match_all("/'(?:key|secret)'\s*=>/", $contents);
        $envAssignments = preg_match_all("/'(?:key|secret)'\s*=>\s*env\(/", $contents);

        $this->assertGreaterThan(0, $assignments);
        $this->assertSame($assignments, $envAssignments);
    }

    public function test_cloud_disks_are_fakeable_without_the_optional_aws_adapter(): void
    {
        foreach (self::CLOUD_DISKS as $disk) {
            Storage::fake($disk);

            Storage::disk($disk)->put('probe.txt', 'ok');
            Storage::disk($disk)->assertExists('probe.txt');
        }
    }

    public function test_aws_s3_adapter_installation_is_still_deferred_to_p4_08(): void
    {
        $adapter = 'League\\Flysystem\\AwsS3V3\\AwsS3V3Adapter';

        // P4-02 gate: only meaningful while the optional AWS adapter is absent.
        // issue: P4-08; expires: 2027-03-31.
        if (class_exists($adapter)) {
            $this->markTestSkipped('league/flysystem-aws-s3-v3 is installed (AwsS3V3Adapter exists); remove that optional package to run the P4-02 adapter-absent gate.');
        }

        $this->assertFalse(class_exists($adapter), 'Adapter S3 belum boleh diwajibkan sebelum P4-08.');
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, array{exists: bool, value: string|false, env_exists: bool, env: mixed, server_exists: bool, server: mixed}>
     */
    private function pushEnv(array $values): array
    {
        $backup = [];

        foreach ($values as $key => $value) {
            $backup[$key] = [
                'exists' => getenv($key) !== false,
                'value' => getenv($key),
                'env_exists' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
            ];

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }

        return $backup;
    }

    /**
     * @param  array<string, array{exists: bool, value: string|false, env_exists: bool, env: mixed, server_exists: bool, server: mixed}>  $backup
     */
    private function popEnv(array $backup): void
    {
        foreach ($backup as $key => $state) {
            if ($state['env_exists']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($state['server_exists']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($state['exists']) {
                putenv($key.'='.$state['value']);
            } else {
                putenv($key);
            }
        }
    }

    private function assertTemporaryUrlTtl(
        callable $makeUrl,
        int $ttl,
        string $path,
        string $logical,
        bool $signed = false,
    ): void {
        $before = now()->addMinutes($ttl)->getTimestamp();
        $url = $makeUrl();
        $after = now()->addMinutes($ttl)->getTimestamp();

        $this->assertNotNull($url, $logical);
        $this->assertStringContainsString($path, $url, $logical);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        // Storage::fake() memakai `expiration`; route bertanda tangan lokal
        // memakai `expires`.
        $expires = $query['expiration'] ?? $query['expires'] ?? null;

        $this->assertNotNull($expires, $logical);
        $this->assertGreaterThanOrEqual($before, (int) $expires, $logical);
        $this->assertLessThanOrEqual($after, (int) $expires, $logical);

        if ($signed) {
            $this->assertArrayHasKey('signature', $query, $logical);
        }
    }
}
