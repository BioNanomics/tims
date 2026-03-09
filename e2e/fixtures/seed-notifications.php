<?php

/**
 * Seed or clear test notifications for e2e tests.
 *
 * Usage (local):
 *   ./vendor/bin/sail php e2e/fixtures/seed-notifications.php <email> seed
 *   ./vendor/bin/sail php e2e/fixtures/seed-notifications.php <email> clear
 *
 * Usage (CI):
 *   php e2e/fixtures/seed-notifications.php <email> seed
 *   php e2e/fixtures/seed-notifications.php <email> clear
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$email  = $argv[1] ?? 'e2e@example.com';
$action = $argv[2] ?? 'seed';

$user = App\Models\User::where('email', $email)->firstOrFail();

// Always clear existing notifications first
DB::table('notifications')->where('notifiable_id', $user->id)->delete();

if ($action === 'clear') {
    echo "Cleared notifications for {$email}\n";
    exit(0);
}

// Seed 3 test notifications: 2 unread, 1 read
DB::table('notifications')->insert([
    [
        'id'              => (string) Str::uuid(),
        'type'            => 'App\\Notifications\\LowStockNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id'   => $user->id,
        'data'            => json_encode([
            'title'   => 'Low Stock Alert',
            'message' => 'Widget is running low (Qty: 3)',
            'url'     => '/dashboard',
        ]),
        'read_at'    => null,
        'created_at' => now(),
        'updated_at' => now(),
    ],
    [
        'id'              => (string) Str::uuid(),
        'type'            => 'App\\Notifications\\TransferRequestNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id'   => $user->id,
        'data'            => json_encode([
            'title'   => 'Transfer Request',
            'message' => 'New transfer request from Central Supply',
            'url'     => '/dashboard',
        ]),
        'read_at'    => null,
        'created_at' => now()->subMinutes(5),
        'updated_at' => now()->subMinutes(5),
    ],
    [
        'id'              => (string) Str::uuid(),
        'type'            => 'App\\Notifications\\CheckoutOverdueNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id'   => $user->id,
        'data'            => json_encode([
            'title'   => 'Checkout Overdue',
            'message' => 'Item XYZ checkout is overdue',
            'url'     => '/dashboard',
        ]),
        'read_at'    => now()->subHour(),
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ],
]);

echo "Seeded 3 notifications for {$email}\n";
