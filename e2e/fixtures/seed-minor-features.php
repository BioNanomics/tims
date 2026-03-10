<?php

/**
 * Seed an unverified user for email-verification E2E tests.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-minor-features.php
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-minor-features.php
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$email = 'e2e-unverified@example.com';

// Upsert — idempotent across parallel workers
App\Models\User::updateOrCreate(
    ['email' => $email],
    [
        'name'              => 'E2E Unverified User',
        'password'          => bcrypt('Password123!'),
        'email_verified_at' => null, // intentionally unverified
    ],
);

echo "Seeded unverified user: {$email}\n";
