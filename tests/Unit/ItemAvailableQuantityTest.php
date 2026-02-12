<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemAvailableQuantityTest extends TestCase
{
    use RefreshDatabase;

    public function test_available_quantity_without_checkouts_or_transfers(): void
    {
        $location = Location::factory()->create();
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        $this->assertEquals(100, $item->available_quantity);
        $this->assertEquals(0, $item->checked_out_quantity);
        $this->assertEquals(0, $item->pending_transfer_quantity);
    }

    public function test_available_quantity_with_checkouts(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Check out 30 units
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 30,
            'checked_out_at' => now(),
        ]);

        $this->assertEquals(70, $item->fresh()->available_quantity);
        $this->assertEquals(30, $item->fresh()->checked_out_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_available_quantity_with_pending_transfer(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create pending transfer for 20 units
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 20,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Pending transfers should reduce available quantity to prevent overbooking
        $this->assertEquals(80, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->checked_out_quantity);
        $this->assertEquals(20, $item->fresh()->pending_transfer_quantity);
    }

    public function test_available_quantity_with_approved_transfer(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create approved transfer for 25 units
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 25,
            'quantity_approved' => 25,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 25,
            'quantity_approved' => 25,
            'transfer_type' => 'permanent',
        ]);

        // Simulate what happens in reality: when transfer is approved, inventory is reduced
        $item->adjustQuantity(-25, 'Approved transfer');

        // Approved transfers are NOT counted in pending_transfer_quantity because
        // inventory is already reduced at approval time via adjustInventoryOnApproval()
        // Available = 75 (quantity_on_hand after reduction) - 0 (checkouts) - 0 (pending transfers) = 75
        $this->assertEquals(75, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->checked_out_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_available_quantity_with_checkouts_and_pending_transfers(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();
        
        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Check out 30 units
        $item->checkouts()->create([
            'user_id' => $user->id,
            'quantity' => 30,
            'checked_out_at' => now(),
        ]);

        // Create pending transfer for 20 units
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 20,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Available = 100 - 30 (checked out) - 20 (pending transfer) = 50
        $this->assertEquals(50, $item->fresh()->available_quantity);
        $this->assertEquals(30, $item->fresh()->checked_out_quantity);
        $this->assertEquals(20, $item->fresh()->pending_transfer_quantity);
    }

    public function test_completed_transfer_does_not_affect_available_quantity(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create completed transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'completed',
            'quantity_requested' => 20,
            'quantity_approved' => 20,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
            'completed_at' => now(),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'quantity_approved' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Completed transfers should not reduce available quantity
        $this->assertEquals(100, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_cancelled_transfer_does_not_affect_available_quantity(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create cancelled transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'cancelled',
            'quantity_requested' => 20,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Cancelled transfers should not reduce available quantity
        $this->assertEquals(100, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_rejected_transfer_does_not_affect_available_quantity(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create rejected transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'rejected',
            'quantity_requested' => 20,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Rejected transfers should not reduce available quantity
        $this->assertEquals(100, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_pending_loan_affects_available_quantity(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create pending loan transfer
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 15,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 15,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
        ]);

        // Pending loans should reduce available quantity to prevent overbooking
        $this->assertEquals(85, $item->fresh()->available_quantity);
        $this->assertEquals(15, $item->fresh()->pending_transfer_quantity);
    }

    public function test_returned_loan_does_not_affect_available_quantity(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create approved loan that has been returned
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'approved',
            'quantity_requested' => 15,
            'quantity_approved' => 15,
            'requested_by_user_id' => $user->id,
            'approved_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 15,
            'quantity_approved' => 15,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(7),
            'actual_return_at' => now(), // Loan has been returned
        ]);

        // Returned loans should not reduce available quantity
        $this->assertEquals(100, $item->fresh()->available_quantity);
        $this->assertEquals(0, $item->fresh()->pending_transfer_quantity);
    }

    public function test_multiple_pending_transfers(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationC = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create first pending transfer for 20 units
        $transfer1 = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending',
            'quantity_requested' => 20,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer1->id,
            'source_item_id' => $item->id,
            'quantity' => 20,
            'transfer_type' => 'permanent',
        ]);

        // Create second pending transfer for 15 units
        $transfer2 = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationC->id,
            'status' => 'pending',
            'quantity_requested' => 15,
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer2->id,
            'source_item_id' => $item->id,
            'quantity' => 15,
            'transfer_type' => 'permanent',
        ]);

        // Available = 100 - 20 (first pending) - 15 (second pending) = 65
        $this->assertEquals(65, $item->fresh()->available_quantity);
        $this->assertEquals(35, $item->fresh()->pending_transfer_quantity);
    }

    public function test_uses_approved_quantity_when_available(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $user = User::factory()->create();

        $item = $locationA->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 100,
        ]);

        // Create PENDING transfer where approved quantity differs from requested
        // (This tests that when a transfer has quantity_approved set but is still pending,
        // we use the approved quantity, not the requested quantity)
        $transfer = Transfer::create([
            'source_location_id' => $locationA->id,
            'destination_location_id' => $locationB->id,
            'status' => 'pending', // Changed to pending to test the approved quantity logic
            'quantity_requested' => 30,
            'quantity_approved' => 25, // Approved less than requested
            'requested_by_user_id' => $user->id,
            'is_trusted_transfer' => true,
        ]);

        TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 30,
            'quantity_approved' => 25, // Approved less than requested
            'transfer_type' => 'permanent',
        ]);

        // Should use approved quantity (25), not requested (30)
        // Since transfer is pending, it should count in pending_transfer_quantity
        $this->assertEquals(75, $item->fresh()->available_quantity);
        $this->assertEquals(25, $item->fresh()->pending_transfer_quantity);
    }
}


