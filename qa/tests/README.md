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

Each test class's docblock and method names say what it covers. Integration
tests write to the dev forum, so isolate their rows (a throwaway member or
synthetic currency) and clean up in `tearDown()`.

Why not hampel/xenforo-test-framework? For XF 2.3 on PHP 8.2 it requires
framework v3.x, which pins PHPUnit 10 (the harness here is on 11) and is a
mocking unit-test tool, not a DB-integration one. This suite keeps PHPUnit 11,
adds no dependency, and still cannot run in public CI either way (licensed
runtime), so it is wired into the local release checklist instead.

## Composer (dev only, never shipped)

`qa/vendor/` is gitignored. `qa/composer.json` requires only `phpunit`
for now.
