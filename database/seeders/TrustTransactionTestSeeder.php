<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Database\Seeder;

class TrustTransactionTestSeeder extends Seeder
{
    public function run(): void
    {
        $trust = TrustRelationship::with(['requesterLocation', 'requestedLocation'])->findOrFail(1);

        $requester = $trust->requesterLocation;
        $requested = $trust->requestedLocation;

        // Grab a user from each side, falling back to any user
        $requesterUser = User::whereHas('locations', fn ($q) => $q->where('locations.id', $requester->id))->first()
            ?? User::first();
        $requestedUser = User::whereHas('locations', fn ($q) => $q->where('locations.id', $requested->id))->first()
            ?? User::first();

        // Grab up to 3 items from the requester location to use as transfer source
        $sourceItems = Item::where('location_id', $requester->id)->limit(3)->get();

        if ($sourceItems->count() < 2) {
            $this->command->warn("Fewer than 2 items in location '{$requester->name}' — grabbing from any location.");
            $sourceItems = Item::limit(3)->get();
        }

        // 1. Manual credit — requester tops up the balance first (so debit won't fail)
        $trust->credit(500.00, $requesterUser, $requester, 'Manual balance top-up — Q2 operating funds');
        $this->command->line('  ✓ credit');

        // 2. Transfer charge — multi-item completed transfer
        $quantities = $sourceItems->map(fn () => rand(2, 6));
        $totalQty = $quantities->sum();

        $transfer = Transfer::create([
            'source_location_id'      => $requester->id,
            'destination_location_id' => $requested->id,
            'requested_by_user_id'    => $requesterUser->id,
            'approved_by_user_id'     => $requestedUser->id,
            'quantity_requested'      => $totalQty,
            'quantity_approved'       => $totalQty,
            'status'                  => 'completed',
            'is_trusted_transfer'     => true,
            'sender_approved_at'      => now()->subDays(4),
            'receiver_approved_at'    => now()->subDays(4),
            'completed_at'            => now()->subDays(4),
            'charge_applied'          => true,
            'charge_amount'           => 212.50,
            'notes'                   => 'Multi-item test transfer for CSV export verification',
        ]);

        foreach ($sourceItems as $i => $item) {
            $qty = $quantities[$i];
            TransferItem::create([
                'transfer_id'           => $transfer->id,
                'source_item_id'        => $item->id,
                'destination_item_id'   => null,
                'source_item_name'      => $item->name,
                'destination_item_name' => $item->name,
                'quantity'              => $qty,
                'quantity_approved'     => $qty,
                'transfer_type'         => 'permanent',
                'merged'                => false,
            ]);
        }

        // Record the charge against the trust balance
        $trust->credit(212.50, $requesterUser, $requester,
            "Transfer #{$transfer->id} — {$sourceItems->count()}-item trusted transfer charge", $transfer);
        $this->command->line('  ✓ transfer_charge (multi-item transfer)');

        // 3. Manual debit — requested side withdraws funds
        $trust->debit(88.75, $requestedUser, $requested, 'Reimbursement for shared consumables used in joint project');
        $this->command->line('  ✓ debit');

        // 4. Audit entry — lifecycle event
        $trust->logAudit($requesterUser, $requester,
            'Trust relationship settings updated: charge_setting changed from "never" to "ask"');
        $this->command->line('  ✓ audit');

        $this->command->info("Done — 4 transactions added to trust relationship #{$trust->id} ({$requester->name} ↔ {$requested->name}).");
    }
}
