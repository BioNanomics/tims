# Pack size transition (#253)

How to move existing inventory onto vendor pack sizes after #340 ships.

**Scope: only the REFINERY's own location.** Team locations are not converted. Their items keep a pack size of 1 and keep meaning whatever they meant before. Teams can still give pack sizes to new items, or to items they already count in single units. `items:convert-to-units` requires `--location` and refuses any item from another location, so a stray ID in a CSV can't touch a team's inventory.

## What changes, and what doesn't

After #340, TIMS counts stock in **single units** everywhere. A pack size (units per pack, set per vendor on `item_vendor.pack_size`) only changes how orders round up: needing 30 from a 25-pack vendor orders 2 packs. Purchase order lines save the pack size they were ordered with.

The migrations give every existing vendor link and PO line a pack size of 1, so **deploying changes nothing on its own**. The risk comes later, with items that have been counted *in packs*: "Zip ties 100pk" with 3 on hand meaning 3 bags. If someone sets that item's pack size to 100 without converting it, TIMS reads 3 bags as 3 zip ties, and the shopping list orders 1/100th of what it should.

This branch adds three things to handle that:

| Piece | What it does |
|---|---|
| `php artisan items:pack-candidates` | Read-only. Writes a CSV of items whose names look like packs, with what's open on each one. |
| `php artisan items:convert-to-units` | Converts items from packs to units in one transaction per item. Has a dry run, writes a backup, and logs history. |
| Item edit guard | Everywhere, including team locations: setting a pack size on an item that has stock asks the user to confirm the count is already single units. If they've been counting packs, it tells them to leave the pack size at 1. |

## 1. Before deploying

- [ ] Back up the production database (see `database.md`).
- [ ] Merge this PR into `packsizes`, then #340 into `main`.

## 2. Deploy

- [ ] Deploy and run `php artisan migrate`. This runs `2026_12_09_000001_add_pack_size_to_item_vendor_table` and `2026_12_10_000001_add_pack_size_to_purchase_order_items_table`; neither touches item data.
- [ ] Smoke test on a throwaway item. Give it a vendor pack size of 25, add 30 to the shopping list, and check it reads "2 packs of 25 = 50 (+20 extra)". Create the PO, receive 1 pack + 5 loose, then un-receive.

## 3. Find the items counted in packs

```bash
php artisan items:pack-candidates --location=<REFINERY location id>
php artisan items:pack-candidates --location=<REFINERY location id> --all   # every item with stock, not just pack-like names
```

The CSV goes to `storage/app/private/pack-size-transition/candidates-<timestamp>.csv`. Items that already have a pack size are left out. Name matching is a starting point: it misses packs named without a count and flags a few things sold singly.

Open it in a spreadsheet and fill in two columns for each row:

- `decision`: `convert` (the item is a pack, so count it in units from now on), `merge` (there is also a singles item for the same part; see section 5), or `leave` (it really is one thing).
- `pack_size`: units per pack, required when `decision` is `convert`.

Find the REFINERY location's ID in the admin area, or pass its exact name (`--location="..."`); a name shared by two locations is refused.

## 4. Convert

Always dry-run first:

```bash
php artisan items:convert-to-units --location=<REFINERY location id> --from-csv=path/to/candidates.csv --dry-run
# or individual items:
php artisan items:convert-to-units --location=<REFINERY location id> 412 418 --pack-size=100 --dry-run
```

Then run it for real with `--user-id=<your user id>`, so the history entries carry your name. It asks for confirmation unless you pass `--force`.

For each item, one transaction:

| Changes (× or ÷ pack size) | Left as is |
|---|---|
| `quantity_on_hand`, `restock_threshold` | Completed transfers and their `charged_unit_price` |
| `item_storage_location.quantity` and its `restock_threshold` | Received and cancelled purchase orders |
| `cost`, `price` (÷, to the cent) | `stock_movements` and earlier item history |
| `item_vendor.pack_size` on every linked vendor, or only the ones named with `--vendor=` | |
| Open shopping list lines (`quantity`) | |
| Lines on draft, ordered and partially received POs: `quantity_ordered`, `quantity_received`, `unit_cost`, `pack_size`, `packs_ordered` (with `--vendor=`, lines from the other linked vendors are scaled too but stay at pack size 1) | |

