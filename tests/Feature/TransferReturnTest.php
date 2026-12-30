<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TransferRejectedNotification;
use App\Notifications\TransferReturnWithdrawnNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cancelling a transfer both sides approved (#231). Approval has already taken the sender's
 * stock and applied the charge, so the receiver's cancel creates a return transfer back to
 * the sender. Accepting it puts the stock back and reverses the charge; rejecting it leaves
 * the items with the receiver and refunds nothing.
 */
class TransferReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $userA;

    private User $userB;

    private Location $locationA;

    private Location $locationB;

    private TrustRelationship $relationship;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userA = User::factory()->create();
        $this->userB = User::factory()->create();
        $this->locationA = Location::factory()->create(['name' => 'Location A', 'require_transfer_approval' => true]);
        $this->locationB = Location::factory()->create(['name' => 'Location B', 'require_transfer_approval' => true]);
        $this->locationA->addUser($this->userA, 'admin');
        $this->locationB->addUser($this->userB, 'admin');

        $this->relationship = TrustRelationship::create([
            'requester_location_id' => $this->locationA->id,
            'requested_location_id' => $this->locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0.00,
            'requester_charge_setting' => 'always',
        ]);
    }

    /**
     * A sends 10 of the item to B through the real flow; B approves, so A's stock is taken
     * and B is charged 10 × $5.
     */
    private function approvedTransfer(Item $item, ?callable $beforeApproval = null, string $type = 'permanent'): Transfer
    {
        $this->actingAs($this->userA)->post(route('locations.transfers.store', $this->locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $this->locationB->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'transfer_type' => $type,
        ] + ($type === 'loan' ? ['expected_return_at' => now()->addWeek()->toDateString()] : []));
        $transfer = Transfer::where('source_location_id', $this->locationA->id)->latest('id')->firstOrFail();

        if ($beforeApproval) {
            $beforeApproval($transfer);
        }

        $this->actingAs($this->userB)->post(route('locations.transfers.receiver-approve', [$this->locationB, $transfer]));

        $transfer->refresh();
        $this->assertSame('approved', $transfer->status);
        // Loans don't take stock or charge anything on approval.
        $this->assertSame($type === 'loan' ? 20 : 10, $item->fresh()->quantity_on_hand);
        $this->assertEquals($type === 'loan' ? 0.00 : 50.00, $this->balanceOfA());

        return $transfer;
    }

    private function balanceOfA(): float
    {
        return (float) $this->relationship->fresh()->getBalanceForLocation($this->locationA->id);
    }

    private function cancelAsReceiver(Transfer $transfer): Transfer
    {
        $this->actingAs($this->userB)->post(route('locations.transfers.cancel', [$this->locationB, $transfer]))
            ->assertSessionHas('success');

        return Transfer::where('return_of_transfer_id', $transfer->id)->firstOrFail();
    }

    public function test_receiver_cancelling_an_approved_transfer_requests_a_return(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);

        $return = $this->cancelAsReceiver($transfer);

        $this->assertSame('pending', $return->status);
        $this->assertSame($this->locationB->id, $return->source_location_id);
        $this->assertSame($this->locationA->id, $return->destination_location_id);
        $this->assertNotNull($return->sender_approved_at);
        $this->assertNull($return->receiver_approved_at);
        $this->assertEquals(50.00, $return->charge_amount);

        $line = $return->transferItems->sole();
        $this->assertNull($line->source_item_id);
        $this->assertSame($item->id, $line->destination_item_id);
        $this->assertSame(10, $line->quantity);
        $this->assertSame($item->name, $line->source_item_name);
        $this->assertSame(5.0, (float) $line->charged_unit_price);

        // Nothing moves until the sender decides.
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(10, $item->fresh()->quantity_on_hand);
        $this->assertEquals(50.00, $this->balanceOfA());
    }

    public function test_accepting_the_return_puts_the_stock_back_and_reverses_the_charge(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        // A price change since doesn't matter: exactly what was charged goes back.
        $item->update(['price' => 8.00]);

        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('success');

        $this->assertSame(20, $item->fresh()->quantity_on_hand);
        $this->assertEquals(0.00, $this->balanceOfA());
        $this->assertSame('cancelled', $transfer->fresh()->status);

        $return->refresh();
        $this->assertSame('completed', $return->status);
        $this->assertNotNull($return->completed_at);
        $this->assertNotNull($return->trust_relationship_transaction_id);
    }

    public function test_rejecting_the_return_leaves_the_items_with_the_receiver(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        $this->actingAs($this->userA)->post(route('locations.transfers.reject', [$this->locationA, $return]))
            ->assertSessionHas('success');

        $this->assertSame('rejected', $return->fresh()->status);
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(10, $item->fresh()->quantity_on_hand);
        $this->assertEquals(50.00, $this->balanceOfA());

        // B can now complete the original transfer and keeps the items.
        $this->actingAs($this->userB)->post(route('locations.transfers.complete', [$this->locationB, $transfer]), [
            'completion_option' => 'create_new',
            'new_item_name' => 'Received Item',
        ])->assertSessionHasNoErrors();

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame(10, Item::where('location_id', $this->locationB->id)->sole()->quantity_on_hand);
    }

    public function test_the_return_goes_back_to_the_storage_location_the_stock_left_from(): void
    {
        $this->locationA->update(['storage_location_mode' => 'hierarchy']);
        $pit = $this->locationA->storageLocations()->create(['name' => 'Pit', 'sort_order' => 0]);
        $backstock = $this->locationA->storageLocations()->create(['name' => 'Backstock', 'sort_order' => 1]);

        $item = $this->locationA->items()->create([
            'name' => 'Spare Belt',
            'price' => 5.00,
            'quantity_on_hand' => 20,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 5],
            $backstock->id => ['quantity' => 15],
        ]);

        $transfer = $this->approvedTransfer($item, fn (Transfer $transfer) => $transfer->transferItems()->update(['source_storage_location_id' => $backstock->id]));
        $this->assertSame(5, $item->storageLocations()->find($backstock->id)->pivot->quantity);

        $return = $this->cancelAsReceiver($transfer);
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]));

        $item->refresh();
        $this->assertSame(20, $item->quantity_on_hand);
        $this->assertSame(5, $item->storageLocations()->find($pit->id)->pivot->quantity);
        $this->assertSame(15, $item->storageLocations()->find($backstock->id)->pivot->quantity);
    }

    public function test_the_original_cannot_be_completed_or_cancelled_again_while_the_return_is_pending(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $this->cancelAsReceiver($transfer);

        $this->actingAs($this->userB)->post(route('locations.transfers.complete', [$this->locationB, $transfer]), [
            'completion_option' => 'create_new',
            'new_item_name' => 'Received Item',
        ])->assertSessionHasErrors('error');
        $this->assertSame('approved', $transfer->fresh()->status);

        $this->actingAs($this->userB)->post(route('locations.transfers.cancel', [$this->locationB, $transfer]))
            ->assertSessionHas('error');
        $this->assertSame(1, Transfer::where('return_of_transfer_id', $transfer->id)->count());
    }

    public function test_a_return_is_only_accepted_once_and_never_through_the_normal_approval(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        $this->actingAs($this->userA)->post(route('locations.transfers.receiver-approve', [$this->locationA, $return]))
            ->assertSessionHasErrors('error');
        $this->assertSame('pending', $return->fresh()->status);

        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]));
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('error');

        $this->assertSame(20, $item->fresh()->quantity_on_hand);
        $this->assertEquals(0.00, $this->balanceOfA());
    }

    public function test_only_the_location_getting_the_items_back_can_accept_the_return(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        $this->actingAs($this->userB)->post(route('locations.transfers.accept-return', [$this->locationB, $return]))
            ->assertSessionHas('error');

        $this->assertSame('pending', $return->fresh()->status);
        $this->assertSame(10, $item->fresh()->quantity_on_hand);
    }

    public function test_the_sender_cannot_cancel_an_approved_transfer(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);

        $this->actingAs($this->userA)->post(route('locations.transfers.cancel', [$this->locationA, $transfer]))
            ->assertSessionHas('error');

        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(0, Transfer::where('return_of_transfer_id', $transfer->id)->count());
    }

    public function test_a_return_cannot_be_accepted_once_its_item_was_deleted(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        $item->delete();

        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, "{$item->name} was deleted from your inventory"));

        // Nothing changed: no refund without the stock, and A can still reject the return.
        $this->assertSame('pending', $return->fresh()->status);
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertEquals(50.00, $this->balanceOfA());
        $this->assertSame(10, Item::withTrashed()->find($item->id)->quantity_on_hand);
    }

    #[DataProvider('linesThatTookStock')]
    public function test_the_same_item_on_two_lines_gets_back_what_approval_took(bool $firstLineOnly): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);

        $this->actingAs($this->userA)->post(route('locations.transfers.store', $this->locationA), [
            'direction' => 'outgoing',
            'other_location_id' => $this->locationB->id,
            'items' => [
                ['item_id' => $item->id, 'quantity' => 4, 'transfer_type' => 'permanent'],
                ['item_id' => $item->id, 'quantity' => 3, 'transfer_type' => 'permanent'],
            ],
        ]);
        $transfer = Transfer::where('source_location_id', $this->locationA->id)->latest('id')->firstOrFail();
        $this->assertCount(2, $transfer->transferItems);

        $this->actingAs($this->userB)->post(route('locations.transfers.receiver-approve', [$this->locationB, $transfer]));
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(13, $item->fresh()->quantity_on_hand);
        if ($firstLineOnly) {
            // Approved when only the first line of an item took stock.
            $transfer->transferItems()->latest('id')->first()->update(['stock_taken' => []]);
            $item->update(['quantity_on_hand' => 16]);
        }
        $balanceAfterApproval = $this->balanceOfA();

        $return = $this->cancelAsReceiver($transfer);
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('success');

        $this->assertSame(20, $item->fresh()->quantity_on_hand);
        $this->assertEquals(0.00, $this->balanceOfA());
        $this->assertNotEquals(0.00, $balanceAfterApproval);
    }

    public static function linesThatTookStock(): array
    {
        return ['both lines' => [false], 'only the first line' => [true]];
    }

    public function test_split_stock_goes_back_to_the_locations_it_was_taken_from(): void
    {
        $this->locationA->update(['storage_location_mode' => 'hierarchy']);
        $pit = $this->locationA->storageLocations()->create(['name' => 'Pit', 'sort_order' => 0]);
        $backstock = $this->locationA->storageLocations()->create(['name' => 'Backstock', 'sort_order' => 1]);

        $item = $this->locationA->items()->create([
            'name' => 'Spare Belt',
            'price' => 5.00,
            'quantity_on_hand' => 20,
            'consumable' => false,
            'quantity_split_by_location' => true,
        ]);
        $item->storageLocations()->attach([
            $pit->id => ['quantity' => 5],
            $backstock->id => ['quantity' => 15],
        ]);

        // No source storage location chosen: approval picks where to take the 10 from.
        $transfer = $this->approvedTransfer($item);
        $taken = $transfer->transferItems->sole()->fresh()->stock_taken;
        $this->assertSame(10, array_sum(array_column($taken, 'quantity')));

        $return = $this->cancelAsReceiver($transfer);
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('success');

        $item->refresh();
        $this->assertSame(20, $item->quantity_on_hand);
        $this->assertSame(5, $item->storageLocations()->find($pit->id)->pivot->quantity);
        $this->assertSame(15, $item->storageLocations()->find($backstock->id)->pivot->quantity);
    }

    public function test_a_line_approved_before_stock_was_recorded_still_returns_its_quantity(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $transfer->transferItems()->update(['stock_taken' => null]);

        $return = $this->cancelAsReceiver($transfer);
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('success');

        $this->assertSame(20, $item->fresh()->quantity_on_hand);
    }

    public function test_a_returned_loan_cannot_be_marked_as_returned_again(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item, type: 'loan');
        $this->assertSame(20, $item->fresh()->quantity_on_hand);

        $return = $this->cancelAsReceiver($transfer);
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('success');
        $this->assertSame(20, $item->fresh()->quantity_on_hand);
        // Closed, so nothing lists it as an open loan from B to A.
        $this->assertNotNull($return->transferItems()->sole()->actual_return_at);

        // Even with the line still open, a return is never a loan to give back.
        $return->transferItems()->update(['actual_return_at' => null]);
        $this->actingAs($this->userB)->post(route('locations.transfers.return', [$this->locationB, $return]))
            ->assertSessionHasErrors('error');
        $this->assertSame(20, $item->fresh()->quantity_on_hand);
    }

    public function test_the_receiver_can_withdraw_a_pending_return_and_complete_the_original(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        Notification::fake();
        $this->actingAs($this->userB)->get(route('locations.transfers.show', [$this->locationB, $return]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canWithdrawReturn', true)->where('canAcceptReturn', false));
        $this->actingAs($this->userB)->post(route('locations.transfers.withdraw-return', [$this->locationB, $return]))
            ->assertRedirect(route('locations.transfers.show', [$this->locationB, $transfer]))
            ->assertSessionHas('success');

        // The return is closed and nothing moved.
        $this->assertSame('cancelled', $return->fresh()->status);
        $this->assertSame('approved', $transfer->fresh()->status);
        $this->assertSame(10, $item->fresh()->quantity_on_hand);
        $this->assertEquals(50.00, $this->balanceOfA());

        // Recorded and announced as withdrawn, not as a rejection.
        $this->assertDatabaseHas('item_history', ['item_id' => $item->id, 'event_type' => 'transfer_return_withdrawn']);
        $this->assertDatabaseMissing('item_history', ['item_id' => $item->id, 'event_type' => 'transfer_rejected']);
        Notification::assertSentTo($this->userA, TransferReturnWithdrawnNotification::class, function ($notification) use ($transfer) {
            $this->assertSame("Location B withdrew the return of transfer #{$transfer->id}.", $notification->toArray($this->userA)['message']);
            $this->assertSame('Return Withdrawn by Location B', $notification->toMail($this->userA)->subject);

            return true;
        });
        Notification::assertNotSentTo($this->userA, TransferRejectedNotification::class);

        // A can't answer it any more.
        $this->actingAs($this->userA)->post(route('locations.transfers.accept-return', [$this->locationA, $return]))
            ->assertSessionHas('error');
        $this->actingAs($this->userA)->post(route('locations.transfers.reject', [$this->locationA, $return]))
            ->assertSessionHas('error');
        $this->assertSame(10, $item->fresh()->quantity_on_hand);

        $this->actingAs($this->userB)->post(route('locations.transfers.complete', [$this->locationB, $transfer]), [
            'completion_option' => 'create_new',
            'new_item_name' => 'Received Item',
        ])->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    public function test_each_side_only_gets_its_own_way_to_close_a_return(): void
    {
        $item = Item::factory()->create(['location_id' => $this->locationA->id, 'price' => 5.00, 'quantity_on_hand' => 20]);
        $transfer = $this->approvedTransfer($item);
        $return = $this->cancelAsReceiver($transfer);

        // A accepts or rejects: no cancel button, and no cancelling or withdrawing by request.
        $this->actingAs($this->userA)->get(route('locations.transfers.show', [$this->locationA, $return]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canCancel', false)
                ->where('canAcceptReturn', true)
                ->where('canWithdrawReturn', false));
        foreach (['cancel', 'withdraw-return'] as $action) {
            $this->actingAs($this->userA)->post(route("locations.transfers.{$action}", [$this->locationA, $return]))
                ->assertSessionHas('error');
        }

        // B withdraws; it doesn't reject its own return.
        $this->actingAs($this->userB)->post(route('locations.transfers.reject', [$this->locationB, $return]))
            ->assertSessionHas('error');

        $this->assertSame('pending', $return->fresh()->status);
    }
}
