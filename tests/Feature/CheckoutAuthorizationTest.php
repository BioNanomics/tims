<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_can_checkin_own_checkout(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $response = $this->actingAs($member)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_member_cannot_checkin_other_users_checkout(): void
    {
        $member1 = User::factory()->create();
        $member2 = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member1, 'member');
        $location->addUser($member2, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member 1 checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member1->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Member 2 tries to check it in
        $response = $this->actingAs($member2)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertForbidden();
        $this->assertNull($checkout->fresh()->returned_at);
    }

    public function test_inventory_manager_can_checkin_any_checkout(): void
    {
        $member = User::factory()->create();
        $inventoryManager = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');
        $location->addUser($inventoryManager, 'inventory_manager');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Inventory manager checks it in
        $response = $this->actingAs($inventoryManager)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_admin_can_checkin_any_checkout(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');
        $location->addUser($admin, 'admin');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Admin checks it in
        $response = $this->actingAs($admin)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_global_admin_can_checkin_any_checkout(): void
    {
        $member = User::factory()->create();
        $globalAdmin = User::factory()->create(['is_admin' => true]);
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Global admin (not a member of location) checks it in
        $response = $this->actingAs($globalAdmin)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertRedirect(route('locations.items.show', [$location, $item]));
        $this->assertNotNull($checkout->fresh()->returned_at);
    }

    public function test_suspended_user_cannot_checkin_checkout(): void
    {
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Suspend the member
        $location->suspendUser($member, User::factory()->create(['is_admin' => true]));

        // Suspended member tries to check in their own checkout
        $response = $this->actingAs($member)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        // Suspended members are turned away by the location.not-suspended middleware.
        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
        $this->assertNull($checkout->fresh()->returned_at);
    }

    public function test_non_member_cannot_checkin_checkout(): void
    {
        $member = User::factory()->create();
        $nonMember = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($member, 'member');

        $item = $location->items()->create([
            'name' => 'Test Item',
            'quantity_on_hand' => 10,
            'consumable' => false,
        ]);

        // Member checks out the item
        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        // Non-member tries to check it in
        $response = $this->actingAs($nonMember)
            ->post(route('locations.items.checkin', [$location, $item, $checkout]));

        $response->assertForbidden();
        $this->assertNull($checkout->fresh()->returned_at);
    }
}