It writes no stock movements and sends no low-stock alerts, because this is a change of unit, not of stock. It adds a "Converted to Single Units" history entry with the before and after values, and appends the same to `storage/app/private/pack-size-transition/conversions-<timestamp>.jsonl`. Entries in the item's history *before* that one count packs.

**Blocked items are skipped, and the command says why:**

- **Belongs to another location:** it's outside this transition; leave it.
- **Open checkout:** check it in first.
- **On a pending or approved transfer** (as source, destination or merge target): complete or cancel it first.
- **Already has a pack size:** its stock may already be in units, so check it by hand.
- **Already converted:** it has a "Converted to Single Units" history entry. Re-running the same CSV is safe; these are skipped.
- **Price doesn't divide to the cent.** Prices are stored with 2 decimals, so $8.99 per 100 becomes $0.09 each, and a bag then adds up to $9.00. The command shows the exact difference. Re-run with `--allow-rounding` to accept it. See the caveat at the end.

**Don't un-receive a PO created before the conversion** for an item that has since been converted. Fully received POs still count packs, so un-receiving 2 packs of 100 would take out 2 units, not 200; on partially received ones, the stock can come out of the wrong storage location. Correct the count with an inventory adjustment instead.

### Order

Before kickoff, convert only the REFINERY consumables teams draw on during build season (hardware, zip ties, rivets, inserts). Do the rest as they come up, or in May–Jul. Build season is the worst time for a wrong count.

### Undo

There's no undo command. Each line in the JSONL backup holds the full before state of the item, its storage-location rows, its shopping list lines and its PO lines, so an item can be restored by hand from that file.

## 5. Merging a pack item into a singles item

There's no merge command yet. For "Screw" (singles) plus "Screw 25pk" (packs) at the same location:

1. Convert "Screw 25pk" with `items:convert-to-units` (its stock is now in units).
2. On "Screw", add the converted on-hand as an inventory adjustment, and give its vendor link the pack size.
3. Move any open shopping list lines over to "Screw".
4. Delete "Screw 25pk". Its history stays with the deleted item.

## 6. Tell teams

Post the announcement (draft in the PR description) before kickoff. Teams' own inventories don't change, so it mostly matters for what they request from the REFINERY and for new items. Post the REFINERY paragraph (transfers arriving as single pieces) separately, and only once step 4 has run on production; before that it isn't true. The key points:

- Shopping list quantities mean **units you need**, and TIMS rounds up to whole packs.
- On items you've been counting in packs, leave the pack size at 1.
- Transfers from the REFINERY now arrive as single pieces. A team that merges one into an item it counts by the bag has to fix that count by hand: 100 zip ties is 1 bag, not 100. TIMS doesn't catch this (a deliberate call; there's no guard on transfer merges).

## 7. First week after

- [ ] Orders with the wrong pack quantity: target 0 (roadmap T4).
- [ ] Spot-check carts for Shopify and BigCommerce vendors. They now send **packs**, so the product link must point at the pack variant, not a single.
- [ ] Completed REFINERY → team transfers of converted items that merged into an existing team item: check the team's count jumped by bags, not by single pieces.
- [ ] Any item that got a pack size above 1 without a "Converted to Single Units" history entry: check that the confirmation was right.

## Caveat: sub-cent unit prices

`items.price`, `items.cost`, `purchase_order_items.unit_cost`, `stock_movements.unit_cost` and `transfer_items.charged_unit_price` are all `decimal(10,2)`. Once stock is counted in units, cheap hardware has real per-unit prices below a cent ($3.50 per 100 zip ties is $0.035 each), which can't be stored. Teams are charged item prices on transfers, so that rounding turns into real money once a few hundred units move. The conversion command refuses to round silently. The lasting fix is to widen these columns (e.g. `decimal(12,4)`). That needs its own PR, because many pages print prices raw (`${{ item.unit_cost }}`) and would show four decimals.
