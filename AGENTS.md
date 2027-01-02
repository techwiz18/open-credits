# OpenCredits — AI agent guidance

OpenCredits is a free (MIT) credits system add-on for XenForo 2.3+, developed in
`addon-src/OpenCredits/Credits/`. This file is the project-specific steering;
the upstream XenForo 2.3.10 guidance installed by `xf-dev:install-ai-agents`
lives in `.agents/skills/` (load it as described below).

## Project shape

Paths below and in issues are relative to the add-on root
`addon-src/OpenCredits/Credits/` unless they start with `docs/`, `qa/`,
`scripts/`, or `src/`.

- **Add-on source:** `addon-src/OpenCredits/Credits/` (bind-mounted into the dev forum).
- **Runtime `src/`:** licensed XenForo 2.3.10, gitignored — never commit it.
  The XF tree unpacks at `src/src/XF/` (not `src/XF/`); see `docs/DEV.md`.
- **`_output/`:** the add-on's development surface (templates, phrases, options,
  routes, etc.).
- **`_data/`:** generated release artifacts (gitignored); never edit by hand.
- **Tests:** `./scripts/dev.sh help` lists every command and test kind; every
  check step (and its lint file set) is defined once in `scripts/check.sh`
  (`./scripts/check.sh list`); test details (including arg forwarding) are in
  `qa/tests/README.md`. The tracked pre-commit hook runs `test check` plus the
  host checks; `install-hooks` wires it up. Integration needs the licensed dev
  forum, so neither CI nor the hook runs it: run `./scripts/dev.sh test all`
  (it seeds itself) before pushing changes to services or adapters.
- **Worktrees:** copy `src/` from any worktree that has it (never symlink it,
  and delete any `src/addon-src` / `src/addon-test` copies) and reuse or claim
  the dev stack; see `docs/DEV.md#worktrees-and-the-dev-stack`. Claim the stack
  in `HANDOFF.md` before seeding or running integration.
- **Docs:** `docs/DEV.md`, `docs/ARCHITECTURE.md`, `docs/XF-DEV-GOTCHAS.md`, `docs/API.md`.
- **`HANDOFF.md`:** local-only session notes (gitignored).

## Runner

The XF skill's `compose.yaml`/`xf` runner detection does not match this project
(we use `docker-compose.yml` + the `web` container). Use the documented runner:

```bash
docker compose exec -T web php /var/www/html/cmd.php <command>
```

`./scripts/dev.sh` wraps the common lifecycle/packaging helpers.

The host has no PHP; run every PHP command (including `php -l`, PHPUnit, and
PHPStan) inside the `web` container. Inside it the addon is
`/var/www/html/src/addons/OpenCredits/Credits`; the synced test copy is
`/var/www/html/.qatmp`.

## Workflow

- Before reading code for a task: `git fetch`, then `git log --oneline
  HEAD..origin/main`. Commits listed there mean the files on disk are stale.
- Start each issue from `origin/main`: `git switch -c
  dev/<issue>-<slug> origin/main`. Never stack a new branch on another feature
  tip. If the session starts detached or already has commits, create the branch
  from `origin/main` and cherry-pick only this issue's commits
  (`git switch -c dev/<issue>-<slug> origin/main && git cherry-pick <sha>...`);
  a rebase would replay the inherited branch too.
- One branch and PR per issue. If `dev/<issue>-<slug>` already exists on the
  remote, continue on that branch instead of creating a second one, after
  bringing it up to date with `origin/main` (fast-forward or merge).
- **Spec batches:** a dependent ticket is not started on an unmerged tip. Land
  the blocking ticket's PR (ask for review) before branching the ticket that
  needs it.
- Features on `dev/*`; merge to `main` only after full testing; cut releases
  from `main`. `main` is always release-ready.
- An implemented issue is finished when it is committed, pushed, and opened as
  a PR against `main` that links the issue (`Closes #<n>`). Leave the issue
  open until the PR merges; the merge closes it.
- Read `docs/DEV.md` (release checklist) and `docs/XF-DEV-GOTCHAS.md` before
  touching `_output`.
- **Never run `xf-dev:export` manually.** It is destructive and is only invoked
  internally by `xf-addon:build-release`.
- Use `xf-make:*` for artifacts that have a command (templates, phrases,
  options, entities, services, controllers, routes, listeners, jobs, etc.).
  There is **no** `xf-make` for widgets or BBCodes — create those in `_output`
  manually.
- After manual `_output` edits: `xf-dev:import --addon=OpenCredits/Credits`
  (scoped), then `./scripts/dev.sh fix-perms`.
- A diff that moves or removes a module, public constant, or documented
  convention updates `docs/ARCHITECTURE.md` (file map + conventions) in the
  same commit.
- Release: build from a clean/scratch install, run `xf-addon:validate-json`,
  `./scripts/dev.sh test all`, fresh-install + upgrade smokes, then tag/publish. See `docs/DEV.md`.

## Deferred to 1.x

- Adopt the `~~...~~` phrase-boundary marker convention (and consider migrating
  existing strings) as the first 1.x i18n task.

## XenForo skills

Load the relevant skill from `.agents/skills/` for the task at hand:

| Skill | When to use |
|---|---|
| `xf-shared-policy` | Always — runner detection, artifact boundaries, import/export, `xf-make`, phrase conventions |
| `xf-addon-dev` | Add-on code, `Setup.php`, class extensions, add-on templates/phrases |
| `xf-core-dev` | Changes under `src/XF/`, `js/xf/`, `src/addons/XF/` (usually not needed here) |
| `xf-scaffold-make` | Creating artifacts with `xf-make:*` |
| `xf-template-phrase` | Templates, phrases, template modifications |
| `opencredits-ux` | UI/UX and IA for the credits wallet and profile tab; read before any member-facing layout change |

Load only the skills relevant to the task; combine when work spans areas. The
universal rules in `xf-shared-policy` take precedence, except where this file
documents a project-specific runner or path.

## Agent skills

### Issue tracker

Issues live in GitHub Issues for `techwiz18/open-credits`. See `docs/agents/issue-tracker.md`.

### Triage labels

Triage uses the five default labels (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`). See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: one `GLOSSARY.md` + `docs/adr/` at the repo root. See `docs/agents/domain.md`.

### PR review comments

Bot review comments are triaged with a fixed rubric instead of read ad hoc. See `docs/agents/pr-comments.md`.
