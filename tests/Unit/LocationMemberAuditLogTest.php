<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\LocationMemberAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationMemberAuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_creates_audit_entry(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();
        $target = User::factory()->create();

        $entry = LocationMemberAuditLog::log(
            $location,
            $actor,
            'role_changed',
            $target,
            ['role' => 'member'],
            ['role' => 'admin'],
            ['reason' => 'promotion']
        );

        $this->assertDatabaseHas('location_member_audit_logs', [
            'id' => $entry->id,
            'location_id' => $location->id,
            'actor_user_id' => $actor->id,
            'target_user_id' => $target->id,
            'action' => 'role_changed',
        ]);

        $this->assertEquals(['role' => 'member'], $entry->old_value);
        $this->assertEquals(['role' => 'admin'], $entry->new_value);
        $this->assertEquals(['reason' => 'promotion'], $entry->metadata);
    }

    public function test_log_creates_entry_without_target_user(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $entry = LocationMemberAuditLog::log(
            $location,
            $actor,
            'join_link_created'
        );

        $this->assertNull($entry->target_user_id);
        $this->assertNull($entry->old_value);
        $this->assertNull($entry->new_value);
    }

    public function test_get_action_description_returns_known_actions(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $actions = [
            'role_changed' => 'Changed role',
            'suspended' => 'Suspended',
            'unsuspended' => 'Unsuspended',
            'invited' => 'Invited',
            'invitation_accepted' => 'Invitation accepted',
            'invitation_declined' => 'Invitation declined',
            'join_request_created' => 'Join request created',
            'join_request_approved' => 'Join request approved',
            'join_request_denied' => 'Join request denied',
            'member_added' => 'Added as member',
            'member_removed' => 'Removed',
            'join_link_created' => 'Join link created',
            'join_link_revoked' => 'Join link revoked',
            'ownership_transferred' => 'Ownership transferred to',
        ];

        foreach ($actions as $action => $description) {
            $entry = LocationMemberAuditLog::log($location, $actor, $action);
            $this->assertEquals($description, $entry->getActionDescription(), "Action '{$action}' should map to '{$description}'");
        }
    }

    public function test_get_action_description_returns_action_key_for_unknown_action(): void
    {
        $entry = new LocationMemberAuditLog();
        $entry->action = 'unknown_action';

        $this->assertEquals('unknown_action', $entry->getActionDescription());
    }

    public function test_timestamps_are_disabled(): void
    {
        $log = new LocationMemberAuditLog();

        $this->assertFalse($log->timestamps);
    }

    public function test_created_at_is_cast_to_datetime(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $entry = LocationMemberAuditLog::log($location, $actor, 'member_added');

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $entry->created_at);
    }

    public function test_old_and_new_values_cast_as_arrays(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $entry = LocationMemberAuditLog::log(
            $location,
            $actor,
            'role_changed',
            null,
            ['role' => 'member'],
            ['role' => 'admin']
        );

        $entry->refresh();

        $this->assertIsArray($entry->old_value);
        $this->assertIsArray($entry->new_value);
    }

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $entry = LocationMemberAuditLog::log($location, $actor, 'member_added');

        $this->assertInstanceOf(Location::class, $entry->location);
        $this->assertEquals($location->id, $entry->location->id);
    }

    public function test_target_user_relationship(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();
        $target = User::factory()->create();

        $entry = LocationMemberAuditLog::log($location, $actor, 'suspended', $target);

        $this->assertInstanceOf(User::class, $entry->targetUser);
        $this->assertEquals($target->id, $entry->targetUser->id);
    }

    public function test_actor_user_relationship(): void
    {
        $location = Location::factory()->create();
        $actor = User::factory()->create();

        $entry = LocationMemberAuditLog::log($location, $actor, 'member_added');

        $this->assertInstanceOf(User::class, $entry->actorUser);
        $this->assertEquals($actor->id, $entry->actorUser->id);
    }
}
