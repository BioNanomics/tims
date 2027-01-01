<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FinanceAccount;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceTransaction;
use App\Models\Item;
use App\Models\Location;
use App\Models\Transfer;
use App\Models\TrustBalanceAdjustmentRequest;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\RefineryTrustService;
use App\Services\TrustFinanceRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Trust activity with The REFINERY recorded in the team's finances (#300). */
class TrustFinanceRecorderTest extends TestCase
{
    use RefreshDatabase;

    private Location $refinery;

    private Location $team;

    private User $admin;

    private User $refineryAdmin;

    private TrustRelationship $trust;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-30 10:00:00');
        Notification::fake();

        $this->refinery = Location::factory()->create(['name' => 'The REFINERY', 'require_transfer_approval' => true]);
        config(['tims.refinery_location_id' => $this->refinery->id]);
        $this->team = Location::factory()->create(['name' => 'Team Alpha', 'require_transfer_approval' => true]);
        app(RefineryTrustService::class)->connect($this->team);

        [$this->admin, $this->refineryAdmin] = User::factory()->count(2)->create()->all();
        $this->team->addUser($this->admin, 'admin');
        $this->refinery->addUser($this->refineryAdmin, 'admin');

        $this->trust = TrustRelationship::betweenLocations($this->team, $this->refinery)->sole();
        $this->chargeSetting('always');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chargeSetting(string $setting): void
    {
        $this->trust->update(['requester_charge_setting' => $setting, 'requested_charge_setting' => $setting]);
    }

    private function item(Location $location, string $name, float $price, array $attributes = []): Item
    {
        return Item::factory()->create($attributes + ['location_id' => $location->id, 'name' => $name, 'price' => $price, 'quantity_on_hand' => 100, 'consumable' => true]);
    }

    /**
     * Send items through the real flow. Lines are [item, quantity, type].
     */
    private function send(Location $from, array $lines, array $extra = []): Transfer
    {
        [$sender, $to] = $from->is($this->team) ? [$this->admin, $this->refinery] : [$this->refineryAdmin, $this->team];

        $this->actingAs($sender)->post(route('locations.transfers.store', $from), $extra + [
            'direction' => 'outgoing',
            'other_location_id' => $to->id,
            'items' => array_map(fn (array $line) => [
                'item_id' => $line[0]->id,
                'quantity' => $line[1],
                'transfer_type' => $line[2] ?? 'permanent',
                'expected_return_at' => ($line[2] ?? null) === 'loan' ? now()->addWeek()->toDateString() : null,
            ], $lines),
        ])->assertSessionHasNoErrors();

        return Transfer::latest('id')->firstOrFail();
    }

    private function receive(Transfer $transfer): Transfer
    {
        $team = $transfer->destinationLocation;
        $this->actingAs($team->is($this->team) ? $this->admin : $this->refineryAdmin)
            ->post(route('locations.transfers.receiver-approve', [$team, $transfer]))->assertSessionHasNoErrors();
        $this->assertSame('approved', $transfer->refresh()->status);

        return $transfer;
    }

