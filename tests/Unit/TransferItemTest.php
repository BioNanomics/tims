<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferItemTest extends TestCase
{
    use RefreshDatabase;

    // ========== Type Check Tests ==========

    public function test_is_loan_returns_true_for_loan_type(): void
    {
        $item = TransferItem::factory()->loan()->create();
        $this->assertTrue($item->isLoan());
    }

    public function test_is_loan_returns_false_for_permanent_type(): void
    {
        $item = TransferItem::factory()->permanent()->create();
        $this->assertFalse($item->isLoan());
    }

    public function test_is_permanent_returns_true_for_permanent_type(): void
    {
        $item = TransferItem::factory()->permanent()->create();
        $this->assertTrue($item->isPermanent());
    }

    public function test_is_permanent_returns_false_for_loan_type(): void
    {
        $item = TransferItem::factory()->loan()->create();
        $this->assertFalse($item->isPermanent());
    }

    // ========== Overdue Tests ==========

    public function test_is_overdue_returns_true_for_past_due_unreturned_loan(): void
    {
        $item = TransferItem::factory()->loan()->create([
            'expected_return_at' => now()->subDay(),
            'actual_return_at' => null,
        ]);
        $this->assertTrue($item->isOverdue());
    }

    public function test_is_overdue_returns_false_for_future_due_loan(): void
    {
        $item = TransferItem::factory()->loan()->create([
            'expected_return_at' => now()->addDays(7),
            'actual_return_at' => null,
        ]);
        $this->assertFalse($item->isOverdue());
    }

    public function test_is_overdue_returns_false_for_returned_loan(): void
    {
        $item = TransferItem::factory()->loan()->create([
            'expected_return_at' => now()->subDay(),
            'actual_return_at' => now(),
        ]);
        $this->assertFalse($item->isOverdue());
    }

    public function test_is_overdue_returns_false_for_permanent_type(): void
    {
        $item = TransferItem::factory()->permanent()->create();
        $this->assertFalse($item->isOverdue());
    }

    public function test_is_overdue_returns_false_for_loan_without_expected_return(): void
    {
        $item = TransferItem::factory()->create([
            'transfer_type' => 'loan',
            'expected_return_at' => null,
            'actual_return_at' => null,
        ]);
        $this->assertFalse($item->isOverdue());
    }

    // ========== Returned Tests ==========

    public function test_is_returned_returns_true_for_returned_loan(): void
    {
        $item = TransferItem::factory()->loan()->create([
            'actual_return_at' => now(),
        ]);
        $this->assertTrue($item->isReturned());
    }

    public function test_is_returned_returns_false_for_unreturned_loan(): void
    {
        $item = TransferItem::factory()->loan()->create([
            'actual_return_at' => null,
        ]);
        $this->assertFalse($item->isReturned());
    }

    public function test_is_returned_returns_false_for_permanent_type(): void
    {
        $item = TransferItem::factory()->permanent()->create([
            'actual_return_at' => now(),
        ]);
        // isPermanent with actual_return_at set is not a loan, so isReturned() is false
        $this->assertFalse($item->isReturned());
    }

    // ========== Merged Tests ==========

    public function test_is_merged_returns_true_when_merged(): void
    {
        $item = TransferItem::factory()->create(['merged' => true]);
        $this->assertTrue($item->isMerged());
    }

    public function test_is_merged_returns_false_when_not_merged(): void
    {
        $item = TransferItem::factory()->create(['merged' => false]);
        $this->assertFalse($item->isMerged());
    }

    // ========== Receipt Configuration Tests ==========

    public function test_has_receipt_configuration_returns_true_when_option_set(): void
    {
        $item = TransferItem::factory()->create(['completion_option' => 'create_new']);
        $this->assertTrue($item->hasReceiptConfiguration());
    }

    public function test_has_receipt_configuration_returns_false_when_option_null(): void
    {
        $item = TransferItem::factory()->create(['completion_option' => null]);
        $this->assertFalse($item->hasReceiptConfiguration());
    }

    // ========== Ready for Completion Tests ==========

    public function test_is_ready_for_completion_returns_true_with_config_and_source_item(): void
    {
        $location = Location::factory()->create();
        $sourceItem = Item::factory()->create(['location_id' => $location->id]);
        $item = TransferItem::factory()->create([
            'completion_option' => 'create_new',
            'source_item_id' => $sourceItem->id,
        ]);
        $this->assertTrue($item->isReadyForCompletion());
    }

    public function test_is_ready_for_completion_returns_false_without_config(): void
    {
        $location = Location::factory()->create();
        $sourceItem = Item::factory()->create(['location_id' => $location->id]);
        $item = TransferItem::factory()->create([
            'completion_option' => null,
            'source_item_id' => $sourceItem->id,
        ]);
        $this->assertFalse($item->isReadyForCompletion());
    }

    public function test_is_ready_for_completion_returns_false_without_source_item(): void
    {
        $item = TransferItem::factory()->create([
            'completion_option' => 'create_new',
            'source_item_id' => null,
        ]);
        $this->assertFalse($item->isReadyForCompletion());
    }

    // ========== Effective Quantity Tests ==========

    public function test_effective_quantity_returns_approved_when_set(): void
    {
        $item = TransferItem::factory()->create([
            'quantity' => 10,
            'quantity_approved' => 7,
        ]);
        $this->assertEquals(7, $item->effective_quantity);
    }

    public function test_effective_quantity_returns_requested_when_approved_is_null(): void
    {
        $item = TransferItem::factory()->create([
            'quantity' => 10,
            'quantity_approved' => null,
        ]);
        $this->assertEquals(10, $item->effective_quantity);
    }
}
