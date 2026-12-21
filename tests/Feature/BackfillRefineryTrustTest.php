<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * tims:backfill-refinery-trust (#258): every existing location ends up with exactly one
 * active REFINERY relationship with the #257 defaults.
 */
class BackfillRefineryTrustTest extends TestCase
{
    use RefreshDatabase;

    private Location $refinery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->refinery = Location::factory()->create(['name' => 'The REFINERY']);
        config(['tims.refinery_location_id' => $this->refinery->id]);
    }

    private function relationship(Location $team, Location $refinery, array $attributes = [], float $balance = 0): TrustRelationship
    {
        $relationship = TrustRelationship::create($attributes + [
            'requester_location_id' => $team->id,
            'requested_location_id' => $refinery->id,
            'status' => 'pending',
            'requested_at' => now()->subMonth(),
            'requester_charge_setting' => 'never',
            'requested_charge_setting' => 'ask',
            'requester_auto_approve_incoming' => true,
            'requested_auto_approve_incoming' => true,
            'requester_allow_inventory_browsing' => true,
            'requested_allow_inventory_browsing' => false,
        ]);
        if ($balance !== 0.0) {
            $relationship->forceFill(['balance' => $balance])->save();
        }

        return $relationship;
    }

    private function assertActiveWithDefaults(Location $team): TrustRelationship
    {
        $this->assertSame(1, TrustRelationship::betweenLocations($team, $this->refinery)->count());
        $relationship = TrustRelationship::betweenLocations($team, $this->refinery)->sole();

        $this->assertTrue($relationship->isActive());
        $this->assertNull($relationship->revoked_by_location_id);
        $this->assertSame('always', $relationship->getChargeSettingForSender($team->id));
        $this->assertSame('always', $relationship->getChargeSettingForSender($this->refinery->id));
        $this->assertTrue($relationship->allowsInventoryBrowsingBy($team->id));
        $this->assertFalse($relationship->allowsInventoryBrowsingBy($this->refinery->id));

        $teamSide = $relationship->requester_location_id === $team->id ? 'requester' : 'requested';
        $refinerySide = $teamSide === 'requester' ? 'requested' : 'requester';
        $this->assertFalse($relationship->{"{$teamSide}_auto_approve_incoming"});
        $this->assertFalse($relationship->{"{$refinerySide}_auto_approve_incoming"});

        return $relationship;
    }

    public function test_a_location_without_a_relationship_gets_one(): void
    {
        $team = Location::factory()->create();

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Created: 1 · Activated: 0 · Reactivated: 0 · Unchanged: 0')
            ->assertSuccessful();

        $relationship = $this->assertActiveWithDefaults($team);
        $this->assertSame($team->id, $relationship->requester_location_id);
    }

    public function test_a_pending_relationship_is_activated_with_the_defaults(): void
    {
        $team = Location::factory()->create();
        $relationship = $this->relationship($team, $this->refinery);

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Activated: 1')
            ->assertSuccessful();

        $this->assertSame($relationship->id, $this->assertActiveWithDefaults($team)->id);
    }

    public function test_a_pending_relationship_requested_by_the_refinery_is_activated_without_changing_direction(): void
    {
        $team = Location::factory()->create();
        $relationship = $this->relationship($this->refinery, $team);

        $this->artisan('tims:backfill-refinery-trust')->assertSuccessful();

        $active = $this->assertActiveWithDefaults($team);
        $this->assertSame($relationship->id, $active->id);
        $this->assertSame($this->refinery->id, $active->requester_location_id);
    }

    public function test_a_rejected_relationship_is_activated(): void
    {
        $team = Location::factory()->create();
        $this->relationship($team, $this->refinery, ['status' => 'rejected', 'responded_at' => now()->subWeek()]);

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Activated: 1')
            ->assertSuccessful();

        $this->assertActiveWithDefaults($team);
    }

    public function test_a_revoked_relationship_is_reactivated_keeping_its_balance_and_history(): void
    {
        $team = Location::factory()->create();
        $admin = User::factory()->create();
        $relationship = $this->relationship($team, $this->refinery, ['status' => 'approved', 'responded_at' => now()->subMonth()]);
        $relationship->credit(125.50, $admin, $team, 'Old credit');
        $relationship->revoke($this->refinery);

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Reactivated: 1')
            ->assertSuccessful();

        $active = $this->assertActiveWithDefaults($team);
        $this->assertSame($relationship->id, $active->id);
        $this->assertSame('125.50', $active->balance);
        $this->assertSame(1, $active->transactions()->where('description', 'Old credit')->count());
    }

    public function test_an_active_relationship_keeps_its_settings(): void
    {
        $team = Location::factory()->create();
        $relationship = $this->relationship($team, $this->refinery, ['status' => 'approved', 'responded_at' => now()->subMonth()]);
        $before = $relationship->fresh()->getAttributes();

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Unchanged: 1')
            ->assertSuccessful();

        $this->assertEquals($before, $relationship->fresh()->getAttributes());
    }

    public function test_the_refinery_gets_no_relationship_with_itself(): void
    {
        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Created: 0')
            ->assertSuccessful();

        $this->assertSame(0, TrustRelationship::count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $none = Location::factory()->create();
        $pending = Location::factory()->create();
        $revoked = Location::factory()->create();
        $this->relationship($pending, $this->refinery);
        $this->relationship($revoked, $this->refinery, ['status' => 'revoked', 'revoked_at' => now(), 'revoked_by_location_id' => $revoked->id]);
        $before = TrustRelationship::orderBy('id')->get()->map->getAttributes()->all();

        $this->artisan('tims:backfill-refinery-trust', ['--dry-run' => true])
            ->expectsOutputToContain('Would create: 1 · Would activate: 1 · Would reactivate: 1 · Unchanged: 0')
            ->assertSuccessful();

        $this->assertEquals($before, TrustRelationship::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(0, TrustRelationship::betweenLocations($none, $this->refinery)->count());
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $locations = Location::factory()->count(2)->create();
        $this->relationship($locations[1], $this->refinery);

        $this->artisan('tims:backfill-refinery-trust')->assertSuccessful();
        $after = TrustRelationship::orderBy('id')->get()->map->getAttributes()->all();

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('Created: 0 · Activated: 0 · Reactivated: 0 · Unchanged: 2')
            ->assertSuccessful();

        $this->assertEquals($after, TrustRelationship::orderBy('id')->get()->map->getAttributes()->all());
        foreach ($locations as $location) {
            $this->assertActiveWithDefaults($location);
        }
    }

    public function test_audit_rows_are_written_when_a_user_is_given(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $created = Location::factory()->create();
        $pending = Location::factory()->create();
        $relationship = $this->relationship($pending, $this->refinery);

        $this->artisan('tims:backfill-refinery-trust', ['--user-id' => $admin->id])->assertSuccessful();

        $this->assertSame(1, TrustRelationship::betweenLocations($created, $this->refinery)->sole()->transactions()->where('type', 'audit')->count());
        $audit = $relationship->transactions()->where('type', 'audit')->sole();
        $this->assertSame($admin->id, $audit->performed_by_user_id);
        $this->assertStringContainsString("was 'pending'", $audit->description);
    }

    public function test_two_rows_for_the_same_pair_are_left_alone_and_reported(): void
    {
        $team = Location::factory()->create();
        $this->relationship($team, $this->refinery);
        $this->relationship($this->refinery, $team);

        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('more than one relationship row')
            ->assertFailed();

        $this->assertSame(0, TrustRelationship::betweenLocations($team, $this->refinery)->where('status', 'approved')->count());
    }

    public function test_missing_or_wrong_config_fails_without_writing(): void
    {
        Location::factory()->create();

        config(['tims.refinery_location_id' => null]);
        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('TIMS_REFINERY_LOCATION_ID is not set')
            ->assertFailed();

        config(['tims.refinery_location_id' => 999999]);
        $this->artisan('tims:backfill-refinery-trust')
            ->expectsOutputToContain('no location has that id')
            ->assertFailed();

        $this->assertSame(0, TrustRelationship::count());
    }
}