    private function complete(Transfer $transfer, array $options): void
    {
        $this->actingAs($this->admin)->post(route('locations.transfers.complete', [$this->team, $transfer]), [
            'items' => $transfer->transferItems->map(fn ($line) => ['transfer_item_id' => $line->id] + $options)->all(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('completed', $transfer->refresh()->status);
    }

    private function returnIt(Transfer $transfer): void
    {
        [$receiver, $receiverUser, $sender, $senderUser] = $transfer->destination_location_id === $this->team->id
            ? [$this->team, $this->admin, $this->refinery, $this->refineryAdmin]
            : [$this->refinery, $this->refineryAdmin, $this->team, $this->admin];
        $this->actingAs($receiverUser)->post(route('locations.transfers.cancel', [$receiver, $transfer]))->assertSessionHas('success');
        $return = Transfer::where('return_of_transfer_id', $transfer->id)->sole();

        $accept = fn () => $this->actingAs($senderUser)->post(route('locations.transfers.accept-return', [$sender, $return]));
        $accept();
        $this->assertSame('completed', $return->refresh()->status);
        $accept(); // Submitted twice.
    }

    private function adjust(Location $by, string $type, string $amount): TrustBalanceAdjustmentRequest
    {
        $byTeam = $by->is($this->team);
        $request = TrustBalanceAdjustmentRequest::create([
            'trust_relationship_id' => $this->trust->id, 'amount' => $amount, 'type' => $type, 'description' => 'Grant',
            'requested_by_user_id' => ($byTeam ? $this->admin : $this->refineryAdmin)->id, 'requested_by_location_id' => $by->id, 'status' => 'pending',
        ]);
        [$other, $user] = $byTeam ? [$this->refinery, $this->refineryAdmin] : [$this->team, $this->admin];
        $approve = fn () => $this->actingAs($user)->post(route('locations.trust-balance-adjustment-requests.approve', [$other, $request]));
        $approve();
        $approve(); // Submitted twice.

        return $request->refresh();
    }

    /** @return array<int, array{string, string, int, float, float}> */
    private function recorded(): array
    {
        return $this->team->financeTransactions()->orderBy('id')->get()
            ->map(fn (FinanceTransaction $t) => [$t->type, $t->description, $t->quantity, (float) $t->unit_cost, (float) $t->amount])->all();
    }

    private function assertMatchesTrustBalance(float $expected): void
    {
        $this->assertSame($expected, $this->trust->fresh()->getBalanceForLocation($this->team->id) + 0.0);

        $account = $this->team->financeAccounts()->where('type', FinanceAccount::TYPE_REFINERY)->sole();
        $signed = FinanceTransaction::where('finance_account_id', $account->id)->get()
            ->sum(fn (FinanceTransaction $t) => ($t->type === 'income' ? 1 : -1) * (int) round($t->amount * 100));
        $this->assertSame((int) round($expected * 100), (int) $signed);
        $this->assertSame(0, $this->refinery->financeTransactions()->count());
    }

    private function categoryName(FinanceTransaction $transaction): ?string
    {
        return $this->team->financeCategories()->find($transaction->finance_category_id)?->name;
    }

    /** Map one of the team's item categories to a finance category. */
    private function mapped(string $itemCategory, string $financeCategory): Category
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $category = Category::create(['location_id' => $this->team->id, 'name' => $itemCategory]);
        FinanceCategoryMapping::create([
            'location_id' => $this->team->id,
            'category_id' => $category->id,
            'finance_category_id' => $this->team->financeCategories()->where('name', $financeCategory)->value('id'),
        ]);

        return $category;
    }

    public function test_received_items_are_one_expense_per_line_and_loans_are_skipped(): void
    {
        $transfer = $this->send($this->refinery, [
            [$this->item($this->refinery, 'Bolt', 0.25), 10],
            [$this->item($this->refinery, 'Drill', 80), 1, 'loan'],
            [$this->item($this->refinery, 'Motor', 40), 2],
        ]);
        $this->assertSame([], $this->recorded(), 'Nothing is recorded before approval.');

        $this->receive($transfer);

        $expected = [['expense', 'Bolt', 10, 0.25, 2.5], ['expense', 'Motor', 2, 40.0, 80.0]];
        $this->assertSame($expected, $this->recorded());
        $this->assertMatchesTrustBalance(-82.5);

        // Approving again, completing, and recording again add nothing.
        $this->actingAs($this->admin)->post(route('locations.transfers.receiver-approve', [$this->team, $transfer]));
        $this->complete($transfer, ['completion_option' => 'create_new', 'new_item_name' => 'New']);
        app(TrustFinanceRecorder::class)->record($transfer->trustRelationshipTransaction);
        $this->assertSame($expected, $this->recorded());
        $this->assertMatchesTrustBalance(-82.5);
    }

    public function test_sent_items_are_income(): void
    {
        $this->receive($this->send($this->team, [[$this->item($this->team, 'Gearbox', 30), 3]]));

        $this->assertSame([['income', 'Gearbox', 3, 30.0, 90.0]], $this->recorded());
        $this->assertMatchesTrustBalance(90.0);
    }

    public function test_an_auto_approved_transfer_is_recorded(): void
    {
        Location::query()->update(['require_transfer_approval' => false]);
        $this->send($this->refinery, [[$this->item($this->refinery, 'Bolt', 2), 5]]);

        $this->assertSame([['expense', 'Bolt', 5, 2.0, 10.0]], $this->recorded());
        $this->assertMatchesTrustBalance(-10.0);
    }

    public function test_uncharged_transfers_are_recorded_as_zero(): void
    {
        $this->chargeSetting('never');
        $transfer = $this->receive($this->send($this->refinery, [[$this->item($this->refinery, 'Bolt', 2), 5]]));
        $this->receive($this->send($this->team, [[$this->item($this->team, 'Gearbox', 30), 3]]));

        $this->assertSame([['expense', 'Bolt', 5, 0.0, 0.0], ['income', 'Gearbox', 3, 0.0, 0.0]], $this->recorded());

        // Charged only when completed: the $0 transaction gets the charge instead of a second one.
        $this->chargeSetting('always');
        $this->complete($transfer, ['completion_option' => 'create_new', 'new_item_name' => 'Bolt']);
        $this->assertSame(['expense', 'Bolt', 5, 2.0, 10.0], $this->recorded()[0]);
        $this->assertCount(2, $this->recorded());
        $this->assertMatchesTrustBalance(-10.0);
    }

    public function test_lines_always_add_up_to_the_charge(): void
    {
        // Three lines of half a cent: $0.02 in total, though each would round to $0.01.
        $lines = array_map(fn (string $name) => [$this->item($this->refinery, $name, 0.005), 1], ['A', 'B', 'C']);
        $this->receive($this->send($this->refinery, $lines));

        $this->assertSame([0.01, 0.01, 0.0], array_column($this->recorded(), 4));
        $this->assertMatchesTrustBalance(-0.02);
    }

    public function test_an_agreed_price_is_split_over_the_lines_by_value(): void
    {
        // Worth $100, but the sender asks for $50 and the team agrees.
        $transfer = $this->send($this->refinery, [
            [$this->item($this->refinery, 'Motor', 40), 2],
            [$this->item($this->refinery, 'Bolt', 1), 20],
        ], ['charge_applied' => true, 'override_charge_amount' => 50]);
        $this->actingAs($this->admin)->post(route('locations.transfers.approve-price-override', [$this->team, $transfer]))->assertSessionHasNoErrors();
        $this->assertSame('approved', $transfer->refresh()->status);

        $this->assertSame([['expense', 'Motor', 2, 20.0, 40.0], ['expense', 'Bolt', 20, 0.5, 10.0]], $this->recorded());
        $this->assertMatchesTrustBalance(-50.0);
    }

    public function test_returning_a_transfer_reverses_its_transactions_once(): void
    {
        $received = $this->receive($this->send($this->refinery, [
            [$this->item($this->refinery, 'Drill', 80), 1, 'loan'],
            [$this->item($this->refinery, 'Bolt', 0.25), 10],
            [$this->item($this->refinery, 'Motor', 40), 2],
        ]));
        $tools = $this->team->financeCategories()->where('name', 'Tools')->sole();
        $this->team->financeTransactions()->where('description', 'Motor')->sole()->update(['finance_category_id' => $tools->id, 'consumable' => false]);

        $this->returnIt($received);

        $this->assertSame([['expense', 'Returned: Bolt', 10, -0.25, -2.5], ['expense', 'Returned: Motor', 2, -40.0, -80.0]], array_slice($this->recorded(), 2));
        $this->assertCount(4, $this->recorded());
        $this->assertSame(0.0, (float) FinanceTransaction::where('finance_category_id', $tools->id)->sum('amount'));
        $this->assertFalse(FinanceTransaction::where('description', 'Returned: Motor')->sole()->consumable);
        $this->assertMatchesTrustBalance(0.0);

        $this->returnIt($this->receive($this->send($this->team, [[$this->item($this->team, 'Gearbox', 30), 3]])));
        $this->assertSame(['income', 'Returned: Gearbox', 3, -30.0, -90.0], $this->recorded()[5]);
        $this->assertMatchesTrustBalance(0.0);
    }

    public function test_adjustments_from_either_side_are_income_or_expenses(): void
    {
        $this->adjust($this->team, 'credit', '500');      // The team gets $500.
        $this->adjust($this->refinery, 'debit', '100');   // The REFINERY gives $100.
        $this->adjust($this->team, 'debit', '30');        // The team pays $30.
        $this->adjust($this->refinery, 'credit', '20');   // The REFINERY takes $20.

        $this->assertSame([['income', 500.0], ['income', 100.0], ['expense', 30.0], ['expense', 20.0]], array_map(fn ($t) => [$t[0], $t[4]], $this->recorded()));
        $this->assertSame('Other', $this->categoryName($this->team->financeTransactions()->first()));
        $this->assertMatchesTrustBalance(550.0);
    }

    public function test_a_move_to_a_team_account_is_not_also_an_expense(): void
    {
        app(FinanceService::class)->ensureSetup($this->team);
        $refinery = $this->team->financeAccounts()->sole();
        $school = $this->team->financeAccounts()->create(['type' => FinanceAccount::TYPE_MANUAL, 'name' => 'School', 'opening_balance' => 0]);
        $move = ['type' => 'move', 'description' => 'Fees', 'finance_account_id' => $refinery->id, 'to_account_id' => $school->id, 'unit_cost' => '40', 'occurred_on' => '2026-12-30'];
        $store = route('locations.finances.transactions.store', $this->team);

        // Asked for and approved.
        $this->actingAs($this->admin)->post($store, $move)->assertSessionHasNoErrors();
        $this->actingAs($this->refineryAdmin)->post(route('locations.trust-balance-adjustment-requests.approve', [$this->refinery, TrustBalanceAdjustmentRequest::sole()]));
        $this->assertSame([['move', 'Fees', 1, 40.0, 40.0]], $this->recorded());
        $this->assertMatchesTrustBalance(-40.0);

        // Linked to an earlier balance change, which was recorded as an expense until then.
        $this->adjust($this->team, 'debit', '25');
        $this->assertSame('expense', $this->recorded()[1][0]);
        $debit = $this->trust->transactions()->latest('id')->first();
        $this->actingAs($this->admin)->post($store, ['trust_transaction_id' => $debit->id] + $move)->assertSessionHasNoErrors();
        $this->assertSame(['move', 'move'], array_column($this->recorded(), 0));
        $this->assertMatchesTrustBalance(-65.0);

        // Unlinking it brings the expense back.
        $linked = $this->team->financeTransactions()->latest('id')->first();
        $this->delete(route('locations.finances.transactions.destroy', [$this->team, $linked]))->assertSessionHas('success');
        $this->assertSame(['move', 'expense'], array_column($this->recorded(), 0));
        $this->assertSame(0, FinanceTransaction::where('trust_transaction_id', $debit->id)->count());
        $this->assertMatchesTrustBalance(-65.0);
    }

    public function test_category_and_durability_come_from_the_item(): void
    {
        $hardware = $this->mapped('Hardware', 'Robot Parts');
        $power = $this->mapped('Power Tools', 'Tools');

        // The sender's category stands for the team's one of the same name.
        $sent = $this->item($this->refinery, 'Bolt', 1);
        $sent->categories()->attach(Category::create(['location_id' => $this->refinery->id, 'name' => 'hardware ']));
        $merged = $this->receive($this->send($this->refinery, [[$sent, 1]]));
        $transaction = $this->team->financeTransactions()->sole();
        $this->assertSame(['Robot Parts', true], [$this->categoryName($transaction), $transaction->consumable]);

        // Merged into the team's own item, that item decides.
        $own = $this->item($this->team, 'Bolt', 1, ['consumable' => false]);
        $own->categories()->attach($power);
        $this->complete($merged, ['completion_option' => 'merge_manual', 'merge_with_item_id' => $own->id]);
        $transaction->refresh();
        $this->assertSame(['Tools', false], [$this->categoryName($transaction), $transaction->consumable]);

        // Unless the team already chose something else.
        $chosen = $this->receive($this->send($this->refinery, [[$sent, 1]]));
        $transaction = $this->team->financeTransactions()->latest('id')->first();
        $travel = $this->team->financeCategories()->where('name', 'Travel')->value('id');
        $transaction->update(['finance_category_id' => $travel]);
        $this->complete($chosen, ['completion_option' => 'merge_manual', 'merge_with_item_id' => $own->id]);
        $this->assertSame('Travel', $this->categoryName($transaction->refresh()));

        // What the team sends uses its own item; anything unmapped is "Other".
        $own->categories()->sync([$hardware->id]);
        $this->receive($this->send($this->team, [[$own->fresh(), 1], [$this->item($this->team, 'Misc', 1), 1]]));
        $names = $this->team->financeTransactions()->where('type', 'income')->orderBy('id')->get()->map(fn ($t) => $this->categoryName($t))->all();
        $this->assertSame(['Robot Parts', 'Other'], $names);
    }

    public function test_only_activity_with_the_refinery_is_recorded(): void
    {
        config(['tims.refinery_location_id' => Location::factory()->create()->id]);
        $this->receive($this->send($this->refinery, [[$this->item($this->refinery, 'Bolt', 2), 5]]));
        $this->adjust($this->team, 'credit', '500');

        $this->assertSame(0, FinanceTransaction::count());
    }

    public function test_the_list_links_each_transaction_to_its_source(): void
    {
        $transfer = $this->receive($this->send($this->refinery, [[$this->item($this->refinery, 'Bolt', 2), 5]]));
        $this->adjust($this->team, 'credit', '500');
        $member = User::factory()->create();
        $this->team->addUser($member, 'member');
        $url = route('locations.finances.transactions.index', $this->team);

        $this->actingAs($this->admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('transactions.data.0.source.url', route('locations.trust-relationships.show', [$this->team, $this->trust]))
            ->where('transactions.data.1.source.url', route('locations.transfers.show', [$this->team, $transfer])));

        // Members can't open those pages.
        $this->actingAs($member)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('transactions.data.0.source', null)->where('transactions.data.1.source', null));
    }
}
