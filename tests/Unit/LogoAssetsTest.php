<?php

namespace Tests\Unit;

use Tests\TestCase;

class LogoAssetsTest extends TestCase
{
    public function test_app_shell_does_not_unconditionally_preload_the_default_logo(): void
    {
        $shell = file_get_contents(resource_path('views/app.blade.php'));

        $this->assertStringNotContainsString(
            'rel="preload" as="image" href="/images/logo.jpg"',
            $shell,
        );
        $this->assertStringNotContainsString('/images/logo.jpg', $shell);
    }

    public function test_every_responsive_logo_variant_is_published(): void
    {
        $this->assertFileExists(public_path('images/logo.jpg'));

        foreach ([96, 192, 288] as $width) {
            foreach (['avif', 'webp', 'jpg'] as $extension) {
                $path = public_path("images/logo-{$width}.{$extension}");

                $this->assertFileExists($path);
                $this->assertGreaterThan(0, filesize($path));
            }
        }
    }
}
