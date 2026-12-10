<?php

namespace Tests\Feature\Vercel;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Kontrak boot container Vercel: APP_URL wajib ada dan wajib https sebelum
 * aplikasi sempat menghasilkan URL https://localhost.
 *
 * Script dijalankan dengan TURSO_DATABASE_URL dummy agar cabang libsql dipakai
 * (migrasi boot dilewati). Test jalur sukses memakai executable `frankenphp`
 * palsu di PATH supaya proses exec terakhir tidak menyentuh runtime asli.
 */
final class EntrypointAppUrlTest extends TestCase
{
    private string $repo;

    private string $script;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = dirname(__DIR__, 3);
        $this->script = $this->repo.DIRECTORY_SEPARATOR.'docker'.DIRECTORY_SEPARATOR.'vercel-entrypoint.sh';

        $this->assertFileExists($this->script);
    }

    public function test_entrypoint_requires_app_url(): void
    {
        $process = $this->runEntrypoint(['APP_URL' => false]);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(1, $process->getExitCode(), $output);
        $this->assertStringContainsString('APP_URL is required', $process->getErrorOutput());
    }

    public function test_entrypoint_rejects_non_https_app_url(): void
    {
        $process = $this->runEntrypoint(['APP_URL' => 'http://localhost:8000']);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(1, $process->getExitCode(), $output);
        $this->assertStringContainsString('APP_URL must use https://', $process->getErrorOutput());
        $this->assertStringContainsString('ALLOW_INSECURE_APP_URL=true', $process->getErrorOutput());
    }

    public function test_entrypoint_allows_http_app_url_only_with_local_override(): void
    {
        $process = $this->runEntrypoint([
            'APP_URL' => 'http://localhost:8000',
            'ALLOW_INSECURE_APP_URL' => 'true',
        ], fakeFrankenphp: true);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('WARNING: APP_URL', $process->getErrorOutput());
        $this->assertStringContainsString('fake-frankenphp', $process->getOutput());
    }

    public function test_entrypoint_accepts_https_app_url(): void
    {
        $process = $this->runEntrypoint([
            'APP_URL' => 'https://minepos.example.test',
        ], fakeFrankenphp: true);

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $output);
        $this->assertStringNotContainsString('WARNING: APP_URL', $process->getErrorOutput());
        $this->assertStringContainsString('fake-frankenphp', $process->getOutput());
    }

    /**
     * @param  array<string, string|false>  $environment
     */
    private function runEntrypoint(array $environment, bool $fakeFrankenphp = false): Process
    {
        $base = [
            'APP_KEY' => 'base64:'.str_repeat('A', 32),
            'APP_URL' => false,
            'ALLOW_INSECURE_APP_URL' => false,
            'TURSO_DATABASE_URL' => 'libsql://entrypoint-test.invalid',
            'DB_CONNECTION' => 'libsql',
            'RUN_MIGRATIONS' => 'false',
            'PATH' => (string) getenv('PATH'),
        ];

        $binDirectory = null;

        if ($fakeFrankenphp) {
            $binDirectory = $this->fakeFrankenphp();
            $base['PATH'] = $binDirectory.PATH_SEPARATOR.$base['PATH'];
        }

        try {
            $process = new Process(
                ['bash', $this->script],
                $this->repo,
                array_merge($base, $environment),
                null,
                30,
            );

            $process->run();

            return $process;
        } finally {
            if ($binDirectory !== null) {
                $this->removeDirectory($binDirectory);
            }
        }
    }

    private function fakeFrankenphp(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-entrypoint-'.bin2hex(random_bytes(8));

        $this->assertTrue(mkdir($directory, 0777, true) || is_dir($directory));

        $path = $directory.DIRECTORY_SEPARATOR.'frankenphp';

        $this->assertNotFalse(file_put_contents($path, "#!/bin/sh\necho fake-frankenphp-ok\n"));
        @chmod($path, 0755);

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_dir($path)) {
                $this->removeDirectory($path);

                continue;
            }

            @unlink($path);
        }

        @rmdir($directory);
    }
}
