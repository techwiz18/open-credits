# OpenCredits tests

Tests live in `qa/` (repo root) — deliberately outside `addon-src/` so
release zips stay clean by construction (the builder ships the addon dir
minus `_output`/`_releases`/dotfiles; no exclusion config needed).

## Unit (`qa/tests/Unit`, plain PHPUnit, no XenForo boot)

Dependency-free static helpers only. Host has no PHP, so tests run from a
synced copy inside the `web` container (gitignored `src/.qatmp`):

```bash
./scripts/dev.sh test unit
./scripts/dev.sh test unit --filter LedgerTest   # one file; extra args reach PHPUnit
```

Args after `unit`/`integration`/`stan` are forwarded verbatim (quoted values
with spaces stay one argument); `lint`, `check`, `all`, `seed` and `clean` take
none and exit 2 if given any.

The wrapper re-syncs `qa/tests/` into `.qatmp` before every run (a stale copy
can no longer report a false green) and installs dev dependencies on the first
run. Delete `src/.qatmp` if `qa/composer.json` changes.
`qa/phpunit.xml` sets `failOnEmptyTestSuite`, so a zero-test run fails.

`./scripts/dev.sh test check` runs the `check` step (lint + style + unit + PHPStan, no
seeded content needed) through the docker adapter; the tracked pre-commit hook
runs it alongside the host checks. Install the hook once per clone with
`./scripts/dev.sh install-hooks`.

The steps, their commands, flags and the lint file set are defined once in
`scripts/check.sh` — run `./scripts/check.sh list` for the canonical table
(the same one `docs/DEV.md#checks` points at). Public CI calls those steps with
the host-PHP adapter, so local and CI cannot drift.

(On any machine with PHP 8.2+ just run `cd qa && composer install && ./vendor/bin/phpunit` — public CI runs the same PHPUnit through `scripts/check.sh unit`.)

## Assertions

Every assertion pins a value or behaviour. If it would still pass when the
code under test changed, delete it — a tautology buys a green tick and no
coverage.

## Static analysis (`qa/phpstan.neon`, level 5, no XenForo boot)

`php -l` and the unit suite both pass undefined variables silently (PHP
warns; the expression evaluates as intended), so phpstan covers `Service/`
plus `tests/Unit`. XF parents are analysis-only doubles:
`tests/bootstrap.php` owns them, including the `XF` facade (it must stay the
single definition — a second static copy shadows the runtime one and blinds
the analysis), and `tests/phpstan-bootstrap.php` adds the `XF\Entity\User`
analysis double. Run:

```bash
./scripts/dev.sh test stan
```

`./scripts/dev.sh test lint` lints the synced `qa/` tree and the bind-mounted
`addon-src` tree with `php -l` (the same files public CI lints). Use it after
editing the seeder or tests; a syntax error is otherwise only discovered when
the file is executed or after push.

## Integration (`qa/tests/Integration`, real XenForo boot)

DB-backed service tests run against the licensed dev forum. The bootstrap
(`tests/integration-bootstrap.php`) boots the real app from `OC_XF_ROOT`;
without it the framework is not loaded (public CI runs only the unit suite).

```bash
./scripts/dev.sh test all     # seeds, then lint + style + unit + PHPStan + integration
./scripts/dev.sh test seed    # only for a bare `test integration`: content-dependent tests
./scripts/dev.sh test integration
./scripts/dev.sh test integration --filter InflationControl   # one file
./scripts/dev.sh test clean   # remove the seeded content again
```

Content-dependent tests (backfill, charge render/unlock, negative-balance)
skip on a bare forum; `test seed` creates three plain members, a thread with
three replies, and an inactive 0-decimal currency, and `test clean` removes
them again. Re-seeding also clears the charge rows earlier runs parked on those
posts, so it is safe to seed over a used forum. The wrapper runs integration with `--display-skipped
--fail-on-skipped`, so an unseeded forum fails with the seed hint instead of
passing silently. The suite also runs in random order
(`executionOrder="random"`) so static-cache leaks between tests surface.
Integration-only pins (for example `DemurrageAdaptersTest`, which needs the XF
boot to build a controller) are not covered by public CI; run
`./scripts/dev.sh test all` before merging — it seeds the fixtures, then runs
`check`, so there is no need to run both, and it can be run twice in a row.

Covered today:
- `PruneHistoryTest` — prune + rebuild keeps balances exact; redeem, backfill,
  and reaction dedupe rows survive; net-zero rows are still pruned; the current
  earning day is never touched; and the preview counts exactly the rows the run
  deletes (a `user_id = 0` row is neither previewed nor pruned). It writes only
  under a throwaway member (the rebuild only counts live members, so synthetic
  ids would never rebuild).
