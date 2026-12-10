/**
 * Vendor pack math. Stock is always counted in single units; a vendor may sell an
 * item in packs (e.g. 25 screws per pack). Part-packs round up so we never under-order.
 * Mirrors app/Support/PackOrder.php.
 */
export interface PackOrder {
    unitsNeeded: number;
    packSize: number;
    packs: number;
    unitsOrdered: number;
    extraUnits: number;
}

export function packOrder(unitsNeeded: number, packSize: number | null | undefined): PackOrder {
    const units = Math.max(0, Math.floor(Number(unitsNeeded) || 0));
    const size = Math.max(1, Math.floor(Number(packSize) || 1));
    const packs = Math.ceil(units / size);
    const unitsOrdered = packs * size;

    return { unitsNeeded: units, packSize: size, packs, unitsOrdered, extraUnits: unitsOrdered - units };
}

/**
 * Short label for a shopping list line, e.g. "2 packs of 25 = 50 (+20 extra)".
 * Null when the vendor sells the item individually, so nothing extra is shown.
 */
export function describePackOrder(order: PackOrder): string | null {
    if (order.packSize <= 1 || order.unitsNeeded === 0) {
        return null;
    }

    const packs = `${order.packs} ${order.packs === 1 ? 'pack' : 'packs'} of ${order.packSize}`;
    const extra = order.extraUnits > 0 ? ` (+${order.extraUnits} extra)` : '';

    return `${packs} = ${order.unitsOrdered}${extra}`;
}
