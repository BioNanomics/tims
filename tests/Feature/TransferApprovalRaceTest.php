<?php

namespace Tests\Feature;

use App\Http\Controllers\TransferApprovalController;
use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Two approvals of the same transfer can be in flight at once (a double-click, or two
 * managers approving together). Each test loads the transfer before the first approval
 * lands, then replays the approval with that stale copy: what a second request that
 * read the row before the first one committed would see.
 */
class TransferApprovalRaceTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;

    private User $receiver;

    private Location $source;

    private Location $destination;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = User::factory()->create();
        $this->receiver = User::factory()->create();
        $this->source = Location::factory()->create(['name' => 'Source', 'require_transfer_approval' => true]);
        $this->destination = Location::factory()->create(['name' => 'Destination', 'require_transfer_approval' => true]);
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

        $this->item = Item::factory()->create([
            'location_id' => $this->source->id,
            'name' => 'Widget',
            'price' => 5.00,
            'quantity_on_hand' => 10,
            'quantity_split_by_location' => false,
        ]);
    }

    public function test_a_second_sender_approval_in_flight_does_not_complete_the_transfer_again(): void
    {
        $transfer = $this->receiverRequests(8);
        $transfer->update(['completion_option' => 'create_new']);
        $stale = $this->staleCopy($transfer);

        $this->actingAs($this->sender)
            ->post(route('locations.transfers.sender-approve', [$this->source, $transfer]))
            ->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->fresh()->status);

        $this->approveAgain('senderApprove', $this->sender, $this->source, $stale);

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame(2, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(1, $this->destination->items()->where('name', 'Widget')->count());
        $this->assertSame(8, (int) $this->destination->items()->sum('quantity_on_hand'));
    }

    public function test_a_second_receiver_approval_in_flight_does_not_complete_the_transfer_again(): void
    {
        $transfer = $this->senderOffers(8);
        $stale = $this->staleCopy($transfer);
        $receipt = ['completion_option' => 'create_new'];

        $this->actingAs($this->receiver)
            ->post(route('locations.transfers.receiver-approve', [$this->destination, $transfer]), $receipt)
            ->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->fresh()->status);

        $this->approveAgain('receiverApprove', $this->receiver, $this->destination, $stale, $receipt);

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame(2, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(1, $this->destination->items()->where('name', 'Widget')->count());
        $this->assertSame(8, (int) $this->destination->items()->sum('quantity_on_hand'));
    }

    public function test_sender_approval_checks_stock_as_it_is_when_the_transfer_is_approved(): void
    {
        $transfer = $this->receiverRequests(8);
        // The request loaded the item while it still had 10 on hand...
        $stale = $this->staleCopy($transfer);
        // ...and before it got to approve, 6 were used elsewhere.
        $this->item->adjustQuantity(-6, 'Used on the robot');

        $this->approveAgain('senderApprove', $this->sender, $this->source, $stale);

        $this->assertErrorContains('only 4 units available');
        $this->assertSame('pending', $transfer->fresh()->status);
        $this->assertNull($transfer->fresh()->sender_approved_at);
        $this->assertSame(4, $this->item->fresh()->quantity_on_hand);
    }

    public function test_receiver_approval_refuses_when_the_source_no_longer_has_the_stock(): void
    {
        $transfer = $this->senderOffers(8);
        // After the sender approved, 6 were used elsewhere.
        $this->item->adjustQuantity(-6, 'Used on the robot');

        $this->actingAs($this->receiver)
            ->post(route('locations.transfers.receiver-approve', [$this->destination, $transfer]))
            ->assertSessionHasErrors('error');

        $this->assertErrorContains('only 4 units available');
        $this->assertSame('pending', $transfer->fresh()->status);
        $this->assertNull($transfer->fresh()->receiver_approved_at);
        $this->assertSame(4, $this->item->fresh()->quantity_on_hand);
    }

    public function test_a_second_price_override_approval_in_flight_does_not_complete_the_transfer_again(): void
    {
        $transfer = $this->receiverRequests(8);
        $transfer->update(['completion_option' => 'create_new']);
        $this->actingAs($this->sender)
            ->post(route('locations.transfers.sender-approve', [$this->source, $transfer]), ['override_price' => 30])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $transfer->fresh()->awaiting_price_override_approval);
        $stale = $this->staleCopy($transfer);

        $this->actingAs($this->receiver)
            ->post(route('locations.transfers.approve-price-override', [$this->destination, $transfer]))
            ->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->fresh()->status);

        $this->approveAgain('approvePriceOverride', $this->receiver, $this->destination, $stale);

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertSame(2, $this->item->fresh()->quantity_on_hand);
        $this->assertSame(1, $this->destination->items()->where('name', 'Widget')->count());
    }

    public function test_price_override_approval_refuses_when_the_source_no_longer_has_the_stock(): void
    {
        $transfer = $this->receiverRequests(8);
        $this->actingAs($this->sender)
            ->post(route('locations.transfers.sender-approve', [$this->source, $transfer]), ['override_price' => 30])
            ->assertSessionHasNoErrors();
        // While the receiver considered the new price, 6 were used elsewhere.
        $this->item->adjustQuantity(-6, 'Used on the robot');

        $this->actingAs($this->receiver)
            ->post(route('locations.transfers.approve-price-override', [$this->destination, $transfer]))
            ->assertSessionHasErrors('error');

        $this->assertErrorContains('only 4 units available');
        $this->assertSame('pending', $transfer->fresh()->status);
        $this->assertTrue((bool) $transfer->fresh()->awaiting_price_override_approval);
        $this->assertSame(4, $this->item->fresh()->quantity_on_hand);
    }

    /** The destination asks the source for stock; the receiver's side is approved on creation. */
    private function receiverRequests(int $quantity): Transfer
    {
        $this->actingAs($this->receiver)->post(route('locations.transfers.store', $this->destination), [
            'direction' => 'incoming',
            'other_location_id' => $this->source->id,
            'item_id' => $this->item->id,
            'quantity' => $quantity,
            'transfer_type' => 'permanent',
        ])->assertSessionHasNoErrors();

        $transfer = Transfer::latest('id')->firstOrFail();
        $this->assertNotNull($transfer->receiver_approved_at);
        $this->assertNull($transfer->sender_approved_at);

        return $transfer;
    }

    /** The source offers stock to the destination; the sender's side is approved on creation. */
    private function senderOffers(int $quantity): Transfer
    {
        $this->actingAs($this->sender)->post(route('locations.transfers.store', $this->source), [
            'direction' => 'outgoing',
            'other_location_id' => $this->destination->id,
            'item_id' => $this->item->id,
            'quantity' => $quantity,
            'transfer_type' => 'permanent',
        ])->assertSessionHasNoErrors();

        $transfer = Transfer::latest('id')->firstOrFail();
        $this->assertNotNull($transfer->sender_approved_at);
        $this->assertNull($transfer->receiver_approved_at);

        return $transfer;
    }

    /** The transfer as a request that read it now would hold it, items included. */
    private function staleCopy(Transfer $transfer): Transfer
    {
        return Transfer::with('transferItems.sourceItem')->findOrFail($transfer->id);
    }

    /** Run an approval action directly with a stale transfer, as a second in-flight request would. */
    private function approveAgain(string $action, User $user, Location $location, Transfer $stale, array $input = []): void
    {
        $this->actingAs($user);
        $request = Request::create('/', 'POST', $input);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        $this->app->make(TransferApprovalController::class)->{$action}($request, $location, $stale);
    }

    private function assertErrorContains(string $text): void
    {
        $errors = $this->app['session.store']->get('errors');
        $this->assertNotNull($errors, 'Expected an error in the session.');
        $this->assertStringContainsString($text, $errors->first('error'));
    }
}
