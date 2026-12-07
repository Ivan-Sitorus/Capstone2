<?php

namespace Tests\Feature\Vercel;

use PHPUnit\Framework\TestCase;

/**
 * Static contract for the P6-09 Vercel environment template.
 *
 * The test reads `.env.vercel.example` as text. It does not deploy to Vercel,
 * contact Turso/R2, or claim a live environment PASS. It guards the key list,
 * the profile values (libSQL, cookie session, array cache, database queue and
 * rate limits, S3/R2 storage), and the absence of committed secrets or legacy
 * database/cache/storage drivers.
 */
class VercelEnvTemplateTest extends TestCase
{
    private const TEMPLATE = '.env.vercel.example';

    /**
     * Appendix A keys that apply to the `vercel` profile.
     *
     * @var list<string>
     */
    private const REQUIRED_KEYS = [
        'APP_NAME',
        'APP_ENV',
        'APP_DEBUG',
        'APP_PROFILE',
        'APP_KEY',
        'APP_URL',
        'APP_TIMEZONE',
        'APP_DISPLAY_TIMEZONE',
        'DB_CONNECTION',
        'DB_FOREIGN_KEYS',
        'TURSO_DATABASE_URL',
        'TURSO_AUTH_TOKEN',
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
        'DB_QUEUE_CONNECTION',
        'DB_QUEUE_RETRY_AFTER',
        'FILESYSTEM_DISK',
        'EXPORT_DISK',
        'STORAGE_PRIVATE_SIGNED_URL_TTL',
        'STORAGE_EXPORTS_SIGNED_URL_TTL',
        'R2_ACCESS_KEY_ID',
        'R2_SECRET_ACCESS_KEY',
        'R2_REGION',
        'R2_ENDPOINT',
        'R2_USE_PATH_STYLE_ENDPOINT',
        'R2_MEDIA_BUCKET',
        'R2_PRIVATE_BUCKET',
        'R2_EXPORTS_BUCKET',
        'R2_MEDIA_URL',
        'R2_BUCKET',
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
     * Keys whose values must never be a real credential in the repository.
     *
     * @var list<string>
     */
    private const SECRET_KEYS = [
        'APP_KEY',
        'TURSO_AUTH_TOKEN',
        'R2_ACCESS_KEY_ID',
        'R2_SECRET_ACCESS_KEY',
        'DATAMINING_API_KEY',
        'CRON_SECRET',
    ];

    private string $contents;

    /**
     * @var array<string, string>
     */
    private array $env;

    protected function setUp(): void
    {
        parent::setUp();

        $path = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.self::TEMPLATE;
        $this->assertFileExists($path);

        $this->contents = (string) file_get_contents($path);
        $this->env = $this->parseEnv($this->contents);
    }

    public function test_template_lists_every_appendix_a_key_exactly_once(): void
    {
        $missing = array_values(array_diff(self::REQUIRED_KEYS, array_keys($this->env)));

        $this->assertSame([], $missing, 'Missing Appendix A keys: '.implode(', ', $missing));

        // parseEnv() already asserts duplicates, but keep the failure explicit.
        $activeKeys = array_keys($this->env);
        $this->assertSame($activeKeys, array_values(array_unique($activeKeys)));
    }

    public function test_template_targets_the_vercel_libsql_profile(): void
    {
        $this->assertSame('vercel', $this->env['APP_PROFILE']);
        $this->assertSame('production', $this->env['APP_ENV']);
        $this->assertSame('false', $this->env['APP_DEBUG']);
        $this->assertSame('libsql', $this->env['DB_CONNECTION']);
        $this->assertSame('true', $this->env['DB_FOREIGN_KEYS']);
        $this->assertStringStartsWith('libsql://', $this->env['TURSO_DATABASE_URL']);
        $this->assertStringContainsString('<database>', $this->env['TURSO_DATABASE_URL']);
        $this->assertMatchesRegularExpression('/^<[^<>\s]+>$/', $this->env['TURSO_AUTH_TOKEN']);
        $this->assertSame('WEB', $this->env['POS_TERMINAL_CODE']);
        $this->assertSame('UTC', $this->env['APP_TIMEZONE']);
        $this->assertSame('Asia/Jakarta', $this->env['APP_DISPLAY_TIMEZONE']);
    }

    public function test_session_is_cookie_encrypted_and_secure(): void
    {
        $this->assertSame('cookie', $this->env['SESSION_DRIVER']);
        $this->assertSame('30', $this->env['SESSION_LIFETIME']);
        $this->assertSame('true', $this->env['SESSION_ENCRYPT']);
        $this->assertSame('true', $this->env['SESSION_SECURE_COOKIE']);
        $this->assertSame('true', $this->env['SESSION_HTTP_ONLY']);
        $this->assertSame('lax', $this->env['SESSION_SAME_SITE']);

        // The cookie driver must not open a session database connection.
        $this->assertArrayNotHasKey('SESSION_CONNECTION', $this->env);
        $this->assertArrayNotHasKey('SESSION_TABLE', $this->env);
    }

    public function test_cache_is_array_while_rate_limits_stay_in_the_database(): void
    {
        $this->assertSame('array', $this->env['CACHE_STORE']);
        $this->assertSame('database', $this->env['RATE_LIMIT_STORE']);
        $this->assertSame('rate_limits', $this->env['RATE_LIMIT_TABLE']);
        $this->assertNotSame('array', $this->env['RATE_LIMIT_STORE']);
    }

    public function test_queue_is_database_on_the_libsql_connection(): void
    {
        $this->assertSame('database', $this->env['QUEUE_CONNECTION']);
        $this->assertSame('libsql', $this->env['DB_QUEUE_CONNECTION']);
        $this->assertSame('1900', $this->env['DB_QUEUE_RETRY_AFTER']);
        $this->assertSame('datamining', $this->env['DATAMINING_QUEUE']);
    }

    public function test_storage_uses_s3_and_three_r2_buckets(): void
    {
        $this->assertSame('s3', $this->env['FILESYSTEM_DISK']);
        $this->assertSame('s3', $this->env['EXPORT_DISK']);
        $this->assertSame('15', $this->env['STORAGE_PRIVATE_SIGNED_URL_TTL']);
        $this->assertSame('15', $this->env['STORAGE_EXPORTS_SIGNED_URL_TTL']);
        $this->assertSame('true', $this->env['R2_USE_PATH_STYLE_ENDPOINT']);
        $this->assertSame('auto', $this->env['R2_REGION']);

        $buckets = [
            'R2_MEDIA_BUCKET' => $this->env['R2_MEDIA_BUCKET'],
            'R2_PRIVATE_BUCKET' => $this->env['R2_PRIVATE_BUCKET'],
            'R2_EXPORTS_BUCKET' => $this->env['R2_EXPORTS_BUCKET'],
        ];

        foreach ($buckets as $key => $value) {
            $this->assertMatchesRegularExpression('/^<[^<>\s]+>$/', $value, "{$key} must be a placeholder bucket name.");
        }

        $this->assertCount(3, array_unique($buckets), 'media, private, and exports must use separate buckets.');
        $this->assertSame($this->env['R2_EXPORTS_BUCKET'], $this->env['R2_BUCKET']);
        $this->assertStringStartsWith('https://', $this->env['R2_ENDPOINT']);
        $this->assertStringContainsString('<account-id>', $this->env['R2_ENDPOINT']);
        $this->assertStringStartsWith('https://', $this->env['R2_MEDIA_URL']);
        $this->assertStringContainsString('<media-cdn-domain>', $this->env['R2_MEDIA_URL']);
    }

    public function test_template_has_no_legacy_database_cache_queue_or_storage_drivers(): void
    {
        $forbiddenTerms = [
            'mysql',
            'mariadb',
            'pgsql',
            'postgres',
            'postgresql',
            'sqlsrv',
            'tidb',
            'blob',
        ];

        foreach ($forbiddenTerms as $term) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b'.preg_quote($term, '/').'\b/i',
                $this->contents,
                "Template must not mention legacy term [{$term}].",
            );
        }

