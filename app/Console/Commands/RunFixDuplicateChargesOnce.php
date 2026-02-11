<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

class RunFixDuplicateChargesOnce extends Command
{
    protected $signature = 'transfers:run-fix-duplicate-once {--live : Run in live mode instead of dry-run}';
    protected $description = 'Run fix-duplicate-charges and save output to storage/logs/fix-duplicate-output.txt';

    public function handle()
    {
        $isLive = $this->option('live');
        $outputFile = storage_path('logs/fix-duplicate-output.txt');
        
        // Start capturing output
        ob_start();
        
        echo "=== Running Fix Duplicate Charges ===\n";
        echo "Mode: " . ($isLive ? "LIVE" : "DRY RUN") . "\n";
        echo "Time: " . now() . "\n\n";
        
        try {
            // Run the command
            $exitCode = Artisan::call('transfers:fix-duplicate-charges', [
                '--dry-run' => !$isLive
            ]);
            
            echo "\n=== Command Output ===\n";
            echo Artisan::output();
            echo "\n=== Exit Code: {$exitCode} ===\n";
            
        } catch (\Exception $e) {
            echo "\n=== ERROR ===\n";
            echo $e->getMessage() . "\n";
            echo $e->getTraceAsString() . "\n";
        }
        
        // Get all output
        $output = ob_get_clean();
        
        // Save to file
        file_put_contents($outputFile, $output);
        
        // Also output to console
        echo $output;
        
        $this->info("\nOutput saved to: {$outputFile}");
        $this->info("You can view it with: cat storage/logs/fix-duplicate-output.txt");
        
        return 0;
    }
}

