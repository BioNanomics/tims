<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service for monitoring and reporting notification failures.
 * 
 * This class provides utilities to track notification errors,
 * generate reports, and help diagnose notification delivery issues.
 */
class NotificationErrorMonitor
{
    /**
     * Get recent failed notification jobs.
     *
     * @param int $limit
     * @return \Illuminate\Support\Collection
     */
    public function getRecentFailures(int $limit = 50)
    {
        return DB::table('failed_jobs')
            ->where('payload', 'like', '%Notification%')
            ->orderBy('failed_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(function ($job) {
                $payload = json_decode($job->payload, true);
                $exception = json_decode($job->exception, true);
                
                return [
                    'id' => $job->id,
                    'uuid' => $job->uuid,
                    'connection' => $job->connection,
                    'queue' => $job->queue,
                    'failed_at' => $job->failed_at,
                    'notification_class' => $this->extractNotificationClass($payload),
                    'error_message' => $this->extractErrorMessage($job->exception),
                    'attempts' => $payload['attempts'] ?? 0,
                ];
            });
    }

    /**
     * Get failure statistics grouped by notification type.
     *
     * @param int $days Number of days to look back
     * @return array
     */
    public function getFailureStatsByType(int $days = 7): array
    {
        $failures = DB::table('failed_jobs')
            ->where('payload', 'like', '%Notification%')
            ->where('failed_at', '>=', now()->subDays($days))
            ->get();

        $stats = [];
        
        foreach ($failures as $job) {
            $payload = json_decode($job->payload, true);
            $notificationClass = $this->extractNotificationClass($payload);
            
            if (!isset($stats[$notificationClass])) {
                $stats[$notificationClass] = [
                    'count' => 0,
                    'first_failure' => $job->failed_at,
                    'last_failure' => $job->failed_at,
                ];
            }
            
            $stats[$notificationClass]['count']++;
            
            if ($job->failed_at < $stats[$notificationClass]['first_failure']) {
                $stats[$notificationClass]['first_failure'] = $job->failed_at;
            }
            
            if ($job->failed_at > $stats[$notificationClass]['last_failure']) {
                $stats[$notificationClass]['last_failure'] = $job->failed_at;
            }
        }

        return $stats;
    }

    /**
     * Check notification system health.
     *
     * @return array
     */
    public function checkHealth(): array
    {
        $recentFailures = DB::table('failed_jobs')
            ->where('payload', 'like', '%Notification%')
            ->where('failed_at', '>=', now()->subHour())
            ->count();

        $pendingJobs = DB::table('jobs')
            ->where('payload', 'like', '%Notification%')
            ->count();

        $oldestPendingJob = DB::table('jobs')
            ->where('payload', 'like', '%Notification%')
            ->orderBy('created_at', 'asc')
            ->first();

        return [
            'status' => $recentFailures > 10 ? 'unhealthy' : 'healthy',
            'recent_failures' => $recentFailures,
            'pending_jobs' => $pendingJobs,
            'oldest_pending_job_age' => $oldestPendingJob 
                ? now()->diffInMinutes(\Carbon\Carbon::createFromTimestamp($oldestPendingJob->created_at), absolute: true) 
                : 0,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Extract notification class name from job payload.
     *
     * @param array|null $payload
     * @return string
     */
    protected function extractNotificationClass(?array $payload): string
    {
        if (!$payload || !isset($payload['data']['command'])) {
            return 'Unknown';
        }

        $command = unserialize($payload['data']['command']);
        
        if (is_object($command) && method_exists($command, 'notification')) {
            $notification = $command->notification();
            return get_class($notification);
        }

        return 'Unknown';
    }

    /**
     * Extract error message from exception string.
     *
     * @param string $exception
     * @return string
     */
    protected function extractErrorMessage(string $exception): string
    {
        // Try to extract the main error message from the exception string
        if (preg_match('/^([^:]+):(.+?)(?:\n|$)/s', $exception, $matches)) {
            return trim($matches[2]);
        }

        return substr($exception, 0, 200);
    }
}

