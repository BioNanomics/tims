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
| `php artisan items:convert-to-units` | Converts items from packs to units in one transaction per item, and can merge a pack item into the singles item for the same part. Has a dry run, writes a backup, and logs history. |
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

Open it in a spreadsheet and fill in these columns for each row:

- `decision`: `convert` (the item is a pack, so count it in units from now on), `merge` (there is also a singles item for the same part; see section 5), or `leave` (it really is one thing).
- `pack_size`: units per pack, required when `decision` is `convert` or `merge`.
- `merge_into`: ID of the singles item, required when `decision` is `merge`. `possible_merge_into` suggests items at the same location with the same name minus the pack count; check that they really are the same part. More than one suggestion can mean the singles item itself is in TIMS twice.
- `loose_at` and `packs_at`: optional, for merges where the loose pieces and the packs are kept in different places; see section 5.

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
| `cost`, `price` (÷, to 4 decimals) | `stock_movements` and earlier item history |
| `item_vendor.pack_size` on every linked vendor, or only the ones named with `--vendor=` | |
| Open shopping list lines (`quantity`) | |
| Lines on draft, ordered and partially received POs: `quantity_ordered`, `quantity_received`, `unit_cost`, `pack_size`, `packs_ordered` (with `--vendor=`, lines from the other linked vendors are scaled too but stay at pack size 1) | |

It writes no stock movements and sends no low-stock alerts, because this is a change of unit, not of stock. It adds a "Converted to Single Units" history entry with the before and after values, and appends the same to `storage/app/private/pack-size-transition/conversions-<timestamp>.jsonl`. Entries in the item's history *before* that one count packs.

**Blocked items are skipped, and the command says why:**

- **Belongs to another location:** it's outside this transition; leave it.
- **Open checkout:** check it in first.
- **On a pending or approved transfer** (as source, destination or merge target): complete or cancel it first.
- **On loan** (a completed loan that hasn't been returned): return it first.
- **Already has a pack size:** its stock may already be in units, so check it by hand.
- **Already converted:** it has a "Converted to Single Units" history entry. Re-running the same CSV is safe; these are skipped.
- **Price changes what a pack adds up to.** Unit prices are stored with 4 decimals, so $5.50 per 100 is exactly $0.055 each. Very large packs can still drift: $8.99 per 1,000 becomes $0.009 each, and a pack then adds up to $9.00. The command blocks when a pack would be off by half a cent or more, and shows the difference. Re-run with `--allow-rounding` to accept it.

**Don't un-receive a PO created before the conversion** for an item that has since been converted. Fully received POs still count packs, so un-receiving 2 packs of 100 would take out 2 units, not 200; on partially received ones, the stock can come out of the wrong storage location. Correct the count with an inventory adjustment instead.

### Order

Before kickoff, convert only the REFINERY consumables teams draw on during build season (hardware, zip ties, rivets, inserts). Do the rest as they come up, or in May–Jul. Build season is the worst time for a wrong count.

### Undo

There's no undo command. Each line in the JSONL backup holds the full before state of the item, its storage-location rows, its shopping list lines and its PO lines, so an item can be restored by hand from that file.

## 5. Merging a pack item into a singles item

For "Screw" (singles) plus "Screw 25pk" (packs) at the same location, mark the pack item's row `merge` in the CSV with `merge_into` set to the singles item's ID. One run can hold both `convert` and `merge` rows. Or do a single item:

```bash
php artisan items:convert-to-units --location=<REFINERY location id> 412 --pack-size=25 --merge-into=398 --dry-run
```

In one transaction per item, it converts "Screw 25pk", adds its stock to "Screw", moves its open shopping list and purchase order lines there, and deletes "Screw 25pk", whose earlier history stays with it. Both items get a "Pack Item Merged" history entry.

- **"Screw" keeps its own name, price, cost and thresholds.** Only blanks are filled from the pack item.
- **Vendor pack sizes.** A pack size already on "Screw" stays. If it has none and the pack item has one vendor, that vendor gets the pack size, along with the pack item's part number and product link. Where the pack item has none, the singles item's stays and the dry run warns: if it's for a single piece, change it to the pack's, or orders will come up short. If the pack item has several vendors, they may sell different pack sizes, so none is set and the dry run says so: set them by hand afterwards, or merge that item in a run of its own with `--vendor=<id>`.
- **Storage locations.** If "Screw" keeps stock per storage location, the packs' stock stays where it is. If it doesn't, "Screw" is linked to the places the packs are kept. Empty locations are linked too; their low-stock thresholds carry over when both items keep stock per location.
- **Loose pieces and packs in different places.** If "Screw" has one count today, merging gives one total and you can no longer see how many are loose. To keep them apart, name both storage locations by ID: `loose_at` and `packs_at` in the CSV, or `--loose-at=` and `--packs-at=` for a single item. "Screw" then starts keeping stock per storage location: what it had goes to `loose_at`, the packs' units to `packs_at`, and it is no longer listed anywhere else.
  - Each place keeps the restock threshold of the item it came from, the pack item's in single units. The item-wide threshold becomes 0, so it only warns when both places are empty (it stays blank if neither item had one).
  - Open checkouts and outgoing transfers of "Screw" that aren't finished (pending or approved, loans and returns included) count against `loose_at`. The dry run lists the transfers.
  - A pack place with a threshold of 0 and no packs left counts as low straight away, and is in the run's combined alert.
  - It refuses items that already keep stock per storage location (leave both columns blank for those) and robots. When several pack items merge into one singles item, split it with the first, then merge the others in a later run without `loose_at` and `packs_at`.
- **Low stock.** If a singles item is still under its threshold afterwards, managers get one combined alert for the run.

It refuses the same things as a conversion (section 4), except that price rounding doesn't matter for the item itself. **Read the warnings in the dry run**, especially a price that doesn't match: it usually means a wrong pack size or two different parts.

To undo a merge by hand, use the same JSONL backup: it holds the before values of both items. Received purchase orders stay with the deleted pack item, so un-receiving one no longer changes any stock. **Don't un-receive a partly received order after a merge** either: if the singles item keeps stock per storage location, the stock can come out of the wrong one. The dry run lists these orders; correct the count with an inventory adjustment instead.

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

## Sub-cent unit prices

Unit prices and costs (`items`, `purchase_order_items`, `stock_movements`, `transfer_items`, `transfers.new_item_price`) are `decimal(12,4)` since #358, so per-piece prices such as $0.055 are stored exactly. Totals (transfer charges, trust balances, transactions) stay at 2 decimals and are rounded once, at the total. Deploy that migration before converting: without it the database rounds unit prices to the cent.
