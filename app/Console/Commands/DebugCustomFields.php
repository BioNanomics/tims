<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Location;
use Illuminate\Console\Command;

class DebugCustomFields extends Command
{
    protected $signature = 'debug:custom-fields {location_id}';
    protected $description = 'Debug custom field definitions for a location';

    public function handle()
    {
        $locationId = $this->argument('location_id');
        $location = Location::find($locationId);

        if (!$location) {
            $this->error("Location {$locationId} not found");
            return 1;
        }

        $this->info("Location: {$location->name} (ID: {$location->id})");
        $this->newLine();

        $categories = Category::where('location_id', $location->id)
            ->whereNotNull('custom_fields')
            ->get();

        if ($categories->isEmpty()) {
            $this->warn('No categories with custom fields found');
            return 0;
        }

        foreach ($categories as $category) {
            $this->info("Category: {$category->name} (ID: {$category->id})");
            
            if (empty($category->custom_fields)) {
                $this->line('  No custom fields');
                continue;
            }

            foreach ($category->custom_fields as $index => $field) {
                $this->line("  Field #{$index}:");
                $this->line("    Name: '{$field['name']}'");
                $this->line("    Name Length: " . strlen($field['name']));
                $this->line("    Name (hex): " . bin2hex($field['name']));
                $this->line("    Type: {$field['type']}");
                $this->line("    Required: " . ($field['required'] ? 'yes' : 'no'));
                
                if (isset($field['options']) && is_array($field['options'])) {
                    $this->line("    Options:");
                    foreach ($field['options'] as $optIndex => $option) {
                        $this->line("      [{$optIndex}] '{$option}' (length: " . strlen($option) . ", hex: " . bin2hex($option) . ")");
                    }
                } else {
                    $this->line("    Options: none");
                }
                $this->newLine();
            }
        }

        return 0;
    }
}

