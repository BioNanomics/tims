<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The sender chooses which storage location a requested item comes from when approving. */
class TransferTakeFromTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;

    private User $receiver;

    private Location $source;

    private Location $destination;

    private StorageLocation $organizer;

    private StorageLocation $drawer;

    private Item $rivets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->sender = User::factory()->create();
        $this->receiver = User::factory()->create();
        $this->source = Location::factory()->create(['require_transfer_approval' => true]);
        $this->destination = Location::factory()->create(['require_transfer_approval' => true]);
        $this->source->addUser($this->sender, 'admin');
        $this->destination->addUser($this->receiver, 'admin');
        TrustRelationship::create([
            'requester_location_id' => $this->source->id,
            'requested_location_id' => $this->destination->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
        ]);

        $this->organizer = StorageLocation::create(['location_id' => $this->source->id, 'name' => 'Organizer', 'type' => 'bin']);
        $this->drawer = StorageLocation::create(['location_id' => $this->source->id, 'name' => 'Drawer', 'type' => 'bin']);
        $this->rivets = Item::factory()->create([
            'location_id' => $this->source->id, 'name' => 'Rivet', 'price' => 0.05, 'quantity_on_hand' => 672, 'quantity_split_by_location' => true,
        ]);
        $this->rivets->storageLocations()->attach([
            $this->organizer->id => ['quantity' => 72],
            $this->drawer->id => ['quantity' => 600],
        ]);
    }

    /** The receiver asks for rivets through the real flow; returns its one line. */
    private function requestRivets(int $quantity, string $type = 'permanent'): TransferItem
    {
        $this->actingAs($this->receiver)->post(route('locations.transfers.store', $this->destination), [
            'direction' => 'incoming',
            'other_location_id' => $this->source->id,
            'items' => [['item_id' => $this->rivets->id, 'quantity' => $quantity, 'transfer_type' => $type]],
        ])->assertSessionHasNoErrors();

        return TransferItem::where('source_item_id', $this->rivets->id)->latest('id')->firstOrFail();
    }

    private function approve(Transfer $transfer, array $choices)
    {
        return $this->actingAs($this->sender)->post(route('locations.transfers.sender-approve', [$this->source, $transfer]), [
            'source_storage_location_ids' => $choices,
        ]);
    }

    private function assertStock(int $organizer, int $drawer): void
    {
        $rivets = $this->rivets->fresh();
        $this->assertEquals([$this->organizer->id => $organizer, $this->drawer->id => $drawer], $rivets->pivotQuantities());
        $this->assertSame($organizer + $drawer, $rivets->quantity_on_hand);
    }

    public function test_a_request_takes_from_the_location_the_sender_chooses(): void
    {
        $line = $this->requestRivets(20);

        $this->approve($line->transfer, [$line->id => $this->organizer->id])->assertSessionHasNoErrors();

        $this->assertSame('approved', $line->transfer->fresh()->status);
        $this->assertSame($this->organizer->id, $line->fresh()->source_storage_location_id);
        $this->assertStock(52, 600);
    }

    public function test_the_choice_is_kept_when_the_receiver_still_has_to_accept_a_price(): void
    {
        $line = $this->requestRivets(20);

        $this->actingAs($this->sender)->post(route('locations.transfers.sender-approve', [$this->source, $line->transfer]), [
            'override_price' => 5,
            'source_storage_location_ids' => [$line->id => $this->organizer->id],
        ])->assertSessionHasNoErrors();
        $this->assertStock(72, 600);

        $this->actingAs($this->receiver)->post(route('locations.transfers.approve-price-override', [$this->destination, $line->transfer]))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $line->transfer->fresh()->status);
        $this->assertStock(52, 600);
    }

    private function split(Transfer $transfer, array $splits)
    {
        return $this->actingAs($this->sender)->post(route('locations.transfers.sender-approve', [$this->source, $transfer]), ['source_splits' => $splits]);
    }

    public function test_one_line_can_be_split_between_locations_and_returned_to_them(): void
    {
        $line = $this->requestRivets(75);

        $this->split($line->transfer, [$line->id => [$this->organizer->id => 25, $this->drawer->id => 50]])->assertSessionHasNoErrors();

        $this->assertSame('approved', $line->transfer->fresh()->status);
        $this->assertSame(1, $line->transfer->transferItems()->count());
        $this->assertStock(47, 550);

        $transfers = app(TransferService::class);
        $transfers->acceptReturn($transfers->requestReturn($line->transfer->fresh(), $this->receiver)->fresh(), $this->sender);
        $this->assertStock(72, 600);
    }

    public function test_a_split_reserves_its_share_while_the_receiver_considers_a_price(): void
    {
        $line = $this->requestRivets(75);
        $this->actingAs($this->sender)->post(route('locations.transfers.sender-approve', [$this->source, $line->transfer]), [
            'override_price' => 9,
            'source_splits' => [$line->id => [$this->organizer->id => 25, $this->drawer->id => 50]],
        ])->assertSessionHasNoErrors();

        $this->assertStock(72, 600);
        foreach ([$this->rivets->fresh(), Item::with(Item::eagerLoadBundleForAvailableQuantity())->find($this->rivets->id)] as $rivets) {
            $this->assertSame(47, $rivets->availableQuantityAt($this->organizer));
            $this->assertSame(550, $rivets->availableQuantityAt($this->drawer));
        }

        $this->actingAs($this->receiver)->post(route('locations.transfers.approve-price-override', [$this->destination, $line->transfer]))
            ->assertSessionHasNoErrors();
        $this->assertStock(47, 550);
    }

    public function test_a_split_with_everything_at_one_location_is_a_plain_choice(): void
    {
        $line = $this->requestRivets(20);

        $this->split($line->transfer, [$line->id => [$this->organizer->id => 20, $this->drawer->id => 0]])->assertSessionHasNoErrors();

        $this->assertSame($this->organizer->id, $line->fresh()->source_storage_location_id);
        $this->assertNull($line->fresh()->source_split);
        $this->assertStock(52, 600);
    }

    public function test_refuses_a_split_that_does_not_add_up_or_takes_too_much(): void
    {
        $line = $this->requestRivets(75);
        $refused = [
            'add up to 70' => [$this->organizer->id => 20, $this->drawer->id => 50],
            'Only 72' => [$this->organizer->id => 74, $this->drawer->id => 1],
        ];

        foreach ($refused as $message => $amounts) {
            $this->split($line->transfer, [$line->id => $amounts])->assertSessionHasErrors("source_storage_location_ids.{$line->id}");
            $this->assertStringContainsString($message, session('errors')->first());
        }
        $this->split($line->transfer, [$line->id => [$this->organizer->id => -5, $this->drawer->id => 80]])->assertSessionHasErrors();

        $this->assertSame('pending', $line->transfer->fresh()->status);
        $this->assertNull($line->fresh()->source_split);
        $this->assertStock(72, 600);
    }

    public function test_a_loan_comes_from_one_location(): void
    {
        $line = $this->requestRivets(75, 'loan');

        $this->actingAs($this->sender)->get(route('locations.transfers.show', [$this->source, $line->transfer]))
            ->assertInertia(fn ($page) => $page->where('sourceStorageLines.0.can_split', false));
        $this->split($line->transfer, [$line->id => [$this->organizer->id => 25, $this->drawer->id => 50]])
            ->assertSessionHasErrors("source_storage_location_ids.{$line->id}");
    }

    public function test_choosing_automatic_can_take_from_several_locations(): void
    {
        $line = $this->requestRivets(650);

        $this->approve($line->transfer, [$line->id => null])->assertSessionHasNoErrors();

        $this->assertStock(22, 0);
    }

    public function test_approving_without_a_choice_still_works(): void
    {
        $line = $this->requestRivets(20);

        $this->approve($line->transfer, [])->assertSessionHasNoErrors();

        $this->assertStock(72, 580);
    }

    public function test_refuses_a_location_without_enough_or_that_is_not_the_items(): void
    {
        $line = $this->requestRivets(100);
        $error = "source_storage_location_ids.{$line->id}";
        $elsewhere = StorageLocation::create(['location_id' => $this->source->id, 'name' => 'Elsewhere', 'type' => 'bin']);

        foreach ([$this->organizer->id, $elsewhere->id] as $refused) {
            $this->approve($line->transfer, [$line->id => $refused])->assertSessionHasErrors($error);
        }

        $this->drawer->update(['type' => StorageLocation::TYPE_ROBOT]);
        $this->approve($line->transfer, [$line->id => $this->drawer->id])->assertSessionHas('errors');

        $this->assertSame('pending', $line->transfer->fresh()->status);
        $this->assertNull($line->transfer->fresh()->sender_approved_at);
        $this->assertNull($line->fresh()->source_storage_location_id);
        $this->assertStock(72, 600);
    }

    public function test_a_location_already_on_the_line_does_not_count_against_itself(): void
    {
        $line = $this->requestRivets(72);
        $line->update(['source_storage_location_id' => $this->organizer->id]);

        $this->actingAs($this->sender)->get(route('locations.transfers.show', [$this->source, $line->transfer]))
            ->assertInertia(fn ($page) => $page
                ->where('sourceStorageLines.0.source_storage_location_id', $this->organizer->id)
                ->where('sourceStorageLines.0.choices.1.quantity', 72));

        $this->approve($line->transfer, [$line->id => $this->organizer->id])->assertSessionHasNoErrors();
        $this->assertStock(0, 600);
    }

    public function test_one_transfer_can_take_the_same_item_from_two_locations(): void
    {
        $line = $this->requestRivets(70);
        $second = $line->replicate();
        $second->fill(['quantity' => 10])->save();

        // 70 + 10 is more than the organizer has.
        $this->approve($line->transfer, [$line->id => $this->organizer->id, $second->id => $this->organizer->id])
            ->assertSessionHasErrors("source_storage_location_ids.{$second->id}");
        $this->assertStock(72, 600);

        $this->approve($line->transfer, [$line->id => $this->organizer->id, $second->id => $this->drawer->id])->assertSessionHasNoErrors();
        $this->assertStock(2, 590);
    }

    public function test_lines_of_one_item_cannot_add_up_to_more_than_there_is(): void
    {
        $line = $this->requestRivets(400);
        $line->replicate()->save();

        $this->approve($line->transfer, [])->assertSessionHasErrors('error');
        $this->assertStock(72, 600);
    }

    public function test_the_transfer_page_offers_the_choice_only_to_the_approving_sender(): void
    {
        $line = $this->requestRivets(20);
        $show = fn (User $user, Location $location) => $this->actingAs($user)->get(route('locations.transfers.show', [$location, $line->transfer]));

        $show($this->sender, $this->source)->assertInertia(fn ($page) => $page
            ->has('sourceStorageLines', 1)
            ->where('sourceStorageLines.0.id', $line->id)
            ->where('sourceStorageLines.0.item_name', 'Rivet')
            ->where('sourceStorageLines.0.quantity', 20)
            ->where('sourceStorageLines.0.source_storage_location_id', $this->drawer->id)
            ->where('sourceStorageLines.0.choices.0.quantity', 600)
            ->where('sourceStorageLines.0.choices.1.path', 'Organizer')
            ->where('sourceStorageLines.0.choices.1.quantity', 72));
        $show($this->receiver, $this->destination)->assertInertia(fn ($page) => $page->has('sourceStorageLines', 0));

        $line->update(['quantity' => 650]);
        $show($this->sender, $this->source)->assertInertia(fn ($page) => $page->where('sourceStorageLines.0.source_storage_location_id', null));
    }
}
