<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustInvitationTokenTest extends TestCase
{
    use RefreshDatabase;

    // ─── Store (create token) ────────────────────────────────────────

    public function test_admin_can_create_token_with_expiration_and_max_uses(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 7,
                'max_uses' => 5,
            ]
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));
        $response->assertSessionHas('success', 'Trust invitation link created successfully.');
        $response->assertSessionHas('generated_token');

        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
            'max_uses' => 5,
            'uses_count' => 0,
            'is_active' => true,
        ]);
    }

    public function test_admin_can_create_token_with_no_max_uses_defaults_to_single_use(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 14,
            ]
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));

        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'location_id' => $location->id,
            'max_uses' => 1,
        ]);
    }

    public function test_admin_can_create_unlimited_use_token_by_passing_zero(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 7,
                'max_uses' => 0,
            ]
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));

        // 0 is converted to null by the mutator for unlimited uses
        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'location_id' => $location->id,
            'max_uses' => null,
        ]);
    }

    public function test_store_validates_expires_in_days_required(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'max_uses' => 5,
            ]
        );

        $response->assertSessionHasErrors('expires_in_days');
    }

    public function test_store_validates_expires_in_days_max(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 31,
                'max_uses' => 1,
            ]
        );

        $response->assertSessionHasErrors('expires_in_days');
    }

    public function test_store_validates_max_uses_max(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 7,
                'max_uses' => 101,
            ]
        );

        $response->assertSessionHasErrors('max_uses');
    }

    // ─── Index (list tokens) ────────────────────────────────────────

    public function test_admin_can_list_valid_tokens_for_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        // Create valid tokens
        $validToken = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create an expired token — should not appear
        TrustRelationshipInvitationToken::factory()->expired()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        // Create a revoked token — should not appear
        TrustRelationshipInvitationToken::factory()->inactive()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->getJson(
            route('locations.trust-invitation-tokens.index', $location)
        );

        $response->assertOk();
        $response->assertJsonCount(1, 'tokens');
        $response->assertJsonPath('tokens.0.id', $validToken->id);
    }

    public function test_index_does_not_include_fully_used_tokens(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        TrustRelationshipInvitationToken::factory()->fullyUsed()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
            'max_uses' => 3,
            'uses_count' => 3,
        ]);

        $response = $this->actingAs($user)->getJson(
            route('locations.trust-invitation-tokens.index', $location)
        );

        $response->assertOk();
        $response->assertJsonCount(0, 'tokens');
    }

    public function test_index_returns_token_details(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
            'max_uses' => 10,
            'uses_count' => 2,
        ]);

        $response = $this->actingAs($user)->getJson(
            route('locations.trust-invitation-tokens.index', $location)
        );

        $response->assertOk();
        $response->assertJsonPath('tokens.0.id', $token->id);
        $response->assertJsonPath('tokens.0.token', $token->token);
        $response->assertJsonPath('tokens.0.max_uses', 10);
        $response->assertJsonPath('tokens.0.uses_count', 2);
        $response->assertJsonPath('tokens.0.created_by', $user->name);
    }

    // ─── Destroy (revoke token) ─────────────────────────────────────

    public function test_admin_can_revoke_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
            'created_by_user_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.trust-invitation-tokens.destroy', [$location, $token])
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));
        $response->assertSessionHas('success', 'Trust invitation link revoked successfully.');

        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'id' => $token->id,
            'is_active' => false,
        ]);
    }

    public function test_cannot_revoke_token_belonging_to_another_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create();
        $location->addUser($user, 'admin');
        $otherLocation->addUser($user, 'admin');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $otherLocation->id,
            'created_by_user_id' => $user->id,
        ]);

        // Try to revoke the token via the wrong location
        $response = $this->actingAs($user)->delete(
            route('locations.trust-invitation-tokens.destroy', [$location, $token])
        );

        $response->assertNotFound();

        // Token should still be active
        $this->assertDatabaseHas('trust_relationship_invitation_tokens', [
            'id' => $token->id,
            'is_active' => true,
        ]);
    }

    // ─── Authorization ──────────────────────────────────────────────

    public function test_non_admin_member_cannot_create_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 7,
                'max_uses' => 1,
            ]
        );

        $response->assertForbidden();
    }

    public function test_non_admin_member_cannot_list_tokens(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->getJson(
            route('locations.trust-invitation-tokens.index', $location)
        );

        $response->assertForbidden();
    }

    public function test_non_admin_member_cannot_revoke_token(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.trust-invitation-tokens.destroy', [$location, $token])
        );

        $response->assertForbidden();
    }

    public function test_unauthenticated_user_cannot_access_token_routes(): void
    {
        $location = Location::factory()->create();

        $this->post(route('locations.trust-invitation-tokens.store', $location))
            ->assertRedirect(route('login'));

        $this->getJson(route('locations.trust-invitation-tokens.index', $location))
            ->assertUnauthorized();

        $token = TrustRelationshipInvitationToken::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->delete(route('locations.trust-invitation-tokens.destroy', [$location, $token]))
            ->assertRedirect(route('login'));
    }

    public function test_global_admin_can_manage_tokens_without_location_membership(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();

        // Store
        $response = $this->actingAs($admin)->post(
            route('locations.trust-invitation-tokens.store', $location),
            [
                'expires_in_days' => 7,
                'max_uses' => 1,
            ]
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));

        $token = TrustRelationshipInvitationToken::where('location_id', $location->id)->first();

        // Index
        $response = $this->actingAs($admin)->getJson(
            route('locations.trust-invitation-tokens.index', $location)
        );

        $response->assertOk();

        // Destroy
        $response = $this->actingAs($admin)->delete(
            route('locations.trust-invitation-tokens.destroy', [$location, $token])
        );

        $response->assertRedirect(route('locations.trust-relationships.index', $location));
    }
}
