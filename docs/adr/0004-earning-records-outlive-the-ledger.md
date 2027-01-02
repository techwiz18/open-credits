# Earning records outlive the ledger

A post or thread earns once per currency. That fact is kept in its own record,
which history prune never deletes, and both the live award path and the
historical backfill consult it. The ledger row alone cannot carry it: prune
removes post and thread rows, after which a backfill, an undelete or a
re-approval would pay the same content again (#78).

Backfill payments create earning records too, so undeleting or re-approving
backfilled content does not pay it again. Each record says whether the live
path or a backfill created it: a forced run repeats backfilled content and
still skips content that earned live. Only posts and threads have earning
records; reaction rows are already kept by prune, and registration and daily
visit are not content.

## Considered options

**Exempt post and thread rows from history prune.** Rejected: they are likely
most of the ledger, so pruning would do little.

**Leave the gap and warn the admin.** Rejected: a warning does not stop the
second payment.

## Consequences

The upgrade adds a table and fills it from the ledger rows that still exist.
Rows pruned before the upgrade cannot be recovered, and earlier backfills left
no per-content trace to fill from. The backfill page says so, without blocking
the run, on forums whose history has been pruned. Members already paid twice
keep the credits; the release notes list the fix under `Fixes`.
