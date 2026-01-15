<?php

namespace App\Notifications\Concerns;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trait for handling notification failures with comprehensive logging.
 * 
 * This trait provides consistent error handling across all notification classes,
 * ensuring that failures are properly logged and tracked without blocking other notifications.
 */
trait HandlesNotificationFailures
{
    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var array<int, int>
     */
    public $backoff = [60, 300, 900]; // 1 min, 5 min, 15 min

    /**
     * Determine the time at which the job should timeout.
     *
     * @var int
     */
    public $timeout = 120;

    /**
     * Handle a job failure.
     *
     * @param  \Throwable  $exception
     * @return void
     */
    public function failed(Throwable $exception): void
    {
        $notificationClass = get_class($this);
        $notifiableInfo = $this->getNotifiableInfo();
        $notificationData = $this->getNotificationData();

        // Log comprehensive error details
        Log::channel('notifications')->error('Notification failed after all retry attempts', [
            'notification_class' => $notificationClass,
            'notification_type' => $this->getNotificationType(),
            'notifiable_type' => $notifiableInfo['type'] ?? 'unknown',
            'notifiable_id' => $notifiableInfo['id'] ?? null,
            'notifiable_email' => $notifiableInfo['email'] ?? null,
            'notification_data' => $notificationData,
            'error_message' => $exception->getMessage(),
            'error_code' => $exception->getCode(),
            'error_file' => $exception->getFile(),
            'error_line' => $exception->getLine(),
            'stack_trace' => $exception->getTraceAsString(),
            'timestamp' => now()->toIso8601String(),
        ]);

        // Call custom failure handler if defined
        if (method_exists($this, 'onNotificationFailed')) {
            $this->onNotificationFailed($exception);
        }
    }

    /**
     * Get information about the notifiable entity.
     *
     * @return array<string, mixed>
     */
    protected function getNotifiableInfo(): array
    {
        // The notifiable is not directly available in the failed() method,
        // but we can extract it from the job payload if needed
        return [
            'type' => 'User', // Default assumption
            'id' => null,
            'email' => null,
        ];
    }

    /**
     * Get the notification type identifier.
     *
     * @return string
     */
    protected function getNotificationType(): string
    {
        // Try to get from toArray method if it exists
        if (method_exists($this, 'toArray')) {
            try {
                $data = $this->toArray(new \stdClass());
                return $data['type'] ?? 'unknown';
            } catch (\Throwable $e) {
                // Ignore errors when trying to get type
            }
        }

        return 'unknown';
    }

    /**
     * Get notification data for logging.
     *
     * @return array<string, mixed>
     */
    protected function getNotificationData(): array
    {
        $data = [];

        // Extract public properties that contain notification data
        $reflection = new \ReflectionClass($this);
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $name = $property->getName();
            $value = $property->getValue($this);

            // Convert models to basic info
            if (is_object($value) && method_exists($value, 'getKey')) {
                $data[$name] = [
                    'class' => get_class($value),
                    'id' => $value->getKey(),
                ];
            } elseif (is_scalar($value) || is_null($value)) {
                $data[$name] = $value;
            } else {
                $data[$name] = gettype($value);
            }
        }

        return $data;
    }

    /**
     * Log a warning when a notification is being retried.
     *
     * @param  int  $attempt
     * @param  \Throwable  $exception
     * @return void
     */
    protected function logRetryAttempt(int $attempt, Throwable $exception): void
    {
        Log::channel('notifications')->warning('Notification retry attempt', [
            'notification_class' => get_class($this),
            'notification_type' => $this->getNotificationType(),
            'attempt' => $attempt,
            'max_tries' => $this->tries,
            'error_message' => $exception->getMessage(),
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}

