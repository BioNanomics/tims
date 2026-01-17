<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Command to check database connection health and configuration.
 * 
 * This command helps diagnose database connection issues by:
 * - Testing the database connection
 * - Checking MySQL timeout settings
 * - Verifying connection pool configuration
 * - Reporting on connection statistics
 */
class CheckDatabaseHealth extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'db:health
                          {--detailed : Show detailed MySQL configuration}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check database connection health and configuration';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('🔍 Checking Database Health...');
        $this->newLine();

        // Test basic connection
        if (!$this->testConnection()) {
            return Command::FAILURE;
        }

        // Check timeout settings
        $this->checkTimeoutSettings();

        // Check connection statistics
        $this->checkConnectionStats();

        // Show detailed configuration if requested
        if ($this->option('detailed')) {
            $this->showDetailedConfig();
        }

        $this->newLine();
        $this->info('✅ Database health check complete!');

        return Command::SUCCESS;
    }

    /**
     * Test basic database connection.
     */
    protected function testConnection(): bool
    {
        $this->line('Testing database connection...');

        try {
            $pdo = DB::connection()->getPdo();
            $result = DB::select('SELECT 1 as test');
            
            $this->info('  ✓ Connection successful');
            $this->line('  Database: ' . config('database.connections.' . config('database.default') . '.database'));
            $this->line('  Host: ' . config('database.connections.' . config('database.default') . '.host'));
            
            return true;
        } catch (PDOException $e) {
            $this->error('  ✗ Connection failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Check MySQL timeout settings.
     */
    protected function checkTimeoutSettings(): void
    {
        $this->newLine();
        $this->line('Checking timeout settings...');

        try {
            $timeouts = DB::select("SHOW VARIABLES LIKE '%timeout%'");
            
            $important = ['wait_timeout', 'interactive_timeout', 'connect_timeout'];
            
            foreach ($timeouts as $timeout) {
                if (in_array($timeout->Variable_name, $important)) {
                    $value = $timeout->Value;
                    $hours = round($value / 3600, 2);
                    
                    $status = $value >= 28800 ? '✓' : '⚠';
                    $this->line("  {$status} {$timeout->Variable_name}: {$value}s ({$hours}h)");
                    
                    if ($value < 28800) {
                        $this->warn("    Recommended: 28800s (8h) or higher");
                    }
                }
            }
        } catch (PDOException $e) {
            $this->error('  ✗ Could not check timeout settings: ' . $e->getMessage());
        }
    }

    /**
     * Check connection statistics.
     */
    protected function checkConnectionStats(): void
    {
        $this->newLine();
        $this->line('Checking connection statistics...');

        try {
            $stats = DB::select("SHOW STATUS LIKE 'Threads_%'");
            
            foreach ($stats as $stat) {
                if (in_array($stat->Variable_name, ['Threads_connected', 'Threads_running'])) {
                    $this->line("  • {$stat->Variable_name}: {$stat->Value}");
                }
            }

            $maxConnections = DB::select("SHOW VARIABLES LIKE 'max_connections'");
            if (!empty($maxConnections)) {
                $this->line("  • max_connections: {$maxConnections[0]->Value}");
            }
        } catch (PDOException $e) {
            $this->error('  ✗ Could not check connection stats: ' . $e->getMessage());
        }
    }

    /**
     * Show detailed MySQL configuration.
     */
    protected function showDetailedConfig(): void
    {
        $this->newLine();
        $this->line('Detailed MySQL Configuration:');

        try {
            $configs = [
                'max_allowed_packet',
                'max_execution_time',
                'innodb_buffer_pool_size',
                'query_cache_size',
            ];

            foreach ($configs as $config) {
                $result = DB::select("SHOW VARIABLES LIKE '{$config}'");
                if (!empty($result)) {
                    $value = $result[0]->Value;
                    // Convert bytes to MB for size values
                    if (str_contains($config, 'size') || str_contains($config, 'packet')) {
                        $value = round($value / 1024 / 1024, 2) . 'MB';
                    }
                    $this->line("  • {$config}: {$value}");
                }
            }
        } catch (PDOException $e) {
            $this->error('  ✗ Could not retrieve detailed config: ' . $e->getMessage());
        }
    }
}

