# OpenCredits architecture (LLM / contributor reference)

Source of truth: `addon-src/OpenCredits/Credits/`. It is bind-mounted into the
dev forum container at `src/addons/OpenCredits/Credits/` (see `docker-compose.yml`).
The licensed XenForo runtime unpacks under `src/`, with the XF tree at
`src/src/XF/`; it is gitignored and never committed.

## File map

| Path | Role |
|---|---|
| `addon.json` | Add-on meta. Current: 1.0.1 / 1000170. Requires XF 2.3.0+, PHP 8.2+ |
| `Setup.php` | Install/upgrade/uninstall steps. Owns schema + seed data |
| `Listener.php` | All code-event listener callbacks (no business logic); maps entity events into `EarningContext` raw facts and delegates daily login, never deciding award eligibility |
| `Service/Transact.php` | Façade for every money path (earn, transfer, redeem, charge, prune, rebuild); supplies the `Earning`, `EarnAlert`, `LedgerWrite`, `InflationMint`, `DemurrageRunner`, `BackfillRunner` and `HistoryPrune` modules and keeps the public API integrators call |
| `Service/Earning.php` | **The one award decision chain**: takes an `EarningContext` with raw event facts (visibility, first-post, insert/update transition, counted/self reaction) and owns event eligibility, forum/group scope, daily caps, dedupe keys, inflation/faucet clamp requests and deciding whether a flagged award alerts (delegating the payload and send to `EarnAlert`). Account standing is enforced by the shared award write on the same locked user row as the ledger movement. Also owns daily-login eligibility (standing and registration-day suppression from the locked user row), the lock/recheck, the award, and the faucet-bound claim marker. `Transact::awardByTrigger()`, `Transact::award()` and `Transact::awardDailyLoginIfNeeded()` delegate here |
| `Service/EarningContext.php` | Immutable award context: trigger, member, content, node, group ids, dedupe key, and raw event facts (`isVisible`, `isFirstPost`, `isInsert`, `wasVisible`, `isCounted`, `isSelfReaction`) defaulting to a visible, counted, non-self insert that is not a first post |
| `Service/EarnAlert.php` | **The one earn-alert owner**: builds the `oc_earn` `xf_user_alert` payload (`amount`, `currency_id`, `currency_title`, `prefix`, `suffix`, `decimals`, `reason`) from explicit amount and currency facts, rounds to the currency decimals, defaults the reason from the trigger label, applies the global `ocSendEarnAlerts` option, and sends via `XF:UserAlert::alertFromUser` without ever throwing. Award alerts (when the event's `send_alert` flag is set) and transfer alerts both go through it; transfers pass explicit facts instead of fabricating an event row |
| `Service/LedgerWrite.php` | **The one runtime author of balance changes and ledger rows.** `commit(movement)` owns user-row lock order, currency precision, the overdraw policy, `xf_oc_balance`, the `oc_credits` mirror, and the `xf_oc_transaction` row shape; `rebuildBalances()` recomputes cached balances and the mirror for rebuilds, `recopyPrimaryMirror()` copies the stored balances of a newly switched primary into the mirror, and `purgeBalance()` drops a deleted member's row. Callers own the transaction and the post-commit event, and every write drops the request cache. Only one-time `Setup` migrations write balances outside it |
| `Service/InflationMint.php` | **The shared member-mint seam in front of `LedgerWrite`**: owns inflation settings and applicability, the locked balance and daily-faucet allowance reads, the clamp verdict, the `LedgerWrite::commit()` call, and the faucet row recorded inside the caller's transaction only after a successful commit. Redeem uses its all-or-nothing mode; member-facing adjustments use its partial-credit mode and track the faucet ledger whenever inflation is enabled (trusted adjustments bypass inflation). Callers own the transaction, user/code locks and post-commit event |
| `Service/RequestCache.php` | **The one request-scoped memo**: balance rows, active event rows, the primary currency id, the charge price/unlock-stats state and the per-request `ContentCharge` instance. Writes call `invalidate()`; tests call `reset()` |
| `Service/Ledger.php` | Ledger vocabulary: the one trigger-label map (`label()`, award-only `eventTriggers()`), trigger constants, and stored markers (`NOTE_BACKFILL`, `NOTE_REACTION_PREFIX`) shared by history, alerts, and the prune guard |
| `Service/AccountStanding.php` | **The one account-standing rule**: four verdicts (earn, receive, send, unlock) over one state table, pure so every money path reads the same decision |
| `Service/WalletView.php` | **The one wallet view**: viewable currencies, selection order (requested → primary → lowest id), the viewer's balance, show flags, the send verdict, pager/switch/form URLs, amount step, and wallet-vs-member-tab mode. The controller, `XF/Entity/User` getters, the widget and both wallet templates read it |
| `Service/WalletHistory.php` | **The one wallet history page**: `page(user, currencyId, page, perPage) → entries / total / page` — count and paged query, page clamped into range, display rows per trigger kind with counterparties and content links resolved in bulk and visibility checked against the current visitor. Reads only |
| `Service/DemurrageRunner.php` | Demurrage pass lifecycle behind `run(batchSize, force, budget) → busy / done / resume`; owns the burn math (`burn()`) and the "pass can run" verdict, so preview and the pass share one formula; burns and orphan purges go through the `LedgerWrite` module supplied by `Transact` |
| `Service/BackfillRunner.php` | Historical-backfill lifecycle behind `preview()`, `start(eventIds, scope, force) → ok / no_events / no_eligible_events / inactive_currencies` (resets markers) and `step(state, maxRunTime, batchSize, onBatch) → done or resume`; owns the candidate query, the content cutoff (only content created before the run, or the half-finished marker it resumes, started), the `AwardScope` tally, the batch loop and the resume/completion marker, so preview and the run share one query; ledger rows go through the `LedgerWrite` module supplied by `Transact` |
| `Service/HistoryPrune.php` | **The one history-prune module**: `preview()`, `start(days)` (fixes the cutoff) and `step(state, maxRunTime, batchSize, onBatch) → done or resume` over one `deletable()` predicate and one current-day cutoff; batches per-member snapshots; `Transact::pruneHistory()` (one batch) and the admin Tools preview/run both go through it |
| `Service/ContentCharge.php` | `[charge]` premium-content module: the one access verdict (built on `ChargeAccess`), the **charge quote** and `unlock()` that render and the unlock POST act on, parser-based post price (highest valid block), idempotent per-(content, member, currency) purchase (charge row plus one two-leg `LedgerWrite` movement), paid/unlock-count/unlock-stats reads, orphan unlock-row purge, and the per-request prior-purchase memo |
| `Service/ChargeAccess.php` | **The one charge-access verdict table**: `denied` → `author` → `staff` → `bypass` → `paid` → `locked`, pure so render and unlock share one answer |
| `Service/ChargeRedactor.php` | **The one way charged text is removed** from a message, on XenForo's parser tree |
| `XF/Str/Formatter.php`, `XF/Entity/Post.php`, `XF/Search/Data/Post.php`, `XF/Search/Data/Thread.php` | Class extensions that apply `ChargeRedactor` to snippets and quotes, the API `message`, and the search index |
| `Entity/Currency.php` | **The one owner of the currency lifecycle rules**: the precision guard, exactly one primary which is active and visible, the deletion checks and the primary-switch follow-up, so every entity save and delete obeys them |
| `Entity/CreditEvent.php`, `Entity/Transaction.php` | Entity structures |
| `BbCode/Charge.php` | `[charge=X]` renderer: formats the charge quote as body, locked box or author stats |
| `XF/BbCode/Renderer/Html.php` | Class extension that resets per-message `[charge]` state as each render starts (XenForo reuses renderers) |
| `Pub/Controller/Credits.php` | `/credits` wallet, `/credits/member` profile tab, redeem/transfer save; legacy transfer/redeem GETs redirect. Maps `WalletView` values and a `WalletHistory` page into view params |
| `Widget/TopHolders.php` | "Top credit holders" leaderboard widget (top N by balance, one currency, `ocView`-gated); keeps only its guest gate — currency visibility/selection comes from `WalletView`. Lists strict `valid` accounts only — a display choice, not account standing |
| `Cli/Command/Rebuild.php` | `oc-credits:rebuild` CLI (calls the service) |
| `Cli/Command/Demurrage.php` | `oc-credits:demurrage` CLI (`--preview` or run now; calls the runner) |
| `Job/ToolRun.php`, `Job/Backfill.php`, `Job/Prune.php`, `Job/Rebuild.php` | Manual unique jobs behind the three resumable Tools runs: thin callers of a module's time-limited step that save the finished run's counts in the simple cache (`OpenCredits/Credits`, keyed by the job's `KEY`) |
| `Cron/DailyLogin.php` | Stub (daily_login is awarded via `visitor_setup`, not cron) |
| `Cron/Demurrage.php` | Demurrage cron (every 15 min); 10s budget per tick through `Service/DemurrageRunner`, resumable |
| `_output/` | Dev-output JSON/HTML/TXT synced into XF on install/upgrade |

## Database

* `xf_oc_currency(currency_id, title, prefix, suffix, decimals, allow_negative, active, is_primary, visible)`
  Seed: `(1, 'Credits', '$', '', 2, 1, 1, 1, 1)`. Exactly one primary (profile
  main stat + `xf_user.oc_credits` mirror); `visible` currencies list in
  postbit/menu; the profile tab lists all active ones.
* `xf_oc_balance(user_id, currency_id, balance)` — cached per-currency balances
  maintained by `LedgerWrite` on every write; missing row means 0. Keyed
  `(currency_id, balance)` (`currency_balance`) so the leaderboard widget is a
  range scan, not a filesort.
* `xf_oc_event(event_id, currency_id, trigger, amount, forum_ids, usergroup_ids, max_per_day, active)`
  Seeded triggers: `thread 5.00`, `post 1.00`, `reaction_received 2.00`,
  `register 10.00`, `daily_login 5.00`.
* `xf_oc_transaction(transaction_id, user_id, currency_id, amount, trigger, content_type, content_id, event_id, note, log_date)`
  Append-only ledger. `event_id` links historical-backfill rows to their event
  (0 for normal rows); `log_date` and `event_id` are indexed for prune/backfill.
  **Both `amount` columns are SIGNED** (`->unsigned(false)`); XF defaults
  numerics to unsigned, which rejects debit rows — see GOTCHAS.
* `xf_user.oc_credits DECIMAL(10,2)` — denormalized balance, rebuilt from ledger.
* `xf_oc_charge(charge_id, content_type, content_id, user_id, author_user_id,
  currency_id, amount, charge_date)` — premium-content purchases. Unique per
  `(content_type, content_id, user_id, currency_id)`, so a member never pays
  twice for the same content, even if its price changes; `amount` is what that
  member paid. Rows are removed when the post or the payer/author is
  hard-deleted; ledger rows stay as financial history.
* `xf_oc_code(code_id, code, currency_id, amount, max_uses, uses, expiry_date,
  active)` — redeem codes. Codes are normalized on lookup; `uses`/`max_uses`
  enforce caps; `expiry_date` is a Unix timestamp (0 = never).
* `xf_oc_backfill(backfill_id, event_id, user_id, last_user_id, started_date,
  completed_date)` — resumable backfill state, one row per (event, scope).
  `user_id` is 0 for a site-wide run or the member id for a per-member run;
  `last_user_id` is the last committed user-id boundary; `completed_date = 0`
  while running.
* `xf_oc_inflation(currency_id, last_run, cursor_user_id, pass_started,
  pass_token, pass_rate, pass_decimals)` — resumable demurrage state for the
  primary currency. `last_run` is the last completed pass; `cursor_user_id`
  resumes an in-flight pass; `pass_token` (0 = idle) claims a pass for exactly
  one runner and `pass_rate`/`pass_decimals` snapshot the configuration for
  the whole pass. Each burn and cursor advance commits in one transaction
  guarded by the token; a concurrent runner that loses the race gets `busy`
  instead of double-burning, and an hour-stale unprogressed claim is reclaimed
  rather than blocking forever.
* `xf_oc_faucet(user_id, currency_id, day_start, amount)` — daily mint ledger:
  what member mints actually credited today. Updated in the same transaction
  as the award, so duplicating/disabling/deleting an event mid-day cannot move
  the allowance and custom integrator triggers count the same as built-in ones.
* `xf_oc_daily_claim(user_id, day_start)` — daily-visit claim markers written
  by `Service/Earning` when the faucet clamps the daily award to zero, so the
  per-request visitor path short-circuits instead of retrying a write
  transaction. Cap-bound clamps leave no marker: freed cap headroom retries
  later the same day.

## Trigger matrix (listener → service call)

| Code event (hint) | Listener method | Trigger awarded to |
|---|---|---|
| `entity_post_save` (`XF\Entity\Thread`) | `threadEntityPostSave` | maps state/insert/transition/node facts; `Earning` awards visible inserts and visible transitions |
| `entity_post_save` (`XF\Entity\Post`) | `postEntityPostSave` | maps state/insert/transition/position/node facts; `Earning` awards visible inserts and transitions, skips position 0 |
| `entity_post_save` (`XF\Entity\ReactionContent`) | `reactionContentEntityPostSave` | maps insert/counted/self/reactor/node facts; `Earning` awards counted non-self inserts once per reactor |
| `entity_post_save` (`XF\Entity\User`) | `userEntityPostSave` | maps the insert fact; `Earning` awards new users and enforces standing on the locked row |
| `visitor_setup` (no hint) | `visitorSetup` | logged-in member only; delegates to `Earning` via `awardDailyLoginIfNeeded` (standing/register-day decided under the user lock, once/day) |
| `entity_structure` (`XF\Entity\User`) | `userEntityStructure` | exposes `oc_credits` on the User entity |
| `criteria_user` (no hint) | `userCriteria` | rules `oc_credits_more` (>=) / `oc_credits_fewer` (<) |
| `entity_post_delete` (`XF\Entity\Post`) | `postEntityPostDelete` | removes unlock rows for the deleted post |
| `user_delete_clean_init` (no hint) | `userDeleteCleanInit` | removes unlock rows where the member was payer/author |

All earning paths funnel into `Service/Earning` through
`Transact::award(EarningContext $context)`; `Transact::awardByTrigger()` keeps
its documented signature as a thin delegate that builds a context with the
default raw facts (visible, counted, non-self insert, not a first post). The
listener maps each entity event into those raw facts only; `Earning` makes
the eligibility call. `Earning` awards EVERY active event for the trigger (so
overlapping per-currency events stack), owning insert/visibility-transition
and reaction fact eligibility, first-post and forum/group scope, daily caps,
dedupe keys, the inflation/faucet clamp request and whether a flagged award
alerts (through `Service/EarnAlert`, the one owner of alert payloads and
delivery), then writes through the shared award transaction. Transfers send
their alert through the same `EarnAlert` owner with explicit amount, currency,
sender and reason facts. Account standing is checked on the same locked
`xf_user` row as that movement; privileged `adjust()` remains ungated.
Amounts are quantized to each currency's decimals before any check; dust that
rounds to zero is refused. Reaction events map a per-reactor dedupe key into
the context, which `Earning` enforces, so un-react/re-react cycles pay once per
reactor per content. Threads/replies
created under moderation award on the visible transition. Events may carry
forum/usergroup restrictions (`xf_oc_event.forum_ids`, `usergroup_ids`);
forum scoping applies to thread/post content, group scoping to all earn paths.
Each event row's scope is decoded once by `AwardScope::scopeFor()` for both the
live award and backfill.
Transfers floor at zero and never overdraw; `adjust()` obeys the currency's
`allow_negative` policy (below). Daily login follows the same module:
`Earning::awardDailyLoginIfNeeded()` checks standing and registration day
from the locked `xf_user` row (registration day skips the daily bonus), fast-
paths today's ledger/claim marker, rechecks inside the lock, awards, and
writes the faucet-bound claim marker. The visitor listener only verifies a
logged-in member exists, resets the request cache, and delegates.

Rebuilds use `Transact::rebuildAllBalances()` (ledger → `xf_oc_balance` rows +
primary mirror in `xf_user.oc_credits`).
`Transact::getBalance()` reads the cached row (missing = 0). Every committed
change fires the `oc_credits_adjust` code event with
`($userId, $currencyId, $amount, $trigger, $contentId)` for cross-addon hooks.

## Enforced rules and known limits

* `ocView` gates history, member pane, profile displays, and postbit; `visible`
  currencies only. Revoking hides the addon completely.
* Account standing (`Service/AccountStanding`, ADR 0002) decides who may act:
  banned, rejected and disabled accounts earn nothing; unconfirmed and
  awaiting-approval accounts earn and receive but cannot send or unlock;
  `email_bounce` counts as an active account, so it may do all four. The
  services (`Service/Earning`'s award write and daily-login path,
  `Transact::transfer()`, `Transact::redeem()`, `ContentCharge::purchase()`)
  enforce the verdict on the row they lock, and the controllers refuse early
  for the message. The public privileged `Transact::adjust()` remains ungated
  by standing. The top-holders widget keeps its strict `valid` filter as a
  display choice, not standing.
* Transfers always floor at zero; `adjust()` enforces each currency's
  `allow_negative` and refuses unknown users/currencies and inactive
  currencies. Positive deltas are always allowed so a legacy negative balance
  can recover; negative deltas still floor. Transfer with an unresolvable
  `currency_id` errors instead of falling back; the transfer form/save needs
  `ocView` + `ocTransfer` and offers the form only when the sender may send.
* Awards skip inactive currencies; registration and the daily visit follow
  account standing, so an unapproved account's bonus is waiting when it
  activates.
* Daily boundaries default to UTC midnights (`Transact::dayStart()`),
  ignoring forum/user time zones — consistent for all members and ungameable
  by traveling; configurable to board time or a fixed offset via options.
  Registration day skips the daily bonus on the same boundary.
* No clawback on content delete (by design; ledger history stays), but unlock
  rows are removed when a post or member is hard-deleted. Backfill runs
  per-event, scopes the event's `forum_ids`/`usergroup_ids`, skips first posts
  for post events, quantizes to currency decimals, and skips inactive
  currencies. Completion is keyed on `event_id`; each site-wide batch commits
  its rows and resume marker atomically, so a timeout resumes without
  double-paying. The admin action, preview, and state rows all belong to
  `Service/BackfillRunner`; the controller only parses the form and maps its
  verdict and queues the job. Site-wide runs also exclude already per-member-backfilled
  users; `max_per_day` counts per (event, currency) excluding backfill rows and
  is best-effort under concurrency; no per-day guard races the daily award
  thanks to the user-row lock.
* Inflation control is primary-currency only and off by default. A balance cap
  and a daily faucet **amount** clamp member mints (earnings through
  `Earning`/`award()`, redemptions) to the headroom / remaining allowance; the
  headroom is floored to the currency's smallest unit so legacy sub-unit
  balances cannot round their way over the cap. The faucet is tracked in
  `xf_oc_faucet`, never derived from event rows. Member mints go through the
  shared `InflationMint` module (requested by `Service/Earning` for awards) and
  `LedgerWrite`. Redeems are all-or-nothing:
  a capped code stays unused and returns `capped`; their faucet row commits
  only with a successful mint and only when the faucet is on. Member-facing
  `adjust()` callers pass `$respectInflation = true` and take partial credit
  from the clamp, reporting the actual credited amount; adjustments track the
  faucet row whenever inflation is enabled even if the faucet is currently off,
  so switching it on mid-day still sees the morning's earnings. Transfers and
  charges are supply-neutral and never clamped. The public `adjust()` is
  privileged and bypasses inflation by default. A daily award clamped to zero
  by an exhausted faucet writes a marker in `xf_oc_daily_claim`, so the
  per-request visitor path short-circuits; cap-bound clamps leave no marker
  since headroom can free later the same day. The daily-login eligibility,
  lock/recheck, award and claim-marker decision all live in `Service/Earning`.
  Demurrage burns `rate%` of positive primary balances once per `days`,
  rounds to the currency, floors at zero, skips (and purges the cached rows
  of) deleted members, and runs from a resumable pass owned by
  `Service/DemurrageRunner`: the `ocDemurrage` cron ticks every 15 minutes
  with a 10s budget while a pass is in flight, Tools offers preview
  (excluding already-processed members) + a time-bounded run-now with resume
  state, and the CLI runs full. All three pass a budget and branch on the
  runner's `busy` / `done` / `resume` verdict; none reads or writes pass
  tokens or cursors. Overlapping runners get `busy`, never a second pass.
  Switching primary seeds `last_run` so the new
  currency does not burn immediately. The legacy `xf_user.oc_credits` mirror
  follows the same deltas. These are economy controls, not a security
  boundary.

## Frontend

* Route prefix `credits` → `Pub\Controller\Credits`: `actionIndex` (the wallet:
  balance, compact redeem/transfer, history paged 10 with 10/20/50 footer links), `actionMember` (the
  per-member profile tab), `actionTransferSave` / `actionRedeemSave` (POST,
  CSRF via `xf:form`). The legacy `actionTransfer` / `actionRedeem` GETs
  redirect to the wallet. The route's context is `ocCredits`, which marks the
  Credits nav tab active.
* Templates: `credits_index` (wallet) and `credits_member` (per-member tab).
  The wallet owns the redeem/transfer actions and the full history; the
  per-member tab shows the member's balances, a "Send credits" form for other
  members, and an "Open wallet" link for self. On single-currency forums the
  self tab renders the wallet template directly; other members keep the
  per-member card. `Service/WalletView` decides currency visibility/selection,
  the balance, the show flags, the amount step, wallet-vs-member-tab mode and
  every pager/switch/form URL, so templates branch only on those values, never
  on which surface embedded them. When the wallet is embedded, the view builds
  member-route URLs and `oc_in_tab`/`oc_return_user_id` hidden fields;
  `oc_credits_tab.js` reloads those links inside the pane.
* Template mods: `oc_credits_postbit` (`message_macros`, after reaction score),
  `oc_credits_account_menu` (`account_visitor_menu`, visitor stats),
  `oc_credits_criteria` (`helper_criteria`, admin trophy/promotion form).
* Permissions (namespace `general`, own interface tab `ocCredits`):
  `ocView` (history, member pane, transfer), `ocTransfer` (transfer form +
  save; both permissions are required). Default deny;
  install/upgrade auto-allows both for the group titled `Registered`.
* Display options (`ocCredits` option group): `ocShowPostbit`, `ocShowMenu`,
  `ocShowProfileStats`, `ocShowProfileTab`, `ocShowWalletRedeem`,
  `ocShowTransfer` (all default on), plus `ocProfileTabMode`
  (`auto`/`wallet`/`member`; `auto` loads the wallet on single-currency
  forums). When the profile tab is off, the profile stat links to the wallet;
  the transfer/redeem toggles hide their wallet blocks (transfer also hides the
  per-member send form).
* Inflation options (`ocCredits` group): `ocInflationEnabled` (off),
  `ocInflationBalanceCap`, `ocInflationFaucetDaily`,
  `ocInflationDemurrageRate` (0 disables each lever), and
  `ocInflationDemurrageDays` (default 7). Primary currency only. The faucet
  counts every member mint in `xf_oc_faucet` (all sources share the one
  allowance); stale faucet/claim rows are pruned on every inflation tick.
* Earnings require a participable account: banned, rejected, and disabled
  members earn nothing from any trigger (checked on the locked member row in
  the shared award write, mirroring the register path).
* Tools (`oc-tools` admin route): rebuild, historical backfill (lump sums per
  member per post/thread event, scoped by the event's forum/group restrictions,
  completion keyed on `event_id`) and prune (batched snapshots, current day
  protected) run as resumable manual jobs on XenForo's progress page; each
  allows one unfinished run, and a second attempt offers resume or cancel
  (cancelling keeps committed batches). Also
  adjust (grant/remove a member's credits), and demurrage (preview + run-now
  with a 25s budget and resume/busy states; the `ocDemurrage` cron ticks every
  15 minutes with a 10s budget and applies the configured rate once per
  period).
* Widget `oc_top_holders` (`Widget`/`TopHolders.php`): top N members by balance
  in one currency (primary by default, or any visible active currency),
  `ocView`-gated, excludes banned/disabled and zero balances. Guests are hidden
  unless the widget's `show_guests` option is enabled (or `ocView` is granted
  to the guest group). One aggregate `xf_oc_balance ⋈ xf_user` query + one user
  fetch. Templates: `oc_widget_top_holders` (public) and
  `widget_def_options_oc_top_holders` (admin options: count, currency, guests).
* `[charge=X]…[/charge]` (`BbCode/Charge.php`) shows a locked box in place of
  the post content until the reader pays X of the primary currency. Render and
  the unlock POST act on one **charge quote**,
  `ContentCharge::quote($post, $visitor, $blockOption)`: the access verdict,
  the currency, price, balance and the author's unlock count and earnings as plain values, and, for a
  locked member, why they cannot buy. Outside forum posts it answers only
  `bypass` (guests and `ocView`) or `denied`. The verdict comes from the pure
  `ChargeAccess` table in this priority: `denied` (non-exempt member without
  `ocView`), `author`, `staff`/admin/moderator, `ocChargeFree` bypass, `paid`
  (a charge row exists for the member, any currency), then `locked`. Author
  beats staff so the stats line renders once; guests stay locked even if the
  guest group is granted the bypass. The cannot-buy reasons, in priority:
  no active currency, no saved price, guest, account standing, author cannot
  receive, funds. Standing, receivability and balance are advisory reads;
  `purchase()` re-checks under lock.
  This is a **credits-gated display, not content protection**: the body
  remains in the post message. Convention: anything that shows a message
  outside the gated renderer removes charged text with `ChargeRedactor`, and
  the email renderer always shows a notice because mail is rendered under the
  sender, not the recipient.
* The price is the **highest** valid `[charge]` block in the saved message,
  since one purchase unlocks the post; blocks inside a post quote (a
  `[quote]` naming a `post:`) do not count. A message with no valid saved price shows the block's own price with
  no Unlock button. The unlock form posts to `/credits/unlock`, which checks
  `canView()` and calls `ContentCharge::unlock()`: it acts on a fresh quote,
  refuses a submitted `price` that no longer matches (no `price`, as from an
  older customised template, skips the check), and runs the flood check only
  before calling `purchase()`. One purchase per (post, member) unlocks every
  block. The author sees one "Members unlocked: N · total earned" line per
  post, counting every unlock in the currency being charged, at any price,
  and summing what the buyers paid. `Transact::contentCharge()` returns one module per request from the
  request cache; it memoises each member's prior-purchase answer per content,
  and a committed purchase invalidates the cache so an integrator purchase is
  visible to the next render.
* The `charge` button is added once to the editor toolbar (`moreText` group,
  all viewports) by `Setup::syncEditorButton()` on install/upgrade; existing
  placements are left alone, and admins can move or remove it via the BB code
  button manager.

## Conventions for new work

* Currency rules live on `Entity/Currency`: save and delete currencies through
  the entity and do not repeat its checks in a caller. Outside the
  entity, only `Setup` writes `xf_oc_currency` directly. A primary switch changes no balances, so it does
  not rebuild and does not repair drift; the Tools rebuild does that.
* Never write balances, the primary-currency mirror or insert ledger rows
  outside `Service/LedgerWrite.php` (callers reach it through
  `Transact::ledgerWrite()`); only one-time `Setup` migrations are exempt.
  `Transact::adjust()`, `Transact::transfer()`, `Transact::redeem()`,
  `ContentCharge`, `DemurrageRunner`, `BackfillRunner` and the balance rebuild
  all write through the module, and member mints go through the shared
  `InflationMint` seam on top of it. `scripts/check-balance-writes.sh` enforces
  the boundary with only `LedgerWrite` and `Setup` allowlisted.
* Test stubs derive canned service results from the owner's factory (a stub
  subclass may call the protected `result()`), never hand-copy the keys, so a
  new result field flows through one definition.
