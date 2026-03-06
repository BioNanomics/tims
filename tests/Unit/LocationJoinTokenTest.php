<?php

namespace Tests\Unit;

use App\Models\Location;
use App\Models\LocationJoinToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationJoinTokenTest extends TestCase
{
    use RefreshDatabase;

    private function createToken(array $overrides = []): LocationJoinToken
    {
        $location = Location::factory()->create();
        $user = User::factory()->create();

        return LocationJoinToken::create(array_merge([
            'location_id' => $location->id,
            'token' => LocationJoinToken::generateToken(),
            'created_by_user_id' => $user->id,
            'expires_at' => now()->addDays(7),
            'max_uses' => 10,
            'uses_count' => 0,
            'default_role' => 'member',
            'is_active' => true,
        ], $overrides));
    }

    // ========== generateToken ==========

    public function test_generate_token_creates_64_char_hex_string(): void
    {
        $token = LocationJoinToken::generateToken();

        $this->assertIsString($token);
        $this->assertEquals(64, strlen($token));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    public function test_generate_token_creates_unique_tokens(): void
    {
        $token1 = LocationJoinToken::generateToken();
        $token2 = LocationJoinToken::generateToken();

        $this->assertNotEquals($token1, $token2);
    }

    // ========== isValid ==========

    public function test_is_valid_returns_true_for_active_non_expired_within_limit(): void
    {
        $token = $this->createToken();

        $this->assertTrue($token->isValid());
    }

    public function test_is_valid_returns_false_when_inactive(): void
    {
        $token = $this->createToken(['is_active' => false]);

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_false_when_expired(): void
    {
        $token = $this->createToken(['expires_at' => now()->subDay()]);

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_false_when_max_uses_reached(): void
    {
        $token = $this->createToken(['max_uses' => 10, 'uses_count' => 10]);

        $this->assertFalse($token->isValid());
    }

    public function test_is_valid_returns_true_when_max_uses_is_null(): void
    {
        $token = $this->createToken(['max_uses' => null, 'uses_count' => 100]);

        $this->assertTrue($token->isValid());
    }

    // ========== incrementUses ==========

    public function test_increment_uses_increments_uses_count(): void
    {
        $token = $this->createToken(['uses_count' => 0]);

        $token->incrementUses();

        $this->assertEquals(1, $token->fresh()->uses_count);
    }

    public function test_increment_uses_increments_from_existing_count(): void
    {
        $token = $this->createToken(['uses_count' => 5]);

        $token->incrementUses();

        $this->assertEquals(6, $token->fresh()->uses_count);
    }

    // ========== deactivate ==========

    public function test_deactivate_sets_is_active_to_false(): void
    {
        $token = $this->createToken(['is_active' => true]);

        $token->deactivate();

        $this->assertFalse($token->fresh()->is_active);
    }

    // ========== Scopes ==========

    public function test_scope_valid_returns_only_valid_tokens(): void
    {
        $valid = $this->createToken();
        $expired = $this->createToken(['expires_at' => now()->subDay()]);
        $inactive = $this->createToken(['is_active' => false]);
        $fullyUsed = $this->createToken(['max_uses' => 10, 'uses_count' => 10]);

        $validTokens = LocationJoinToken::valid()->get();

        $this->assertTrue($validTokens->contains($valid));
        $this->assertFalse($validTokens->contains($expired));
        $this->assertFalse($validTokens->contains($inactive));
        $this->assertFalse($validTokens->contains($fullyUsed));
    }

    public function test_scope_valid_includes_unlimited_use_tokens(): void
    {
        $unlimited = $this->createToken(['max_uses' => null, 'uses_count' => 50]);

        $validTokens = LocationJoinToken::valid()->get();

        $this->assertTrue($validTokens->contains($unlimited));
    }

    public function test_scope_by_token_finds_by_token_string(): void
    {
        $token = $this->createToken();

        $found = LocationJoinToken::byToken($token->token)->first();

        $this->assertNotNull($found);
        $this->assertEquals($token->id, $found->id);
    }

    public function test_scope_by_token_returns_empty_for_nonexistent_token(): void
    {
        $found = LocationJoinToken::byToken('nonexistent')->first();

        $this->assertNull($found);
    }

    // ========== getJoinUrl ==========

    public function test_get_join_url_returns_full_url_with_token(): void
    {
        $token = $this->createToken();

        $url = $token->getJoinUrl();

        $this->assertStringContainsString('/locations/join/' . $token->token, $url);
    }

    // ========== Relationships ==========

    public function test_location_relationship(): void
    {
        $location = Location::factory()->create();
        $token = $this->createToken(['location_id' => $location->id]);

        $this->assertEquals($location->id, $token->location->id);
    }

    public function test_created_by_relationship(): void
    {
        $user = User::factory()->create();
        $token = $this->createToken(['created_by_user_id' => $user->id]);

        $this->assertEquals($user->id, $token->createdBy->id);
    }
}
