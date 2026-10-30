<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class EnvironmentHardeningTest extends TestCase
{
    public function test_env_example_disables_debug(): void
    {
        $values = $this->parseEnvFile(base_path('.env.example'));

        $this->assertSame('false', $values['APP_DEBUG'] ?? null);
        $this->assertSame('', $values['APP_KEY'] ?? null);
    }

    public function test_env_testing_key_is_scoped_to_testing_environment(): void
    {
        $values = $this->parseEnvFile(base_path('.env.testing'));

        $this->assertSame('testing', $values['APP_ENV'] ?? null);
        $this->assertStringStartsWith('base64:', $values['APP_KEY'] ?? '');
    }

    public function test_dockerfile_upgrades_curl_and_libcurl_without_changing_php_base(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));

        $this->assertIsString($dockerfile);
        $this->assertMatchesRegularExpression('/^FROM php:\d+\.\d+\.\d+-fpm-alpine[\d.]+$/m', $dockerfile);
        $this->assertMatchesRegularExpression('/apk upgrade --no-cache curl libcurl/', $dockerfile);
    }

    private function parseEnvFile(string $path): array
    {
        $this->assertFileExists($path);

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value);
        }

        return $values;
    }
}
