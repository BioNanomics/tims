<?php

namespace Tests\Feature;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessRequestControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    // ──────────────────────────────────────────────────
    // index
    // ──────────────────────────────────────────────────

    public function test_index_returns_pending_access_requests(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
            'message' => 'Please let me in',
        ]);

        // Also create a non-pending request that should NOT appear
        AccessRequest::factory()->create([
            'user_id' => User::factory()->create()->id,
            'location_id' => $location->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($admin)->get(route('locations.access-requests.index', $location));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Locations/AccessRequests/Index')
            ->has('requests', 1)
            ->where('requests.0.id', $accessRequest->id)
            ->where('requests.0.message', 'Please let me in')
            ->where('location.id', $location->id)
        );
    }

    public function test_index_requires_authentication(): void
    {
        $location = Location::factory()->create();

        $response = $this->get(route('locations.access-requests.index', $location));

        $response->assertRedirect(route('login'));
    }

    public function test_index_requires_authorization(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $response = $this->actingAs($member)->get(route('locations.access-requests.index', $location));

        $response->assertForbidden();
    }

    // ──────────────────────────────────────────────────
    // approve
    // ──────────────────────────────────────────────────

    public function test_approve_grants_access_and_updates_status(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($admin)->patch(route('access-requests.approve', $accessRequest));

        $response->assertRedirect(route('locations.access-requests.index', $location));
        $response->assertSessionHas('success');

        $accessRequest->refresh();
        $this->assertEquals('approved', $accessRequest->status);
        $this->assertEquals($admin->id, $accessRequest->responded_by);
        $this->assertNotNull($accessRequest->responded_at);

        // User should now be a member of the location
        $this->assertTrue($location->hasUser($requester));
    }

    public function test_approve_requires_authorization(): void
    {
        $member = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($member)->patch(route('access-requests.approve', $accessRequest));

        $response->assertForbidden();

        // Status should remain pending
        $this->assertEquals('pending', $accessRequest->fresh()->status);
    }

    public function test_approve_already_processed_request_returns_error(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $location->id,
            'status' => 'rejected',
            'responded_by' => $admin->id,
            'responded_at' => now(),
        ]);

        $response = $this->actingAs($admin)->patch(route('access-requests.approve', $accessRequest));

        $response->assertSessionHasErrors('request');
    }

    // ──────────────────────────────────────────────────
    // reject
    // ──────────────────────────────────────────────────

    public function test_reject_denies_access_and_updates_status(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($admin)->patch(route('access-requests.reject', $accessRequest));

        $response->assertRedirect(route('locations.access-requests.index', $location));
        $response->assertSessionHas('success');

        $accessRequest->refresh();
        $this->assertEquals('rejected', $accessRequest->status);
        $this->assertEquals($admin->id, $accessRequest->responded_by);
        $this->assertNotNull($accessRequest->responded_at);

        // User should NOT be a member of the location
        $this->assertFalse($location->hasUser($requester));
    }

    public function test_reject_requires_authorization(): void
    {
        $member = User::factory()->create();
        $requester = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $accessRequest = AccessRequest::factory()->create([
            'user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($member)->patch(route('access-requests.reject', $accessRequest));

        $response->assertForbidden();

        // Status should remain pending
        $this->assertEquals('pending', $accessRequest->fresh()->status);
    }

    public function test_reject_already_processed_request_returns_error(): void
    {
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');

        $accessRequest = AccessRequest::factory()->create([
            'location_id' => $location->id,
            'status' => 'approved',
            'responded_by' => $admin->id,
            'responded_at' => now(),
        ]);

        $response = $this->actingAs($admin)->patch(route('access-requests.reject', $accessRequest));

        $response->assertSessionHasErrors('request');
    }
}
