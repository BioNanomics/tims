<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class TestCommand extends Command
{
    protected $signature = 'test:output';
    protected $description = 'Test if commands are working';

    public function handle()
    {
        $this->info('Command is working!');
        $this->line('PHP version: ' . PHP_VERSION);
        $this->line('Laravel version: ' . app()->version());
        return 0;
    }
}

