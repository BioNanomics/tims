<?php

namespace Tests\Unit;

use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTest extends TestCase
{
    use RefreshDatabase;

    // ========== Status Check Tests ==========

    public function test_is_pending_returns_true_when_status_is_pending(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'pending']);
        $this->assertTrue($transfer->isPending());
    }

    public function test_is_pending_returns_false_when_status_is_not_pending(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'approved']);
        $this->assertFalse($transfer->isPending());
    }

    public function test_is_approved_returns_true_when_status_is_approved(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'approved']);
        $this->assertTrue($transfer->isApproved());
    }

    public function test_is_approved_returns_false_when_status_is_not_approved(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'pending']);
        $this->assertFalse($transfer->isApproved());
    }

    public function test_is_completed_returns_true_when_status_is_completed(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'completed']);
        $this->assertTrue($transfer->isCompleted());
    }

    public function test_is_completed_returns_false_when_status_is_not_completed(): void
    {
        $transfer = Transfer::factory()->create(['status' => 'pending']);
        $this->assertFalse($transfer->isCompleted());
    }

    public function test_is_ad_hoc_returns_true_when_not_trusted(): void
    {
        $transfer = Transfer::factory()->create(['is_trusted_transfer' => false]);
        $this->assertTrue($transfer->isAdHoc());
    }

    public function test_is_ad_hoc_returns_false_when_trusted(): void
    {
        $transfer = Transfer::factory()->create(['is_trusted_transfer' => true]);
        $this->assertFalse($transfer->isAdHoc());
    }

    public function test_is_loan_returns_true_when_transfer_has_loan_items(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $this->assertTrue($transfer->isLoan());
    }

    public function test_is_loan_returns_false_when_transfer_has_no_loan_items(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);

        $this->assertFalse($transfer->isLoan());
    }

    // ========== Scope Tests ==========

    public function test_scope_pending_filters_pending_transfers(): void
    {
        Transfer::factory()->create(['status' => 'pending']);
        Transfer::factory()->create(['status' => 'approved']);
        Transfer::factory()->create(['status' => 'completed']);

        $this->assertCount(1, Transfer::pending()->get());
    }

    public function test_scope_approved_filters_approved_transfers(): void
    {
        Transfer::factory()->create(['status' => 'pending']);
        Transfer::factory()->create(['status' => 'approved']);
        Transfer::factory()->create(['status' => 'completed']);

        $this->assertCount(1, Transfer::approved()->get());
    }

    public function test_scope_completed_filters_completed_transfers(): void
    {
        Transfer::factory()->create(['status' => 'pending']);
        Transfer::factory()->create(['status' => 'approved']);
        Transfer::factory()->create(['status' => 'completed']);

        $this->assertCount(1, Transfer::completed()->get());
    }

    public function test_scope_for_location_filters_by_source_or_destination(): void
    {
        $location = Location::factory()->create();
        Transfer::factory()->create(['source_location_id' => $location->id]);
        Transfer::factory()->create(['destination_location_id' => $location->id]);
        Transfer::factory()->create(); // unrelated

        $this->assertCount(2, Transfer::forLocation($location->id)->get());
    }

    public function test_scope_loans_filters_transfers_with_loan_items(): void
    {
        $loanTransfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create(['transfer_id' => $loanTransfer->id]);

        $permanentTransfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $permanentTransfer->id]);

        $this->assertCount(1, Transfer::loans()->get());
        $this->assertEquals($loanTransfer->id, Transfer::loans()->first()->id);
    }

    public function test_scope_overdue_loans_filters_transfers_with_overdue_loan_items(): void
    {
        $overdueTransfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create([
            'transfer_id' => $overdueTransfer->id,
            'expected_return_at' => now()->subDay(),
            'actual_return_at' => null,
        ]);

        $notOverdueTransfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create([
            'transfer_id' => $notOverdueTransfer->id,
            'expected_return_at' => now()->addDays(7),
            'actual_return_at' => null,
        ]);

        $this->assertCount(1, Transfer::overdueLoans()->get());
        $this->assertEquals($overdueTransfer->id, Transfer::overdueLoans()->first()->id);
    }

    public function test_scope_by_join_token_finds_transfer_with_valid_token(): void
    {
        $token = Transfer::generateJoinToken();
        Transfer::factory()->create([
            'join_token' => $token,
            'join_token_expires_at' => now()->addHours(24),
        ]);

        $this->assertCount(1, Transfer::byJoinToken($token)->get());
    }

    public function test_scope_by_join_token_excludes_expired_tokens(): void
    {
        $token = Transfer::generateJoinToken();
        Transfer::factory()->create([
            'join_token' => $token,
            'join_token_expires_at' => now()->subHour(),
        ]);

        $this->assertCount(0, Transfer::byJoinToken($token)->get());
    }

    public function test_scope_awaiting_pairing_filters_correctly(): void
    {
        // Awaiting pairing: ad-hoc, pending, valid token
        Transfer::factory()->create([
            'is_trusted_transfer' => false,
            'status' => 'pending',
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);

        // Not awaiting: trusted transfer
        Transfer::factory()->create([
            'is_trusted_transfer' => true,
            'status' => 'pending',
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);

        $this->assertCount(1, Transfer::awaitingPairing()->get());
    }

    // ========== Dual Approval Tests ==========

    public function test_is_sender_approved_returns_true_when_sender_approved_at_is_set(): void
    {
        $transfer = Transfer::factory()->create(['sender_approved_at' => now()]);
        $this->assertTrue($transfer->isSenderApproved());
    }

    public function test_is_sender_approved_returns_false_when_sender_approved_at_is_null(): void
    {
        $transfer = Transfer::factory()->create(['sender_approved_at' => null]);
        $this->assertFalse($transfer->isSenderApproved());
    }

    public function test_is_receiver_approved_returns_true_when_receiver_approved_at_is_set(): void
    {
        $transfer = Transfer::factory()->create(['receiver_approved_at' => now()]);
        $this->assertTrue($transfer->isReceiverApproved());
    }

    public function test_is_receiver_approved_returns_false_when_receiver_approved_at_is_null(): void
    {
        $transfer = Transfer::factory()->create(['receiver_approved_at' => null]);
        $this->assertFalse($transfer->isReceiverApproved());
    }

    public function test_is_both_parties_approved_returns_true_when_both_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
        ]);
        $this->assertTrue($transfer->isBothPartiesApproved());
    }

    public function test_is_both_parties_approved_returns_false_when_only_sender_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'sender_approved_at' => now(),
            'receiver_approved_at' => null,
        ]);
        $this->assertFalse($transfer->isBothPartiesApproved());
    }

    public function test_is_both_parties_approved_returns_false_when_only_receiver_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'sender_approved_at' => null,
            'receiver_approved_at' => now(),
        ]);
        $this->assertFalse($transfer->isBothPartiesApproved());
    }

    public function test_is_awaiting_pairing_returns_true_for_ad_hoc_pending_with_valid_token(): void
    {
        $transfer = Transfer::factory()->create([
            'is_trusted_transfer' => false,
            'status' => 'pending',
            'receiver_approved_at' => null,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);
        $this->assertTrue($transfer->isAwaitingPairing());
    }

    public function test_is_awaiting_pairing_returns_false_when_trusted(): void
    {
        $transfer = Transfer::factory()->create([
            'is_trusted_transfer' => true,
            'status' => 'pending',
            'receiver_approved_at' => null,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);
        $this->assertFalse($transfer->isAwaitingPairing());
    }

    public function test_is_awaiting_pairing_returns_false_when_receiver_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'is_trusted_transfer' => false,
            'status' => 'pending',
            'receiver_approved_at' => now(),
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);
        $this->assertFalse($transfer->isAwaitingPairing());
    }

    public function test_is_awaiting_pairing_returns_false_when_token_expired(): void
    {
        $transfer = Transfer::factory()->create([
            'is_trusted_transfer' => false,
            'status' => 'pending',
            'receiver_approved_at' => null,
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->subHour(),
        ]);
        $this->assertFalse($transfer->isAwaitingPairing());
    }

    // ========== Join Token Tests ==========

    public function test_is_join_token_valid_returns_true_for_future_expiry(): void
    {
        $transfer = Transfer::factory()->create([
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->addHours(24),
        ]);
        $this->assertTrue($transfer->isJoinTokenValid());
    }

    public function test_is_join_token_valid_returns_false_for_expired_token(): void
    {
        $transfer = Transfer::factory()->create([
            'join_token' => Transfer::generateJoinToken(),
            'join_token_expires_at' => now()->subHour(),
        ]);
        $this->assertFalse($transfer->isJoinTokenValid());
    }

    public function test_is_join_token_valid_returns_false_when_no_token(): void
    {
        $transfer = Transfer::factory()->create([
            'join_token' => null,
            'join_token_expires_at' => null,
        ]);
        $this->assertFalse($transfer->isJoinTokenValid());
    }

    public function test_generate_join_token_returns_64_character_hex_string(): void
    {
        $token = Transfer::generateJoinToken();
        $this->assertEquals(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function test_generate_join_token_returns_unique_values(): void
    {
        $token1 = Transfer::generateJoinToken();
        $token2 = Transfer::generateJoinToken();
        $this->assertNotEquals($token1, $token2);
    }

    public function test_get_join_url_returns_url_when_token_set(): void
    {
        $token = Transfer::generateJoinToken();
        $transfer = Transfer::factory()->create(['join_token' => $token]);
        $this->assertEquals(url('/transfers/join/' . $token), $transfer->getJoinUrl());
    }

    public function test_get_join_url_returns_null_when_no_token(): void
    {
        $transfer = Transfer::factory()->create(['join_token' => null]);
        $this->assertNull($transfer->getJoinUrl());
    }

    // ========== Receipt Configuration Tests ==========

    public function test_has_receipt_configuration_returns_true_with_transfer_level_config(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => 'create_new']);
        $this->assertTrue($transfer->hasReceiptConfiguration());
    }

    public function test_has_receipt_configuration_returns_true_when_all_items_configured(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => 'create_new',
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => 'merge_suggested',
        ]);

        $this->assertTrue($transfer->hasReceiptConfiguration());
    }

    public function test_has_receipt_configuration_returns_false_when_not_all_items_configured(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => 'create_new',
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => null,
        ]);

        $this->assertFalse($transfer->hasReceiptConfiguration());
    }

    public function test_has_receipt_configuration_returns_false_when_no_items(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        $this->assertFalse($transfer->hasReceiptConfiguration());
    }

    public function test_has_any_receipt_configuration_returns_true_when_some_items_configured(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => 'create_new',
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => null,
        ]);

        $this->assertTrue($transfer->hasAnyReceiptConfiguration());
    }

    public function test_has_any_receipt_configuration_returns_false_when_no_items_configured(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => null,
        ]);

        $this->assertFalse($transfer->hasAnyReceiptConfiguration());
    }

    public function test_get_items_needing_receipt_configuration_returns_unconfigured_items(): void
    {
        $transfer = Transfer::factory()->create(['completion_option' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => 'create_new',
        ]);
        $unconfigured = TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'completion_option' => null,
        ]);

        $needing = $transfer->getItemsNeedingReceiptConfiguration();
        $this->assertCount(1, $needing);
        $this->assertEquals($unconfigured->id, $needing->first()->id);
    }

    public function test_can_auto_complete_returns_true_when_all_conditions_met(): void
    {
        $transfer = Transfer::factory()->create([
            'status' => 'approved',
            'completion_option' => 'create_new',
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
        ]);

        $this->assertTrue($transfer->canAutoComplete());
    }

    public function test_can_auto_complete_returns_false_when_not_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'status' => 'pending',
            'completion_option' => 'create_new',
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
        ]);

        $this->assertFalse($transfer->canAutoComplete());
    }

    public function test_can_auto_complete_returns_false_when_no_receipt_config(): void
    {
        $transfer = Transfer::factory()->create([
            'status' => 'approved',
            'completion_option' => null,
            'sender_approved_at' => now(),
            'receiver_approved_at' => now(),
        ]);

        $this->assertFalse($transfer->canAutoComplete());
    }

    public function test_can_auto_complete_returns_false_when_sender_not_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'status' => 'approved',
            'completion_option' => 'create_new',
            'sender_approved_at' => null,
            'receiver_approved_at' => now(),
        ]);

        $this->assertFalse($transfer->canAutoComplete());
    }

    // ========== Pricing Tests ==========

    public function test_calculate_total_value_sums_permanent_items_only(): void
    {
        $location = Location::factory()->create();
        $permanentItem = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 10.00,
        ]);
        $loanItem = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 25.00,
        ]);

        $transfer = Transfer::factory()->create(['source_location_id' => $location->id]);
        TransferItem::factory()->permanent()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $permanentItem->id,
            'quantity' => 3,
            'quantity_approved' => null,
        ]);
        TransferItem::factory()->loan()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $loanItem->id,
            'quantity' => 2,
        ]);

        // Only permanent item: 3 * 10.00 = 30.00, loan is excluded
        $this->assertEquals(30.00, $transfer->calculateTotalValue());
    }

    public function test_calculate_total_value_uses_approved_quantity_when_set(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 10.00,
        ]);

        $transfer = Transfer::factory()->create(['source_location_id' => $location->id]);
        TransferItem::factory()->permanent()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 5,
            'quantity_approved' => 3,
        ]);

        // Uses approved qty: 3 * 10.00 = 30.00
        $this->assertEquals(30.00, $transfer->calculateTotalValue());
    }

    public function test_get_effective_charge_amount_returns_charge_amount_first(): void
    {
        $transfer = Transfer::factory()->create([
            'charge_amount' => 50.00,
            'override_charge_amount' => 75.00,
            'price_overridden' => true,
            'calculated_charge_amount' => 60.00,
        ]);

        $this->assertEquals(50.00, $transfer->getEffectiveChargeAmount());
    }

    public function test_get_effective_charge_amount_returns_override_when_no_final_charge(): void
    {
        $transfer = Transfer::factory()->create([
            'charge_amount' => null,
            'override_charge_amount' => 75.00,
            'price_overridden' => true,
            'calculated_charge_amount' => 60.00,
        ]);

        $this->assertEquals(75.00, $transfer->getEffectiveChargeAmount());
    }

    public function test_get_effective_charge_amount_returns_calculated_when_no_override(): void
    {
        $transfer = Transfer::factory()->create([
            'charge_amount' => null,
            'override_charge_amount' => null,
            'price_overridden' => false,
            'calculated_charge_amount' => 60.00,
        ]);

        $this->assertEquals(60.00, $transfer->getEffectiveChargeAmount());
    }

    public function test_get_effective_charge_amount_falls_back_to_calculated_total(): void
    {
        $location = Location::factory()->create();
        $item = Item::factory()->create([
            'location_id' => $location->id,
            'price' => 20.00,
        ]);

        $transfer = Transfer::factory()->create([
            'source_location_id' => $location->id,
            'charge_amount' => null,
            'override_charge_amount' => null,
            'price_overridden' => false,
            'calculated_charge_amount' => null,
        ]);
        TransferItem::factory()->permanent()->create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 2,
        ]);

        $this->assertEquals(40.00, $transfer->getEffectiveChargeAmount());
    }

    public function test_get_price_difference_returns_null_when_not_overridden(): void
    {
        $transfer = Transfer::factory()->create([
            'price_overridden' => false,
            'override_charge_amount' => null,
        ]);

        $this->assertNull($transfer->getPriceDifference());
    }

    public function test_get_price_difference_returns_difference_when_overridden(): void
    {
        $transfer = Transfer::factory()->create([
            'price_overridden' => true,
            'override_charge_amount' => 100.00,
            'calculated_charge_amount' => 80.00,
        ]);

        $this->assertEquals(20.00, $transfer->getPriceDifference());
    }

    public function test_is_price_overridden_returns_correct_value(): void
    {
        $overridden = Transfer::factory()->create(['price_overridden' => true]);
        $notOverridden = Transfer::factory()->create(['price_overridden' => false]);

        $this->assertTrue($overridden->isPriceOverridden());
        $this->assertFalse($notOverridden->isPriceOverridden());
    }

    public function test_needs_price_override_approval_returns_correct_value(): void
    {
        $awaiting = Transfer::factory()->create(['awaiting_price_override_approval' => true]);
        $notAwaiting = Transfer::factory()->create(['awaiting_price_override_approval' => false]);

        $this->assertTrue($awaiting->needsPriceOverrideApproval());
        $this->assertFalse($notAwaiting->needsPriceOverrideApproval());
    }

    public function test_is_price_override_approved_returns_true_when_approved(): void
    {
        $transfer = Transfer::factory()->create(['price_override_approved' => true]);
        $this->assertTrue($transfer->isPriceOverrideApproved());
    }

    public function test_is_price_override_approved_returns_false_when_not_approved(): void
    {
        $transfer = Transfer::factory()->create(['price_override_approved' => false]);
        $this->assertFalse($transfer->isPriceOverrideApproved());
    }

    public function test_is_price_override_rejected_returns_true_when_rejected(): void
    {
        $transfer = Transfer::factory()->create([
            'price_override_approved' => false,
            'price_override_approved_at' => now(),
        ]);
        $this->assertTrue($transfer->isPriceOverrideRejected());
    }

    public function test_is_price_override_rejected_returns_false_when_not_yet_decided(): void
    {
        $transfer = Transfer::factory()->create([
            'price_override_approved' => null,
            'price_override_approved_at' => null,
        ]);
        $this->assertFalse($transfer->isPriceOverrideRejected());
    }

    public function test_is_price_override_rejected_returns_false_when_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'price_override_approved' => true,
            'price_override_approved_at' => now(),
        ]);
        $this->assertFalse($transfer->isPriceOverrideRejected());
    }

    // ========== Loan Logic Tests ==========

    public function test_has_loan_items_returns_true_when_loan_items_exist(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $this->assertTrue($transfer->hasLoanItems());
    }

    public function test_has_loan_items_returns_false_when_no_loan_items(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);

        $this->assertFalse($transfer->hasLoanItems());
    }

    public function test_has_permanent_items_returns_true_when_permanent_items_exist(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);

        $this->assertTrue($transfer->hasPermanentItems());
    }

    public function test_has_permanent_items_returns_false_when_no_permanent_items(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $this->assertFalse($transfer->hasPermanentItems());
    }

    public function test_has_mixed_types_returns_true_with_both_types(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $this->assertTrue($transfer->hasMixedTypes());
    }

    public function test_has_mixed_types_returns_false_with_single_type(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);

        $this->assertFalse($transfer->hasMixedTypes());
    }

    public function test_effective_transfer_type_returns_permanent_when_no_items(): void
    {
        $transfer = Transfer::factory()->create();
        $this->assertEquals('permanent', $transfer->effective_transfer_type);
    }

    public function test_effective_transfer_type_returns_loan_when_all_loan(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $transfer->refresh();
        $this->assertEquals('loan', $transfer->effective_transfer_type);
    }

    public function test_effective_transfer_type_returns_mixed_when_both_types(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);
        TransferItem::factory()->loan()->create(['transfer_id' => $transfer->id]);

        $transfer->refresh();
        $this->assertEquals('mixed', $transfer->effective_transfer_type);
    }

    public function test_effective_transfer_type_returns_permanent_when_all_permanent(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->permanent()->create(['transfer_id' => $transfer->id]);

        $transfer->refresh();
        $this->assertEquals('permanent', $transfer->effective_transfer_type);
    }

    // ========== Pending/Overdue Loan Attributes ==========

    public function test_pending_loan_items_returns_unreturned_loans(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create([
            'transfer_id' => $transfer->id,
            'actual_return_at' => null,
        ]);
        TransferItem::factory()->loan()->create([
            'transfer_id' => $transfer->id,
            'actual_return_at' => now(),
        ]);
        TransferItem::factory()->permanent()->create([
            'transfer_id' => $transfer->id,
        ]);

        $this->assertCount(1, $transfer->pending_loan_items);
    }

    public function test_overdue_loan_items_returns_overdue_loans(): void
    {
        $transfer = Transfer::factory()->create();
        TransferItem::factory()->loan()->create([
            'transfer_id' => $transfer->id,
            'expected_return_at' => now()->subDay(),
            'actual_return_at' => null,
        ]);
        TransferItem::factory()->loan()->create([
            'transfer_id' => $transfer->id,
            'expected_return_at' => now()->addDays(7),
            'actual_return_at' => null,
        ]);

        $this->assertCount(1, $transfer->overdue_loan_items);
    }

    // ========== Direction Detection Tests ==========

    public function test_is_receiver_initiated_when_no_source_location(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => null,
            'destination_location_id' => Location::factory()->create()->id,
        ]);

        $this->assertTrue($transfer->isReceiverInitiated());
    }

    public function test_is_not_receiver_initiated_when_no_destination_location(): void
    {
        $transfer = Transfer::factory()->create([
            'source_location_id' => Location::factory()->create()->id,
            'destination_location_id' => null,
        ]);

        $this->assertFalse($transfer->isReceiverInitiated());
    }

    public function test_is_receiver_initiated_when_receiver_approved_first(): void
    {
        $transfer = Transfer::factory()->create([
            'receiver_approved_at' => now()->subMinute(),
            'sender_approved_at' => now(),
        ]);

        $this->assertTrue($transfer->isReceiverInitiated());
    }

    public function test_is_not_receiver_initiated_when_sender_approved_first(): void
    {
        $transfer = Transfer::factory()->create([
            'sender_approved_at' => now()->subMinute(),
            'receiver_approved_at' => now(),
        ]);

        $this->assertFalse($transfer->isReceiverInitiated());
    }

    public function test_is_receiver_initiated_when_only_receiver_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'receiver_approved_at' => now(),
            'sender_approved_at' => null,
        ]);

        $this->assertTrue($transfer->isReceiverInitiated());
    }

    public function test_is_not_receiver_initiated_when_only_sender_approved(): void
    {
        $transfer = Transfer::factory()->create([
            'sender_approved_at' => now(),
            'receiver_approved_at' => null,
        ]);

        $this->assertFalse($transfer->isReceiverInitiated());
    }

    // ========== Computed Attribute Tests ==========

    public function test_total_quantity_requested_uses_transfer_level_when_set(): void
    {
        $transfer = Transfer::factory()->create(['quantity_requested' => 10]);

        $this->assertEquals(10, $transfer->total_quantity_requested);
    }

    public function test_total_quantity_requested_sums_items_when_transfer_level_is_zero(): void
    {
        $transfer = Transfer::factory()->create(['quantity_requested' => 0]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity' => 5,
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity' => 3,
        ]);

        $this->assertEquals(8, $transfer->total_quantity_requested);
    }

    public function test_total_quantity_approved_uses_transfer_level_when_set(): void
    {
        $transfer = Transfer::factory()->create(['quantity_approved' => 7]);

        $this->assertEquals(7, $transfer->total_quantity_approved);
    }

    public function test_total_quantity_approved_sums_items_when_transfer_level_is_null(): void
    {
        $transfer = Transfer::factory()->create(['quantity_approved' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity_approved' => 4,
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity_approved' => 6,
        ]);

        $this->assertEquals(10, $transfer->total_quantity_approved);
    }

    public function test_total_quantity_approved_returns_null_when_any_item_not_approved(): void
    {
        $transfer = Transfer::factory()->create(['quantity_approved' => null]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity_approved' => 4,
        ]);
        TransferItem::factory()->create([
            'transfer_id' => $transfer->id,
            'quantity_approved' => null,
        ]);

        $this->assertNull($transfer->total_quantity_approved);
    }

    public function test_total_quantity_approved_returns_null_when_no_items(): void
    {
        $transfer = Transfer::factory()->create(['quantity_approved' => null]);
        $this->assertNull($transfer->total_quantity_approved);
    }
}
