<?php

namespace Tests\Unit\Support;

use App\Support\LocalConsoleGuard;
use PHPUnit\Framework\TestCase;

class LocalConsoleGuardTest extends TestCase
{
    public function test_allows_only_console_in_local_or_testing(): void
    {
        $this->assertTrue(LocalConsoleGuard::allows(true, 'local'));
        $this->assertTrue(LocalConsoleGuard::allows(true, 'testing'));

        $this->assertFalse(LocalConsoleGuard::allows(false, 'local'));
        $this->assertFalse(LocalConsoleGuard::allows(true, 'production'));
    }
}
