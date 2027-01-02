# From restock targets to approved purchase orders

**Proposal for [TIMS #385](https://github.com/BioNanomics/tims/issues/385).** A buyer should be able to answer three questions from the shopping list. How many units do we need? What would each supplier charge for enough whole packs? What amount is ready for sign-off?

Keep a dated price history for **each team's item–supplier pair**. A scheduled check updates the catalog. The buyer selects a supplier and confirms the purchase amount. An executive signs off on that specific request. Only the buyer's placement step creates an order.

## What a buyer sees

These examples use fictional USD prices. A team wants 100 spacers, has 20 spare and expects 30 more on open POs. With none on the shopping list, it needs **50 units**. All three linked suppliers appear together after a run, including those without a usable new price.

| Supplier | Source and result | Price per pack | Price per unit | Buy for 50 units | Line amount |
| --- | --- | ---: | ---: | --- | ---: |
| A | Public listing less 20%, estimated | $80 for 10 | $8.00 | 5 packs, 0 extra | $400 |
| B | Current supplier quote, confirmed for this quantity | $300 for 40 | $7.50 | 2 packs, 30 extra | $600 |
| C | Page changed, check failed | Last seen $75 for 10 | Stale | 5 packs | Unknown |

B has the lower unit price, but buying whole packs makes A the cheaper estimate for this order. The buyer can refresh one row, inspect its history or choose a different supplier. A failed check leaves C visible without presenting its old price as today's offer. TIMS never switches suppliers automatically.

**How A gets to $400.** The page lists a 10-pack at $100. An applicable 20% discount gives an estimated $80 per pack, or $400 for five. If the cart shows $390, the buyer records that total once. Show the $10 difference and keep the estimate for comparison. Keep that confirmation on the basket. The catalog still shows the $80 pack estimate.

## Stocking and supplier selection

Follow the proposed [stock level workflow in #367](https://github.com/BioNanomics/tims/issues/367). Set an optional target in single units above the existing low-stock threshold when both are present. With a target, suggest replenishment when spare stock is at or below the threshold, or below target if the threshold is blank. Without a target, keep manual ordering.

```text
additional units = max(0, target − spare units − open PO units − units already listed)
```

- Use the [item-wide spare quantity](../app/Models/Item.php), which excludes stock installed on robots. Sum outstanding PO units as ordered less received, floored at zero per line. Follow the existing open PO statuses, including legacy drafts while they count. The combined `on_order_quantity` also includes inbound transfers. Use the PO component alone for this proposal and show inbound transfers separately.
- Let the buyer edit or skip suggestions. Recompute the gap under a lock before adding so a repeat or concurrent restock does not duplicate demand. A line under review stays on the list and counts once. Keep trusted-team requests on the transfer path. Offer manual pricing or linking for free-text lines.
- Compare the **full resulting line quantity** across all linked vendors. Use [PackOrder::for](../app/Support/PackOrder.php) for packs, units ordered and overage. Changing supplier keeps units needed and recalculates the SKU, link, pack, applicable quantity tier and amount. Invalidate the previous cart confirmation. See [#306](https://github.com/BioNanomics/tims/issues/306) and [#381](https://github.com/BioNanomics/tims/issues/381).

## How TIMS gets a price

### One configurable lookup per pair

Set the source order, check interval and discount rules per team and supplier. Allow overrides for an individual item at that supplier. A supplier can offer API pricing for parts and quote-only pricing for custom work. Check secondary suppliers even when the preferred supplier has a price.

For scheduled checks use one sellable pack by default, or a configured comparison quantity for that pair. Save the applicable quantity range. During PO preparation, look up the actual number of packs when it falls outside that range. Mark the line unpriced until a matching offer is available.

Add a `PriceSource` interface under `app/Services/Pricing`. Each adapter implements `fetch(PriceQuery): PriceResult`. The query identifies the team, vendor account, SKU or variant, pack, quantity basis, currency and permitted source. A result carries an observation or a typed failure such as `rate_limited`, `ambiguous_variant` or `price_missing`. A separate resolver applies commercial terms so parser changes cannot silently change discount behavior.

| Strategy | Evidence and handling |
| --- | --- |
| Supplier API or feed | Match the exact offer. Record whether the response is a public list price or an account price, plus its quantity tier and validity. |
| Storefront data | Reuse Shopify product JSON, BigCommerce product data or schema.org offers. Match a unique variant and pack before reading the price. |
| HTML scraping | When structured data is unavailable and scraping is permitted, use a versioned supplier-specific parser for the expected product element. Treat missing selectors, ambiguous prices, a sign-in screen or an unexpected layout as failures, even on HTTP 200. |
| Quote or cart | Let a buyer record the source, amount, scope, quantity, time, expiry and supporting reference. On scheduled runs, check validity and flag a missing or expired quote. Never simulate checkout. |

Extract the guarded HTTP client and parsers from [ProductScraperService](../app/Services/ProductScraperService.php). Reuse the SKU matching rules in [VendorCartLinkService](../app/Services/VendorCartLinkService.php), which currently builds cart links. Reject an ambiguous SKU, wrong pack, unexpected currency or missing amount. Check whether each source reports cents or dollars. Never guess a variant from its position on the page. Validate supplier host and [outbound URL](../app/Support/OutboundUrlGuard.php) on each redirect, bound response size and time, and respect supplier access rules and rate limits.

### Resolve and retain the evidence

1. For the selected quantity, prefer a valid matching quote or confirmed account price. A buyer-confirmed order total takes precedence for that exact basket. Neither receives another discount.
2. Otherwise use a validated public pack price. Apply one eligible, dated rule to that price, such as `100.00 × (1 − 2000 / 10000) = 80.00` for 2,000 basis points. Record the public amount, rule version and estimated net amount separately. Exclude ineligible items and expired rules. Without a rule, show the public price as an estimate.
3. Fall back only to an explicitly configured source for the same offer. Preserve the failed attempt and label any lower-confidence replacement. If nothing qualifies, show the last valid amount with its original date as stale, or **Unknown** if none exists. Show an out-of-stock offer for reference and exclude it from purchasable options.
4. Normalize source units and currency before comparison. Use fixed-point decimal arithmetic, extend exact pack prices by pack count and round once to currency precision per line. Keep [four decimal places](../app/Support/UnitPrice.php) for PO unit costs. An $8.99 pack of 1,000 still costs $8.99 even though its displayed unit cost rounds to $0.0090. Keep currencies separate.

### Proposed records

| Record | Fields and invariants |
| --- | --- |
| Supplier settings and pair overrides | Scope defaults to `(location_id, vendor_id)` even for global vendors. Key overrides by the team's existing [item_vendor](../database/migrations/2025_12_13_050503_create_item_vendor_table.php) ID. Store strategy, schedule, next due time, configuration version and visibility. Version terms by eligibility and effective dates. |
| `price_runs` and `price_run_items` | Record team, trigger, planned time, start, finish and counts. Freeze the selected pair IDs and configuration versions before dispatch. Enforce one result per run and pair. Retain attempt reasons, last successful observation ID and outcome. |
| `price_observations` | Append dated evidence with team, item, supplier, source and parser version, offer identity, quantity tier, pack, currency, list and effective amounts, rule, confidence, availability, visibility and expiry. Index by team, pair and time. Preserve identity when a link is removed. |
| Purchase requests and revisions | Snapshot lines, selected evidence, reconciled vendor totals, adjustments, notes and approval decisions. Keep the source list IDs and a unique placement reference per approved vendor revision. Retain the snapshot independently of the live catalog. |

Start existing links as **Unchecked**. [PO creation](../app/Http/Controllers/PurchaseOrderController.php) currently seeds lines from `items.cost`. Do not backfill that one value as evidence for every supplier or change it on refresh. Changing the SKU, URL, pack or account requires revalidation. Old observations remain attached to the old offer.

## Scheduled validation

### Start a run and account for every pair

1. Schedule `prices:check-due` every minute in [routes/console.php](../routes/console.php) with `withoutOverlapping()`. Compute daily, weekly or calendar-monthly due dates in the configured time zone, stored in UTC. Anchor monthly checks to the chosen day, using the last day of shorter months. After downtime, run each overdue pair once. **Check now** uses the same jobs for one pair, selected lines or the whole catalog without shifting the schedule.
2. Claim due pairs transactionally, then queue ID-only jobs after commit. Serialize concurrent checks of a pair. Ignore superseded results if the configuration changed or a newer result won. Retry transient timeouts, 429 and 5xx responses with bounded backoff and jitter, honoring `Retry-After`. Limit concurrency per supplier. Finalize abandoned jobs as failures after a deadline so one supplier cannot stall a run.
3. Finish when every selected pair has an outcome. Count successes, fallbacks, unavailable items, manual reviews, missing configurations and failures. A full run includes every active link, even one without a strategy.

Build the catalog from all active item–vendor links and join the results after **every** run. Label unselected rows **Not checked this run** with the previous result and date. Show last attempt, last success, next check, source, status and price history. Filter by supplier, item, changes, stale prices and failures.

Treat a price as stale as soon as it expires, its check fails without a usable fallback, or the next scheduled check misses its deadline. When a rule or quote starts or expires, recalculate and check for changes even between monthly runs. A rule can change an estimate without making old source evidence fresh.

### Notify buyers of changes

Compare public and effective prices separately against the last valid values for the same team, supplier account, offer, currency, pack and quantity tier. Record increases and decreases, including changes caused by discount rules. Report changes to pack size, quantity tier, currency or confidence separately. The first result sets a baseline. A failure never creates a drop to zero.

When changes occur, send authorized buyers one digest per team and run through their enabled in-app and email channels. Reuse [notification preferences](../app/Models/NotificationPreference.php) and the [existing queued summary pattern](../app/Notifications/DailyShoppingListSummaryNotification.php). Deduplicate by run, recipient and channel. Link to a protected view showing old and new amounts, absolute and percentage change, reason and affected open requests. Show percentage as unavailable for a zero baseline.

**Example alert.** For A, a public increase from $100 to $105 changes the estimate from $80 to $84 per pack (+5%), adding $20 for five packs. The confirmed $390 basket remains intact.

Track failures and recoveries separately from price changes. Group repeated parser failures by supplier and adapter version. Send maintainers a sanitized repair task with the error code and a synthetic failing fixture. A developer or coding agent can fix the adapter, add a regression test and rerun affected pairs after review. Keep manual confirmation available while the adapter is down.

## Executive sign-off and placement

**Send to Cart** should use the selected lines for one supplier. Today the cart builder gathers every shopping-list line for that vendor. Bind confirmation to the selected lines, quantities, variants, currency and included charges. Record whether shipping and tax are included. Use the confirmed total once, with a visible reconciliation against the estimated lines. Keep order-wide adjustments separate. [The current PO total](../app/Models/PurchaseOrder.php) treats missing unit costs as zero, so the new path needs explicit unknowns and an authoritative order amount.

An authorized executive sees one summary per restock request and can open the underlying items, sources and notes.

| Supplier and purpose | Needs approval | Approved | Known total |
| --- | ---: | ---: | ---: |
| A · spacers, confirmed cart | $390 | — | $390 |
| D · wiring, approved quote | — | $200 | $200 |
| E · sheet material, quote pending | — | — | Excluded |
| **Total, one quote pending** | **$390** | **$200** | **$590** |

- Submit by supplier. Lock the selected list rows during submission and allow only one active request per line. Display estimates separately for planning. The proposed default requires a confirmed amount for final sign-off. Pending quotes stay visible and do not block other vendors. Approval moves $390 into Approved and leaves the known total at $590.
- Record the approver, timestamp, amount and revision. Allow return for changes. A refresh can flag a variance without rewriting a signed amount. A changed basket, expired confirmation or changed payable amount requires reconfirmation and renewed approval of the affected supplier.
- A request stays separate from POs because drafts already count toward incoming stock (see [#310](https://github.com/BioNanomics/tims/issues/310)). Approval alone changes no stock, expenses or order notifications.
- At placement, lock the revision and recheck the live list IDs, quantities, vendor account, SKU, variant and pack size against the snapshot. On mismatch, leave the list intact and require a new revision. Otherwise create one ordered PO per supplier, copy the approved totals and pack details, and consume only those lines in the same transaction. A retry returns the same PO. Preserve unit-based receiving.

## Confidentiality and nonprofit purchasing

Set collection, retention and publication permissions by team, supplier and source. Keep prices internal when sharing terms are unknown. Preserve each source’s restrictions on refresh. Apply the strictest input permissions to derived prices. A confidential discount can coexist with a shareable public listing. Enforce retention limits on source evidence and keep only permitted approval records. Avoid storing raw pages or sensitive URLs in logs, job payloads and repair reports.

[Team members can currently view POs](../app/Policies/LocationPolicy.php). Add distinct permissions for restricted prices, purchasing approval and publication. Filter server-side before rendering, exporting, cloning, sending notifications or sharing with trusted teams. Recheck access at delivery. Withhold totals and savings that would reveal a protected amount. Keep private data out of shared item fields and vendor records.

Where permitted, the nonprofit can publish the public listing and offer **Purchase through the nonprofit** with the explanation “Your purchase helps fund our activities.” Publishing a negotiated price or savings requires separate permission and an explicit choice. The invitation can stand alone.

## Delivery and verification

| Step | Acceptance check |
| --- | --- |
| 1. Pair history, permissions and manual quotes | Two teams share a global vendor. A private quote is visible only to the authorized team’s buyers and approvers. Check direct responses, exports, cloned items and notification delivery after access is revoked. |
| 2. Adapters, schedules and alerts | Use fake HTTP responses and a frozen clock. Test three suppliers for one item, changed markup, wrong SKU, pack or currency, quote expiry, rate limiting, a missed month-end and overlapping jobs. Verify coverage, one change notice, no repeat for unchanged prices and recovery without lost history. |
| 3. Stocking and comparison | Exercise partial receipts, robot stock, already listed units, repeat restock, pack rounding, discount exceptions and vendor changes. Verify A and B above with both SQLite and MariaDB. |
| 4. Approval and PO handoff | Walk the example through the UI. Check the $590 total, order-only discount, pending quote, changed basket, renewed approval, duplicate placement and partial receiving. Verify existing POs still open with their original amounts. |

Pilot with one team and a few suppliers. Compare estimates with actual carts and review the share of pairs with current prices, failure rates by adapter and estimate-to-cart differences before expanding. Allow disabling one adapter without interrupting manual purchasing.