        $this->assertNotSame('database', $this->env['SESSION_DRIVER']);
        $this->assertNotSame('database', $this->env['CACHE_STORE']);
        $this->assertNotSame('local', $this->env['FILESYSTEM_DISK']);
        $this->assertNotSame('local', $this->env['EXPORT_DISK']);
        $this->assertNotSame('sync', $this->env['QUEUE_CONNECTION']);

        foreach ([
            'DB_HOST',
            'DB_PORT',
            'DB_DATABASE',
            'DB_USERNAME',
            'DB_PASSWORD',
            'DB_CHARSET',
            'DB_COLLATION',
            'DB_MYSQL_TIMEZONE',
            'MYSQL_ATTR_SSL_CA',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $this->env, "Vercel template must not define [{$key}].");
        }

        $this->assertDoesNotMatchRegularExpression('/^SESSION_DRIVER=database$/mi', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/^CACHE_STORE=database$/mi', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/^QUEUE_CONNECTION=sync$/mi', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/^FILESYSTEM_DISK=local$/mi', $this->contents);
    }

    public function test_secret_keys_are_placeholders_and_not_real_credentials(): void
    {
        foreach (self::SECRET_KEYS as $key) {
            $value = $this->env[$key];

            $this->assertMatchesRegularExpression(
                '/^<[^<>\s]+>$/',
                $value,
                "{$key} must be a `<...>` placeholder, not a committed value.",
            );
        }

        $this->assertMatchesRegularExpression('/^https:\/\/<project>\.vercel\.app$/', $this->env['APP_URL']);

        // Common credential shapes that must never appear in the template.
        $this->assertDoesNotMatchRegularExpression('/\bAKIA[0-9A-Z]{16}\b/', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/\b(?:ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{20,}\b/', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/', $this->contents);
        $this->assertDoesNotMatchRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]{20,}$/m', $this->contents);
    }

