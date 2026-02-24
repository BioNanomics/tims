<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function createCheckout(array $attributes = []): ItemCheckout
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();
        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
        ]);

        return $item->checkouts()->create(array_merge([
            'user_id' => $user->id,
            'quantity' => 1,
            'checked_out_at' => now(),
        ], $attributes));
    }

    public function test_is_overdue_returns_true_when_past_expected_return_and_not_returned(): void
    {
        $checkout = $this->createCheckout([
            'expected_return_at' => now()->subDay(),
            'returned_at' => null,
        ]);

        $this->assertTrue($checkout->isOverdue());
    }

    public function test_is_overdue_returns_false_when_already_returned(): void
    {
        $checkout = $this->createCheckout([
            'expected_return_at' => now()->subDay(),
            'returned_at' => now(),
        ]);

        $this->assertFalse($checkout->isOverdue());
    }

    public function test_is_overdue_returns_false_when_no_expected_return(): void
    {
        $checkout = $this->createCheckout([
            'expected_return_at' => null,
            'returned_at' => null,
        ]);

        $this->assertFalse($checkout->isOverdue());
    }

    public function test_is_overdue_returns_false_when_expected_return_in_future(): void
    {
        $checkout = $this->createCheckout([
            'expected_return_at' => now()->addWeek(),
            'returned_at' => null,
        ]);

        $this->assertFalse($checkout->isOverdue());
    }

    public function test_is_active_returns_true_when_not_returned(): void
    {
        $checkout = $this->createCheckout([
            'returned_at' => null,
        ]);

        $this->assertTrue($checkout->isActive());
    }

    public function test_is_active_returns_false_when_returned(): void
    {
        $checkout = $this->createCheckout([
            'returned_at' => now(),
        ]);

        $this->assertFalse($checkout->isActive());
    }

    public function test_mark_as_returned_sets_returned_at(): void
    {
        $checkout = $this->createCheckout([
            'returned_at' => null,
        ]);

        $this->assertTrue($checkout->isActive());

        $checkout->markAsReturned();

        $this->assertNotNull($checkout->returned_at);
        $this->assertFalse($checkout->isActive());
    }

    public function test_is_loan_transfer_returns_true_when_transfer_item_id_set(): void
    {
        $transferItem = TransferItem::factory()->create();

        $checkout = $this->createCheckout([
            'transfer_item_id' => $transferItem->id,
        ]);

        $this->assertTrue($checkout->isLoanTransfer());
    }

    public function test_is_loan_transfer_returns_false_when_transfer_item_id_null(): void
    {
        $checkout = $this->createCheckout();

        $this->assertFalse($checkout->isLoanTransfer());
    }

    public function test_is_cross_location_checkout_returns_true_when_borrowing_location_set(): void
    {
        $borrowingLocation = Location::factory()->create();

        $checkout = $this->createCheckout([
            'borrowing_location_id' => $borrowingLocation->id,
        ]);

        $this->assertTrue($checkout->isCrossLocationCheckout());
    }

    public function test_is_cross_location_checkout_returns_false_when_no_borrowing_location(): void
    {
        $checkout = $this->createCheckout();

        $this->assertFalse($checkout->isCrossLocationCheckout());
    }

    public function test_is_location_loan_requires_both_transfer_and_cross_location(): void
    {
        $borrowingLocation = Location::factory()->create();
        $transferItem = TransferItem::factory()->create();

        $checkout = $this->createCheckout([
            'transfer_item_id' => $transferItem->id,
            'borrowing_location_id' => $borrowingLocation->id,
        ]);

        $this->assertTrue($checkout->isLocationLoan());
    }

    public function test_is_location_loan_returns_false_without_transfer(): void
    {
        $borrowingLocation = Location::factory()->create();

        $checkout = $this->createCheckout([
            'borrowing_location_id' => $borrowingLocation->id,
        ]);

        $this->assertFalse($checkout->isLocationLoan());
    }

    public function test_is_tracking_only_returns_true_when_flag_set(): void
    {
        $checkout = $this->createCheckout([
            'is_tracking_only' => true,
        ]);

        $this->assertTrue($checkout->isTrackingOnly());
    }

    public function test_is_tracking_only_returns_false_when_flag_not_set(): void
    {
        $checkout = $this->createCheckout([
            'is_tracking_only' => false,
        ]);

        $this->assertFalse($checkout->isTrackingOnly());
    }

    public function test_scope_active_filters_to_non_returned(): void
    {
        $active = $this->createCheckout(['returned_at' => null]);
        $returned = $this->createCheckout(['returned_at' => now()]);

        $results = ItemCheckout::active()->get();

        $this->assertTrue($results->contains($active));
        $this->assertFalse($results->contains($returned));
    }

    public function test_scope_overdue_filters_correctly(): void
    {
        $overdue = $this->createCheckout([
            'expected_return_at' => now()->subDay(),
            'returned_at' => null,
        ]);

        $notOverdue = $this->createCheckout([
            'expected_return_at' => now()->addWeek(),
            'returned_at' => null,
        ]);

        $returnedOverdue = $this->createCheckout([
            'expected_return_at' => now()->subDay(),
            'returned_at' => now(),
        ]);

        $results = ItemCheckout::overdue()->get();

        $this->assertTrue($results->contains($overdue));
        $this->assertFalse($results->contains($notOverdue));
        $this->assertFalse($results->contains($returnedOverdue));
    }

    public function test_scope_loan_transfers_filters_correctly(): void
    {
        $transferItem = TransferItem::factory()->create();

        $loanTransfer = $this->createCheckout(['transfer_item_id' => $transferItem->id]);
        $regular = $this->createCheckout();

        $results = ItemCheckout::loanTransfers()->get();

        $this->assertTrue($results->contains($loanTransfer));
        $this->assertFalse($results->contains($regular));
    }

    public function test_scope_affects_quantity_excludes_tracking_only(): void
    {
        $regular = $this->createCheckout(['is_tracking_only' => false]);
        $trackingOnly = $this->createCheckout(['is_tracking_only' => true]);
        $nullTracking = $this->createCheckout(); // is_tracking_only defaults to null

        $results = ItemCheckout::affectsQuantity()->get();

        $this->assertTrue($results->contains($regular));
        $this->assertFalse($results->contains($trackingOnly));
        $this->assertTrue($results->contains($nullTracking));
    }

    public function test_scope_tracking_only_filters_correctly(): void
    {
        $trackingOnly = $this->createCheckout(['is_tracking_only' => true]);
        $regular = $this->createCheckout(['is_tracking_only' => false]);

        $results = ItemCheckout::trackingOnly()->get();

        $this->assertTrue($results->contains($trackingOnly));
        $this->assertFalse($results->contains($regular));
    }

    public function test_scope_cross_location_filters_correctly(): void
    {
        $borrowingLocation = Location::factory()->create();

        $crossLocation = $this->createCheckout([
            'borrowing_location_id' => $borrowingLocation->id,
        ]);
        $regular = $this->createCheckout();

        $results = ItemCheckout::crossLocation()->get();

        $this->assertTrue($results->contains($crossLocation));
        $this->assertFalse($results->contains($regular));
    }
}
