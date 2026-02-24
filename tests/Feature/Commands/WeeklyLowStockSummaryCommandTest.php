<?php

namespace Tests\Feature\Commands;

use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Notifications\WeeklyLowStockSummaryNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WeeklyLowStockSummaryCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that location with items below restock threshold receives summary.
     */
    public function test_location_with_low_stock_items_receives_summary(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 3,
            'restock_threshold' => 10,
        ]);

        $exitCode = Artisan::call('notifications:generate-weekly-low-stock-summary');

        $this->assertEquals(0, $exitCode);
        Notification::assertSentTo($admin, WeeklyLowStockSummaryNotification::class);
    }

    /**
     * Test that location with healthy stock levels is skipped.
     */
    public function test_location_with_healthy_stock_is_skipped(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $admin = User::factory()->create();

        $location->users()->attach($admin->id, ['role' => 'admin']);

        Item::factory()->create([
            'location_id' => $location->id,
            'quantity_on_hand' => 50,
            'restock_threshold' => 10,
        ]);

        $exitCode = Artisan::call('notifications:generate-weekly-low-stock-summary');

        $this->assertEquals(0, $exitCode);
        Notification::assertNothingSent();
    }

    /**
     * Test that items are grouped correctly by location.
     */
    public function test_items_grouped_correctly_by_location(): void
    {
        Notification::fake();

        $location1 = Location::factory()->create();
        $location2 = Location::factory()->create();

        $admin1 = User::factory()->create();
        $admin2 = User::factory()->create();

        $location1->users()->attach($admin1->id, ['role' => 'admin']);
        $location2->users()->attach($admin2->id, ['role' => 'admin']);

        Item::factory()->create([
            'location_id' => $location1->id,
            'quantity_on_hand' => 2,
            'restock_threshold' => 10,
        ]);

        Item::factory()->create([
            'location_id' => $location2->id,
            'quantity_on_hand' => 1,
            'restock_threshold' => 5,
        ]);

        $exitCode = Artisan::call('notifications:generate-weekly-low-stock-summary');

        $this->assertEquals(0, $exitCode);

        // Each location's admin should receive their own summary
        Notification::assertSentTo($admin1, WeeklyLowStockSummaryNotification::class);
        Notification::assertSentTo($admin2, WeeklyLowStockSummaryNotification::class);
    }
}
