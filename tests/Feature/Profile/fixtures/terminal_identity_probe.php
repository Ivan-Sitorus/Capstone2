<?php

/**
 * Test-only probe: boot the application with the environment passed by the
 * parent process so POS_TERMINAL_CODE is read through the real config loader.
 * It does not use Illuminate\Foundation\Testing\TestCase.
 */

use App\Profiles\Profile;
use App\Support\TerminalIdentity;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../../../vendor/autoload.php';

$app = require __DIR__.'/../../../../bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

echo json_encode([
    'profile' => Profile::fromConfig()->value,
    'terminal_code' => TerminalIdentity::code(),
], JSON_THROW_ON_ERROR);
