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
            'transfer_type' => 'permanent',
            'notes' => 'Need swerve modules for competition robot',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer1->id,
            'source_item_id' => $swerve->id,
            'destination_item_id' => null,
            'quantity' => 2,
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
            'transfer_type' => 'permanent',
            'notes' => 'NEO motors for drivetrain',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer2->id,
            'source_item_id' => $neo->id,
            'destination_item_id' => null,
            'quantity' => 4,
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
            'transfer_type' => 'permanent',
            'notes' => 'Motor controllers for robot',
        ]);

        TransferItem::create([
            'transfer_id' => $transfer3->id,
            'source_item_id' => $sparkMax->id,
            'destination_item_id' => null,
            'quantity' => 2,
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

        // Transfer 4: Loan - Team Alpha loaning to Team Beta (but needs trust first)
        // This is commented out since Team Alpha and Team Beta don't have approved trust yet
        // Uncomment after approving the pending trust relationship
        /*
        $transfer4 = Transfer::create([
            'source_location_id' => $teamAlpha->id,
            'destination_location_id' => $teamBeta->id,
            'requested_by_user_id' => $team2Owner->id,
            'quantity_requested' => 1,
            'status' => 'pending',
            'transfer_type' => 'loan',
            'expected_return_at' => now()->addDays(14),
            'notes' => 'Borrowing motor controller for testing',
        ]);
        */
    }
}

