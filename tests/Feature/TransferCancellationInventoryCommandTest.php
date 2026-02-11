<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferCancellationInventoryCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_diagnose_command_finds_no_issues_when_inventory_is_correct(): void
    {
        // Create a cancelled transfer with correct inventory
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'cancelled',
            'quantity_approved' => 10,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'quantity_approved' => 10,
        ]);

        // Run diagnostic command
        $this->artisan('transfers:diagnose-cancelled-inventory')
            ->expectsOutput('✅ No inventory discrepancies found!')
            ->assertExitCode(0);
    }

    public function test_diagnose_command_can_filter_by_days(): void
    {
        // Create an old cancelled transfer (outside the default 30-day window)
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $sourceLocation->id,
            'quantity_on_hand' => 100,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'cancelled',
            'quantity_approved' => 10,
            'updated_at' => now()->subDays(60), // 60 days ago
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 10,
            'quantity_approved' => 10,
        ]);

        // Should not find it with default 30 days
        $this->artisan('transfers:diagnose-cancelled-inventory --days=30')
            ->expectsOutputToContain('No cancelled transfers found')
            ->assertExitCode(0);

        // Should find it with 90 days
        $this->artisan('transfers:diagnose-cancelled-inventory --days=90')
            ->expectsOutputToContain('Found 1 cancelled transfer')
            ->assertExitCode(0);
    }

    public function test_diagnose_command_can_filter_by_item_id(): void
    {
        $sourceLocation = Location::factory()->create();
        $destLocation = Location::factory()->create();
        
        $item1 = Item::factory()->create(['location_id' => $sourceLocation->id]);
        $item2 = Item::factory()->create(['location_id' => $sourceLocation->id]);

        $transfer1 = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'cancelled',
        ]);

        $transfer2 = Transfer::factory()->create([
            'source_location_id' => $sourceLocation->id,
            'destination_location_id' => $destLocation->id,
            'status' => 'cancelled',
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer1->id,
            'source_item_id' => $item1->id,
        ]);

        TransferItem::factory()->create([
            'transfer_id' => $transfer2->id,
            'source_item_id' => $item2->id,
        ]);

        // Should only check item1
        $this->artisan("transfers:diagnose-cancelled-inventory --item-id={$item1->id}")
            ->expectsOutputToContain("Item: {$item1->name}")
            ->assertExitCode(0);
    }

    public function test_fix_command_runs_in_dry_run_mode_by_default(): void
    {
        $this->artisan('transfers:fix-cancelled-inventory --dry-run')
            ->expectsOutputToContain('DRY RUN MODE')
            ->expectsOutputToContain('No changes will be made')
            ->assertExitCode(0);
    }

    public function test_fix_command_requires_user_id_to_exist(): void
    {
        $this->artisan('transfers:fix-cancelled-inventory --user-id=99999')
            ->expectsOutputToContain('User ID 99999 not found')
            ->assertExitCode(1);
    }

    public function test_commands_are_registered(): void
    {
        // Verify commands are available
        $this->artisan('list')
            ->expectsOutputToContain('transfers:diagnose-cancelled-inventory')
            ->expectsOutputToContain('transfers:fix-cancelled-inventory')
            ->assertExitCode(0);
    }
}

