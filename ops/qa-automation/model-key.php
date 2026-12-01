<?php

use Illuminate\Contracts\Console\Kernel;

// Private pipe to Codex's credential helper. Never invoke from a terminal or log its output.
try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $key = trim((string) config('services.omniroute.api_key'));
    if ($key === '') {
        exit(1);
    }
    fwrite(STDOUT, $key);
} catch (Throwable) {
    fwrite(STDERR, "QA model credential is unavailable.\n");
    exit(1);
}
