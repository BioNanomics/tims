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

/** One line as sent to a vendor's cart: `quantity` is the number of packs ordered. */
export interface CartOrderLine {
    quantity: number;
    pack_size: number;
    units_needed: number;
    units_ordered: number;
}

/**
 * How a cart line reads before checkout, e.g. "2 × 25-pack (50 units; 30 needed)",
 * or "qty 3" for items sold individually.
 */
export function describeCartLine(line: CartOrderLine): string {
    if (line.pack_size <= 1) {
        return `qty ${line.quantity}`;
    }

    return `${line.quantity} × ${line.pack_size}-pack (${line.units_ordered} units; ${line.units_needed} needed)`;
}

/** True when at least one line is ordered in packs of more than one unit. */
export function hasPackedLines(lines: CartOrderLine[]): boolean {
    return lines.some((line) => line.pack_size > 1);
}

/** Whole packs and loose units in an amount of units, e.g. 35 from 25-packs = 1 pack + 10. */
export function splitIntoPacks(units: number, packSize: number | null | undefined): { packs: number; loose: number } {
    const total = Math.max(0, Math.floor(Number(units) || 0));
    const size = Math.max(1, Math.floor(Number(packSize) || 1));

    return { packs: Math.floor(total / size), loose: total % size };
}

/**
 * An amount of units as packs for a line ordered in packs: "2 packs (50 units)",
 * "1 pack + 10 (35 units)" or "15 units". Just the number for items sold individually.
 */
export function describeUnitsInPacks(units: number, packSize: number | null | undefined): string {
    const size = Math.max(1, Math.floor(Number(packSize) || 1));
    const total = Math.max(0, Math.floor(Number(units) || 0));
    if (size <= 1) {
        return String(total);
    }

    const { packs, loose } = splitIntoPacks(total, size);
    if (packs === 0) {
        return `${total} ${total === 1 ? 'unit' : 'units'}`;
    }

    const packText = `${packs} ${packs === 1 ? 'pack' : 'packs'}`;
    const looseText = loose > 0 ? ` + ${loose}` : '';

    return `${packText}${looseText} (${total} units)`;
}