* Domain logic that is not an XF service is a plain class under `Service/`
  (`Earning`, `EarningContext`, `EarnAlert`, `AwardScope`, `AccountStanding`,
  `InflationClamp`, `InflationMint`, `LedgerWrite`, `DemurrageRunner`,
  `BackfillRunner`, `HistoryPrune`, `ContentCharge`, `ChargeAccess`, `WalletView`, `WalletHistory`),
  constructed directly or through a `Transact` factory. You do not need
  `\XF::app()->service()` for it.
* Award decisions go through `Service/Earning` via `EarningContext` with raw
  event facts (visibility, first-post, insert/transition, counted/self
  reaction); `Listener` maps events into facts only and never branches on
  eligibility or calls `AccountStanding` for awards. Daily-login eligibility
  (standing and registration-day suppression from the locked row), the
  lock/recheck, the award and the faucet-bound claim marker also live in
  `Earning`; `Listener::visitorSetup()` only checks a logged-in member and
  delegates through `Transact::awardDailyLoginIfNeeded()`. No caller passes
  hardcoded scope booleans. `AwardScope` and `InflationClamp` stay internal
  seams shared with backfill and redemption; `AwardScope::eligible()` decides
  scope, visibility and first-post only, with account standing applied by
  callers (the shared award write live, `countEligible()` for backfill). Award
  standing is enforced on the locked user row by the shared award write;
  privileged `Transact::adjust()` keeps its ungated default.
