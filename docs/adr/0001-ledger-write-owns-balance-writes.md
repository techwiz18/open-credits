# LedgerWrite owns balance writes; callers own the transaction

Every money path wrote balances the same way: open a transaction, lock the
member row, quantize to the currency's precision, check the negative-balance
floor, upsert `xf_oc_balance`, mirror `xf_user.oc_credits`, insert the
`xf_oc_transaction` row. `Service/LedgerWrite.php` now owns that protocol behind
`commit(movement)`. Callers keep the transaction, because their side tables
(charge rows, code counters, faucet tallies, resume markers) must commit with
the money, and because the cache clear and the `oc_credits_adjust` event must
not fire for a transaction that later rolls back.

## Considered options

**Lock the currency row through `commit()`**, so a currency deactivated mid-move
cannot be written. Rejected: every award, transfer and charge would contend on
one row, a global mutex on the hot path, to close a window where a single write
lands just after an admin deactivates the currency. Deactivation is not
deletion: the balance stays consistent and nothing is exposed, and the existing
`adjust()` reads `active` the same way, so the window is pre-existing rather
than introduced. Revisit only if deactivation is ever made destructive or
audited per movement.

## Consequences

The cutover is complete: `Service/LedgerWrite.php` is the sole runtime author
of `xf_oc_balance`, the `xf_user.oc_credits` mirror and `xf_oc_transaction`
rows. Every money path (`Transact::adjust()`, `transfer()`, `redeem()`,
`ContentCharge::purchase()`, `DemurrageRunner`, `BackfillRunner` and the
balance rebuild) writes through it, and the legacy `Transact` helpers
(`applyBalanceDelta()`, `allowsResultingBalance()`, `trackFaucetMint()`) are
deleted. `scripts/check-balance-writes.sh` allowlists only
`Service/LedgerWrite.php` and one-time `Setup.php` migrations.

Member mints sit behind `Service/InflationMint.php` on top of the writer: it
owns inflation settings and applicability, the locked balance and daily-faucet
reads, the clamp verdict, the `LedgerWrite::commit()` call, and the faucet row
committed inside the caller's transaction only after a successful commit.
Redeem uses its all-or-nothing mode; member-facing adjustments use its
partial-credit mode and track the faucet ledger whenever inflation is enabled,
while trusted adjustments bypass inflation. Callers keep their own
transaction, member/code locks and post-commit event, as above.
