<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\TrustRelationshipInvitationToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\TrustRelationshipInvitationToken>
 */
class TrustRelationshipInvitationTokenFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'token' => TrustRelationshipInvitationToken::generateToken(),
            'created_by_user_id' => User::factory(),
            'expires_at' => now()->addDays(7),
            'max_uses' => 1,
            'uses_count' => 0,
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the token is expired.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subDay(),
        ]);
    }

    /**
     * Indicate that the token is inactive/revoked.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }

    /**
     * Indicate that the token has been fully used.
     */
    public function fullyUsed(): static
    {
        return $this->state(fn (array $attributes) => [
            'uses_count' => $attributes['max_uses'] ?? 1,
        ]);
    }

    /**
     * Indicate that the token allows unlimited uses.
     */
    public function unlimited(): static
    {
        return $this->state(fn (array $attributes) => [
            'max_uses' => null,
        ]);
    }

    /**
     * Set a specific number of maximum uses.
     */
    public function maxUses(int $count): static
    {
        return $this->state(fn (array $attributes) => [
            'max_uses' => $count,
        ]);
    }

    /**
     * Set the expiration to a specific number of days from now.
     */
    public function expiresInDays(int $days): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->addDays($days),
        ]);
    }
}