    public function test_mining_binding_mail_log_and_feature_flags_are_documented(): void
    {
        $this->assertSame('', $this->env['DATAMINING_URL'], 'The mining URL is injected by the service binding.');
        $this->assertMatchesRegularExpression('/^<[^<>\s]+>$/', $this->env['DATAMINING_API_KEY']);
        $this->assertStringContainsString('binding', $this->contents);
        $this->assertStringContainsString('tidak mewarisi binding', $this->contents);

        $this->assertSame('stderr', $this->env['LOG_CHANNEL']);
        $this->assertSame('warning', $this->env['LOG_LEVEL']);
        $this->assertSame('log', $this->env['MAIL_MAILER']);
        $this->assertStringContainsString('<domain>', $this->env['MAIL_FROM_ADDRESS']);

        foreach (['FEATURE_CUSTOMER_WEB', 'FEATURE_CUSTOMER_API', 'FEATURE_QRIS_PROOF', 'FEATURE_RECEIPT_WHATSAPP', 'FEATURE_DATAMINING', 'FEATURE_EXPORTS'] as $key) {
            $this->assertSame('true', $this->env[$key], "{$key} must keep the server kill-switch default.");
        }
    }

    public function test_comments_cover_secret_rotation_and_pro_hobby_limits(): void
    {
        foreach ([
            'Rotasi secret',
            'APP_KEY',
            'Pro (default)',
            'dua daemon',
            'Hobby (pilot)',
            'satu daemon 1 GiB',
            'Supervisor',
            '420 GB-hours',
            'Active CPU-hours/bulan',
            '9 hari',
            'sekali per hari',
            '[PERLU VERIFIKASI: DevOps, G6]',
        ] as $needle) {
            $this->assertStringContainsString($needle, $this->contents, "Template comment [{$needle}] is missing.");
        }
    }

    /**
     * Parse dotenv-style active assignments. Comments and blank lines are
     * ignored; duplicates and malformed active lines fail the test.
     *
     * @return array<string, string>
     */
    private function parseEnv(string $contents): array
    {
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
                'Malformed active env line at line '.($index + 1).'.',
            );

            [$key, $value] = explode('=', $line, 2);

            $this->assertArrayNotHasKey($key, $values, "Duplicate env key [{$key}] at line ".($index + 1).'.');

            $values[$key] = $this->stripQuotes(trim($value));
        }

        return $values;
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
