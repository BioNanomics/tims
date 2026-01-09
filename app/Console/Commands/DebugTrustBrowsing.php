<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Gate;

class DebugTrustBrowsing extends Command
{
    protected $signature = 'debug:trust-browsing {user_id} {target_location_id}';
    protected $description = 'Debug why a user cannot browse a trusted location';

    public function handle()
    {
        $userId = $this->argument('user_id');
        $targetLocationId = $this->argument('target_location_id');

        $user = User::find($userId);
        $targetLocation = Location::find($targetLocationId);

        if (!$user) {
            $this->error("User {$userId} not found");
            return 1;
        }

        if (!$targetLocation) {
            $this->error("Location {$targetLocationId} not found");
            return 1;
        }

        $this->info("=== Debug Trust Browsing ===");
        $this->info("User: {$user->name} (ID: {$user->id})");
        $this->info("Target Location: {$targetLocation->name} (ID: {$targetLocation->id})");
        $this->newLine();

        // Check if user is global admin
        $this->info("Is Global Admin: " . ($user->isAdmin() ? 'YES' : 'NO'));
        $this->newLine();

        // Get user's locations with roles
        $this->info("User's Locations:");
        $userLocations = $user->locations()->get();
        foreach ($userLocations as $location) {
            $role = $location->pivot->role;
            $this->line("  - {$location->name} (ID: {$location->id}) - Role: {$role}");
        }
        $this->newLine();

        // Get locations where user is admin or inventory_manager
        $managerLocations = $user->locations()
            ->wherePivotIn('role', ['admin', 'inventory_manager'])
            ->pluck('locations.id')
            ->toArray();
        
        $this->info("Locations where user is admin/inventory_manager: " . implode(', ', $managerLocations));
        $this->newLine();

        // Check trust relationships
        $this->info("Trust Relationships:");
        $trusts = TrustRelationship::where('status', 'approved')
            ->whereNull('revoked_at')
            ->where(function ($query) use ($managerLocations, $targetLocation) {
                $query->where(function ($q) use ($managerLocations, $targetLocation) {
                    $q->whereIn('requester_location_id', $managerLocations)
                      ->where('requested_location_id', $targetLocation->id);
                })->orWhere(function ($q) use ($managerLocations, $targetLocation) {
                    $q->where('requester_location_id', $targetLocation->id)
                      ->whereIn('requested_location_id', $managerLocations);
                });
            })
            ->get();

        if ($trusts->isEmpty()) {
            $this->warn("  No active trust relationships found!");
        } else {
            foreach ($trusts as $trust) {
                $this->line("  Trust ID: {$trust->id}");
                $this->line("    Requester: Location {$trust->requester_location_id}");
                $this->line("    Requested: Location {$trust->requested_location_id}");
                $this->line("    Status: {$trust->status}");
                $this->line("    Revoked: " . ($trust->revoked_at ? 'YES' : 'NO'));
                $this->line("    Requester allows browsing: " . ($trust->requester_allow_inventory_browsing ? 'YES' : 'NO'));
                $this->line("    Requested allows browsing: " . ($trust->requested_allow_inventory_browsing ? 'YES' : 'NO'));
                $this->newLine();
            }
        }

        // Test the policy
        $this->info("Policy Check:");
        $canBrowse = Gate::forUser($user)->allows('browseInventory', $targetLocation);
        $this->line("  Can browse: " . ($canBrowse ? 'YES' : 'NO'));

        if (!$canBrowse) {
            $this->error("\n❌ User CANNOT browse this location's inventory");
            $this->info("\nPossible reasons:");
            $this->line("  1. User doesn't have admin/inventory_manager role at any location");
            $this->line("  2. No active trust relationship exists");
            $this->line("  3. Trust relationship doesn't have browsing enabled on the correct side");
        } else {
            $this->info("\n✅ User CAN browse this location's inventory");
        }

        return 0;
    }
}

