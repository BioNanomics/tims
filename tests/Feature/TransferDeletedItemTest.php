<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TransferRequestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Teams often hand items over when the transfer is created and approve it much later, after the
 * sender has deleted the item. The transfer still names, charges for and delivers that item.
 */
class TransferDeletedItemTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;

    private User $receiver;

    private Location $source;

    private Location $destination;

    private TrustRelationship $relationship;

    private Item $module;

    private Item $tube;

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
        $this->relationship = TrustRelationship::create([
            'requester_location_id' => $this->source->id,
            'requested_location_id' => $this->destination->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
            'requester_charge_setting' => 'always',
            'requested_charge_setting' => 'always',
        ]);

        $this->module = Item::factory()->create(['location_id' => $this->source->id, 'name' => 'Swerve Module', 'price' => 200, 'quantity_on_hand' => 4]);
        $this->tube = Item::factory()->create(['location_id' => $this->source->id, 'name' => 'Box Tube', 'price' => 36, 'quantity_on_hand' => 10]);
    }

    /** The sender sends 4 modules and 4 tubes. */
    private function sendBoth(string $moduleType = 'permanent'): Transfer
    {
        $this->actingAs($this->sender)->post(route('locations.transfers.store', $this->source), [
            'direction' => 'outgoing',
            'other_location_id' => $this->destination->id,
            'items' => [
                ['item_id' => $this->module->id, 'quantity' => 4, 'transfer_type' => $moduleType]
                + ($moduleType === 'loan' ? ['expected_return_at' => now()->addWeek()->toDateString()] : []),
                ['item_id' => $this->tube->id, 'quantity' => 4, 'transfer_type' => 'permanent'],
            ],
        ])->assertSessionHasNoErrors();

        return Transfer::latest('id')->firstOrFail();
    }

    /** The sender deletes the module, as when its count was already down to nothing (or not). */
    private function deleteModule(int $quantityLeft): void
    {
        $this->module->update(['quantity_on_hand' => $quantityLeft]);
        $this->actingAs($this->sender)->delete(route('locations.items.destroy', [$this->source, $this->module]));
        $this->assertSoftDeleted($this->module);
    }

    private function approveAsReceiver(Transfer $transfer): void
    {
        $this->actingAs($this->receiver)->post(route('locations.transfers.receiver-approve', [$this->destination, $transfer]))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $transfer->fresh()->status);
    }

    private function receiveBoth(Transfer $transfer): void
    {
        $this->actingAs($this->receiver)->post(route('locations.transfers.complete', [$this->destination, $transfer]), [
            'items' => $transfer->transferItems()->orderBy('id')->get()->map(fn (TransferItem $line) => [
                'transfer_item_id' => $line->id,
                'completion_option' => 'create_new',
                'new_item_name' => $line->sourceItem->name,
            ])->all(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->fresh()->status);
    }

    private function assertReceived(string $name, int $quantity): void
    {
        $this->assertSame($quantity, Item::where('location_id', $this->destination->id)->where('name', $name)->sole()->quantity_on_hand);
    }

    #[TestWith([0])]
    #[TestWith([4])]
    public function test_a_late_approval_still_charges_for_and_delivers_a_deleted_item(int $quantityLeft): void
    {
        $transfer = $this->sendBoth();
        $this->deleteModule($quantityLeft);
        $this->approveAsReceiver($transfer);
        $this->receiveBoth($transfer);

        $this->assertReceived('Swerve Module', 4);
        $this->assertReceived('Box Tube', 4);
        $this->assertEquals(944.00, $this->relationship->fresh()->getBalanceForLocation($this->source->id));

        // Deleting the item already took it out of the sender's inventory.
        $this->assertSame($quantityLeft, Item::withTrashed()->find($this->module->id)->quantity_on_hand);
        $this->assertSoftDeleted($this->module);
        $this->assertSame([], $transfer->transferItems()->orderBy('id')->first()->stock_taken);
        $this->assertSame(6, $this->tube->fresh()->quantity_on_hand);
    }

    /** Transfers approved before this was handled have no stock_taken on the deleted item's line. */
    public function test_a_transfer_already_approved_with_a_deleted_item_can_be_received(): void
    {
        $transfer = $this->sendBoth();
        $this->deleteModule(0);
        $this->approveAsReceiver($transfer);
        $transfer->transferItems()->orderBy('id')->first()->update(['stock_taken' => null]);

        $this->receiveBoth($transfer);

        $this->assertReceived('Swerve Module', 4);
        $this->assertReceived('Box Tube', 4);
    }

    public function test_receipt_settings_saved_in_advance_deliver_a_deleted_item(): void
    {
        $transfer = $this->sendBoth();
        $transfer->transferItems()->update(['completion_option' => 'create_new']);
        $this->deleteModule(0);

        $this->actingAs($this->receiver)->post(route('locations.transfers.receiver-approve', [$this->destination, $transfer]));

        $this->assertSame('completed', $transfer->fresh()->status);
        $this->assertReceived('Swerve Module', 4);
        $this->assertReceived('Box Tube', 4);
    }

    public function test_the_sender_can_approve_a_request_for_an_item_deleted_since(): void
    {
        $this->actingAs($this->receiver)->post(route('locations.transfers.store', $this->destination), [
            'direction' => 'incoming',
            'other_location_id' => $this->source->id,
            'items' => [['item_id' => $this->module->id, 'quantity' => 4, 'transfer_type' => 'permanent']],
        ])->assertSessionHasNoErrors();
        $transfer = Transfer::latest('id')->firstOrFail();
        $this->deleteModule(0);

        $this->actingAs($this->sender)->post(route('locations.transfers.sender-approve', [$this->source, $transfer]))
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $transfer->fresh()->status);
        $this->receiveBoth($transfer);
        $this->assertReceived('Swerve Module', 4);
    }

    public function test_a_loan_of_a_deleted_item_is_received_and_given_back(): void
    {
        $transfer = $this->sendBoth('loan');
        $this->deleteModule(0);
        $this->approveAsReceiver($transfer);
        $this->receiveBoth($transfer);

        $this->assertReceived('Swerve Module', 4);
        $this->assertSame(0, ItemCheckout::where('item_id', $this->module->id)->count());
        $this->actingAs($this->sender)->get(route('dashboard'))->assertOk();

        $this->actingAs($this->receiver)->post(route('locations.transfers.return', [$this->destination, $transfer]))
            ->assertSessionHas('success');
        $this->assertReceived('Swerve Module', 0);
        $this->assertNotNull($transfer->transferItems()->orderBy('id')->first()->actual_return_at);
    }

    public function test_pages_the_email_and_the_pdf_name_the_deleted_item(): void
    {
        $transfer = $this->sendBoth();
        $this->deleteModule(0);

        // The receiver gets both lines to set up, whichever one was deleted.
        $this->actingAs($this->receiver)->get(route('locations.transfers.show', [$this->destination, $transfer]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('transfer.transfer_items.0.source_item.name', 'Swerve Module')
                ->has('transferItemsData', 2)
                ->where('transferItemsData.0.source_item.name', 'Swerve Module')
                ->where('transferItemsData.1.source_item.name', 'Box Tube'));

        $this->actingAs($this->sender)->get(route('locations.transfers.show', [$this->source, $transfer]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('transfer.transfer_items.0.source_item.name', 'Swerve Module'));
        $this->actingAs($this->sender)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingTransfers.0.item_name', 'Swerve Module (+1 more)'));

        $mail = (new TransferRequestNotification($transfer->fresh()))->toMail($this->receiver);
        $this->assertStringContainsString('Swerve Module (Qty: 4)', implode("\n", $mail->introLines));

        $html = view('transfers.pdf-invoice', ['transfer' => $transfer->fresh(), 'transferValue' => 0, 'exportedBy' => 'Someone'])->render();
        $this->assertStringContainsString('Swerve Module', $html);
    }
}
