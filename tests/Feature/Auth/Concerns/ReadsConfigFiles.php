<?php

namespace Tests\Feature\Auth\Concerns;

/**
 * Memuat file config langsung dengan environment terkontrol. Dipakai untuk
 * menguji default per profil tanpa bergantung pada APP_PROFILE proses PHPUnit
 * atau pada env yang sudah di-force oleh phpunit.xml.
 */
trait ReadsConfigFiles
{
    /**
     * @var list<string>
     */
    private const CONFIG_ENV_KEYS = [
        'APP_ENV',
        'APP_NAME',
        'APP_PROFILE',
        'AUTH_GUARD',
        'AUTH_MODEL',
        'AUTH_PASSWORD_BROKER',
        'AUTH_PASSWORD_EXPIRE',
        'AUTH_PASSWORD_RESET_TOKEN_TABLE',
        'AUTH_PASSWORD_THROTTLE',
        'AUTH_PASSWORD_TIMEOUT',
        'AUTH_TIMEBOX_DURATION',
        'ANDROID_OWNER_EMAIL',
        'ANDROID_OWNER_NAME',
        'RATE_LIMIT_STORE',
        'RATE_LIMIT_TABLE',
        'SESSION_CONNECTION',
        'SESSION_COOKIE',
        'SESSION_DOMAIN',
        'SESSION_DRIVER',
        'SESSION_ENCRYPT',
        'SESSION_EXPIRE_ON_CLOSE',
        'SESSION_HTTP_ONLY',
        'SESSION_LIFETIME',
        'SESSION_PARTITIONED_COOKIE',
        'SESSION_PATH',
        'SESSION_SAME_SITE',
        'SESSION_SECURE_COOKIE',
        'SESSION_STORE',
        'SESSION_TABLE',
    ];

    /**
     * @param  array<string, string>  $environment
     * @return array<string, mixed>
     */
    protected function loadConfigFile(string $file, array $environment): array
    {
        $keys = array_values(array_unique(array_merge(
            self::CONFIG_ENV_KEYS,
            array_keys($environment),
        )));

        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [
                'getenv' => getenv($key),
                'env_exists' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
            ];
        }

        try {
            foreach ($keys as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }

            foreach ($environment as $key => $value) {
                putenv($key.'='.$value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }

            $config = require config_path($file);

            $this->assertIsArray($config);

            return $config;
        } finally {
            foreach ($previous as $key => $state) {
                if ($state['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['getenv']);
                }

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
            }
        }
    }
}
