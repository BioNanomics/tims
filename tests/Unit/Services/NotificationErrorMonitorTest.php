<?php

namespace Tests\Unit\Services;

use App\Services\NotificationErrorMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationErrorMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected NotificationErrorMonitor $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new NotificationErrorMonitor();
    }

    // ---------------------------------------------------------------
    // Helper to insert a failed_jobs row
    // ---------------------------------------------------------------

    private function insertFailedJob(array $overrides = []): int
    {
        return DB::table('failed_jobs')->insertGetId(array_merge([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => 'Illuminate\\Notifications\\SendQueuedNotifications',
                'data' => ['command' => ''],
                'attempts' => 1,
            ]),
            'exception' => 'RuntimeException: Test failure message',
            'failed_at' => now(),
        ], $overrides));
    }

    // ---------------------------------------------------------------
    // Helper to insert a jobs row
    // ---------------------------------------------------------------

    private function insertJob(array $overrides = []): int
    {
        return DB::table('jobs')->insertGetId(array_merge([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => 'Illuminate\\Notifications\\SendQueuedNotifications',
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ], $overrides));
    }

    // ---------------------------------------------------------------
    // getRecentFailures
    // ---------------------------------------------------------------

    public function test_get_recent_failures_returns_failures_with_notification_payload(): void
    {
        $this->insertFailedJob(['failed_at' => now()->subMinutes(5)]);
        $this->insertFailedJob(['failed_at' => now()->subMinutes(10)]);

        $results = $this->service->getRecentFailures();

        $this->assertCount(2, $results);
        $this->assertArrayHasKey('id', $results[0]);
        $this->assertArrayHasKey('uuid', $results[0]);
        $this->assertArrayHasKey('connection', $results[0]);
        $this->assertArrayHasKey('queue', $results[0]);
        $this->assertArrayHasKey('failed_at', $results[0]);
        $this->assertArrayHasKey('notification_class', $results[0]);
        $this->assertArrayHasKey('error_message', $results[0]);
        $this->assertArrayHasKey('attempts', $results[0]);
    }

    public function test_get_recent_failures_excludes_non_notification_jobs(): void
    {
        // Notification job
        $this->insertFailedJob();

        // Non-notification job
        $this->insertFailedJob([
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SomeOtherJob', 'data' => []]),
        ]);

        $results = $this->service->getRecentFailures();

        $this->assertCount(1, $results);
    }

    public function test_get_recent_failures_respects_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->insertFailedJob(['failed_at' => now()->subMinutes($i)]);
        }

        $results = $this->service->getRecentFailures(3);

        $this->assertCount(3, $results);
    }

    public function test_get_recent_failures_ordered_by_failed_at_desc(): void
    {
        $this->insertFailedJob(['failed_at' => now()->subMinutes(30)]);
        $this->insertFailedJob(['failed_at' => now()->subMinutes(5)]);
        $this->insertFailedJob(['failed_at' => now()->subMinutes(60)]);

        $results = $this->service->getRecentFailures();

        // Most recent first
        $this->assertGreaterThanOrEqual(
            $results[1]['failed_at'],
            $results[0]['failed_at']
        );
        $this->assertGreaterThanOrEqual(
            $results[2]['failed_at'],
            $results[1]['failed_at']
        );
    }

    public function test_get_recent_failures_returns_empty_when_no_failures(): void
    {
        $results = $this->service->getRecentFailures();

        $this->assertCount(0, $results);
    }

    // ---------------------------------------------------------------
    // getFailureStatsByType
    // ---------------------------------------------------------------

    public function test_get_failure_stats_by_type_groups_failures_correctly(): void
    {
        // Two failures with the same payload type
        $this->insertFailedJob(['failed_at' => now()->subDays(1)]);
        $this->insertFailedJob(['failed_at' => now()->subDays(2)]);

        // Another failure with different payload
        $this->insertFailedJob([
            'failed_at' => now()->subDays(1),
            'payload' => json_encode([
                'displayName' => 'DifferentNotification',
                'data' => ['command' => ''],
                'attempts' => 0,
            ]),
        ]);

        $stats = $this->service->getFailureStatsByType();

        // Both should resolve to 'Unknown' since we can't unserialize test payloads,
        // but the grouping logic is still exercised
        $this->assertIsArray($stats);
        $this->assertNotEmpty($stats);

        // All 3 should be grouped under 'Unknown'
        $this->assertArrayHasKey('Unknown', $stats);
        $this->assertEquals(3, $stats['Unknown']['count']);
        $this->assertArrayHasKey('first_failure', $stats['Unknown']);
        $this->assertArrayHasKey('last_failure', $stats['Unknown']);
    }

    public function test_get_failure_stats_by_type_excludes_old_failures(): void
    {
        // Recent failure (within 7 days)
        $this->insertFailedJob(['failed_at' => now()->subDays(3)]);

        // Old failure (beyond 7 days)
        $this->insertFailedJob(['failed_at' => now()->subDays(10)]);

        $stats = $this->service->getFailureStatsByType(7);

        $this->assertArrayHasKey('Unknown', $stats);
        $this->assertEquals(1, $stats['Unknown']['count']);
    }

    public function test_get_failure_stats_by_type_respects_days_parameter(): void
    {
        $this->insertFailedJob(['failed_at' => now()->subDays(2)]);
        $this->insertFailedJob(['failed_at' => now()->subDays(4)]);

        // Only 3 days back – should get 1
        $stats = $this->service->getFailureStatsByType(3);
        $this->assertEquals(1, $stats['Unknown']['count']);

        // 5 days back – should get both
        $stats = $this->service->getFailureStatsByType(5);
        $this->assertEquals(2, $stats['Unknown']['count']);
    }

    public function test_get_failure_stats_by_type_returns_empty_when_no_failures(): void
    {
        $stats = $this->service->getFailureStatsByType();

        $this->assertIsArray($stats);
        $this->assertEmpty($stats);
    }

    public function test_get_failure_stats_by_type_tracks_first_and_last_failure(): void
    {
        $earlier = now()->subDays(5);
        $later = now()->subDays(1);

        $this->insertFailedJob(['failed_at' => $earlier]);
        $this->insertFailedJob(['failed_at' => $later]);

        $stats = $this->service->getFailureStatsByType();

        $this->assertEquals(2, $stats['Unknown']['count']);
        $this->assertLessThanOrEqual(
            $stats['Unknown']['last_failure'],
            $later->toDateTimeString()
        );
    }

    // ---------------------------------------------------------------
    // checkHealth
    // ---------------------------------------------------------------

    public function test_check_health_returns_healthy_when_no_failures(): void
    {
        $health = $this->service->checkHealth();

        $this->assertEquals('healthy', $health['status']);
        $this->assertEquals(0, $health['recent_failures']);
        $this->assertEquals(0, $health['pending_jobs']);
        $this->assertEquals(0, $health['oldest_pending_job_age']);
        $this->assertArrayHasKey('checked_at', $health);
    }

    public function test_check_health_returns_healthy_with_few_failures(): void
    {
        // 10 failures – threshold is >10
        for ($i = 0; $i < 10; $i++) {
            $this->insertFailedJob(['failed_at' => now()->subMinutes(5)]);
        }

        $health = $this->service->checkHealth();

        $this->assertEquals('healthy', $health['status']);
        $this->assertEquals(10, $health['recent_failures']);
    }

    public function test_check_health_returns_unhealthy_above_threshold(): void
    {
        // 11 failures in the last hour – exceeds the >10 threshold
        for ($i = 0; $i < 11; $i++) {
            $this->insertFailedJob(['failed_at' => now()->subMinutes(5)]);
        }

        $health = $this->service->checkHealth();

        $this->assertEquals('unhealthy', $health['status']);
        $this->assertEquals(11, $health['recent_failures']);
    }

    public function test_check_health_ignores_failures_older_than_one_hour(): void
    {
        // 15 failures, but all older than 1 hour
        for ($i = 0; $i < 15; $i++) {
            $this->insertFailedJob(['failed_at' => now()->subHours(2)]);
        }

        $health = $this->service->checkHealth();

        $this->assertEquals('healthy', $health['status']);
        $this->assertEquals(0, $health['recent_failures']);
    }

    public function test_check_health_includes_pending_jobs_count(): void
    {
        $this->insertJob();
        $this->insertJob();

        $health = $this->service->checkHealth();

        $this->assertEquals(2, $health['pending_jobs']);
    }

    public function test_check_health_includes_oldest_pending_job_age(): void
    {
        // Insert a job created 30 minutes ago
        $this->insertJob([
            'created_at' => now()->subMinutes(30)->timestamp,
        ]);

        // Insert a more recent job
        $this->insertJob([
            'created_at' => now()->subMinutes(5)->timestamp,
        ]);

        $health = $this->service->checkHealth();

        // Oldest job is ~30 minutes old (use generous tolerance for CI timing)
        $this->assertGreaterThanOrEqual(28, $health['oldest_pending_job_age']);
        $this->assertLessThanOrEqual(32, $health['oldest_pending_job_age']);
    }

    public function test_check_health_oldest_pending_job_age_zero_when_no_jobs(): void
    {
        $health = $this->service->checkHealth();

        $this->assertEquals(0, $health['oldest_pending_job_age']);
    }
}
