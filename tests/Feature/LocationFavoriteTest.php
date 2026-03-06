<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationFavoriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_can_favorite_a_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        $response = $this->actingAs($user)->post(
            route('locations.favorite.store', $location)
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_user', [
            'location_id' => $location->id,
            'user_id' => $user->id,
            'is_favorite' => true,
        ]);
    }

    public function test_member_can_unfavorite_a_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($user, 'member');

        // First, favorite the location
        $location->users()->updateExistingPivot($user->id, [
            'is_favorite' => true,
        ]);

        $response = $this->actingAs($user)->delete(
            route('locations.favorite.destroy', $location)
        );

        $response->assertRedirect();

        $this->assertDatabaseHas('location_user', [
            'location_id' => $location->id,
            'user_id' => $user->id,
            'is_favorite' => false,
        ]);
    }

    public function test_non_member_cannot_favorite_a_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT a member of this location

        $response = $this->actingAs($user)->post(
            route('locations.favorite.store', $location)
        );

        $response->assertForbidden();
    }

    public function test_non_member_cannot_unfavorite_a_location(): void
    {
        $user = User::factory()->create();
        $location = Location::factory()->create();
        // User is NOT a member of this location

        $response = $this->actingAs($user)->delete(
            route('locations.favorite.destroy', $location)
        );

        $response->assertForbidden();
    }
}