* Earn-alert payload construction and sending live only in `Service/EarnAlert`;
  both `Earning` (flagged awards) and `Transact::transfer()` pass explicit
  amount, currency metadata, trigger/reason and sender facts. No caller builds
  an event-row shape for alerts, and the global `ocSendEarnAlerts` gate plus
  the never-throw boundary live there.
* Presentation decisions for the wallet live in `Service/WalletView`, not in
  the controller, entity getters, widget or templates. Add a view rule there so
  the wallet, profile pane and leaderboard cannot drift.
* Per-request caches live in one object, `Service/RequestCache`, reached two
  ways: the instance injected into a class that owns writes (e.g. `LedgerWrite`)
  and `RequestCache::instance()` via `Transact::requestCache()` for read paths.
  It holds balance rows, event rows, the primary currency id, the charge
  price/unlock-stats state and the one `ContentCharge` instance. Production
  writes call `invalidate()` from `LedgerWrite::commit()`/`purgeBalance()`/
  `rebuildBalances()`, the `Transact` adjust/redeem/rebuild post-commit paths,
  `HistoryPrune::prune()`, and a primary switch in `Entity/Currency`, so a new write path
  cannot serve a stale read. `Listener::visitorSetup()`
  calls `RequestCache::reset()` at the request boundary; tests call it between
  cases. There is no per-section clear method left to call. `ContentCharge` keeps
  its prior-purchase, currency and author-standing memos as instance properties
  inside the cache, and a
  purchase writes through `LedgerWrite::commit()`, which invalidates the cache
  so the next access check is DB-fresh.
  The charge quote reads the post price and unlock stats through the same
  cache.
