<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceCategoryMapping;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\RefineryTrustService;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FinanceSetupTest extends TestCase
{
    use RefreshDatabase;

    private Location $refinery;

    private Location $team;

    private User $admin;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-21 10:00:00');

        $this->refinery = Location::factory()->create(['name' => 'The REFINERY']);
        config(['tims.refinery_location_id' => $this->refinery->id]);

        $this->team = Location::factory()->create(['name' => 'Team Alpha']);
        app(RefineryTrustService::class)->connect($this->team);

        $this->admin = User::factory()->create();
        $this->manager = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team->addUser($this->admin, 'admin');
        $this->team->addUser($this->manager, 'inventory_manager');
        $this->team->addUser($this->member, 'member');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function relationship(): TrustRelationship
    {
        return TrustRelationship::betweenLocations($this->team, $this->refinery)->firstOrFail();
    }

    private function refineryAccount(): FinanceAccount
    {
        return $this->team->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY)->firstOrFail();
    }

    // --- Seasons ---

    public function test_season_runs_aug_1_to_jul_31(): void
    {
        $this->assertSame(2026, Season::forDate(CarbonImmutable::parse('2026-08-01'))->startYear);
        $this->assertSame(2026, Season::forDate(CarbonImmutable::parse('2027-07-31 23:59'))->startYear);
        $this->assertSame(2025, Season::forDate(CarbonImmutable::parse('2026-07-31'))->startYear);

        $season = new Season(2026);
        $this->assertSame('2026-08-01', $season->start()->toDateString());
        $this->assertSame('2027-07-31', $season->end()->toDateString());
        $this->assertSame('2026–27', $season->label());
        $this->assertSame(2026, Season::current()->startYear);
    }

    // --- Page and REFINERY account ---

    public function test_member_sees_refinery_account_with_the_trust_balance(): void
    {
        $this->relationship()->credit(250, $this->admin, $this->refinery, 'test');
        $expected = $this->relationship()->fresh()->getBalanceForLocation($this->team->id);
        $this->assertNotEquals(0.0, $expected);

        $this->actingAs($this->member)
            ->get(route('locations.finances.index', $this->team))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Locations/Finances/Index')
                ->where('season.label', '2026–27')
                ->has('accounts', 1)
                ->where('accounts.0.type', 'refinery')
                ->where('accounts.0.name', 'REFINERY')
                ->where('accounts.0.balance', fn ($balance) => (float) $balance === $expected)
                ->where('accounts.0.trust_relationship_id', $this->relationship()->id)
                ->has('financeCategories', count(FinanceCategory::DEFAULTS))
                ->where('can.manageFinances', false));
    }

    public function test_refinery_account_follows_the_trust_balance_both_ways(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);

        $this->relationship()->credit(100, $this->admin, $this->team, 'Team side');
        $this->assertEquals(
            $this->relationship()->fresh()->getBalanceForLocation($this->team->id),
            $this->refineryAccount()->currentBalance()
        );

        $this->relationship()->credit(300, $this->admin, $this->refinery, 'REFINERY side');
        $this->assertEquals(
            $this->relationship()->fresh()->getBalanceForLocation($this->team->id),
            $this->refineryAccount()->currentBalance()
        );
    }

    public function test_overdrawn_refinery_balance_is_negative(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $relationship = $this->relationship();
        // Move the balance against the team: whichever side's credit lowers the team's balance.
        $relationship->credit(80, $this->admin, $this->refinery, 'test');
        if ($relationship->fresh()->getBalanceForLocation($this->team->id) > 0) {
            $relationship->fresh()->credit(160, $this->admin, $this->team, 'test');
        }

        $balance = $this->refineryAccount()->currentBalance();
        $this->assertLessThan(0, $balance);
        $this->assertEquals($this->relationship()->fresh()->getBalanceForLocation($this->team->id), $balance);
    }

    public function test_no_refinery_account_without_a_relationship(): void
    {
        $loner = Location::factory()->create();
        $loner->addUser($this->manager, 'admin');

        $this->actingAs($this->manager)
            ->get(route('locations.finances.index', $loner))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0)->where('refineryConfigured', true));
    }

    public function test_no_refinery_account_when_refinery_is_not_configured(): void
    {
        config(['tims.refinery_location_id' => null]);

        $this->actingAs($this->admin)
            ->get(route('locations.finances.index', $this->team))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0)->where('refineryConfigured', false));
    }

    public function test_no_refinery_account_while_the_relationship_is_pending(): void
    {
        $this->relationship()->update(['status' => 'pending']);

        $this->actingAs($this->admin)
            ->get(route('locations.finances.index', $this->team))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0));
    }

    public function test_refinery_account_follows_the_active_relationship_when_there_are_two(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $old = $this->relationship();
        $old->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'balance' => 999])->save();
        $active = TrustRelationship::create([
            'requester_location_id' => $old->requested_location_id,
            'requested_location_id' => $old->requester_location_id,
            'status' => 'approved',
        ]);
        $active->forceFill(['balance' => 40])->save();

        $account = $this->refineryAccount();
        $this->assertSame($active->id, $account->refineryRelationship()->id);
        $this->assertSame(40.0, abs($account->currentBalance()));
    }

    public function test_zero_refinery_balance_is_not_negative_zero_from_either_side(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $relationship = $this->relationship();

        $this->assertSame('0.0', json_encode($this->refineryAccount()->currentBalance(), JSON_PRESERVE_ZERO_FRACTION));

        $relationship->update([
            'requester_location_id' => $relationship->requested_location_id,
            'requested_location_id' => $relationship->requester_location_id,
        ]);
        $this->assertSame('0.0', json_encode($this->refineryAccount()->currentBalance(), JSON_PRESERVE_ZERO_FRACTION));
    }

    public function test_only_users_who_can_open_the_trust_page_get_its_link(): void
    {
        foreach ([[$this->member, false], [$this->manager, true]] as [$user, $allowed]) {
            $this->actingAs($user)
                ->get(route('locations.finances.index', $this->team))
                ->assertInertia(fn (Assert $page) => $page->where('can.viewTrustRelationships', $allowed));
            $this->actingAs($user)
                ->get(route('locations.trust-relationships.show', [$this->team, $this->relationship()]))
                ->assertStatus($allowed ? 200 : 403);
        }
    }

    public function test_refinery_itself_gets_no_refinery_account(): void
    {
        $user = User::factory()->create();
        $this->refinery->addUser($user, 'admin');

        $this->actingAs($user)
            ->get(route('locations.finances.index', $this->refinery))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 0)->where('isRefinery', true));
    }

    public function test_setup_is_idempotent(): void
    {
        $service = app(FinanceService::class);
        $service->ensureSetup($this->team);
        $service->ensureSetup($this->team);

        $this->assertSame(1, $this->team->financeAccounts()->where('type', 'refinery')->count());
        $this->assertSame(count(FinanceCategory::DEFAULTS), $this->team->financeCategories()->count());
        $this->assertSame(1, $this->team->financeCategories()->where('is_fallback', true)->count());
        $this->assertSame('Other', $this->team->financeCategories()->where('is_fallback', true)->value('name'));
    }

    // --- Permissions ---

    public function test_non_member_cannot_view_finances(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('locations.finances.index', $this->team))
            ->assertForbidden();
    }

    public function test_suspended_member_cannot_view_finances(): void
    {
        $this->team->suspendUser($this->member, $this->admin);

        $this->actingAs($this->member)
            ->get(route('locations.finances.index', $this->team))
            ->assertRedirect();
    }

    public function test_member_cannot_edit_finances(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $other = $this->team->financeCategories()->where('is_fallback', false)->first();

        $this->actingAs($this->member)->post(route('locations.finances.accounts.store', $this->team), [
            'name' => 'FIRST', 'opening_balance' => 10,
        ])->assertForbidden();
        $this->actingAs($this->member)->post(route('locations.finances.categories.store', $this->team), [
            'name' => 'Food',
        ])->assertForbidden();
        $this->actingAs($this->member)->delete(route('locations.finances.categories.destroy', [$this->team, $other]))
            ->assertForbidden();
        $this->actingAs($this->member)->put(route('locations.finances.category-mappings.update', $this->team), [
            'mappings' => [],
        ])->assertForbidden();

        $this->assertDatabaseMissing('finance_accounts', ['name' => 'FIRST']);
    }

    public function test_inventory_manager_and_admin_can_manage(): void
    {
        foreach ([$this->manager, $this->admin] as $i => $user) {
            $this->actingAs($user)
                ->get(route('locations.finances.index', $this->team))
                ->assertInertia(fn (Assert $page) => $page->where('can.manageFinances', true));

            $this->actingAs($user)->post(route('locations.finances.accounts.store', $this->team), [
                'name' => "Account {$i}", 'opening_balance' => 5,
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame(2, $this->team->financeAccounts()->where('type', 'manual')->count());
    }

    // --- Manual accounts ---

    public function test_add_manual_account_with_opening_balance_as_of_season_start(): void
    {
        $this->actingAs($this->manager)->post(route('locations.finances.accounts.store', $this->team), [
            'name' => 'FIRST',
            'opening_balance' => '1250.50',
        ])->assertRedirect()->assertSessionHas('success');

        $account = $this->team->financeAccounts()->where('name', 'FIRST')->firstOrFail();
        $this->assertSame(FinanceAccount::TYPE_MANUAL, $account->type);
        $this->assertSame(2026, $account->opening_balance_season);
        $this->assertSame(1250.5, $account->currentBalance());

        $this->actingAs($this->member)
            ->get(route('locations.finances.index', $this->team))
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 2)
                ->where('accounts.0.type', 'refinery')
                ->where('accounts.1.name', 'FIRST')
                ->where('accounts.1.opening_balance', 1250.5)
                ->where('accounts.1.balance', 1250.5));
    }

    public function test_account_names_are_unique_per_team(): void
    {
        $this->team->financeAccounts()->create(['type' => 'manual', 'name' => 'School', 'opening_balance' => 0]);

        $this->actingAs($this->manager)->post(route('locations.finances.accounts.store', $this->team), [
            'name' => 'School', 'opening_balance' => 1,
        ])->assertSessionHasErrors('name');

        // Another team can use the same name.
        $otherTeam = Location::factory()->create();
        $otherTeam->addUser($this->manager, 'admin');
        $this->actingAs($this->manager)->post(route('locations.finances.accounts.store', $otherTeam), [
            'name' => 'School', 'opening_balance' => 1,
        ])->assertSessionHasNoErrors();
    }

    public function test_refinery_name_is_reserved_for_the_built_in_account(): void
    {
        $account = $this->team->financeAccounts()->create(['type' => 'manual', 'name' => 'FIRST', 'opening_balance' => 0]);

        $this->actingAs($this->manager)->post(route('locations.finances.accounts.store', $this->team), [
            'name' => 'Refinery', 'opening_balance' => 1,
        ])->assertSessionHasErrors('name');
        $this->actingAs($this->manager)->patch(route('locations.finances.accounts.update', [$this->team, $account]), [
            'name' => 'REFINERY', 'opening_balance' => 1,
        ])->assertSessionHasErrors('name');

        app(FinanceService::class)->ensureSetup($this->team);
        $this->assertSame('REFINERY', $this->refineryAccount()->name);
    }

    public function test_opening_balance_is_validated(): void
    {
        $this->actingAs($this->manager)->post(route('locations.finances.accounts.store', $this->team), [
            'name' => 'FIRST', 'opening_balance' => 'lots',
        ])->assertSessionHasErrors('opening_balance');
    }

    public function test_update_and_remove_manual_account(): void
    {
        $account = $this->team->financeAccounts()->create(['type' => 'manual', 'name' => 'FIRST', 'opening_balance' => 10]);

        $this->actingAs($this->manager)->patch(route('locations.finances.accounts.update', [$this->team, $account]), [
            'name' => 'FIRST Robotics', 'opening_balance' => -20,
        ])->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertSame('FIRST Robotics', $account->name);
        $this->assertSame(-20.0, $account->currentBalance());

        $this->actingAs($this->manager)->delete(route('locations.finances.accounts.destroy', [$this->team, $account]))
            ->assertRedirect();
        $this->assertModelMissing($account);
    }

    public function test_refinery_account_cannot_be_edited_or_removed(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $account = $this->refineryAccount();

        $this->actingAs($this->admin)->patch(route('locations.finances.accounts.update', [$this->team, $account]), [
            'name' => 'Mine', 'opening_balance' => 1000,
        ])->assertSessionHas('error');
        $this->actingAs($this->admin)->delete(route('locations.finances.accounts.destroy', [$this->team, $account]))
            ->assertSessionHas('error');

        $account->refresh();
        $this->assertSame('REFINERY', $account->name);
        $this->assertSame(0.0, (float) $account->opening_balance);
    }

    public function test_cannot_touch_another_teams_account(): void
    {
        $otherTeam = Location::factory()->create();
        $account = $otherTeam->financeAccounts()->create(['type' => 'manual', 'name' => 'FIRST', 'opening_balance' => 10]);

        $this->actingAs($this->admin)->patch(route('locations.finances.accounts.update', [$this->team, $account]), [
            'name' => 'Stolen', 'opening_balance' => 0,
        ])->assertNotFound();
        $this->actingAs($this->admin)->delete(route('locations.finances.accounts.destroy', [$this->team, $account]))
            ->assertNotFound();

        $this->assertSame('FIRST', $account->fresh()->name);
    }

    // --- Finance categories ---

    public function test_add_rename_and_remove_finance_categories(): void
    {
        $this->actingAs($this->manager)->post(route('locations.finances.categories.store', $this->team), [
            'name' => 'Food',
        ])->assertSessionHasNoErrors();

        $food = $this->team->financeCategories()->where('name', 'Food')->firstOrFail();
        $this->assertSame(count(FinanceCategory::DEFAULTS) + 1, $this->team->financeCategories()->count());

        $this->actingAs($this->manager)->patch(route('locations.finances.categories.update', [$this->team, $food]), [
            'name' => 'Team meals',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Team meals', $food->fresh()->name);

        $this->actingAs($this->manager)->post(route('locations.finances.categories.store', $this->team), [
            'name' => 'Tools',
        ])->assertSessionHasErrors('name');

        $this->actingAs($this->manager)->delete(route('locations.finances.categories.destroy', [$this->team, $food]))
            ->assertSessionHas('success');
        $this->assertModelMissing($food);
    }

    public function test_fallback_category_can_be_renamed_but_not_removed(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $other = $this->team->financeCategories()->where('is_fallback', true)->firstOrFail();

        $this->actingAs($this->admin)->delete(route('locations.finances.categories.destroy', [$this->team, $other]))
            ->assertSessionHas('error');
        $this->assertModelExists($other);

        $this->actingAs($this->admin)->patch(route('locations.finances.categories.update', [$this->team, $other]), [
            'name' => 'Miscellaneous',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($other->fresh()->is_fallback);
        $this->assertSame('Miscellaneous', $other->fresh()->name);
    }

    // --- Item category mapping ---

    public function test_mapping_own_parent_and_fallback(): void
    {
        $service = app(FinanceService::class);
        $service->ensureSetup($this->team);

        $electronics = Category::create(['location_id' => $this->team->id, 'name' => 'Electronics', 'sort_order' => 0]);
        $sensors = Category::create(['location_id' => $this->team->id, 'name' => 'Sensors', 'parent_id' => $electronics->id, 'sort_order' => 0]);
        $hardware = Category::create(['location_id' => $this->team->id, 'name' => 'Hardware', 'sort_order' => 1]);

        $robotParts = $this->team->financeCategories()->where('name', 'Robot Parts')->firstOrFail();
        $computers = $this->team->financeCategories()->where('name', 'Computers')->firstOrFail();

        $this->actingAs($this->manager)->put(route('locations.finances.category-mappings.update', $this->team), [
            'mappings' => [
                ['category_id' => $electronics->id, 'finance_category_id' => $robotParts->id],
                ['category_id' => $sensors->id, 'finance_category_id' => null],
                ['category_id' => $hardware->id, 'finance_category_id' => null],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Robot Parts', $service->financeCategoryFor($this->team, $electronics)->name);
        $this->assertSame('Robot Parts', $service->financeCategoryFor($this->team, $sensors->fresh())->name, 'unmapped child uses its parent');
        $this->assertSame('Other', $service->financeCategoryFor($this->team, $hardware)->name);
        $this->assertSame('Other', $service->financeCategoryFor($this->team, null)->name);

        // Change one and clear another.
        $this->actingAs($this->manager)->put(route('locations.finances.category-mappings.update', $this->team), [
            'mappings' => [
                ['category_id' => $sensors->id, 'finance_category_id' => $computers->id],
                ['category_id' => $electronics->id, 'finance_category_id' => null],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Computers', $service->financeCategoryFor($this->team, $sensors->fresh())->name);
        $this->assertSame('Other', $service->financeCategoryFor($this->team, $electronics->fresh())->name);
        $this->assertSame(1, FinanceCategoryMapping::where('location_id', $this->team->id)->count());

        $this->actingAs($this->member)
            ->get(route('locations.finances.index', $this->team))
            ->assertInertia(fn (Assert $page) => $page
                ->has('itemCategories', 3)
                ->where('itemCategories.0.name', 'Electronics')
                ->where('itemCategories.1.name', 'Sensors')
                ->where('itemCategories.1.depth', 1)
                ->where("mappings.{$sensors->id}", $computers->id));
    }

    public function test_removing_a_finance_category_sends_its_item_categories_to_other(): void
    {
        $service = app(FinanceService::class);
        $service->ensureSetup($this->team);
        $tools = Category::create(['location_id' => $this->team->id, 'name' => 'Hand tools', 'sort_order' => 0]);
        $toolsFinance = $this->team->financeCategories()->where('name', 'Tools')->firstOrFail();
        FinanceCategoryMapping::create(['location_id' => $this->team->id, 'category_id' => $tools->id, 'finance_category_id' => $toolsFinance->id]);

        $this->actingAs($this->admin)->delete(route('locations.finances.categories.destroy', [$this->team, $toolsFinance]));

        $this->assertSame(0, FinanceCategoryMapping::count());
        $this->assertSame('Other', $service->financeCategoryFor($this->team, $tools)->name);
    }

    public function test_mapping_rejects_another_teams_categories(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $otherTeam = Location::factory()->create();
        app(FinanceService::class)->ensureSetup($otherTeam);

        $theirItemCategory = Category::create(['location_id' => $otherTeam->id, 'name' => 'Theirs', 'sort_order' => 0]);
        $ourItemCategory = Category::create(['location_id' => $this->team->id, 'name' => 'Ours', 'sort_order' => 0]);
        $theirFinanceCategory = $otherTeam->financeCategories()->first();
        $ourFinanceCategory = $this->team->financeCategories()->first();

        $this->actingAs($this->admin)->put(route('locations.finances.category-mappings.update', $this->team), [
            'mappings' => [['category_id' => $theirItemCategory->id, 'finance_category_id' => $ourFinanceCategory->id]],
        ])->assertSessionHasErrors('mappings.0.category_id');

        $this->actingAs($this->admin)->put(route('locations.finances.category-mappings.update', $this->team), [
            'mappings' => [['category_id' => $ourItemCategory->id, 'finance_category_id' => $theirFinanceCategory->id]],
        ])->assertSessionHasErrors('mappings.0.finance_category_id');

        $this->assertSame(0, FinanceCategoryMapping::count());
    }

    public function test_cannot_rename_another_teams_finance_category(): void
    {
        $otherTeam = Location::factory()->create();
        app(FinanceService::class)->ensureSetup($otherTeam);
        $theirs = $otherTeam->financeCategories()->where('is_fallback', false)->first();

        $this->actingAs($this->admin)->patch(route('locations.finances.categories.update', [$this->team, $theirs]), [
            'name' => 'Hacked',
        ])->assertNotFound();
        $this->actingAs($this->admin)->delete(route('locations.finances.categories.destroy', [$this->team, $theirs]))
            ->assertNotFound();
        $this->assertModelExists($theirs);
    }
}
