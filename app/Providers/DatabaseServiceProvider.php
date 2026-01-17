<?php

namespace App\Providers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use PDOException;

/**
 * Service provider for database connection management and monitoring.
 * 
 * This provider:
 * - Monitors slow queries
 * - Logs database connection errors
 * - Handles automatic reconnection on connection loss
 */
class DatabaseServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Log slow queries in production
        if (app()->environment('production')) {
            DB::listen(function (QueryExecuted $query) {
                // Log queries that take longer than 1 second
                if ($query->time > 1000) {
                    Log::warning('Slow database query detected', [
                        'sql' => $query->sql,
                        'bindings' => $query->bindings,
                        'time' => $query->time . 'ms',
                        'connection' => $query->connectionName,
                    ]);
                }
            });
        }

        // Set up automatic reconnection on connection loss
        DB::beforeExecuting(function ($query, $bindings, $connection) {
            try {
                // Verify connection is alive
                $connection->getPdo();
            } catch (PDOException $e) {
                // Connection lost, attempt to reconnect
                Log::warning('Database connection lost during query execution, reconnecting', [
                    'error' => $e->getMessage(),
                    'query' => $query,
                ]);
                
                try {
                    DB::reconnect($connection->getName());
                } catch (PDOException $reconnectException) {
                    Log::error('Failed to reconnect to database', [
                        'error' => $reconnectException->getMessage(),
                        'connection' => $connection->getName(),
                    ]);
                    throw $reconnectException;
                }
            }
        });

        // Log all database connection errors
        DB::connection()->getPdo()->setAttribute(
            \PDO::ATTR_ERRMODE,
            \PDO::ERRMODE_EXCEPTION
        );
    }
}