- `RebuildBalancesTest` — `Transact::rebuildAllBalances()` recomputes cached
  balances and the primary mirror from ledger rows; a scoped-range rebuild
  leaves members outside its user-id range untouched, and a full rebuild
  restores every live member.
- `ChargeTest` — the `[charge]` service (#5): funds move reader → author, one
  purchase writes exactly two ledger legs, a repeat charge (including a changed
  price) is a no-op, overdrafts and inactive currencies are refused without
  writing rows, and self-charges are free. It uses two real members (the service
  locks user rows) plus a synthetic content id.
- `TransferLedgerTest` — transfers through the `LedgerWrite` seam: both
  balances and both ledger rows commit together, each row carrying the
  counterparty as `content_id`; self, non-positive, zero-rounding,
  inactive-currency and insufficient transfers move nothing.
- `ChargeAmountsTest` — the unlock endpoint's parser-based price extractor:
  malformed tags, casing, `[code]`/`[code=rich]`, `[plain]` contents, and
  `maxAmount` picking the highest valid block.
- `ContentChargeTest` (unit) — the pure [charge] price rules: highest valid
  block wins, and non-positive, over-precise (at the currency's decimals), and
  malformed blocks are ignored; also pins the per-content/member
  prior-purchase memo with a counting DB stub, and purchase wiring through
  `LedgerWrite`: one two-leg movement, quantized charge row and events, verdict
  mapping, and inactive/zero-rounded prices refused before `already_paid`.
- `ChargeQuoteTest` (unit) — the charge quote: every verdict and cannot-buy
  reason, saved versus block price, the author's unlock count and earnings, the
  outside-forum-posts rule, and every `unlock()` status (including a changed
  price and the pre-purchase guard).
- `ChargeAccessTest` (unit) — the pure verdict matrix (`denied` → `author` →
  `staff` → `bypass` → `paid` → `locked`), every exemption and the ownerless
  case.
- `ChargeRenderTest` — the renderer gates and fail-closed states: guest,
  non-paid/paid member, one author stats line per post, admin bypass, inactive
  currency, invalid price, and the locked box for each cannot-buy case
  (funds, standing, author cannot receive, unsaved price); a denied or blocked
  member cannot unlock via the controller; an exempt
  crafted POST writes nothing, moves no credits and adds no ledger rows; and
  a purchase through the service is visible to the next render in the same
  request.
- `ChargeUnlockTest` — a crafted cheap `amount` still charges the post's
  highest valid `[charge]` block; a repeat POST writes no second charge; a
  `price` that no longer matches is refused; and a guest POST is refused with
  403.
- `BackfillTest` — the historical backfill through `Service/BackfillRunner`:
  the preview/run query applies the event's forum/group scope and skips first
  posts; the runner writes an `event_id` marker, is idempotent, reports the
  already-completed event as skipped, refuses a per-member run after a
  site-wide run, never repays a range another resume already advanced, and the
  history row is labelled/unlinked.
- `BackfillAdaptersTest` — #24 pins the admin backfill adapter (needs the XF
  boot; no DB writes): the parsed event ids, member scope and force flag, the
  5000-row batch budget, and every runner verdict (`done` renders the result
  block, each failure verdict keeps its operator message).
- `ChargeCleanupTest` — hard-deleting a post drops its unlock rows; member
  deletion covers both payer and author charge rows; and the charge module's
  orphan purge removes unlocks whose post no longer exists.
- `InflationMathTest` (unit) — pure cap/faucet/demurrage math: partial fills,
  sub-unit headroom flooring on 0-decimal currencies, floor-at-zero, rounding.
- `InflationControlTest` — #8 against the dev forum under a synthetic primary
  currency: cap fill/skip + admin bypass, faucet clamp + redeem counting,
  duplicate-event and event-toggle faucet stability, custom-trigger sharing,
  redeem cap/faucet rejection without consuming the code, all-or-nothing redeem
  faucet/event/validity verdicts, member-facing adjustment partial credit with
  mid-day faucet tracking and post-commit events, trusted adjustments bypassing
  inflation, secondary-currency bypass, disabled no-op, at-cap daily-login
  claim markers, resumable/forced demurrage with mirror + ledger checks,
  concurrent-pass busy (single step and multi-batch runner), token-checked
  cursor advance/completion, time-budget stop then cursor resume, interval
  skip vs busy, mid-pass disable stop, primary-switch `last_run` seed, orphan
  purge, 0-decimal headroom flooring, and stale faucet/claim pruning.
- `InflationMintTest` (unit) — shared member-mint orchestration: inflation
  settings and applicability, locked balance/faucet reads, all-or-nothing
  capped verdicts, partial-credit clamping and credited reporting, quantized
  ledger commits, faucet tallies only after a successful commit, and overdraft
  policy passthrough.
- `DemurrageAdaptersTest` — #17 pins the three thin adapters (needs the XF
  boot; no DB writes): the cron budget
  (10s) and interval flag, the admin 25s budget plus `ran = ran || busy`
  verdict mapping — busy, interval-skip and incomplete outcomes are rendered
  through the tracked `oc_tools_demurrage` source and asserted on their visible
  phrase output (busy message, run form, resume guidance) — and the CLI
  full-run/no-budget path with busy vs incomplete wording.
