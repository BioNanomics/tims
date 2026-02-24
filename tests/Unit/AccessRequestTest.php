<?php

namespace Tests\Unit;

use App\Models\AccessRequest;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_approve_sets_status_and_adds_user_to_location(): void
    {
        $accessRequest = AccessRequest::factory()->create();
        $responder = User::factory()->create();

        $accessRequest->approve($responder);

        $accessRequest->refresh();
        $this->assertEquals('approved', $accessRequest->status);
        $this->assertEquals($responder->id, $accessRequest->responded_by);
        $this->assertNotNull($accessRequest->responded_at);
        $this->assertTrue($accessRequest->location->hasUser($accessRequest->user));
    }

    public function test_reject_sets_status_and_does_not_add_user(): void
    {
        $accessRequest = AccessRequest::factory()->create();
        $responder = User::factory()->create();

        $accessRequest->reject($responder);

        $accessRequest->refresh();
        $this->assertEquals('rejected', $accessRequest->status);
        $this->assertEquals($responder->id, $accessRequest->responded_by);
        $this->assertNotNull($accessRequest->responded_at);
        $this->assertFalse($accessRequest->location->hasUser($accessRequest->user));
    }

    public function test_scope_pending(): void
    {
        $pending = AccessRequest::factory()->create(['status' => 'pending']);
        AccessRequest::factory()->create(['status' => 'approved']);
        AccessRequest::factory()->create(['status' => 'rejected']);

        $results = AccessRequest::pending()->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains($pending));
    }

    public function test_scope_approved(): void
    {
        AccessRequest::factory()->create(['status' => 'pending']);
        $approved = AccessRequest::factory()->create(['status' => 'approved']);
        AccessRequest::factory()->create(['status' => 'rejected']);

        $results = AccessRequest::approved()->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains($approved));
    }

    public function test_scope_rejected(): void
    {
        AccessRequest::factory()->create(['status' => 'pending']);
        AccessRequest::factory()->create(['status' => 'approved']);
        $rejected = AccessRequest::factory()->create(['status' => 'rejected']);

        $results = AccessRequest::rejected()->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains($rejected));
    }

    public function test_user_relationship(): void
    {
        $user = User::factory()->create();
        $accessRequest = AccessRequest::factory()->create(['user_id' => $user->id]);

        $this->assertInstanceOf(User::class, $accessRequest->user);
        $this->assertEquals($user->id, $accessRequest->user->id);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $accessRequest = AccessRequest::factory()->create(['location_id' => $location->id]);

        $this->assertInstanceOf(Location::class, $accessRequest->location);
        $this->assertEquals($location->id, $accessRequest->location->id);
    }

    public function test_responder_relationship(): void
    {
        $responder = User::factory()->create();
        $accessRequest = AccessRequest::factory()->create([
            'responded_by' => $responder->id,
        ]);

        $this->assertInstanceOf(User::class, $accessRequest->responder);
        $this->assertEquals($responder->id, $accessRequest->responder->id);
    }

    public function test_responded_at_is_cast_to_datetime(): void
    {
        $accessRequest = AccessRequest::factory()->create();
        $responder = User::factory()->create();

        $accessRequest->approve($responder);
        $accessRequest->refresh();

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $accessRequest->responded_at);
    }
}
