<?php

namespace Tests\Unit\Policies;

use App\Models\ItemCheckout;
use App\Models\Location;
use App\Models\User;
use App\Policies\ItemCheckoutPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemCheckoutPolicyTest extends TestCase
{
    use RefreshDatabase;

    private ItemCheckoutPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new ItemCheckoutPolicy();
    }

    // ──────────────────────────────────────────────────
    // before() — admin bypass
    // ──────────────────────────────────────────────────

    public function test_before_global_admin_bypasses_all_checks(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $result = $this->policy->before($admin, 'checkin');

        $this->assertTrue($result);
    }

    public function test_before_non_admin_falls_through(): void
    {
        $user = User::factory()->create();

        $result = $this->policy->before($user, 'checkin');

        $this->assertNull($result);
    }

    // ──────────────────────────────────────────────────
    // checkin() — role-based authorization
    // ──────────────────────────────────────────────────

    public function test_location_admin_can_checkin_any_checkout_at_their_location(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($admin, 'admin');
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

        $this->assertTrue($this->policy->checkin($admin, $checkout));
    }

    public function test_inventory_manager_can_checkin_any_checkout_at_their_location(): void
    {
        $inventoryManager = User::factory()->create();
        $member = User::factory()->create();
        $location = Location::factory()->create();
        $location->addUser($inventoryManager, 'inventory_manager');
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

        $this->assertTrue($this->policy->checkin($inventoryManager, $checkout));
    }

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

        $this->assertTrue($this->policy->checkin($member, $checkout));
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

        $checkout = $item->checkouts()->create([
            'user_id' => $member1->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $this->assertFalse($this->policy->checkin($member2, $checkout));
    }

    // ──────────────────────────────────────────────────
    // checkin() — suspended user blocking
    // ──────────────────────────────────────────────────

    public function test_suspended_user_cannot_checkin(): void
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

        // Suspend the member
        $location->suspendUser($member, User::factory()->create(['is_admin' => true]));

        $this->assertFalse($this->policy->checkin($member, $checkout));
    }

    // ──────────────────────────────────────────────────
    // checkin() — non-member denied
    // ──────────────────────────────────────────────────

    public function test_non_member_cannot_checkin(): void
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

        $checkout = $item->checkouts()->create([
            'user_id' => $member->id,
            'quantity' => 2,
            'checked_out_at' => now(),
        ]);

        $this->assertFalse($this->policy->checkin($nonMember, $checkout));
    }
}
