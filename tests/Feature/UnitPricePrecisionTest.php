<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemHistory;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\TrustRelationship;
use App\Models\User;
use App\Support\UnitPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unit prices and costs keep 4 decimals; totals are rounded to the cent once (#358).
 */
class UnitPricePrecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $location;

    private Location $partner;

    private TrustRelationship $trust;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->location = Location::factory()->create(['require_transfer_approval' => false]);
        $this->partner = Location::factory()->create(['require_transfer_approval' => false]);
        $this->location->addUser($this->user, 'admin');
        $this->trust = TrustRelationship::create([
            'requester_location_id' => $this->location->id,
            'requested_location_id' => $this->partner->id,
            'status' => 'approved',
            'requested_at' => now(),
            'responded_at' => now(),
            'balance' => 0,
        ]);
    }

    private function item(float $price, array $attributes = []): Item
    {
        return Item::factory()->create(array_merge([
            'location_id' => $this->location->id,
            'price' => $price,
            'cost' => $price,
            'quantity_on_hand' => 500,
        ], $attributes));
    }

    /** @param  array<int, array{0: Item, 1: int}>  $lines */
    private function chargedTransfer(array $lines, float $confirmedTotal): Transfer
    {
        $this->actingAs($this->user)->post(route('locations.transfers.store', $this->location), [
            'direction' => 'outgoing',
            'other_location_id' => $this->partner->id,
            'items' => array_map(fn (array $line) => [
                'item_id' => $line[0]->id,
                'quantity' => $line[1],
                'transfer_type' => 'permanent',
            ], $lines),
            'charge_applied' => true,
            'calculated_charge_amount' => $confirmedTotal,
        ])->assertSessionHasNoErrors();

        return Transfer::with('transferItems')->latest('id')->firstOrFail();
    }

    public function test_every_unit_price_column_keeps_four_decimals(): void
    {
        $item = $this->item(0.0833);
        $this->assertSame('0.0833', $item->fresh()->price);
        $this->assertSame('0.0833', $item->fresh()->cost);

        $order = PurchaseOrder::factory()->create(['location_id' => $this->location->id]);
        $line = PurchaseOrderItem::factory()->create(['purchase_order_id' => $order->id, 'unit_cost' => 0.0833]);
        $this->assertSame('0.0833', $line->fresh()->unit_cost);

        $shelf = StorageLocation::create(['location_id' => $this->location->id, 'name' => 'Shelf', 'type' => 'shelf']);
        $movement = $item->recordStockMovement(null, $shelf->id, 1, StockMovement::TYPE_ADJUSTMENT);
        $this->assertSame('0.0833', $movement->fresh()->unit_cost);

        $transfer = Transfer::factory()->create(['new_item_price' => 0.0833]);
        $this->assertSame('0.0833', $transfer->fresh()->new_item_price);

        $transferItem = TransferItem::create([
            'transfer_id' => $transfer->id,
            'source_item_id' => $item->id,
            'quantity' => 1,
            'new_item_price' => 0.0833,
            'charged_unit_price' => 0.0833,
        ]);
        $this->assertSame('0.0833', $transferItem->fresh()->new_item_price);
        $this->assertSame('0.0833', $transferItem->fresh()->charged_unit_price);
    }

    public function test_item_form_saves_sub_cent_prices_and_history_shows_them(): void
    {
        $item = $this->item(12.50, ['name' => 'Flat head']);

        $this->actingAs($this->user)->patch(route('locations.items.update', [$this->location, $item]), [
            'name' => 'Flat head',
            'quantity_on_hand' => 500,
            'price' => '0.055',
            'cost' => '12.50',
            'consumable' => $item->consumable,
        ])->assertSessionHasNoErrors();

        $this->assertSame('0.0550', $item->fresh()->price);
        $history = ItemHistory::where('item_id', $item->id)->latest('id')->firstOrFail();
        $text = json_encode($history->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Price: $12.50 → $0.055', $text);
        $this->assertStringNotContainsString('Cost:', $text);
    }

    public function test_a_pack_of_100_at_fractions_of_a_cent_charges_the_pack_price(): void
    {
        $transfer = $this->chargedTransfer([[$this->item(0.055), 100]], 5.50);

        $this->assertSame('5.50', $transfer->calculated_charge_amount);
        $this->assertSame('5.50', $transfer->charge_amount);
        $this->assertSame('0.0550', $transfer->transferItems->first()->charged_unit_price);
        $this->assertSame('5.50', $this->trust->transactions()->firstOrFail()->amount);
    }

    public function test_a_charge_is_rounded_once_at_the_total_not_per_line(): void
    {
        // 3 × $0.055 = $0.165 → $0.17. Rounding each line first would charge $0.18.
        $lines = [[$this->item(0.055), 1], [$this->item(0.055), 1], [$this->item(0.055), 1]];
        $transfer = $this->chargedTransfer($lines, 0.17);

        $this->assertSame('0.17', $transfer->charge_amount);
        $this->assertSame('0.17', $this->trust->transactions()->firstOrFail()->amount);
        $this->assertEqualsWithDelta(0.17, array_sum($transfer->allocateCharge(0.17)), 0.0001);
    }

    public function test_float_noise_does_not_tip_a_half_cent(): void
    {
        $this->assertSame(1.01, Transfer::roundTotal(15 * 0.067));
        $this->assertSame(0.17, Transfer::roundTotal(0.055 + 0.055 + 0.055));
    }

    public function test_purchase_order_total_is_rounded_once(): void
    {
        $order = PurchaseOrder::factory()->create(['location_id' => $this->location->id]);
        PurchaseOrderItem::factory()->count(3)->create([
            'purchase_order_id' => $order->id, 'quantity_ordered' => 1, 'unit_cost' => 0.055,
        ]);
        $this->assertSame(0.17, $order->total_cost);

        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $order->id, 'quantity_ordered' => 100, 'unit_cost' => 0.055,
        ]);
        $this->assertSame(5.67, $order->fresh()->total_cost);
    }

    public function test_exports_show_fractions_of_a_cent_and_trim_the_rest(): void
    {
        $screw = $this->item(0.055, ['name' => 'AAA Screw']);
        $this->item(12.5, ['name' => 'BBB Motor']);

        $csv = $this->actingAs($this->user)
            ->get(route('locations.items.export', $this->location))->assertOk();
        $content = $csv->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            ? $csv->streamedContent() : $csv->getContent();
        $this->assertMatchesRegularExpression('/AAA Screw"?,[^,]*,0\.055,0\.055,/', $content);
        $this->assertMatchesRegularExpression('/BBB Motor"?,[^,]*,12\.50,12\.50,/', $content);

        $this->chargedTransfer([[$screw, 100]], 5.50);
        $trustCsv = $this->get(route('locations.trust-relationships.export-csv', [$this->location, $this->trust]))
            ->streamedContent();
        $this->assertStringContainsString('100,0.055,5.50', $trustCsv);
    }

    public function test_unit_price_format(): void
    {
        $this->assertSame('12.50', UnitPrice::format('12.5000'));
        $this->assertSame('0.055', UnitPrice::format(0.055));
        $this->assertSame('0.0833', UnitPrice::format(0.0833));
        $this->assertSame('0.0001', UnitPrice::format(0.0001));
        $this->assertSame('100.00', UnitPrice::format(100));
        $this->assertSame('1,234.50', UnitPrice::format(1234.5, ','));
    }
}
