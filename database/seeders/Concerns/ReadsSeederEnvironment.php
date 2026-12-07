<?php

namespace Database\Seeders\Concerns;

/**
 * Read secrets/overrides that may be supplied by a process environment,
 * phpunit.xml, or a `.env` file.
 *
 * `env()` only sees the immutable Dotenv repository created at boot. Tests and
 * deployment wrappers legitimately set an env var for a single process, so
 * this helper also checks `$_SERVER`, `$_ENV`, and `getenv()`. It treats an
 * empty string as "not configured" so an empty secret can never silently
 * become a usable password.
 */
trait ReadsSeederEnvironment
{
    protected function seederEnvironment(string $key): ?string
    {
        foreach ([$_SERVER, $_ENV] as $source) {
            $value = $source[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        $value = getenv($key);

        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        $value = env($key);

        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return null;
    }
}
