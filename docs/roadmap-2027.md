# TIMS roadmap: November 2026 to the 2027–28 season

_Drafted 2026-11-14 from all 76 open issues in BioNanomics/tims. Updated the same day: pack sizes and a finances MVP pulled in before 2027 kickoff; finances ranked above manufacturing. Review monthly; replan formally at the start of each block below._

## 1. Strategy

TIMS is becoming a closed tool for REFINERY teams (#260). There is no written strategy doc, so the themes below are **inferred from the open epics** and need sign-off from whoever owns TIMS's direction before this plan is shared further.

**Priority order: T1 → T2 → T4 → T3 → T5.** When two pieces of work compete for the same time, the higher theme wins.

| # | Theme | Outcome we want | How we'll know |
|---|---|---|---|
| T1 | **Safe to grow** | Team data and trust money can't leak or be corrupted before dozens more teams join. | 0 open Urgent/High security or data-integrity issues; no stock/balance repairs needed (no new `Fix*` commands). |
| T2 | **REFINERY-only onboarding** | Every team gets in by invitation, on the REFINERY domain, with a working REFINERY trust relationship on day one. | 100% of locations have an active REFINERY relationship; 0 public signups; founders onboard without admin help. |
| T4 | **Team money and ordering in one place** | Teams order the right quantities and stop keeping the REFINERY accounting spreadsheet. | Orders with the wrong pack quantity (target 0); teams with a budget and balances in TIMS at kickoff and on Aug 1, 2027. |
| T3 | **The REFINERY machine queue** | Teams submit CNC and 3D-print jobs through TIMS instead of side channels. | Share of REFINERY jobs submitted in TIMS; median submit-to-pickup time. |
| T5 | **A platform that scales** | TIMS can host more apps and work well from a phone and from agents. | #216 shipped; clicks per target workflow in #268 go down. |

**Calendar constraints:** the `2027 Kickoff` milestone is due **Dec 15, 2026**; FRC kickoff is early January, then build and competition season (Jan–Apr) is when teams use TIMS hardest and tolerate breakage least. Finance seasons start **Aug 1** (#264). The off-season (May–Jul) is the only safe window to *release* big structural changes, though they can be built earlier.

## 2. How agentic development changes the plan

The developers use agentic workflows (Claude Code and similar): agents write most of the code, tests and migrations, and people specify, review, verify and release. That speeds up different kinds of work by very different amounts, so the plan applies a speed-up per type of work instead of one flat factor.

| Type of work | Examples | Speed-up vs. the issue's Effort field | Why |
|---|---|---|---|
| **Scoped fix with a clear test** | Audit issues #228–#250, #185, small UX items | **÷3** | The issue already says what's wrong and how to prove it's fixed. Review is the main human cost. |
| **Well-specified feature** | #253 pack sizes, #264 finances, queue phases, #255/#256, #268 phases | **÷2** | Agents build fast from the detailed specs, but UX decisions, review of larger diffs and manual testing stay human. |
| **Structural change, data migration, money or security-sensitive code** | #216, #257/#258, #264's automatic transactions, #277 Onshape OAuth, #266 SSO | **÷1.5** | Migrations, ledgers and auth need careful line-by-line review and staged rollout; mistakes are costly to undo. |
| **Production operations** | #258 and finance backfills, #267 domain/DNS/Forge move | **÷1** | Done by a person in production. Agents can write the runbook and checks, not do the work. |
| **Blocked on decisions or outside input** | #276 design rules | **÷1 (no speed-up)** | Waiting on REFINERY staff or owners. Agents don't shorten that. |

- **The bottleneck moves from writing code to reviewing it and making decisions.** Capacity below is counted in *human* days (specifying, reviewing, testing, releasing).
- **Release safety, not build speed, limits build season.** Work can be built during Jan–Apr and held behind a flag, then released in a safe window.
- **The speed-ups are a hypothesis.** Measure them in Block A (time from start to merge per Effort level) and recalibrate at the Dec 15 replan.

## 3. The plan

| Block | Dates | T1 Safe to grow | T2 Onboarding | T4 Money and ordering | T3 Machine queue | T5 Platform |
|---|---|---|---|---|---|---|
| **A. Kickoff prep** | Nov 16 – Dec 15 | **Urgent + High audit fixes** #228–#237 (+#185); #231 and #233 first, since finances depend on them | #257 → #258 backfill (prod) → #255 + #256 | **Release pack sizes MVP** (#253) by ~Dec 1. **Build finances MVP** (#264), pilot behind a flag with the REFINERY + 1–2 teams by Dec 15 | #276 questions answered (2026-11-14) | Remove #216 from the Kickoff milestone |
| **B. Holiday window** | Dec 16 – kickoff | Medium audit fixes #238 #239 #245 #246 | — | **Finance backfill in prod; release finances MVP to all teams before kickoff** | — | — |
| **C. Build season** | Jan – Apr 2027 | Low audit fixes #240–#244; keep releases small | #267 domain move (January); #259; then #266 Google sign-in (rewritten for invite-only) | **Finances:** #303 REFINERY view (January), then phase 2: trend report, export, REFINERY-paid POs, season rollover. #127, #125; pack size confirmation prompt fix #366; item stock levels and restock quantities #367; change a shopping list item's vendor #381; keep merged pack labels searchable #383 | **Phase 1 MVP** #279–#284, released by ~mid-Feb; Onshape #277 #278 if time allows | Start #216 on a long-lived branch (no release) |
| **D. Off-season** | May – Jul 2027 | #247 #249 transfer refactors (with #216) | — | Season rollover tested before **Aug 1**; pack-size extras if wanted; link items to a trusted team's matching item #371, then switch shopping list items between a vendor and a trusted team #382 (also after #381) | Onshape (if not done); phase 2 #288–#291; slicing #287 (Bambu Studio). #285/#286 on hold until the REFINERY's design rules exist | **Release #216** + #263 terminology; start #275 → #269 if #216 lands by June |
| **E. Next season** | Aug 2027 → | — | — | — | Phase 3 #292 #293; phases 4–5 #294 #295 | #268 mobile/agentic: #269 → #270 → #271/#272/#273 → #274 |

**Fillers** (cheap with agents; one review slot each): #250, #262, #6, #123, #200.

### 2027 Kickoff checklist (blocks A–B, milestone due Dec 15)

_Status as of 2026-12-30: 27 of 32 issues closed, 1 with an open PR, 4 not started. Dec 17: merged #345, #338, #340, #351 and #350; closed #348 (Mady fixed HTTPS in nginx and removed `TRUSTED_PROXIES`, so #339 stays). `TIMS_REFINERY_LOCATION_ID` is 5 on production and 4 on timsdev. Dec 21: merged #354 (#258); opened #356 (#297) and #357 (#239). Dec 22: pushed Mady's requested changes to #353 and #355. Dec 23: fixed bugs found in our own review of #356, and brought #357 up to date with #353. Dec 28: merged #355 (#256) and #356 (#297); merged #353 (#231); merged #359 (4-decimal unit prices, needed before the production pack size conversion); merged #360 (mapping fix from the #356 review); merged #362 (merges pack items into their matching singles item, #253); opened #363 (#298), #364 (#299, draft) and #365 (#255). Dec 29: merged #357 (#239) and #363 (#298); fixed the slow-save problem Connor found in #363, and in #364 too; marked #364 ready for review; fixed the lost-invitation bug Connor found in #365. Dec 30: merged #364 (#299) and #365 (#255); merged #370 (follow-up to #364); opened #374 (follow-up to #363), #375 (follow-up to #365) and #376 (#300); merged #369 (choose where transfer stock is taken from), which #376 builds on. T1 · Audit rows are from epic [#251](https://github.com/BioNanomics/tims/issues/251)._

| Done | Area | Issue | Title | Priority | Effort | PR | Status |
|---|---|---|---|---|---|---|---|
| ✅ | T1 · Trust ledger | [#231](https://github.com/BioNanomics/tims/issues/231) | Cancelling an approved transfer loses stock and keeps the charge | Urgent | Medium | [#353](https://github.com/BioNanomics/tims/pull/353) | Merged Dec 28. Built as Mady described (Dec 9): only the receiver (or a global admin) can cancel once both sides approved; that creates a return transfer the sender accepts (stock back, charge reversed) or rejects (receiver keeps the items, no refund), or the receiver withdraws (the original transfer stays approved, nothing moves) |
| ✅ | T1 · Audit | [#228](https://github.com/BioNanomics/tims/issues/228) | Any user can return any loan transfer | Urgent | Low | [#325](https://github.com/BioNanomics/tims/pull/325) | Merged Dec 8 |
| ✅ | T1 · Audit | [#229](https://github.com/BioNanomics/tims/issues/229) | Inventory search ignores tenancy | Urgent | Low | [#326](https://github.com/BioNanomics/tims/pull/326) | Merged Dec 11 |
| ✅ | T1 · Audit | [#230](https://github.com/BioNanomics/tims/issues/230) | Reset/invite links can point at an attacker's host | Urgent | Low | [#339](https://github.com/BioNanomics/tims/pull/339) | Merged Dec 14. Mady fixed HTTPS detection in nginx (Dec 16) and removed `TRUSTED_PROXIES`; verification links work on production. Revert [#348](https://github.com/BioNanomics/tims/pull/348) closed |
| ✅ | T1 · Audit | [#232](https://github.com/BioNanomics/tims/issues/232) | Upgrade `laravel/framework` and `phpspreadsheet` | Urgent | Medium | [#345](https://github.com/BioNanomics/tims/pull/345) | Merged Dec 17 (production runs PHP 8.4.28) |
| ✅ | Closed before the plan | [#128](https://github.com/BioNanomics/tims/issues/128) | Trusted locations: full transaction history not loading | High | Low | [#210](https://github.com/BioNanomics/tims/pull/210) | Merged |
| ✅ | Closed before the plan | [#176](https://github.com/BioNanomics/tims/issues/176) | Adjust quantity: can't enter negative numbers on iOS | High | Low | [#254](https://github.com/BioNanomics/tims/pull/254) | Merged |
| ✅ | Closed before the plan | [#207](https://github.com/BioNanomics/tims/issues/207) | CSV export for transactions | High | Low | [#211](https://github.com/BioNanomics/tims/pull/211) | Merged |
| ✅ | T1 · Trust ledger | [#233](https://github.com/BioNanomics/tims/issues/233) | Trust credit/debit row lock is a no-op | High | Low | [#336](https://github.com/BioNanomics/tims/pull/336) | Merged Dec 11 |
| ✅ | T1 · Trust ledger | [#246](https://github.com/BioNanomics/tims/issues/246) | Duplicate trust credit/debit endpoints | Medium | Low | [#346](https://github.com/BioNanomics/tims/pull/346) | Merged Dec 15 |
| ✅ | T1 · Audit | [#235](https://github.com/BioNanomics/tims/issues/235) | SSRF through the product scraper | High | Medium | [#330](https://github.com/BioNanomics/tims/pull/330) | Merged Dec 9 |
| ✅ | T1 · Audit | [#236](https://github.com/BioNanomics/tims/issues/236) | Suspended members can still read location data | High | Medium | [#331](https://github.com/BioNanomics/tims/pull/331) | Merged Dec 9 |
| ✅ | T1 · Audit | [#237](https://github.com/BioNanomics/tims/issues/237) | Restrict spreadsheet import readers to XLSX/CSV | High | Low | [#334](https://github.com/BioNanomics/tims/pull/334) | Merged Dec 11 |
| ✅ | T1 · Audit | [#238](https://github.com/BioNanomics/tims/issues/238) | Transfer completion copies private categories and vendors | Medium | Medium | [#335](https://github.com/BioNanomics/tims/pull/335) | Merged Dec 15. #343 (cleans up items received before the fix, for #342, outside the milestone) also merged Dec 15; run `items:fix-copied-catalog-links` on production, dry run first |
| ✅ | T1 · Audit | [#332](https://github.com/BioNanomics/tims/issues/332) | Loans can be returned repeatedly | — | — | [#333](https://github.com/BioNanomics/tims/pull/333) | Merged Dec 14 (found while fixing #228; added after the plan) |
| ✅ | T1 · Audit | [#245](https://github.com/BioNanomics/tims/issues/245) | Update npm dependencies | Medium | Low | [#344](https://github.com/BioNanomics/tims/pull/344) | Merged Dec 15 |
| ✅ | T1 · Audit | [#234](https://github.com/BioNanomics/tims/issues/234) | Double-submitted approvals can apply twice | High | Medium | [#338](https://github.com/BioNanomics/tims/pull/338) | Merged Dec 17. Remaining unlocked paths in #341 |
| ✅ | T1 · Audit | [#185](https://github.com/BioNanomics/tims/issues/185) | Availability checks outside the transaction | Medium | Medium | [#338](https://github.com/BioNanomics/tims/pull/338) | Merged Dec 17 (fixed with #234) |
| ✅ | T1 · Audit | [#239](https://github.com/BioNanomics/tims/issues/239) | Remove the legacy single-approve endpoint | Medium | Medium | [#357](https://github.com/BioNanomics/tims/pull/357) | Merged Dec 29 |
| ✅ | T2 · Onboarding | [#257](https://github.com/BioNanomics/tims/issues/257) | Mandatory, locked REFINERY trust relationship | High | High | [#350](https://github.com/BioNanomics/tims/pull/350) | Merged Dec 17. `TIMS_REFINERY_LOCATION_ID` set on production and timsdev. Covers new locations only; existing ones are #258 |
| ✅ | T2 · Onboarding | [#258](https://github.com/BioNanomics/tims/issues/258) | Backfill REFINERY relationships (production job) | High | Medium | [#354](https://github.com/BioNanomics/tims/pull/354) | Merged Dec 21. Production run not confirmed yet: run `tims:backfill-refinery-trust --dry-run` on production, check the output, then run it for real |
| ✅ | T2 · Onboarding | [#255](https://github.com/BioNanomics/tims/issues/255) | Close public registration | High | Medium | [#365](https://github.com/BioNanomics/tims/pull/365) | Merged Dec 30. Tell teams: new people now need an invitation or join link. Follow-up from Mady's review: [#375](https://github.com/BioNanomics/tims/pull/375) sends join links only to people who can manage them (open, checks green, waiting on a review) |
| ✅ | T2 · Onboarding | [#256](https://github.com/BioNanomics/tims/issues/256) | Global admin invitations for founders | High | Medium | [#355](https://github.com/BioNanomics/tims/pull/355) | Merged Dec 28. The remaining "Location" wording is left for #263 |
| ✅ | T4 · Pack sizes & finances | [#253](https://github.com/BioNanomics/tims/issues/253) | Pack sizes MVP | High | High | [#340](https://github.com/BioNanomics/tims/pull/340), [#351](https://github.com/BioNanomics/tims/pull/351), [#362](https://github.com/BioNanomics/tims/pull/362) | Merged Dec 17 with #351 (moving existing items to pack sizes). #362 (merged Dec 28) lets the conversion merge a pack item into its matching singles item. On production, merge the pack items that have one (112 of the REFINERY's 128 candidates, by #362's count); converting those in place would leave duplicate items. Post the REFINERY note in the announcement only after the conversion runs on production |
| ✅ | T4 · Pack sizes & finances | [#297](https://github.com/BioNanomics/tims/issues/297) | Finances F1: seasons, accounts, categories | High | High | [#356](https://github.com/BioNanomics/tims/pull/356) | Merged Dec 28. Follow-up from Mady's review: item category mapping rows can shift; fixed in [#360](https://github.com/BioNanomics/tims/pull/360) (merged Dec 28) |
| ✅ | T4 · Pack sizes & finances | [#298](https://github.com/BioNanomics/tims/issues/298) | Finances F2: line-item season budget | High | Medium | [#363](https://github.com/BioNanomics/tims/pull/363) | Merged Dec 29. Follow-up from Connor's review: [#374](https://github.com/BioNanomics/tims/pull/374) counts the Aug 1 starting balance in "Left over" and flags lines missing a date or account (open, checks green, waiting on a review) |
| ✅ | T4 · Pack sizes & finances | [#299](https://github.com/BioNanomics/tims/issues/299) | Finances F3: manual transactions and moves | High | Medium | [#364](https://github.com/BioNanomics/tims/pull/364) | Merged Dec 30. Follow-up from Mady's review: [#370](https://github.com/BioNanomics/tims/pull/370) fixes the empty page after removing the last transaction on it (merged Dec 30) |
| ⬜ | T4 · Pack sizes & finances | [#300](https://github.com/BioNanomics/tims/issues/300) | Finances F4: automatic transactions from the trust ledger | High | High | [#376](https://github.com/BioNanomics/tims/pull/376) | PR open (Dec 30), ready for review, checks green. Waiting on Mady's or Connor's review. Its description lists the decisions to check. Records activity from its deploy on; earlier activity is #304 |
| ⬜ | T4 · Pack sizes & finances | [#301](https://github.com/BioNanomics/tims/issues/301) | Finances F5: "Paid from" account on POs | Medium | Medium | — | Not started (cut candidate 2). #299 is done, so nothing blocks it, but it's best after #300 (#376): it uses the same category rules |
| ⬜ | T4 · Pack sizes & finances | [#302](https://github.com/BioNanomics/tims/issues/302) | Finances F6: overview, balances, budget vs actual | High | Medium | — | Not started. Blocked by #300 (#376); #298 and #299 are done |
| ⬜ | T4 · Pack sizes & finances | [#307](https://github.com/BioNanomics/tims/issues/307) | Finances F9: purchases between teams | High | Medium | — | Not started (cut candidate 3). Blocked by #300 (#376) |
| ⬜ | T4 · Pack sizes & finances | [#304](https://github.com/BioNanomics/tims/issues/304) | Finances F8: backfill the current season (production job) | High | Medium | — | Not started (last, Block B). Blocked by #300 (#376), and #301 if it ships. A person runs it on production |
| ✅ | T3 / T5 · Housekeeping | [#276](https://github.com/BioNanomics/tims/issues/276) | Machine-queue questions answered (2026-11-14) | High | High | — | Done |
| ✅ | T3 / T5 · Housekeeping | [#216](https://github.com/BioNanomics/tims/issues/216) | Removed from the Kickoff milestone | High | High | — | Done |

## 4. Pre-kickoff MVPs: what it takes

### Pack sizes MVP (#253): ≈4 dev-days → ≈2.5 human days

Almost the whole issue is in. It is low-risk because every existing row gets pack size 1, which behaves exactly as today.

| Slice | In the MVP | Dev-days → human days |
|---|---|---|
| P1 | `pack_size` on `item_vendor` (default 1), editable next to vendor SKU; added to the `withPivot` lists in `Item::vendors()` / `Vendor::items()` | 0.5 → 0.25 |
| P2 | Shopping list keeps *units needed*; shows packs, units ordered and the overage ("need 30 → 2 packs = 50, +20 extra"); recalculates on vendor change and merge | 1 → 0.5 |
| P3 | `VendorCartLinkService` sends packs to Shopify/BigCommerce; pre-handoff summary in packs | 0.5 → 0.25 |
| P4 | PO lines snapshot `pack_size` and store `packs_ordered`; quantities stay in base units; unit cost stays per unit | 1 → 0.5 |
| P5 | Receive in packs plus loose units through the existing `receiveQuantity` path; un-receive by recorded base units | 1 → 0.6 |
| — | Tests from the issue's acceptance criteria, one Playwright pass of shopping list → PO → receive, review | → 0.4 |

**Left out of the MVP:** pack price (derive unit cost from it), detecting a Shopify/BigCommerce variant that contradicts the pack size, and showing on-hand stock as "57 (2 packs + 7)". All are additive and are tracked in #306 (no milestone; schedule when users ask for them).

**Order:** before the finances MVP, because finances records PO lines and should see the final PO quantity and unit-cost model.

### Finances MVP (#264): ≈16 dev-days → ≈11 human days (excluding #303, moved to January)

The goal at kickoff: every team can see what it has in each account and how it is doing against a line-item budget, and REFINERY trust activity shows up automatically. The full spreadsheet replacement (reports, export, season rollover) follows in build season.

| Slice | In the MVP | Dev-days → human days |
|---|---|---|
| F1 (#297) | Seasons (fixed: current season Aug 1, 2026 – Jul 31, 2027); REFINERY account derived from the trust balance, identified through #257's config (no funding-source flag); own accounts with opening balances as of Aug 1, 2026; default finance categories (add/rename); item-category → finance-category mapping | 3 → 1.5 |
| F2 (#298) | Budget made of individual line items (description, category, qty × unit cost, expected date, account, durable/consumable), with category and season totals. **Full granularity: the issue says this must not be simplified.** Fast add/duplicate. | 2 → 1 |
| F3 (#299) | Manual income/expense on manual accounts; moving money between the team's own accounts; recategorizing a single transaction | 1.5 → 0.75 |
| F4 (#300) | Automatic transactions from the trust ledger: transfer charges (one per line, using the per-line unit price from merged PR #261), credits/debits, $0 rows for "never"-charge transfers, and reversals when a transfer is cancelled | 3 → 2 |
| F5 (#301) | PO "paid from" account, **manual accounts only**; transaction at order time; kept in sync on edit/cancel | 1.5 → 0.75 |
| F6 (#302) | Overview page: balance per account (overdrawn REFINERY balance flagged), budget vs actual per category with durable/consumable split and amount left, recent activity | 2 → 1 |
| ~~F7 (#303)~~ | **Moved to January** (decided 2026-11-14). REFINERY view: list of connected teams with balance and budget used, each opening that team's finances read-only. Global-admin access covers it until then. | (1.5 → 0.75, not counted) |
| F8 (#304) | Backfill command for the current season's trust transactions, transfers and POs (team-to-team transfers come in as unassigned); run and checked in production by a person | 1 → 1.5 |
| F9 (#307) | Purchases between teams: one expense/income per line for buyer and seller, against the account each **chooses on every transfer**; "REFINERY funds" records nothing yet (still a manual adjustment); unchosen accounts land in a "needs an account" list | 2 → 1.2 |
| — | UX decisions, pilot with the REFINERY and 1–2 teams, fixes from the pilot | → 1 |

**Left out of the MVP (finances phase 2, #305, build season):**
- **POs paid from the REFINERY account**, which debit the trust balance. This changes how trust money moves in the middle of the season, so it gets its own careful release after the MVP has settled. Once it's live, the current season's REFINERY-paid POs are backfilled too, without charging the trust balance twice (#305).
- Monthly budgeted-vs-actual trend report.
- CSV/XLSX export of transactions.
- Drill-down from report totals to individual lines, beyond the basic per-category view.
- Season rollover (closing balances become opening balances). Needed only by Aug 1, 2027.

**Dependencies:** #231 (cancelling an approved transfer keeps the charge) and #233 (trust lock is a no-op) must ship first, or finance will record wrong numbers. #257/#258 give every team the REFINERY relationship that becomes its REFINERY account. Pack sizes should ship first (see above). PR #261 is already merged.

**Decided 2026-11-14:**
- **Teams switch mid-season.** The MVP is released to every team before kickoff, not as a pilot.
- The MVP cut above is agreed. REFINERY-paid POs wait for phase 2 and are then backfilled for the current season.
- The default category list in #264 stands.
- **No funding-source flag:** the REFINERY is the only funding source.
- **Teams re-enter every own-account transaction since Aug 1 by hand.** No spreadsheet import; the manual entry form (#299) must be fast for bulk entry.
- **REFINERY-paid POs are manual trust adjustments today.** The #305 backfill links each PO to its adjustment instead of charging again.
- **Purchases between teams involve real money**, paid from the buyer's REFINERY funds or own accounts, chosen per transfer. Paying with REFINERY funds moves the buyer's REFINERY balance down and the seller's up. Own-account purchases are in the MVP (#307); REFINERY-funded ones are automated in phase 2 (#305) and backfilled like POs.

**Still open:** none for the MVP.

## 5. Other initiative briefs

### T1 · Close the 2026-11-13 audit (#251)
- **Outcome:** no known cross-tenant reads, host-header link poisoning, double-applied approvals or stock/charge loss.
- **Size:** ≈20 dev-days by Effort fields → **≈7 human days** with agents. Urgent and High before Dec 15, Medium in the holidays, Low in January.
- **Order:** #231 and #233 first (finances depend on them). Do #230 before #267. Fold #185 into #234. Do #241 before #266.
- **Agent note:** one PR per issue with a failing test written first; good candidates for parallel agents in separate worktrees.

### T2 · Invite-only, REFINERY-only cutover (#260)
- **Outcome:** every location has the locked REFINERY relationship; signup only by invitation.
- **Size:** ≈10 dev-days → **≈5 human days**, most of it reviewing #257 and running and checking the #258 backfill.
- **Founder invitations (#256) are sent by site (global) admins** (confirmed 2026-11-14).
- **Dependencies:** #257 → #258 → #255 + #256 together → #259 (after in-flight ad-hoc transfers finish). Then #267 domain move (now January, to make room for the MVPs), then #266 SSO.

### T3 · REFINERY machine queue (#276)
- **Outcome:** teams submit jobs through TIMS; staff triage, queue, run, verify and hand off parts.
- **Size:** phase 1 ≈20 dev-days → **≈10 human days**; phase 0 Onshape ≈8 → **≈5**.
- **Change:** now ranked below finances. In build season, finances phase 2 goes first and the queue takes the remaining time. Phase 1 (upload only) still targets mid-February; Onshape moves to the off-season if build season gets tight.
- **Questions answered 2026-11-14:** units (sq in, grams, linear inches), no DXF for the router, TIMS may create Onshape versions, Bambu Studio, no checks for non-Onshape CAD, the REFINERY owns the FeatureScript library, no competition calendar, external processes in scope, no FRCBOM, all manufacturing files deleted 30 days after last manufacture. Nothing blocks phase 1 any more.
- **Still open:** the REFINERY's design rules (deferred; #285/#286 on hold) and the FeatureScript API check (#286 prototype).

### T5 · Organization restructure (#216) then mobile/agentic UI (#268)
- **Size:** #216 ≈25 dev-days → **≈17 human days**; #268 ≈20+ → **≈10–12**.
- **Plan:** start #216 on a branch in build season, release in the off-season. If it lands by June, #268 phases 1–2 start in July. #263 terminology is done inside #216.

## 6. Capacity model

**Assumptions to validate:** ~4 human roadmap days per week across the team (two part-time developers at ~65% roadmap time), ~3 per week in build season; Effort Low = 0.5, Medium = 1.5, High = 4 dev-days, divided by the speed-up in §2.

| Block | Capacity (human days) | Planned (human days) | Utilization |
|---|---|---|---|
| A. Kickoff prep (4 wks, Thanksgiving) | ~15 | ~19: Urgent+High audit 3.3, #257/#258 3.7, #255/#256 1.5, pack sizes 2.5, finances F1–F6 + F9 ~8.2 | **~128%, over by ~4 days** |
| B. Holiday window (~3 wks, reduced) | ~8 | ~8: its own work ~3.8 (Medium audit 1.3, finance backfill 1.5, release fixes ~1) plus ~4 of A's overflow | ~48% on its own; **~100% with A's overflow** |
| **A + B together** | **~23** | **~23** (19 + 3.8) | **~100%, no slack** |
| C. Build season (16 wks × 3) | ~48 | ~35: Low audit 1.3, #267 1.5, #259 0.8, #125/#127 0.9, stock levels #367 0.75, shopping list vendor change #381 0.75, merged pack labels #383 0.75, SSO 1, #303 REFINERY view 0.75, finances phase 2 ~4, queue phase 1 10, Onshape 5.3, #216 start ~3, support/regressions from the MVPs ~4 | ~73% |
| D. Off-season (13 wks × 4) | ~52 | ~41: #216 rest 14, #263 2, refactors 1.8, queue phase 2 ~5 (now three stock units), slicing #287 ~2.7, Onshape (if moved) 5.3, rollover test 1, trusted team item links #371 2, shopping list trusted team switch #382 0.75, #268 start ~5 | ~79% |

**Pre-kickoff is fully booked, and Block A overflows into the holidays by design.** Block A's work adds up to ~19 days against ~15, so about 4 days of it (most likely the end of the finances MVP) finish in the first part of Block B. A and B together fit only if the agent speed-ups hold and nobody loses time over the holidays. To make room I moved #267 domain move, #259, #125, #127 and the Low audit fixes to January.

**Dec 1 checkpoint:** estimate how much Block A work will spill into Block B. If it's more than the ~4 days planned for, cut in this order (cuts 2–4 together save ~3.25 days):
1. ~~F7 REFINERY view → January.~~ Done 2026-11-14 (#303 is in `Build Season 2027`).
2. F5 PO "paid from" (#301) → January. POs are entered as manual transactions until it lands. Saves ~0.75.
3. F9 purchases between teams (#307) → January. Teams enter those purchases as manual transactions until it lands; its backfill then brings past transfers in as unassigned. Saves ~1.2.
4. Medium audit fixes → January. Saves ~1.3.
5. Last resort only: release finances at kickoff to a few teams first and the rest in January. Teams are meant to switch mid-season, so avoid this unless #231/#233 or the backfill slip. Saves ~1.5.

Pack sizes, the Urgent/High audit fixes and the cutover are not on the cut list.

## 7. Not now

| Item | Why not now | What would move it in |
|---|---|---|
| **#216 in the 2027 Kickoff milestone** | #260 says #216 starts after the cutover; it can't land by Dec 15. | Remove it from the milestone now. |
| REFINERY-paid POs, trend report, export, rollover (finances phase 2) | Not needed for the kickoff goal; REFINERY-paid POs change trust money mid-season. | Finances MVP stable in January. |
| Pack price, variant-mismatch warning, on-hand pack display | Additive polish on #253. | User feedback after the MVP. |
| Releasing #216 during build season | Rewriting authorization while teams depend on TIMS is too risky, however fast it's built. | — (build then, release in May.) |
| CAD design-rule checks (#285, #286) | The REFINERY's design rules aren't written yet (decided 2026-11-14 to wait). | The REFINERY provides rules, thresholds and its tool list. |
| Queue phases 3–5 (#292–#295) | Come after the queue proves useful. | Queue MVP in steady use by most teams. |
| #263 terminology on its own | Renaming twice wastes review time; its pairing-code wording is stale after #259. | Done inside #216. |
| #222 shopping list ↔ transfers | Overlaps #263 and #268's rebuilt workflows. | Plan it into #271's workflow rebuilds. |
| #124 reporting module | Overlaps #264 finance reports and #294 analytics. | A reporting need neither of those covers. |
| #9 item images | Items already have one photo (`photo_path`); main gap is #244 (photos are public). | #244 fixed; then re-scope #9. |
| #21 #27 #248 refactors | Superseded by #216, #270 and #269. | Close as superseded when those phases start. |

## 8. Risks and assumptions

1. **Pre-kickoff has no slack.** With #303 moved to January, two MVPs plus the audit and cutover use ~100% of blocks A and B together; Block A alone is ~128% and spills ~4 days into the holidays. Use the Dec 1 checkpoint and the cut list in §6 rather than working through the holidays.
2. **Finances depend on a correct trust ledger.** If #231 or #233 slip, the finances MVP slips with them; don't release automatic transactions on a ledger with known bugs.
3. **Switching mid-season puts work on teams.** They re-enter every own-account transaction since Aug 1 by hand and assign accounts to past purchases between teams. If #299's entry form is slow, teams won't finish and budget vs actual stays wrong; test it with real volumes before kickoff.
4. **Two production data jobs in four weeks** (#258 and the finance backfill), run by a person, with time set aside to check the results.
5. **Review is the bottleneck.** Agents can produce more code than two part-time people can review well. One issue per PR, green CI, and a human reads every diff that touches stock, POs or trust money. If more than ~2 PRs per person per day are waiting, stop starting agent work and review.
6. **Agents miss domain invariants.** The on-hand = sum-of-storage-location-quantities rule, dual approval, PO un-receive by recorded units, and SQLite/MariaDB-compatible SQL. Keep them in `CLAUDE.md` and tested.
7. **#266 Google sign-in was rewritten** (2026-11-14) to fit invite-only: existing users link by verified email; new users need a valid token, and invitations must match the Google email. Keep it behind #255, #241 and #267.
8. **Epic sizes are understated.** #216 and #264 are marked "High" but are multi-week. Re-size them, or split #264 into the MVP slices above.
9. **The speed-ups are a guess.** If Block A shows they're closer to ÷1.5, apply the §6 cut list early; a staged release (cut 5) is the last resort.

## 9. Conflicts between issues, and how they were reconciled (2026-11-14)

Each was recorded on the issues themselves (body edits or comments).

| Conflict | Resolution |
|---|---|
| Finance entries counted twice: #300 records every REFINERY trust row, while #290, #305 and #307 also record the same money | #300 builds one recorder per trust ledger row; the others add source types to it |
| #185 cites the legacy `approve()` as the right pattern; #239 deletes it | #234 (with #185) moves the pattern into the dual-approval methods first, then #239 deletes it; #185 drops its pairing-code row |
| #263 rewrites `Welcome.vue`; #255 deletes it | Removed from #263 |
| #256 reveals that an email is registered; #240 forbids that | Accepted exception for global admins, noted on both |
| New screens ship before the Location → Team rename | #253, #256 and #297–#307 use "team" in their copy |
| Loan lines would show as $0 expenses | #300 skips them (decided 2026-11-14) |
| Finance and manufacturing tables keyed on locations; #216 moves to organizations | Added to #216's migration; rollover tested after it |
| #289 team-supplied material would charge the REFINERY | Sent as loan lines |
| #307 per-transfer account choice vs batch approval (#125) and the shopping-list rework (#222) | One account per batch; #222 reuses the PO "paid from" control |
| #244 and #279 both build private storage | Built once, shared |
| #200 image URLs go through the scraper #235 fixes | Fixed scraper only; images served through TIMS |
| #230 and #267 touch the same host/proxy settings | Env-configured trusted hosts; #267 also covers SPF/DKIM for the new domain |
| #263 and #267 still mention pairing codes / join QR links | Removed; #259 deletes those flows |
| #291 certifications as roles vs #216's new role model | Stored as module data |
| #124 overlaps #305 and #294 | Kept open for what neither covers (demand analysis, PDF, saved templates) |
| Milestone housekeeping | #260 moved to `Build Season 2027`; #6 clarified (location name) with Priority set; #266 labelled and rewritten; #253 raised to High; #267 fields set; #251 checklist shows milestones; #276–#295 link the merged design doc |

## 10. Update cadence

- **Dec 1 checkpoint:** is Block A on track? If not, apply the §6 cut list.
- **Monthly:** check progress against the block, move issues between blocks, update this file.
- **At each block boundary** (Dec 15, kickoff, end of April, Aug 1): replan the next block formally, including the measured agent speed-up.
- Keep GitHub milestones in step with the blocks (set up 2026-11-14):
  - `2027 Kickoff` (due Dec 15) = blocks A–B: audit fixes #185 #228–#239 #245 #246, cutover #255–#258, pack sizes #253, finances MVP #297–#302, #304 and #307.
  - `Build Season 2027` (due Apr 30) = block C: #240–#244, #260 (epic), #267, #259, #266, #303, #305, #125, #127, #366, #367, #381, #383, queue phase 1 #279–#284.
  - `Off-season 2027` (due Jul 31) = block D: #216, #263, #247, #249, Onshape #277 #278 (pull into C if there's time), slicing #287, phase 2 #288–#291, #371, #382. #285 and #286 have no milestone (on hold for the design rules).
  - No milestone: epics #251, #264, #268, #276, block E (#268 phases, queue phases 3–5), fillers, #306 and the "Not now" list.