* Id-list parsing (JSON columns, comma-separated form input) lives in exactly
  one place: `CreditEvent::decodeIdList()`. Do not add local copies.
* Forum-node context is asked of `AwardScope::needsNodeContext()` over
  `Transact::eventRowsForTrigger()`'s cached rows; the listener never queries
  the event table or string-tests `forum_ids` for it. Usergroup context is
  asked the same way through `AwardScope::needsGroupContext()`, so `Earning`
  never parses `usergroup_ids` itself.
* New triggers must be unique per (trigger, currency) while active — the admin
  save refuses duplicates because `Earning::award()` (and its
  `awardByTrigger()` delegate) pays every active row.
* Trigger names, display labels, and the ledger marker strings live in
  `Service/Ledger.php` only. History, admin lists, alerts, and prune read it;
  unknown triggers humanise through `Ledger::label()`.
* New triggers: add a `Ledger::TRIGGER_*` const + `TRIGGER_LABELS` entry (and an
  `eventTriggers()` entry if awardable), seed row in `Setup::seedDefaultEvents()`,
  listener method in `Listener.php`, `_output/code_event_listeners/*.json`,
  version bump + upgrade step.
* New widgets: add the class under `Widget/`, `_output/widget_definitions/{id}.json`
  (only `definition_class`; id comes from the filename), public + admin option
  templates, and the `widget_def.{id}` / `widget_def_desc.{id}` phrases. Version
  bump + upgrade imports it; `_metadata.json` and `_data` are build artifacts.
* New BBCodes: add `_output/bb_codes/{tag}.json` with `bb_code_mode: callback`
  and `callback_class`/`callback_method`, a callback class whose static method
  is `render(array $children, $option, array $tag, array $options, Html $renderer)`
  (use `$renderer->renderSubTree()` for the body and `$options['entity']` for
  the content), plus the `custom_bb_code_title|desc|example|output.{tag}`
  phrases. Version bump + upgrade imports it.
* New `_output` JSON must follow the per-type filename rules — see `docs/XF-DEV-GOTCHAS.md`.
* Run `./scripts/dev.sh fix-perms` after any `xf-make:*` (generators run as root).
* Import new `_output` with a version bump + `xf-addon:upgrade` (not `sync-json`).
