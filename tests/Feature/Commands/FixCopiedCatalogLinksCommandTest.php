<?php

namespace Tests\Feature\Commands;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\TransferItem;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FixCopiedCatalogLinksCommandTest extends TestCase
{
    use RefreshDatabase;

    private Location $sender;

    private Location $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->sender = Location::factory()->create();
        $this->receiver = Location::factory()->create();
    }

    private function category(Location $location, string $name, array $fields = []): Category
    {
        return Category::create([
            'location_id' => $location->id,
            'name' => $name,
            'custom_fields' => array_map(fn (string $field) => ['name' => $field, 'type' => 'text'], $fields),
        ]);
    }

    /** An item at the receiver carrying what a pre-#335 transfer copied from the sender. */
    private function receivedItem(array $customFieldValues = []): Item
    {
        return Item::factory()->create([
            'location_id' => $this->receiver->id,
            'custom_field_values' => $customFieldValues ?: null,
        ]);
    }

    private function runFix(array $options = []): \Illuminate\Testing\PendingCommand
    {
        $command = $this->artisan('items:fix-copied-catalog-links', $options);
        if (empty($options['--dry-run'])) {
            $command->expectsConfirmation('Do you want to apply these changes?', 'yes');
        }

        return $command;
    }

    public function test_reports_nothing_when_items_only_use_their_own_catalog(): void
    {
        $item = $this->receivedItem();
        $item->categories()->attach($this->category($this->receiver, 'Motors')->id);
        $item->vendors()->attach(Vendor::factory()->create(['location_id' => $this->receiver->id])->id);

        $this->artisan('items:fix-copied-catalog-links')
            ->expectsOutput("✅ No items carry another location's categories or vendors.")
            ->assertExitCode(0);
    }

    public function test_remaps_a_sender_category_to_the_receivers_category_of_the_same_name(): void
    {
        $senderMotors = $this->category($this->sender, 'Motors');
        $receiverMotors = $this->category($this->receiver, ' motors ');
        $item = $this->receivedItem();
        $item->categories()->attach($senderMotors->id);

        $this->runFix()->assertExitCode(0);

        $this->assertEquals([$receiverMotors->id], $item->fresh()->categories->pluck('id')->all());
    }

    public function test_detaches_a_sender_category_with_no_single_match_at_the_receiver(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project');
        $senderWheels = $this->category($this->sender, 'Wheels');
        $this->category($this->receiver, 'Wheels');
        $this->category($this->receiver, 'wheels'); // two matches: ambiguous, so detach
        $own = $this->category($this->receiver, 'Electronics');
        $item = $this->receivedItem();
        $item->categories()->attach([$senderSecret->id, $senderWheels->id, $own->id]);

        $this->runFix()->assertExitCode(0);

        $this->assertEquals([$own->id], $item->fresh()->categories->pluck('id')->all());
    }

    public function test_detaches_other_locations_local_vendors_and_keeps_global_and_own_vendors(): void
    {
        $senderLocal = Vendor::factory()->create(['location_id' => $this->sender->id]);
        $senderPendingGlobal = Vendor::factory()->pendingApproval()->create(['location_id' => $this->sender->id]);
        $global = Vendor::factory()->global()->create();
        $own = Vendor::factory()->create(['location_id' => $this->receiver->id]);
        $item = $this->receivedItem();
        $item->vendors()->attach([$senderLocal->id, $senderPendingGlobal->id, $global->id, $own->id]);

        $this->runFix()->assertExitCode(0);

        $this->assertEqualsCanonicalizing([$global->id, $own->id], $item->fresh()->vendors->pluck('id')->all());
    }

    public function test_keeps_only_custom_field_values_defined_by_the_categories_the_item_keeps(): void
    {
        $senderMotors = $this->category($this->sender, 'Motors', ['Voltage', 'Supplier contract']);
        $this->category($this->receiver, 'Motors', ['Voltage']);
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $item = $this->receivedItem(['Voltage' => '12', 'Supplier contract' => 'ACME-42', 'Codename' => 'Falcon']);
        $item->categories()->attach([$senderMotors->id, $senderSecret->id]);

        $this->runFix()->assertExitCode(0);

        $this->assertSame(['Voltage' => '12'], $item->fresh()->custom_field_values);
    }

    public function test_clears_custom_field_values_when_no_category_is_kept(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $item = $this->receivedItem(['Codename' => 'Falcon']);
        $item->categories()->attach($senderSecret->id);

        $this->runFix()->assertExitCode(0);

        $fresh = $item->fresh();
        $this->assertNull($fresh->custom_field_values);
        $this->assertCount(0, $fresh->categories);
    }

    public function test_logs_history_without_the_other_locations_names(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $senderVendor = Vendor::factory()->create(['location_id' => $this->sender->id, 'name' => 'Hidden Supplier']);
        $item = $this->receivedItem(['Codename' => 'Falcon']);
        $item->categories()->attach($senderSecret->id);
        $item->vendors()->attach($senderVendor->id);

        $this->runFix()->assertExitCode(0);

        $history = ItemHistory::where('item_id', $item->id)->sole();
        $this->assertSame('updated', $history->event_type);
        $this->assertSame($this->receiver->id, $history->location_id);
        $this->assertStringContainsString('1 category from another location', $history->notes);
        $this->assertStringContainsString('1 vendor from another location', $history->notes);
        $this->assertStringContainsString('1 custom field value', $history->notes);
        $serialized = $history->notes.json_encode($history->metadata);
        foreach (['Secret Project', 'Hidden Supplier', 'Codename', 'Falcon'] as $private) {
            $this->assertStringNotContainsString($private, $serialized);
        }
        $this->assertSame([$senderSecret->id], $history->metadata['removed_category_ids']);
        $this->assertSame([$senderVendor->id], $history->metadata['removed_vendor_ids']);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $senderVendor = Vendor::factory()->create(['location_id' => $this->sender->id]);
        $item = $this->receivedItem(['Codename' => 'Falcon']);
        $item->categories()->attach($senderSecret->id);
        $item->vendors()->attach($senderVendor->id);

        $this->artisan('items:fix-copied-catalog-links', ['--dry-run' => true])
            ->expectsOutput('To apply these changes, run without --dry-run')
            ->assertExitCode(0);

        $fresh = $item->fresh();
        $this->assertEquals([$senderSecret->id], $fresh->categories->pluck('id')->all());
        $this->assertEquals([$senderVendor->id], $fresh->vendors->pluck('id')->all());
        $this->assertSame(['Codename' => 'Falcon'], $fresh->custom_field_values);
        $this->assertSame(0, ItemHistory::count());
    }

    public function test_declining_the_confirmation_changes_nothing(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project');
        $item = $this->receivedItem();
        $item->categories()->attach($senderSecret->id);

        $this->artisan('items:fix-copied-catalog-links')
            ->expectsConfirmation('Do you want to apply these changes?', 'no')
            ->assertExitCode(0);

        $this->assertEquals([$senderSecret->id], $item->fresh()->categories->pluck('id')->all());
    }

    public function test_location_option_limits_the_fix_to_one_location(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project');
        $item = $this->receivedItem();
        $item->categories()->attach($senderSecret->id);

        $otherReceiver = Location::factory()->create();
        $otherItem = Item::factory()->create(['location_id' => $otherReceiver->id]);
        $otherItem->categories()->attach($senderSecret->id);

        $this->runFix(['--location-id' => $this->receiver->id])->assertExitCode(0);

        $this->assertCount(0, $item->fresh()->categories);
        $this->assertCount(1, $otherItem->fresh()->categories);
    }

    /** @return list<array<string, mixed>> The backup lines the live run wrote */
    private function backupRecords(): array
    {
        $files = Storage::disk('local')->files('fix-copied-catalog-links');
        $this->assertCount(1, $files);

        return array_map(
            fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode(PHP_EOL, Storage::disk('local')->get($files[0])))
        );
    }

    public function test_saves_what_it_removes_to_a_backup_file(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $receiverMotors = $this->category($this->receiver, 'Motors', ['Voltage']);
        $senderVendor = Vendor::factory()->create(['location_id' => $this->sender->id]);
        $item = $this->receivedItem(['Voltage' => '12', 'Codename' => 'Falcon']);
        $item->categories()->attach([$senderSecret->id, $receiverMotors->id]);
        $item->vendors()->attach($senderVendor->id, [
            'item_number' => 'IN-7', 'vendor_sku' => 'SKU-9', 'product_link' => 'https://example.com/p/9',
        ]);

        $this->runFix()->assertExitCode(0);

        $records = $this->backupRecords();
        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame($item->id, $record['item_id']);
        $this->assertSame([$senderSecret->id], array_column($record['removed_categories'], 'id'));
        $this->assertSame($senderVendor->id, $record['removed_vendor_links'][0]['vendor_id']);
        $this->assertSame('IN-7', $record['removed_vendor_links'][0]['item_number']);
        $this->assertSame('SKU-9', $record['removed_vendor_links'][0]['vendor_sku']);
        $this->assertSame('https://example.com/p/9', $record['removed_vendor_links'][0]['product_link']);
        $this->assertSame(['Codename' => 'Falcon'], $record['removed_custom_field_values']);
        $this->assertSame(['Voltage' => '12', 'Codename' => 'Falcon'], $record['custom_field_values_before']);
        $this->assertSame(['Voltage' => '12'], $record['custom_field_values_after']);
    }

    public function test_dry_run_writes_no_backup_file(): void
    {
        $item = $this->receivedItem();
        $item->categories()->attach($this->category($this->sender, 'Secret Project')->id);

        $this->runFix(['--dry-run' => true])->assertExitCode(0);

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_keeps_edits_made_after_the_changes_were_listed(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $receiverMotors = $this->category($this->receiver, 'Motors', ['Voltage']);
        $item = $this->receivedItem(['Voltage' => '12', 'Codename' => 'Falcon']);
        $item->categories()->attach([$senderSecret->id, $receiverMotors->id]);

        // Someone edits the item after the command lists its changes (while the prompt is open).
        $edited = false;
        Item::retrieved(function (Item $retrieved) use ($item, &$edited) {
            if (! $edited && $retrieved->id === $item->id) {
                $edited = true;
                DB::table('items')->where('id', $item->id)
                    ->update(['custom_field_values' => json_encode(['Voltage' => '24', 'Codename' => 'Falcon'])]);
            }
        });

        $this->runFix()->assertExitCode(0);

        $this->assertTrue($edited);
        $this->assertSame(['Voltage' => '24'], $item->fresh()->custom_field_values);
    }

    public function test_cleans_field_values_left_on_a_received_item_whose_sender_category_is_gone(): void
    {
        $receiverMotors = $this->category($this->receiver, 'Motors', ['Voltage']);
        $item = $this->receivedItem(['Voltage' => '12', 'Codename' => 'Falcon']);
        $item->categories()->attach($receiverMotors->id);
        TransferItem::factory()->create(['destination_item_id' => $item->id, 'merged' => false]);

        $this->runFix()->assertExitCode(0);

        $this->assertSame(['Voltage' => '12'], $item->fresh()->custom_field_values);
    }

    public function test_leaves_field_values_on_items_a_transfer_did_not_create(): void
    {
        $receiverMotors = $this->category($this->receiver, 'Motors', ['Voltage']);
        $merged = $this->receivedItem(['Voltage' => '12', 'Notes field' => 'kept']);
        $merged->categories()->attach($receiverMotors->id);
        TransferItem::factory()->create(['destination_item_id' => $merged->id, 'merged' => true]);
        $neverTransferred = $this->receivedItem(['Voltage' => '5', 'Notes field' => 'kept']);
        $neverTransferred->categories()->attach($receiverMotors->id);

        $this->artisan('items:fix-copied-catalog-links')
            ->expectsOutput("✅ No items carry another location's categories or vendors.")
            ->assertExitCode(0);

        $this->assertSame(['Voltage' => '12', 'Notes field' => 'kept'], $merged->fresh()->custom_field_values);
        $this->assertSame(['Voltage' => '5', 'Notes field' => 'kept'], $neverTransferred->fresh()->custom_field_values);
    }

    public function test_leaves_the_senders_own_items_alone(): void
    {
        $senderSecret = $this->category($this->sender, 'Secret Project', ['Codename']);
        $senderVendor = Vendor::factory()->create(['location_id' => $this->sender->id]);
        $sourceItem = Item::factory()->create([
            'location_id' => $this->sender->id,
            'custom_field_values' => ['Codename' => 'Falcon'],
        ]);
        $sourceItem->categories()->attach($senderSecret->id);
        $sourceItem->vendors()->attach($senderVendor->id);

        $this->artisan('items:fix-copied-catalog-links')
            ->expectsOutput("✅ No items carry another location's categories or vendors.")
            ->assertExitCode(0);

        $this->assertSame(['Codename' => 'Falcon'], $sourceItem->fresh()->custom_field_values);
    }
}
