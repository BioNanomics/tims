<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

class RunFixMissingChargesOnce extends Command
{
    protected $signature = 'transfers:run-fix-missing-once {--live : Run in live mode instead of dry-run}';
    protected $description = 'Run fix-missing-charges and save output to storage/logs/fix-missing-output.txt';

    public function handle()
    {
        $isLive = $this->option('live');
        $outputFile = storage_path('logs/fix-missing-output.txt');
        
        // Start capturing output
        ob_start();
        
        echo "=== Running Fix Missing Charges ===\n";
        echo "Mode: " . ($isLive ? "LIVE" : "DRY RUN") . "\n";
        echo "Time: " . now() . "\n\n";
        
        try {
            // Run the command
            $exitCode = Artisan::call('transfers:fix-missing-charges', [
                '--dry-run' => !$isLive,
                '--auto-always' => true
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
        $this->info("You can view it with: cat storage/logs/fix-missing-output.txt");
        
        return 0;
    }
}

