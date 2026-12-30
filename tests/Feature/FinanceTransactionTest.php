<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Location;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Notifications\TrustBalanceAdjustmentRequestNotification;
use App\Services\FinanceService;
use App\Services\RefineryTrustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Manual transactions and moves between accounts (#299). */
class FinanceTransactionTest extends TestCase
{
    use RefreshDatabase;

    private Location $refinery;

    private Location $team;

    private User $admin;

    private User $manager;

    private User $member;

    private User $refineryAdmin;

    private TrustRelationship $trust;

    private FinanceAccount $refineryAccount;

    private FinanceAccount $school;

    private FinanceAccount $first;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 10:00:00');
        Notification::fake();

        $this->refinery = Location::factory()->create(['name' => 'The REFINERY']);
        config(['tims.refinery_location_id' => $this->refinery->id]);

        $this->team = Location::factory()->create(['name' => 'Team Alpha']);
        app(RefineryTrustService::class)->connect($this->team);
        app(FinanceService::class)->ensureSetup($this->team);

        [$this->admin, $this->manager, $this->member, $this->refineryAdmin] = User::factory()->count(4)->create()->all();
        $this->team->addUser($this->admin, 'admin');
        $this->team->addUser($this->manager, 'inventory_manager');
        $this->team->addUser($this->member, 'member');
        $this->refinery->addUser($this->refineryAdmin, 'admin');

        $this->trust = TrustRelationship::betweenLocations($this->team, $this->refinery)->sole();
        $this->trust->credit(1000, $this->admin, $this->team, 'Funding');

        $this->refineryAccount = $this->team->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY)->sole();
        $this->school = $this->account('School', 100);
        $this->first = $this->account('FIRST', 0);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function account(string $name, float $opening): FinanceAccount
    {
        return $this->team->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => $name, 'opening_balance' => $opening]);
    }

    private function categoryId(string $name): int
    {
        return $this->team->financeCategories()->where('name', $name)->value('id');
    }

    private function input(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'expense',
            'description' => 'Registration',
            'finance_account_id' => $this->school->id,
            'finance_category_id' => $this->categoryId('Registration'),
            'quantity' => 1,
            'unit_cost' => '30',
            'occurred_on' => '2026-10-02',
            'consumable' => true,
        ];
    }

    private function move(FinanceAccount $from, FinanceAccount $to, string $amount, array $overrides = []): array
    {
        return $overrides + [
            'type' => 'move',
            'description' => 'Pay registration',
            'finance_account_id' => $from->id,
            'to_account_id' => $to->id,
            'unit_cost' => $amount,
            'occurred_on' => '2026-10-02',
        ];
    }

    private function add(array $input, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->manager)->post(route('locations.finances.transactions.store', $this->team), $input);
    }

    private function automatic(array $overrides = []): FinanceTransaction
    {
        $transaction = $this->team->financeTransactions()->make($this->input($overrides));
        $transaction->source()->associate($this->trust);
        $transaction->save();

        return $transaction;
    }

    /** @param array<string, float> $expected */
    private function assertBalances(array $expected): void
    {
        $actual = $this->team->financeAccounts()->get()->mapWithKeys(fn ($account) => [$account->name => $account->currentBalance()]);
        foreach ($expected as $name => $balance) {
            $this->assertSame($balance, $actual[$name], $name);
        }
        // The REFINERY account is always the trust balance.
        $this->assertSame($this->trust->fresh()->getBalanceForLocation($this->team->id), $actual['REFINERY']);
    }

    private function refineryRequest(): TrustBalanceAdjustmentRequest
    {
        return TrustBalanceAdjustmentRequest::sole();
    }

    private function answer(string $answer)
    {
        return $this->actingAs($this->refineryAdmin)
            ->post(route("locations.trust-balance-adjustment-requests.{$answer}", [$this->refinery, $this->refineryRequest()]))
            ->assertSessionHasNoErrors();
    }

    public function test_income_and_expenses_change_the_account_balance(): void
    {
        $this->add($this->input(['type' => 'income', 'description' => 'Bake sale', 'unit_cost' => '250.10']))->assertSessionHasNoErrors();
        // $0.165, recorded as $0.17.
        $this->add($this->input(['quantity' => 3, 'unit_cost' => '0.055']))->assertSessionHasNoErrors();

        $this->assertBalances(['School' => 349.93, 'FIRST' => 0.0, 'REFINERY' => 1000.0]);
    }

    public function test_a_move_changes_both_balances_and_is_not_income_or_expense(): void
    {
        $this->add($this->move($this->school, $this->first, '40.50'))->assertSessionHasNoErrors();

        $this->assertBalances(['School' => 59.5, 'FIRST' => 40.5]);
        $move = $this->team->financeTransactions()->sole();
        $this->assertSame(['move', null], [$move->type, $move->finance_category_id]);
    }

    public function test_the_refinery_account_takes_no_manual_income_expense_or_moves_in(): void
    {
        foreach (['income', 'expense'] as $type) {
            $this->add($this->input(['type' => $type, 'finance_account_id' => $this->refineryAccount->id]), $this->admin)->assertSessionHasErrors('finance_account_id');
        }
        $this->add($this->move($this->school, $this->refineryAccount, '10'), $this->admin)->assertSessionHasErrors('to_account_id');

        $this->assertSame(0, FinanceTransaction::count());
        $this->assertBalances(['School' => 100.0]);
    }

    public function test_a_move_out_of_the_refinery_account_counts_once_approved(): void
    {
        $this->add($this->move($this->refineryAccount, $this->first, '400'), $this->admin)->assertSessionHasNoErrors();

        $move = $this->team->financeTransactions()->sole();
        $this->assertSame('pending', $move->refineryStatus());
        $this->assertBalances(['FIRST' => 0.0, 'REFINERY' => 1000.0]);
        Notification::assertSentTo($this->refineryAdmin, TrustBalanceAdjustmentRequestNotification::class);

        $this->answer('approve');

        $this->assertSame('approved', $move->fresh()->refineryStatus());
        $this->assertBalances(['FIRST' => 400.0, 'REFINERY' => 600.0]);

        // Settled with The REFINERY, so it stays.
        $this->actingAs($this->admin);
        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $move]))->assertSessionHas('error');
        $this->patch(route('locations.finances.transactions.update', [$this->team, $move]), $this->input())->assertSessionHas('error');
        $this->assertBalances(['FIRST' => 400.0, 'REFINERY' => 600.0]);
    }

    public function test_a_rejected_move_changes_nothing_and_can_be_removed(): void
    {
        $this->add($this->move($this->refineryAccount, $this->first, '400'), $this->admin);
        $move = $this->team->financeTransactions()->sole();

        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $move]))->assertSessionHas('error');
        $this->assertModelExists($move);

        $this->answer('reject');
        $this->assertSame('rejected', $move->fresh()->refineryStatus());
        $this->assertBalances(['FIRST' => 0.0, 'REFINERY' => 1000.0]);

        $this->actingAs($this->manager)->delete(route('locations.finances.transactions.destroy', [$this->team, $move]))->assertSessionHas('success');
        $this->assertModelMissing($move);
    }

    public function test_only_a_team_admin_can_ask_for_a_move_out_of_the_refinery_account(): void
    {
        $this->add($this->move($this->refineryAccount, $this->first, '400'), $this->manager)->assertSessionHasErrors('finance_account_id');

        $this->assertSame(0, FinanceTransaction::count());
        $this->assertSame(0, TrustBalanceAdjustmentRequest::count());
    }

    public function test_a_past_balance_change_is_recorded_as_a_move_without_charging_again(): void
    {
        Carbon::setTestNow('2026-10-05 10:00:00');
        $debit = $this->trust->debit(250, $this->admin, $this->team, 'FIRST registration');
        // Lowering it from The REFINERY's side works the same way.
        $theirs = $this->trust->credit(50, $this->refineryAdmin, $this->refinery, 'Travel');
        Carbon::setTestNow('2026-12-28 10:00:00');

        $this->actingAs($this->manager)->get(route('locations.finances.transactions.index', $this->team))
            ->assertInertia(fn (Assert $page) => $page->has('refineryDebits', 2)->where('refineryDebits.0.id', $theirs->id)->where('refineryDebits.1.id', $debit->id));

        // The amount and date come from the balance change, whatever is sent.
        $input = $this->move($this->refineryAccount, $this->first, '1', ['trust_transaction_id' => $debit->id]);
        $this->add($input)->assertSessionHasNoErrors();

        $move = $this->team->financeTransactions()->sole();
        $this->assertSame(['250.00', '2026-10-05'], [$move->amount, $move->occurred_on->toDateString()]);
        $this->assertSame(0, TrustBalanceAdjustmentRequest::count());
        $this->assertBalances(['FIRST' => 250.0, 'REFINERY' => 700.0]);

        // Not twice.
        $this->add($input)->assertSessionHasErrors('trust_transaction_id');
        $this->assertBalances(['FIRST' => 250.0, 'REFINERY' => 700.0]);

        // Removing it only unlinks it.
        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $move]))->assertSessionHas('success');
        $this->assertBalances(['FIRST' => 0.0, 'REFINERY' => 700.0]);
    }

    public function test_only_this_teams_lowered_refinery_balance_can_be_linked(): void
    {
        $funding = $this->trust->transactions()->where('description', 'Funding')->sole();
        $other = Location::factory()->create();
        app(RefineryTrustService::class)->connect($other);
        $otherTrust = TrustRelationship::betweenLocations($other, $this->refinery)->sole();
        $otherTrust->credit(500, $this->admin, $other, 'Funding');
        $theirs = $otherTrust->debit(100, $this->admin, $other, 'Theirs');

        foreach ([$funding, $theirs] as $row) {
            $this->add($this->move($this->refineryAccount, $this->first, '1', ['trust_transaction_id' => $row->id]))->assertSessionHasErrors('trust_transaction_id');
        }
        $this->assertSame(0, FinanceTransaction::count());
    }

    public function test_editing_and_removing_keep_the_balances_right(): void
    {
        $this->add($this->input());
        $transaction = $this->team->financeTransactions()->sole();
        $url = route('locations.finances.transactions.update', [$this->team, $transaction]);

        $this->patch($url, $this->input(['unit_cost' => '20', 'quantity' => 2]))->assertSessionHasNoErrors();
        $this->assertBalances(['School' => 60.0]);

        // Changing it to a move clears what a move doesn't have.
        $this->patch($url, $this->move($this->school, $this->first, '15'))->assertSessionHasNoErrors();
        $this->assertBalances(['School' => 85.0, 'FIRST' => 15.0]);
        $this->assertNull($transaction->fresh()->finance_category_id);

        $this->patch($url, $this->move($this->refineryAccount, $this->first, '15'))->assertSessionHasErrors('finance_account_id');

        $this->patch($url, $this->input())->assertSessionHasNoErrors();
        $this->assertBalances(['School' => 70.0, 'FIRST' => 0.0]);

        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $transaction]))->assertSessionHas('success');
        $this->assertBalances(['School' => 100.0]);
    }

    public function test_an_automatic_transaction_only_changes_category_and_durability(): void
    {
        $transaction = $this->automatic();

        $this->actingAs($this->manager)
            ->patch(route('locations.finances.transactions.update', [$this->team, $transaction]), $this->input(['finance_category_id' => $this->categoryId('Tools'), 'consumable' => false, 'unit_cost' => '999', 'description' => 'Changed']))
            ->assertSessionHasNoErrors();

        $transaction->refresh();
        $this->assertSame($this->categoryId('Tools'), $transaction->finance_category_id);
        $this->assertFalse($transaction->consumable);
        $this->assertSame(['Registration', '30.00'], [$transaction->description, $transaction->amount]);

        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $transaction]))->assertSessionHas('error');
        $this->assertModelExists($transaction);
    }

    public function test_the_list_can_be_filtered(): void
    {
        $this->add($this->input(['description' => 'Fee']));
        $this->add($this->input(['description' => 'Hotel', 'finance_category_id' => $this->categoryId('Travel'), 'finance_account_id' => $this->first->id, 'occurred_on' => '2026-11-01']));
        $this->add($this->move($this->school, $this->first, '5', ['description' => 'Moved', 'occurred_on' => '2026-12-01']));
        $this->automatic(['description' => 'Auto', 'occurred_on' => '2026-09-01']);

        foreach ([
            [[], ['Moved', 'Hotel', 'Fee', 'Auto']],
            [['account' => $this->first->id], ['Moved', 'Hotel']],
            [['category' => $this->categoryId('Registration')], ['Fee', 'Auto']],
            [['source' => 'automatic'], ['Auto']],
            [['source' => 'manual', 'account' => $this->school->id], ['Moved', 'Fee']],
        ] as [$filters, $expected]) {
            $this->actingAs($this->member)
                ->get(route('locations.finances.transactions.index', [$this->team] + $filters))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Locations/Finances/Transactions')
                    ->where('transactions.data', fn ($rows) => collect($rows)->pluck('description')->all() === $expected));
        }
    }

    public function test_removing_the_only_transaction_on_the_last_page_shows_the_page_before(): void
    {
        for ($i = 1; $i <= 51; $i++) {
            $this->team->financeTransactions()->create($this->input(['description' => "Fee {$i}"]));
        }
        $filters = ['account' => $this->school->id, 'source' => 'manual'];
        $url = fn (int $page) => route('locations.finances.transactions.index', [$this->team] + $filters + ['page' => $page]);

        // The newest entry comes first, so the oldest is alone on page 2.
        $this->actingAs($this->manager)->get($url(2))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1)->where('transactions.data.0.description', 'Fee 1'));

        $oldest = $this->team->financeTransactions()->where('description', 'Fee 1')->sole();
        $this->from($url(2))
            ->delete(route('locations.finances.transactions.destroy', [$this->team, $oldest]))
            ->assertRedirect($url(2));

        $this->get($url(2))->assertRedirect($url(1));
        $this->get($url(1))->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 50)
            ->where('transactions.current_page', 1)
            ->where('filters.account', $this->school->id)
            ->where('filters.source', 'manual')
            ->where('flash.success', 'Transaction removed.'));
    }

    public function test_an_empty_list_opens_without_redirecting(): void
    {
        $url = fn (array $query) => route('locations.finances.transactions.index', [$this->team] + $query);

        $this->actingAs($this->member)->get($url([]))->assertOk();
        $this->get($url(['page' => 9]))->assertRedirect($url(['page' => 1]));
        $this->get($url(['page' => 1]))->assertOk()->assertInertia(fn (Assert $page) => $page->has('transactions.data', 0));
    }

    public function test_members_can_view_but_not_edit_and_other_teams_see_nothing(): void
    {
        $this->add($this->input());
        $transaction = $this->team->financeTransactions()->sole();
        $other = Location::factory()->create();
        $outsider = User::factory()->create();
        $other->addUser($outsider, 'admin');

        $this->actingAs($this->member)->get(route('locations.finances.transactions.index', $this->team))
            ->assertInertia(fn (Assert $page) => $page->has('transactions.data', 1)->where('can.manageFinances', false)->where('refineryDebits', []));
        $this->actingAs($outsider)->get(route('locations.finances.transactions.index', $this->team))->assertForbidden();

        foreach ([$this->member, $outsider] as $user) {
            $this->add($this->input(), $user)->assertForbidden();
            $this->patch(route('locations.finances.transactions.update', [$this->team, $transaction]), $this->input())->assertForbidden();
            $this->delete(route('locations.finances.transactions.destroy', [$this->team, $transaction]))->assertForbidden();
        }
        // Through their own team's URL.
        $this->patch(route('locations.finances.transactions.update', [$other, $transaction]), $this->input())->assertNotFound();
        $this->delete(route('locations.finances.transactions.destroy', [$other, $transaction]))->assertNotFound();
        $this->assertModelExists($transaction);
    }

    public function test_input_is_checked(): void
    {
        $other = Location::factory()->create();
        app(FinanceService::class)->ensureSetup($other);
        $theirs = $other->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => 'School', 'opening_balance' => 0]);

        foreach ([
            ['description', $this->input(['description' => ''])],
            ['type', $this->input(['type' => 'loan'])],
            ['quantity', $this->input(['quantity' => 0])],
            ['unit_cost', $this->input(['unit_cost' => -1])],
            ['occurred_on', $this->input(['occurred_on' => '2026-07-31'])],
            ['occurred_on', $this->input(['occurred_on' => '2026-12-29'])],
            ['finance_account_id', $this->input(['finance_account_id' => null])],
            ['finance_account_id', $this->input(['finance_account_id' => $theirs->id])],
            ['finance_category_id', $this->input(['finance_category_id' => $other->financeCategories()->value('id')])],
            ['to_account_id', $this->move($this->school, $this->school, '5')],
            ['to_account_id', $this->move($this->school, $theirs, '5')],
            ['unit_cost', $this->move($this->school, $this->first, '0')],
            ['unit_cost', $this->move($this->school, $this->first, '1.005')],
        ] as [$field, $input]) {
            $this->add($input)->assertSessionHasErrors($field);
        }
        $this->assertSame(0, FinanceTransaction::count());

        foreach (['2026-08-01', '2026-12-28'] as $date) {
            $this->add($this->input(['occurred_on' => $date]))->assertSessionHasNoErrors();
        }
    }

    public function test_an_account_with_transactions_cannot_be_removed(): void
    {
        $this->add($this->move($this->school, $this->first, '5'));

        foreach ([$this->school, $this->first] as $account) {
            $this->delete(route('locations.finances.accounts.destroy', [$this->team, $account]))->assertSessionHas('error');
            $this->assertModelExists($account);
        }

        $this->team->financeTransactions()->sole()->delete();
        $this->delete(route('locations.finances.accounts.destroy', [$this->team, $this->first]))->assertSessionHas('success');
        $this->assertModelMissing($this->first);
    }

    public function test_removing_a_category_moves_its_transactions_to_other(): void
    {
        $this->add($this->input());

        $this->delete(route('locations.finances.categories.destroy', [$this->team, $this->categoryId('Registration')]))->assertSessionHas('success');

        $this->assertSame($this->categoryId('Other'), $this->team->financeTransactions()->sole()->finance_category_id);
    }
}
