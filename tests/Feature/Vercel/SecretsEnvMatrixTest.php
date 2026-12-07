<?php

namespace Tests\Feature\Vercel;

use PHPUnit\Framework\TestCase;

/**
 * Kontrak P9-03 untuk matriks environment dan secret.
 *
 * Test ini statis: hanya membaca `.env.example`, `.env.vercel.example`, dan
 * `docs/security/secrets.md`. Tidak ada deploy, koneksi Turso/R2, atau klaim
 * bahwa rotasi secret pernah dijalankan.
 */
class SecretsEnvMatrixTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    private const ENV_EXAMPLE = '.env.example';

    private const VERCEL_EXAMPLE = '.env.vercel.example';

    private const SECRETS_DOC = 'docs/security/secrets.md';

    /**
     * @var list<string>
     */
    private const ENV_EXAMPLE_KEYS = [
        'APP_NAME',
        'APP_ENV',
        'APP_DEBUG',
        'APP_PROFILE',
        'APP_KEY',
        'APP_URL',
        'APP_TIMEZONE',
        'APP_DISPLAY_TIMEZONE',
        'DB_CONNECTION',
        'DB_DATABASE',
        'DB_FOREIGN_KEYS',
        'SESSION_DRIVER',
        'SESSION_LIFETIME',
        'SESSION_ENCRYPT',
        'SESSION_SECURE_COOKIE',
        'SESSION_HTTP_ONLY',
        'SESSION_SAME_SITE',
        'CACHE_STORE',
        'RATE_LIMIT_STORE',
        'RATE_LIMIT_TABLE',
        'QUEUE_CONNECTION',
        'DB_QUEUE_RETRY_AFTER',
        'FILESYSTEM_DISK',
        'EXPORT_DISK',
        'STORAGE_PRIVATE_SIGNED_URL_TTL',
        'STORAGE_EXPORTS_SIGNED_URL_TTL',
        'DATAMINING_URL',
        'DATAMINING_API_KEY',
        'DATAMINING_QUEUE',
        'CRON_SECRET',
        'LOG_CHANNEL',
        'LOG_LEVEL',
        'MAIL_MAILER',
        'MAIL_FROM_ADDRESS',
        'MAIL_FROM_NAME',
        'POS_TERMINAL_CODE',
        'TRUSTED_PROXIES',
        'FEATURE_CUSTOMER_WEB',
        'FEATURE_CUSTOMER_API',
        'FEATURE_QRIS_PROOF',
        'FEATURE_RECEIPT_WHATSAPP',
        'FEATURE_DATAMINING',
        'FEATURE_EXPORTS',
    ];

    /**
     * @var list<string>
     */
    private const SECRET_KEYS = [
        'APP_KEY',
        'APP_PREVIOUS_KEYS',
        'TURSO_AUTH_TOKEN',
        'R2_SECRET_ACCESS_KEY',
        'DATAMINING_API_KEY',
        'CRON_SECRET',
        'MAIL_PASSWORD',
        'AWS_SECRET_ACCESS_KEY',
    ];

    /**
     * @var list<string>
     */
    private const FORBIDDEN_DATABASE_TERMS = [
        'mysql',
        'mariadb',
        'pgsql',
        'postgres',
        'postgresql',
        'sqlsrv',
        'tidb',
    ];

    public function test_env_example_lists_the_vps_matrix_keys_exactly_once(): void
    {
        $env = $this->loadEnv(self::ENV_EXAMPLE);

        $missing = array_values(array_diff(self::ENV_EXAMPLE_KEYS, array_keys($env)));

        $this->assertSame([], $missing, 'Missing .env.example keys: '.implode(', ', $missing));
        $this->assertSame(array_keys($env), array_values(array_unique(array_keys($env))));
    }

    public function test_env_example_uses_the_vps_profile_and_secure_session_defaults(): void
    {
        $env = $this->loadEnv(self::ENV_EXAMPLE);

        $this->assertSame('local', $env['APP_ENV']);
        $this->assertSame('vps', $env['APP_PROFILE']);
        $this->assertSame('false', $env['APP_DEBUG']);
        $this->assertSame('', $env['APP_KEY']);
        $this->assertSame('sqlite', $env['DB_CONNECTION']);
        $this->assertSame('database', $env['SESSION_DRIVER']);
        $this->assertSame('30', $env['SESSION_LIFETIME']);
        $this->assertSame('true', $env['SESSION_ENCRYPT']);
        $this->assertSame('true', $env['SESSION_SECURE_COOKIE']);
        $this->assertSame('true', $env['SESSION_HTTP_ONLY']);
        $this->assertSame('lax', $env['SESSION_SAME_SITE']);
        $this->assertSame('UTC', $env['APP_TIMEZONE']);
        $this->assertSame('Asia/Jakarta', $env['APP_DISPLAY_TIMEZONE']);
    }

    public function test_both_templates_enforce_secure_and_encrypted_cookies(): void
    {
        foreach ([self::ENV_EXAMPLE, self::VERCEL_EXAMPLE] as $template) {
            $env = $this->loadEnv($template);

            $this->assertSame('true', $env['SESSION_ENCRYPT'], "{$template}: SESSION_ENCRYPT harus true.");
            $this->assertSame('true', $env['SESSION_SECURE_COOKIE'], "{$template}: SESSION_SECURE_COOKIE harus true.");
            $this->assertSame('true', $env['SESSION_HTTP_ONLY'], "{$template}: SESSION_HTTP_ONLY harus true.");
            $this->assertSame('lax', $env['SESSION_SAME_SITE'], "{$template}: SESSION_SAME_SITE harus lax.");
        }

        $vercel = $this->loadEnv(self::VERCEL_EXAMPLE);
        $this->assertSame('cookie', $vercel['SESSION_DRIVER']);
        $this->assertSame('30', $vercel['SESSION_LIFETIME']);
    }

    public function test_templates_cover_cron_turso_r2_mail_and_trusted_proxies(): void
    {
        $local = $this->contents(self::ENV_EXAMPLE);
        $vercel = $this->contents(self::VERCEL_EXAMPLE);

        foreach ([$local, $vercel] as $contents) {
            foreach ([
                'CRON_SECRET',
                'TRUSTED_PROXIES',
                'TURSO_DATABASE_URL',
                'TURSO_AUTH_TOKEN',
                'R2_ACCESS_KEY_ID',
                'R2_SECRET_ACCESS_KEY',
                'R2_MEDIA_BUCKET',
                'R2_PRIVATE_BUCKET',
                'R2_EXPORTS_BUCKET',
                'MAIL_MAILER',
                'MAIL_USERNAME',
                'MAIL_PASSWORD',
            ] as $needle) {
                $this->assertStringContainsString($needle, $contents, "Template harus menyebut [{$needle}].");
            }
        }

        $this->assertStringContainsString('jangan memakai wildcard', $local);
        $this->assertStringContainsString('jangan memakai wildcard', $vercel);

        $env = $this->loadEnv(self::ENV_EXAMPLE);
        $this->assertSame('database', $env['RATE_LIMIT_STORE']);
        $this->assertSame('cache', $env['RATE_LIMIT_TABLE']);
        $this->assertSame('exports', $env['EXPORT_DISK']);
        $this->assertSame('15', $env['STORAGE_PRIVATE_SIGNED_URL_TTL']);
        $this->assertSame('15', $env['STORAGE_EXPORTS_SIGNED_URL_TTL']);
    }

    public function test_templates_have_no_real_secrets_or_private_keys(): void
    {
        foreach ([self::ENV_EXAMPLE, self::VERCEL_EXAMPLE] as $template) {
            $env = $this->loadEnv($template);
            $contents = $this->contents($template);

            foreach (self::SECRET_KEYS as $key) {
                if (! array_key_exists($key, $env)) {
                    continue;
                }

                $this->assertTrue(
                    $this->isPlaceholder($env[$key]),
                    "{$template}: {$key} harus kosong atau placeholder <...>, bukan nilai asli.",
                );
            }

            $this->assertNoCredentialShape($contents, $template);
        }

        $this->assertSame('', $this->loadEnv(self::ENV_EXAMPLE)['APP_KEY']);
        $this->assertSame('<base64-app-key>', $this->loadEnv(self::VERCEL_EXAMPLE)['APP_KEY']);
    }

    public function test_templates_do_not_enable_forbidden_database_drivers(): void
    {
        foreach ([self::ENV_EXAMPLE, self::VERCEL_EXAMPLE] as $template) {
            $contents = $this->contents($template);

            foreach (self::FORBIDDEN_DATABASE_TERMS as $term) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\b'.preg_quote($term, '/').'\b/i',
                    $contents,
                    "{$template} tidak boleh menyebut driver database lama [{$term}].",
                );
            }

            $env = $this->loadEnv($template);
            $this->assertContains($env['DB_CONNECTION'], ['sqlite', 'libsql'], "{$template}: DB_CONNECTION tidak valid.");

            foreach (['DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'DB_CHARSET', 'DB_COLLATION'] as $key) {
                $this->assertArrayNotHasKey($key, $env, "{$template} tidak boleh mendefinisikan [{$key}].");
            }
        }
    }

    public function test_no_vite_prefixed_value_is_a_secret(): void
    {
        $allowedPublicViteKeys = ['VITE_APP_NAME'];

        foreach ([self::ENV_EXAMPLE, self::VERCEL_EXAMPLE] as $template) {
            $env = $this->loadEnv($template);
            $viteKeys = array_values(array_filter(
                array_keys($env),
                static fn (string $key): bool => str_starts_with($key, 'VITE_'),
            ));

            $this->assertSame(
                [],
                array_values(array_diff($viteKeys, $allowedPublicViteKeys)),
                "{$template}: hanya VITE_APP_NAME yang diizinkan.",
            );

            foreach ($viteKeys as $key) {
                $this->assertDoesNotMatchRegularExpression(
                    '/SECRET|TOKEN|PASSWORD|PASSWD|API_KEY|ACCESS_KEY|PRIVATE|APP_KEY|CREDENTIAL/i',
                    $key,
                    "{$template}: [{$key}] tidak boleh memakai prefix VITE_.",
                );
                $this->assertArrayNotHasKey($key, array_flip(self::SECRET_KEYS));
            }
        }
    }

    public function test_secrets_document_covers_inventory_rotation_and_non_claims(): void
    {
        $document = $this->contents(self::SECRETS_DOC);

        foreach ([
            'APP_KEY',
            'APP_PREVIOUS_KEYS',
            'TURSO_AUTH_TOKEN',
            'R2_ACCESS_KEY_ID',
            'R2_SECRET_ACCESS_KEY',
            'CRON_SECRET',
            'DATAMINING_API_KEY',
            'MAIL_PASSWORD',
            'TRUSTED_PROXIES',
            'SESSION_SECURE_COOKIE',
            'SESSION_ENCRYPT',
            'VITE_',
        ] as $needle) {
            $this->assertStringContainsString($needle, $document, "Dokumen secret harus menyebut [{$needle}].");
        }

        foreach ([
            'Owner',
            '90 hari',
            'Hanya insiden',
            'Least privilege',
            'Revocation',
            'Tidak ada rotasi secret live',
        ] as $needle) {
            $this->assertStringContainsString($needle, $document, "Dokumen secret harus memuat [{$needle}].");
        }

        $this->assertNoCredentialShape($document, self::SECRETS_DOC);
    }

    /**
     * @return array<string, string>
     */
    private function loadEnv(string $template): array
    {
        $contents = $this->contents($template);
        $values = [];
        $lines = preg_split('/\R/', $contents);

        $this->assertIsArray($lines);

        foreach ($lines as $index => $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/^[A-Z][A-Z0-9_]*=.*$/',
                $line,
                "{$template}: baris env tidak valid pada baris ".($index + 1).'.',
            );

            [$key, $value] = explode('=', $line, 2);

            $this->assertArrayNotHasKey(
                $key,
                $values,
                "{$template}: key duplikat [{$key}] pada baris ".($index + 1).'.',
            );

            $values[$key] = $this->stripQuotes(trim($value));
        }

        return $values;
    }

    private function contents(string $path): string
    {
        $fullPath = self::ROOT.DIRECTORY_SEPARATOR.$path;

        $this->assertFileExists($fullPath);

        $contents = file_get_contents($fullPath);

        $this->assertIsString($contents);

        return $contents;
    }

    private function isPlaceholder(string $value): bool
    {
        return $value === ''
            || strcasecmp($value, 'null') === 0
            || preg_match('/^<[^<>\s]+>$/', $value) === 1;
    }

    private function assertNoCredentialShape(string $contents, string $source): void
    {
        foreach ([
            '/\bAKIA[0-9A-Z]{16}\b/',
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/',
            '/\b(?:ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{20,}\b/',
            '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
            '/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/',
            '/^APP_KEY=base64:[A-Za-z0-9+\/=]{20,}$/m',
        ] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $contents, "{$source} mengandung bentuk kredensial asli.");
        }
    }

    private function stripQuotes(string $value): string
    {
        if (strlen($value) < 2) {
            return $value;
        }

        $first = $value[0];
        $last = $value[strlen($value) - 1];

        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            return substr($value, 1, -1);
        }

        return $value;
    }
}
