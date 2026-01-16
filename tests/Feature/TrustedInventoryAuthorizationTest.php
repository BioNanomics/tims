<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedInventoryAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that users cannot access trusted inventory without proper authorization.
     */
    public function test_user_cannot_access_trusted_inventory_without_trust_relationship(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        // User is inventory_manager at locationA
        $locationA->addUser($user, 'inventory_manager');

        // No trust relationship exists
        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertForbidden();
    }

    /**
     * Test that users cannot access trusted inventory when trust relationship is pending.
     */
    public function test_user_cannot_access_trusted_inventory_with_pending_trust(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // Create pending trust relationship
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertForbidden();
    }

    /**
     * Test that users cannot access trusted inventory when trust relationship is revoked.
     */
    public function test_user_cannot_access_trusted_inventory_with_revoked_trust(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // Create revoked trust relationship
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'revoked_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertForbidden();
    }

    /**
     * Test that users cannot access trusted inventory when browsing permission is not granted.
     */
    public function test_user_cannot_access_trusted_inventory_without_browsing_permission(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // Create approved trust relationship but without browsing permission
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => false, // Permission not granted
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertForbidden();
    }

    /**
     * Test that members cannot access trusted inventory even with proper trust relationship.
     */
    public function test_member_cannot_access_trusted_inventory_even_with_trust(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        // User is only a member at locationA
        $locationA->addUser($user, 'member');

        // Create approved trust relationship with browsing permission
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertForbidden();
    }

    /**
     * Test that inventory_manager can access trusted inventory with proper authorization.
     */
    public function test_inventory_manager_can_access_trusted_inventory_with_proper_authorization(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // Create approved trust relationship with browsing permission
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertOk();
    }

    /**
     * Test that admin can access trusted inventory with proper authorization.
     */
    public function test_admin_can_access_trusted_inventory_with_proper_authorization(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'admin');

        // Create approved trust relationship with browsing permission
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertOk();
    }

    /**
     * Test that global admin can access any location's inventory.
     */
    public function test_global_admin_can_access_any_location_inventory(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        // No trust relationship needed for global admin
        $response = $this->actingAs($user)->get("/trusted-inventory/{$location->id}");

        $response->assertOk();
    }

    /**
     * Test authorization works in reverse direction (user's location is requested).
     */
    public function test_authorization_works_when_user_location_is_requested(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // LocationB is the requester, locationA is requested
        // LocationB grants browsing permission to locationA
        TrustRelationship::create([
            'requester_location_id' => $locationB->id,
            'requested_location_id' => $locationA->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requester_allow_inventory_browsing' => true, // LocationB grants permission
        ]);

        // User at locationA should be able to browse locationB's inventory
        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");

        $response->assertOk();
    }

    /**
     * Test that users cannot guess location IDs to access unauthorized inventory.
     */
    public function test_user_cannot_guess_location_ids_to_access_inventory(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // Create multiple locations that user shouldn't have access to
        $unauthorizedLocations = Location::factory()->count(5)->create();

        foreach ($unauthorizedLocations as $location) {
            $response = $this->actingAs($user)->get("/trusted-inventory/{$location->id}");
            $response->assertForbidden();
        }
    }

    /**
     * Test that authorization matches navigation dropdown logic.
     */
    public function test_authorization_matches_navigation_dropdown_logic(): void
    {
        $user = User::factory()->create();
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationC = Location::factory()->create();

        $locationA->addUser($user, 'inventory_manager');

        // LocationB grants browsing to locationA
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => true,
        ]);

        // LocationC does NOT grant browsing to locationA
        TrustRelationship::create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationC->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'requested_allow_inventory_browsing' => false,
        ]);

        // User should be able to access locationB (appears in dropdown)
        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationB->id}");
        $response->assertOk();

        // User should NOT be able to access locationC (doesn't appear in dropdown)
        $response = $this->actingAs($user)->get("/trusted-inventory/{$locationC->id}");
        $response->assertForbidden();
    }
}