- `AwardEligibilityTest` — banned, rejected, and disabled members earn nothing
  from any trigger, while valid and awaiting-approval members earn normally;
  ineligible members also leave no daily-claim marker behind.
- `ListenerAwardTest` — the entity-event listener boundary: hidden threads and
  replies, first-post skipping, approval transitions, hiding/re-approval
  dedupe, visible resaves, threaded forum-node scope, counted/self reactions,
  per-reactor dedupe across un-react/re-react, reaction node resolution, and
  registration standing (active/unapproved vs banned/rejected/disabled) through
  real entity saves.
- `EarningTest` — the earning module's award entry points: locked-row standing
  over a stale cached entity, context visibility/first-post defaults, forum and
  group scope, shared daily caps (same-day only, excluding backfill rows) and
  dedupe, cap/faucet clamping, award alert payload and gates, and the untouched
  privileged `adjust()` standing bypass.
- `DailyLoginTest` — daily login at `Transact::awardDailyLoginIfNeeded()`:
  eligible award once per day, ineligible and registration-day members leave no
  marker, already-claimed/already-awarded days pay nothing, cap-bound retry
  same day, faucet-bound claim marker and retry skip, no active events,
  secondary-currency paths, and the visitor listener delegating eligible and
  registration-day members.
- `EarningModuleTest` (unit) — the earning decision chain with stubs: context
  defaults, hidden/first-post skips, scope and group loading, daily cap and
  dedupe short-circuits, sentinel non-positive user ids, inflation request and
  alert dispatch, refused-award silence, and the daily-login flow (locked-row
  standing/register-day, fast path and in-lock recheck, eligible award, claim
  marker verdicts, rollback).
- `CreditEventTest` (unit) — the shared id-list decoder: comma-separated,
  JSON, and array inputs dedupe to the same list, so repeated ids cannot slip
  past the exact-duplicate guard.
- `LedgerTest` (unit) — the one trigger-label map: every label, the humanised
  unknown-trigger fallback, the awardable subset, and the stored marker strings
  the prune guard relies on.
- `LedgerWriteTest` (unit) — the ledger row shape (defaults, column-width
  truncation, per-leg `content_id`) and rebuild return/cache-drop behavior;
  the rebuilt balances, mirror and user-range scoping are covered by
  `RebuildBalancesTest` and the public `Transact` entry points.
- `WalletViewTest` (unit) — the wallet view's rules without XenForo: selection
  fallback order, balance lookup, amount step, show flags, profile-tab mode,
  per-page choice and per-page URLs.
- `MemberCreditsTest` — drives `WalletView` directly for currency selection,
  balance, step, show flags, pager URLs and tab mode; the wallet page (pagination
  10 by default with per-page links, rendered from the tracked template source),
  retired transfer/redeem redirects, and the per-member profile Credits tab
  (balances; send form for other members; no history for self; single-currency
  self tab uses the wallet).

- `CurrencyLifecycleTest` — the rules on the `Currency` entity: the precision
  guard and stored-scale limit, the active and visible primary, the last-primary
  guard, each deletion check, and a primary switch that clears the old flag,
  seeds the demurrage last run and recopies the mirror without a rebuild.

All clean up in `tearDown()`.

Why not hampel/xenforo-test-framework? For XF 2.3 on PHP 8.2 it requires
framework v3.x, which pins PHPUnit 10 (the harness here is on 11) and is a
mocking unit-test tool, not a DB-integration one. This suite keeps PHPUnit 11,
adds no dependency, and still cannot run in public CI either way (licensed
runtime), so it is wired into the local release checklist instead.

## Composer (dev only, never shipped)

`qa/vendor/` is gitignored. `qa/composer.json` requires only `phpunit`
for now.
