<?php

namespace Tests\Unit\Support;

use App\Support\PackOrder;
use PHPUnit\Framework\TestCase;

class PackOrderTest extends TestCase
{
    public function test_part_packs_round_up_and_report_the_extra(): void
    {
        $order = PackOrder::for(30, 25);

        $this->assertSame(2, $order->packs);
        $this->assertSame(50, $order->unitsOrdered);
        $this->assertSame(20, $order->extraUnits);
        $this->assertTrue($order->isPacked());
    }

    public function test_whole_packs_have_no_extra(): void
    {
        $order = PackOrder::for(50, 25);

        $this->assertSame(2, $order->packs);
        $this->assertSame(0, $order->extraUnits);
    }

    public function test_a_pack_size_of_one_orders_exactly_what_is_needed(): void
    {
        $order = PackOrder::for(7, 1);

        $this->assertSame(7, $order->packs);
        $this->assertSame(7, $order->unitsOrdered);
        $this->assertSame(0, $order->extraUnits);
        $this->assertFalse($order->isPacked());
    }

    public function test_invalid_inputs_are_clamped(): void
    {
        $this->assertSame(7, PackOrder::for(7, 0)->packs);
        $this->assertSame(0, PackOrder::for(-3, 25)->packs);
    }
}
