<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\TrustRelationship;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_between_locations_finds_relationship_where_a_is_requester(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->first();

        $this->assertNotNull($found);
        $this->assertEquals($relationship->id, $found->id);
    }

    public function test_between_locations_finds_relationship_where_b_is_requester(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationB->id,
            'requested_location_id' => $locationA->id,
            'status' => 'approved',
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->first();

        $this->assertNotNull($found);
        $this->assertEquals($relationship->id, $found->id);
    }

    public function test_between_locations_accepts_integer_ids(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $relationship = TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
        ]);

        $found = TrustRelationship::betweenLocations($locationA->id, $locationB->id)->first();

        $this->assertNotNull($found);
        $this->assertEquals($relationship->id, $found->id);
    }

    public function test_between_locations_does_not_find_unrelated_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $locationC = Location::factory()->create();

        TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationC->id,
            'status' => 'approved',
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->first();

        $this->assertNull($found);
    }

    public function test_between_locations_with_active_scope_excludes_revoked(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'approved',
            'revoked_at' => now(),
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->active()->first();

        $this->assertNull($found);
    }

    public function test_between_locations_with_active_scope_excludes_pending(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'status' => 'pending',
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->active()->first();

        $this->assertNull($found);
    }

    public function test_between_locations_with_active_scope_finds_active_relationship(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        $relationship = TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
        ]);

        $found = TrustRelationship::betweenLocations($locationA, $locationB)->active()->first();

        $this->assertNotNull($found);
        $this->assertEquals($relationship->id, $found->id);
    }

    public function test_location_ids_browsable_by_returns_locations_granted_by_requested(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requested_allow_inventory_browsing' => true,
        ]);

        $browsable = TrustRelationship::locationIdsBrowsableBy(collect([$locationA->id]));

        $this->assertTrue($browsable->contains($locationB->id));
    }

    public function test_location_ids_browsable_by_returns_locations_granted_by_requester(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationB->id,
            'requested_location_id' => $locationA->id,
            'requester_allow_inventory_browsing' => true,
        ]);

        $browsable = TrustRelationship::locationIdsBrowsableBy(collect([$locationA->id]));

        $this->assertTrue($browsable->contains($locationB->id));
    }

    public function test_location_ids_browsable_by_excludes_non_browsable(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requested_allow_inventory_browsing' => false,
            'requester_allow_inventory_browsing' => false,
        ]);

        $browsable = TrustRelationship::locationIdsBrowsableBy(collect([$locationA->id]));

        $this->assertFalse($browsable->contains($locationB->id));
    }

    public function test_location_ids_browsable_by_excludes_revoked_relationships(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();

        TrustRelationship::factory()->approved()->create([
            'requester_location_id' => $locationA->id,
            'requested_location_id' => $locationB->id,
            'requested_allow_inventory_browsing' => true,
            'revoked_at' => now(),
        ]);

        $browsable = TrustRelationship::locationIdsBrowsableBy(collect([$locationA->id]));

        $this->assertFalse($browsable->contains($locationB->id));
    }

    public function test_location_ids_browsable_by_returns_empty_for_no_relationships(): void
    {
        $locationA = Location::factory()->create();

        $browsable = TrustRelationship::locationIdsBrowsableBy(collect([$locationA->id]));

        $this->assertTrue($browsable->isEmpty());
    }
}
