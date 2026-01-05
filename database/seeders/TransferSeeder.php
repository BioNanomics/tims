<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Database\Seeder;

class TransferSeeder extends Seeder
{
    /**
     * Seed sample transfers for testing.
     */
    public function run(): void
    {
        $supplier = Location::where('name', 'Central Supply')->first();
        $teamAlpha = Location::where('name', 'Team Alpha')->first();
        $teamBeta = Location::where('name', 'Team Beta')->first();

        $team1Owner = User::where('email', 'team1-owner@tims.local')->first();
        $team2Owner = User::where('email', 'team2-owner@tims.local')->first();
        $supplierOwner = User::where('email', 'supplier-owner@tims.local')->first();

        $swerve = Item::where('name', 'Swerve Drive Module')->first();
        $neo = Item::where('name', 'NEO Brushless Motor')->first();
        $sparkMax = Item::where('name', 'SPARK MAX Motor Controller')->first();

        // Transfer 1: Pending - Team Alpha requesting from Central Supply
        $transfer1 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamAlpha->id,
            'requested_by_user_id' => $team1Owner->id,
            'quantity_requested' => 2,
            'status' => 'pending',
            'notes' => 'Need swerve modules for competition robot',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer1->id,
            'source_item_id' => $swerve->id,
            'destination_item_id' => null,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Transfer 2: Approved - Ready for Team Beta to complete
        $transfer2 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamBeta->id,
            'requested_by_user_id' => $team2Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 4,
            'quantity_approved' => 4,
            'status' => 'approved',
            'notes' => 'NEO motors for drivetrain',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer2->id,
            'source_item_id' => $neo->id,
            'destination_item_id' => null,
            'quantity' => 4,
            'transfer_type' => 'permanent',
        ]);

        // Transfer 3: Completed - Historical record with balance impact
        $transfer3 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamAlpha->id,
            'requested_by_user_id' => $team1Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 2,
            'quantity_approved' => 2,
            'status' => 'completed',
            'notes' => 'Motor controllers for robot',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer3->id,
            'source_item_id' => $sparkMax->id,
            'destination_item_id' => null,
            'quantity' => 2,
            'transfer_type' => 'permanent',
        ]);

        // Update trust relationship balance to reflect the completed transfer
        // $180 worth of items (2 x $90 SPARK MAX)
        $trustRelationship = TrustRelationship::where(function ($query) use ($supplier, $teamAlpha) {
            $query->where('requester_location_id', $teamAlpha->id)
                  ->where('requested_location_id', $supplier->id);
        })->orWhere(function ($query) use ($supplier, $teamAlpha) {
            $query->where('requester_location_id', $supplier->id)
                  ->where('requested_location_id', $teamAlpha->id);
        })->first();

        if ($trustRelationship) {
            // Determine which location is the requester to adjust balance correctly
            if ($trustRelationship->requester_location_id == $teamAlpha->id) {
                // Team Alpha is requester, they owe more (negative balance)
                $trustRelationship->decrement('balance', 180.00);
            } else {
                // Supplier is requester, Team Alpha owes them (positive balance for supplier)
                $trustRelationship->increment('balance', 180.00);
            }
        }

        // Decrement supplier inventory
        $sparkMax->decrement('quantity_on_hand', 2);

        // Create the item at Team Alpha
        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'SPARK MAX Motor Controller',
            'sku' => 'REV-11-2158',
            'price' => 90.00,
            'quantity_on_hand' => 2,
            'restock_threshold' => 0,
            'consumable' => false,
            'notes' => 'Received from Central Supply',
        ]);

        // Get more items for additional transfer scenarios
        $buttonHeadScrews = Item::where('name', '10-32 x 1/2" Button Head Screws (100pk)')
            ->where('location_id', $supplier->id)->first();
        $aluminumExtrusion = Item::where('name', 'Aluminum Extrusion 1x1 - 48" Length')
            ->where('location_id', $supplier->id)->first();
        $roborio = Item::where('name', 'RoboRIO 2')
            ->where('location_id', $supplier->id)->first();

        // ========================================
        // Transfer 4: Loan Transfer - Active loan with expected return
        // ========================================
        $transfer4 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamAlpha->id,
            'requested_by_user_id' => $team1Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 1,
            'quantity_approved' => 1,
            'status' => 'completed',
            'notes' => 'Borrowing RoboRIO for testing',
            'created_at' => now()->subDays(3),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer4->id,
            'source_item_id' => $roborio->id,
            'destination_item_id' => null,
            'quantity' => 1,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(14),
        ]);

        // Decrement supplier inventory for the loan
        $roborio->decrement('quantity_on_hand', 1);

        // Create loaned item at Team Alpha
        Item::create([
            'location_id' => $teamAlpha->id,
            'name' => 'RoboRIO 2',
            'sku' => 'NI-RIO2',
            'price' => 500.00,
            'cost' => 425.00,
            'quantity_on_hand' => 1,
            'restock_threshold' => 0,
            'consumable' => false,
            'notes' => 'On loan from Central Supply - return by ' . now()->addDays(14)->format('Y-m-d'),
        ]);

        // ========================================
        // Transfer 5: Overdue Loan - Past expected return date
        // ========================================
        $transfer5 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamBeta->id,
            'requested_by_user_id' => $team2Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 10,
            'quantity_approved' => 10,
            'status' => 'completed',
            'notes' => 'Aluminum extrusion for prototyping - should have been returned',
            'created_at' => now()->subDays(20),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer5->id,
            'source_item_id' => $aluminumExtrusion->id,
            'destination_item_id' => null,
            'quantity' => 10,
            'transfer_type' => 'loan',
            'expected_return_at' => now()->subDays(5), // 5 days overdue
        ]);

        // Decrement supplier inventory
        $aluminumExtrusion->decrement('quantity_on_hand', 10);

        // Create loaned item at Team Beta
        Item::create([
            'location_id' => $teamBeta->id,
            'name' => 'Aluminum Extrusion 1x1 - 48" Length',
            'sku' => 'WCP-0001',
            'price' => 18.00,
            'cost' => 14.40,
            'quantity_on_hand' => 10,
            'restock_threshold' => 0,
            'consumable' => false,
            'notes' => 'OVERDUE LOAN from Central Supply - was due ' . now()->subDays(5)->format('Y-m-d'),
        ]);

        // ========================================
        // Transfer 6: Rejected Transfer
        // ========================================
        $transfer6 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamAlpha->id,
            'requested_by_user_id' => $team1Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 10,
            'quantity_approved' => 0,
            'status' => 'rejected',
            'notes' => 'Request for 10 NEO motors rejected - insufficient stock and budget concerns',
            'created_at' => now()->subDays(8),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer6->id,
            'source_item_id' => $neo->id,
            'destination_item_id' => null,
            'quantity' => 10,
            'transfer_type' => 'permanent',
        ]);

        // ========================================
        // Transfer 7: Transfer with Charge Applied
        // ========================================
        $transfer7 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamBeta->id,
            'requested_by_user_id' => $team2Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 5,
            'quantity_approved' => 5,
            'status' => 'completed',
            'charge_applied' => true,
            'charge_amount' => 60.00, // 5 x $12
            'notes' => 'Button head screws for robot assembly - charged to Team Beta account',
            'created_at' => now()->subDays(12),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer7->id,
            'source_item_id' => $buttonHeadScrews->id,
            'destination_item_id' => null,
            'quantity' => 5,
            'transfer_type' => 'permanent',
        ]);

        // Update trust relationship balance for the charge
        $trustRelationshipBeta = TrustRelationship::where(function ($query) use ($supplier, $teamBeta) {
            $query->where('requester_location_id', $teamBeta->id)
                  ->where('requested_location_id', $supplier->id);
        })->orWhere(function ($query) use ($supplier, $teamBeta) {
            $query->where('requester_location_id', $supplier->id)
                  ->where('requested_location_id', $teamBeta->id);
        })->first();

        if ($trustRelationshipBeta) {
            if ($trustRelationshipBeta->requester_location_id == $teamBeta->id) {
                $trustRelationshipBeta->decrement('balance', 60.00);
            } else {
                $trustRelationshipBeta->increment('balance', 60.00);
            }
        }

        // Decrement supplier inventory
        $buttonHeadScrews->decrement('quantity_on_hand', 5);

        // Create item at Team Beta
        Item::create([
            'location_id' => $teamBeta->id,
            'name' => '10-32 x 1/2" Button Head Screws (100pk)',
            'sku' => 'MCM-92095A115',
            'price' => 12.00,
            'cost' => 9.60,
            'quantity_on_hand' => 5,
            'restock_threshold' => 1,
            'consumable' => true,
            'notes' => 'Received from Central Supply - charged $60.00',
        ]);

        // ========================================
        // Transfer 8: Partial Approval
        // ========================================
        $transfer8 = Transfer::create([
            'source_location_id' => $supplier->id,
            'destination_location_id' => $teamAlpha->id,
            'requested_by_user_id' => $team1Owner->id,
            'approved_by_user_id' => $supplierOwner->id,
            'quantity_requested' => 6,
            'quantity_approved' => 3, // Only approved half
            'status' => 'approved',
            'notes' => 'Requested 6 swerve modules but only 3 available in stock',
            'created_at' => now()->subDays(4),
        ]);

        TransferItem::create([
            'transfer_id' => $transfer8->id,
            'source_item_id' => $swerve->id,
            'destination_item_id' => null,
            'quantity' => 3, // Approved quantity
            'transfer_type' => 'permanent',
        ]);
    }
}

