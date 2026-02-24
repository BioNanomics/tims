<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustRelationshipInvitationTokenTest extends TestCase
{
    use RefreshDatabase;

    // ========== generateToken ==========

    public function test_generate_token_creates_64_char_hex_string(): void
    {
        $token = TrustRelationshipInvitationToken::generateToken();

        $this->assertIsString($token);
        $this->assertEquals(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function test_generate_token_creates_unique_tokens(): void
    {
        $token1 = TrustRelationshipInvitationToken::generateToken();
        $token2 = TrustRelationshipInvitationToken::generateToken();

        $this->assertNotEquals($token1, $token2);
    }

    // ========== isValid ==========

    public function test_is_valid_returns_true_for_active_non_expired_within_limit(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $this->assertTrue($token->isValid());
    }

    public function test_is_valid_returns_false_when_inactive(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->inactive()->create();

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_false_when_expired(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->expired()->create();

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_false_when_max_uses_reached(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->fullyUsed()->create();

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_true_when_max_uses_is_null(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->unlimited()->create([
            'uses_count' => 100,
        ]);

        $this->assertTrue($token->isValid());
    }

    // ========== getInvalidReason ==========

    public function test_get_invalid_reason_returns_null_when_valid(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $this->assertNull($token->getInvalidReason());
    }

    public function test_get_invalid_reason_returns_revoked_message_when_inactive(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->inactive()->create();

        $this->assertEquals('This invitation has been revoked.', $token->getInvalidReason());
    }

    public function test_get_invalid_reason_returns_expired_message_when_expired(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->expired()->create();

        $this->assertEquals('This invitation has expired.', $token->getInvalidReason());
    }

    public function test_get_invalid_reason_returns_used_message_when_max_uses_reached(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->fullyUsed()->create();

        $this->assertEquals('This invitation has already been used.', $token->getInvalidReason());
    }

    // ========== incrementUses ==========

    public function test_increment_uses_increments_uses_count(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['uses_count' => 0]);

        $token->incrementUses();

        $this->assertEquals(1, $token->fresh()->uses_count);
    }

    public function test_increment_uses_increments_from_existing_count(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['uses_count' => 5]);

        $token->incrementUses();

        $this->assertEquals(6, $token->fresh()->uses_count);
    }

    // ========== deactivate ==========

    public function test_deactivate_sets_is_active_to_false(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['is_active' => true]);

        $token->deactivate();

        $this->assertFalse($token->fresh()->is_active);
    }

    // ========== Scopes ==========

    public function test_scope_valid_returns_only_valid_tokens(): void
    {
        $valid = TrustRelationshipInvitationToken::factory()->create();
        $expired = TrustRelationshipInvitationToken::factory()->expired()->create();
        $inactive = TrustRelationshipInvitationToken::factory()->inactive()->create();
        $fullyUsed = TrustRelationshipInvitationToken::factory()->fullyUsed()->create();

        $validTokens = TrustRelationshipInvitationToken::valid()->get();

        $this->assertTrue($validTokens->contains($valid));
        $this->assertFalse($validTokens->contains($expired));
        $this->assertFalse($validTokens->contains($inactive));
        $this->assertFalse($validTokens->contains($fullyUsed));
    }

    public function test_scope_valid_includes_unlimited_use_tokens(): void
    {
        $unlimited = TrustRelationshipInvitationToken::factory()->unlimited()->create([
            'uses_count' => 50,
        ]);

        $validTokens = TrustRelationshipInvitationToken::valid()->get();

        $this->assertTrue($validTokens->contains($unlimited));
    }

    public function test_scope_by_token_finds_by_token_string(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $found = TrustRelationshipInvitationToken::byToken($token->token)->first();

        $this->assertNotNull($found);
        $this->assertEquals($token->id, $found->id);
    }

    public function test_scope_by_token_returns_empty_for_nonexistent_token(): void
    {
        $found = TrustRelationshipInvitationToken::byToken('nonexistent')->first();

        $this->assertNull($found);
    }

    // ========== getInvitationUrl ==========

    public function test_get_invitation_url_returns_full_url_with_token(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $url = $token->getInvitationUrl();

        $this->assertStringContainsString('/trust-invitations/' . $token->token, $url);
    }

    // ========== setMaxUsesAttribute ==========

    public function test_set_max_uses_attribute_converts_zero_to_null(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['max_uses' => 0]);

        $this->assertNull($token->fresh()->max_uses);
    }

    public function test_set_max_uses_attribute_converts_string_zero_to_null(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['max_uses' => '0']);

        $this->assertNull($token->fresh()->max_uses);
    }

    public function test_set_max_uses_attribute_preserves_non_zero_value(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create(['max_uses' => 5]);

        $this->assertEquals(5, $token->fresh()->max_uses);
    }

    // ========== Relationships ==========

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $token = TrustRelationshipInvitationToken::factory()->create(['location_id' => $location->id]);

        $this->assertEquals($location->id, $token->location->id);
    }

    public function test_created_by_relationship(): void
    {
        $user = User::factory()->create();
        $token = TrustRelationshipInvitationToken::factory()->create(['created_by_user_id' => $user->id]);

        $this->assertEquals($user->id, $token->createdBy->id);
    }

    public function test_trust_relationships_relationship(): void
    {
        $token = TrustRelationshipInvitationToken::factory()->create();

        $this->assertCount(0, $token->trustRelationships);

        $requesterLocation = Location::factory()->create();
        TrustRelationship::create([
            'requester_location_id' => $requesterLocation->id,
            'requested_location_id' => $token->location_id,
            'invitation_token_id' => $token->id,
            'status' => 'pending',
        ]);

        $this->assertCount(1, $token->fresh()->trustRelationships);
    }
}
