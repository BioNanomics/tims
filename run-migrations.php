#!/usr/bin/env php
<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

echo "Running migrations...\n";

$exitCode = $kernel->call('migrate', ['--force' => true]);

echo "Migration exit code: $exitCode\n";

if ($exitCode === 0) {
    echo "✅ Migrations completed successfully!\n";
} else {
    echo "❌ Migrations failed with exit code: $exitCode\n";
}

