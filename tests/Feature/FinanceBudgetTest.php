<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceBudgetLine;
use App\Models\FinanceCategory;
use App\Models\Location;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\RefineryTrustService;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The line-item season budget (#298). */
class FinanceBudgetTest extends TestCase
{
    use RefreshDatabase;

    private Location $team;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 10:00:00');

        $refinery = Location::factory()->create(['name' => 'The REFINERY']);
        config(['tims.refinery_location_id' => $refinery->id]);

        $this->team = Location::factory()->create(['name' => 'Team Alpha']);
        app(RefineryTrustService::class)->connect($this->team);
        app(FinanceService::class)->ensureSetup($this->team);

        $this->manager = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team->addUser($this->manager, 'inventory_manager');
        $this->team->addUser($this->member, 'member');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(string $name, ?Location $team = null): FinanceCategory
    {
        return ($team ?? $this->team)->financeCategories()->where('name', $name)->firstOrFail();
    }

    private function input(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'expense',
            'description' => 'Driver station laptop',
            'finance_category_id' => $this->category('Computers')->id,
            'finance_account_id' => null,
            'quantity' => 2,
            'unit_cost' => '450.00',
            'expected_on' => '2026-11-03',
            'consumable' => false,
        ];
    }

    private function line(array $overrides = [], ?Location $team = null): FinanceBudgetLine
    {
        return ($team ?? $this->team)->financeBudgetLines()->create($this->input($overrides) + ['season' => 2026]);
    }

    private function page(?User $user = null)
    {
        return $this->actingAs($user ?? $this->member)->get(route('locations.finances.budget.index', $this->team))->assertOk();
    }

    public function test_a_line_is_saved_with_every_detail_in_the_current_season(): void
    {
        $refinery = $this->team->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY)->sole();

        $this->actingAs($this->manager)
            ->post(route('locations.finances.budget.store', $this->team), $this->input(['finance_account_id' => $refinery->id]))
            ->assertSessionHasNoErrors();

        $line = $this->team->financeBudgetLines()->sole();
        $this->assertSame(2026, $line->season);

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('Locations/Finances/Budget')
            ->where('season.label', '2026–27')
            ->has('lines', 1)
            ->where('lines.0', [
                'id' => $line->id,
                'type' => 'expense',
                'description' => 'Driver station laptop',
                'finance_category_id' => $this->category('Computers')->id,
                'finance_account_id' => $refinery->id,
                'quantity' => 2,
                'unit_cost' => '450.0000',
                'expected_on' => '2026-11-03',
                'consumable' => false,
                'total' => 900,
            ]));
    }

    public function test_totals_are_added_up_from_the_lines(): void
    {
        $parts = $this->category('Robot Parts');
        // Each rounds to $0.17 on its own, so three come to $0.51 and not to $0.50.
        foreach (range(1, 3) as $i) {
            $this->line(['description' => "Rivets {$i}", 'finance_category_id' => $parts->id, 'quantity' => 3, 'unit_cost' => '0.055']);
        }
        $this->line();
        $this->line(['type' => 'income', 'description' => 'Fall fundraiser', 'finance_category_id' => $this->category('Fundraiser')->id, 'quantity' => 1, 'unit_cost' => '500.10']);
        $this->line(['type' => 'income', 'description' => 'Sold old laptop', 'quantity' => 1, 'unit_cost' => '100']);
        // Another season doesn't count.
        $this->line()->update(['season' => 2025]);

        $equals = fn (float $expected) => fn ($value) => abs((float) $value - $expected) < 0.00001;
        $index = fn (string $name) => $this->team->financeCategories()->pluck('name')->search($name);

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->has('lines', 6)
            ->where('totals.income', $equals(600.10))
            ->where('totals.expenses', $equals(900.51))
            ->where('totals.starting', $equals(0))
            ->where('totals.net', $equals(-300.41))
            ->where("categories.{$index('Robot Parts')}.totals.expenses", $equals(0.51))
            ->where("categories.{$index('Computers')}.totals.income", $equals(100))
            ->where("categories.{$index('Computers')}.totals.expenses", $equals(900))
            ->where("categories.{$index('Travel')}.totals", null));
    }

    public function test_left_over_counts_what_every_account_held_when_the_season_started(): void
    {
        $refinery = Location::find(Location::refineryId());
        $trust = TrustRelationship::betweenLocations($this->team, $refinery)->sole();
        $at = function (string $time, callable $change) {
            Carbon::setTestNow($time);
            $change();
        };

        // Last season: $2,000 left with The REFINERY.
        $at('2026-05-10 12:00:00', fn () => $trust->credit(2500, $this->manager, $this->team, 'Funding'));
        $at('2026-07-31 23:59:59', fn () => $trust->credit(500, $this->manager, $refinery, 'Parts'));
        // This season, from its first second, in each direction and from each side: none of it counts.
        $at('2026-08-01 00:00:00', fn () => $trust->credit(40.10, $this->manager, $this->team, 'Funding'));
        $at('2026-09-01 12:00:00', fn () => $trust->credit(300, $this->manager, $refinery, 'Parts'));
        $at('2026-10-01 12:00:00', fn () => $trust->debit(75.05, $this->manager, $this->team, 'Moved out'));
        $at('2026-11-01 12:00:00', fn () => $trust->logAudit($this->manager, $this->team, 'Settings changed'));
        Carbon::setTestNow('2026-12-28 10:00:00');
        $this->team->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => 'School', 'opening_balance' => 500, 'opening_balance_season' => 2026]);

        $this->line(['type' => 'income', 'quantity' => 1, 'unit_cost' => '10000']);
        $this->line(['quantity' => 1, 'unit_cost' => '15000']);

        $equals = fn (float $expected) => fn ($value) => abs((float) $value - $expected) < 0.00001;
        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('totals.starting', $equals(2500))
            ->where('totals.net', $equals(-2500)));
    }

    public function test_the_refinery_starting_balance_is_right_from_either_side_of_the_relationship(): void
    {
        // Older teams can be the requested side, and their balance may predate the ledger.
        $team = Location::factory()->create();
        $refinery = Location::find(Location::refineryId());
        $trust = TrustRelationship::create(['requester_location_id' => $refinery->id, 'requested_location_id' => $team->id, 'status' => 'approved', 'requested_at' => now()]);
        $trust->forceFill(['balance' => -800])->save(); // The team has $800.
        app(FinanceService::class)->ensureSetup($team);
        $account = $team->financeAccounts()->sole();
        $season = Season::current();

        $this->assertSame(800.0, $account->startingBalance($season));

        $trust->credit(150, $this->manager, $refinery, 'Parts');
        $trust->credit(20, $this->manager, $team, 'Funding');

        $this->assertSame(670.0, $account->currentBalance());
        $this->assertSame(800.0, $account->startingBalance($season));
    }

    public function test_members_can_view_but_not_edit(): void
    {
        $line = $this->line();

        $this->page($this->member)->assertInertia(fn (Assert $page) => $page->has('lines', 1)->where('can.manageFinances', false));
        $this->page($this->manager)->assertInertia(fn (Assert $page) => $page->where('can.manageFinances', true));

        $this->actingAs($this->member);
        $this->post(route('locations.finances.budget.store', $this->team), $this->input())->assertForbidden();
        $this->patch(route('locations.finances.budget.update', [$this->team, $line]), $this->input(['quantity' => 9]))->assertForbidden();
        $this->delete(route('locations.finances.budget.destroy', [$this->team, $line]))->assertForbidden();

        $this->assertSame(2, $this->team->financeBudgetLines()->sole()->quantity);
    }

    public function test_other_teams_cannot_see_or_touch_the_budget(): void
    {
        $line = $this->line();
        $other = Location::factory()->create();
        $outsider = User::factory()->create();
        $other->addUser($outsider, 'admin');

        $this->actingAs($outsider);
        $this->get(route('locations.finances.budget.index', $this->team))->assertForbidden();
        $this->post(route('locations.finances.budget.store', $this->team), $this->input())->assertForbidden();
        // Through their own team's URL.
        $this->patch(route('locations.finances.budget.update', [$other, $line]), $this->input())->assertNotFound();
        $this->delete(route('locations.finances.budget.destroy', [$other, $line]))->assertNotFound();

        $this->assertModelExists($line);
    }

    public function test_a_line_can_be_edited_and_removed(): void
    {
        $line = $this->line();

        $this->actingAs($this->manager)
            ->patch(route('locations.finances.budget.update', [$this->team, $line]), $this->input(['description' => 'Laptop', 'quantity' => 1, 'expected_on' => null]))
            ->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame(['Laptop', 1, null, 2026], [$line->description, $line->quantity, $line->expected_on, $line->season]);

        $this->delete(route('locations.finances.budget.destroy', [$this->team, $line]))->assertSessionHas('success');
        $this->assertModelMissing($line);
    }

    public function test_input_is_checked(): void
    {
        $other = Location::factory()->create();
        app(FinanceService::class)->ensureSetup($other);
        $theirAccount = $other->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => 'School', 'opening_balance' => 0]);

        $this->actingAs($this->manager);
        foreach ([
            ['description', ''],
            ['type', 'transfer'],
            ['quantity', 0],
            ['quantity', 1.5],
            ['unit_cost', -1],
            ['unit_cost', '0.00001'],
            ['expected_on', '2026-07-31'],
            ['expected_on', '2027-08-01'],
            ['finance_category_id', null],
            ['finance_category_id', $this->category('Travel', $other)->id],
            ['finance_account_id', $theirAccount->id],
        ] as [$field, $value]) {
            $this->post(route('locations.finances.budget.store', $this->team), $this->input([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->assertSame(0, FinanceBudgetLine::count());

        // Both ends of the season are in it.
        foreach (['2026-08-01', '2027-07-31'] as $date) {
            $this->post(route('locations.finances.budget.store', $this->team), $this->input(['expected_on' => $date]))->assertSessionHasNoErrors();
        }
    }

    public function test_removing_a_category_moves_its_lines_to_other(): void
    {
        $line = $this->line();

        $this->actingAs($this->manager)
            ->delete(route('locations.finances.categories.destroy', [$this->team, $this->category('Computers')]))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'budget lines and transactions moved to Other'));

        $this->assertSame($this->category('Other')->id, $line->fresh()->finance_category_id);
    }

    public function test_removing_an_account_keeps_its_lines(): void
    {
        $school = $this->team->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => 'School', 'opening_balance' => 0]);
        $line = $this->line(['finance_account_id' => $school->id]);

        $this->actingAs($this->manager)->delete(route('locations.finances.accounts.destroy', [$this->team, $school]))->assertSessionHas('success');

        $this->assertNull($line->fresh()->finance_account_id);
    }
}
