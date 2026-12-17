<?php

namespace App\Support;

/**
 * How many whole vendor packs cover a number of units, and how many extra units that buys.
 *
 * Stock is always counted in single units; packs only matter when ordering.
 * Part-packs round up so we never under-order: needing 30 from a 25-pack vendor
 * means 2 packs = 50 units, 20 extra.
 */
final class PackOrder
{
    private function __construct(
        public readonly int $unitsNeeded,
        public readonly int $packSize,
        public readonly int $packs,
        public readonly int $unitsOrdered,
        public readonly int $extraUnits,
    ) {}

    public static function for(int $unitsNeeded, int $packSize): self
    {
        $unitsNeeded = max(0, $unitsNeeded);
        $packSize = max(1, $packSize);
        $packs = intdiv($unitsNeeded + $packSize - 1, $packSize);
        $unitsOrdered = $packs * $packSize;

        return new self($unitsNeeded, $packSize, $packs, $unitsOrdered, $unitsOrdered - $unitsNeeded);
    }

    /** True when the vendor sells this in packs of more than one unit. */
    public function isPacked(): bool
    {
        return $this->packSize > 1;
    }
}
