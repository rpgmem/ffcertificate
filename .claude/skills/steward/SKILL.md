---
name: steward
description: Conventions for driving this repository's pull requests to merged — CI failures, review comments, merge conflicts and the merge queue. Read on any CI or review event for a PR you opened or drive.
---

# Stewarding a PR in this repository

These conventions add to the PR-handling rules the session already has; they never lift one of its "never"s.

## The merge queue

- One PR is ready with auto-merge armed at a time; the others wait as drafts.
- `develop` requires a branch to be up to date. `mergeable_state: behind` is a step to take (update the branch, or merge `develop` in), never a state to wait out.
- Bring `develop` into a branch by a **merge**, never a rebase, amend or force-push.

## Conflicts that recur

- `CHANGELOG.md` `[Unreleased]`: keep both bullets, in heading order. Nothing else to judge.
- `languages/*.mo` and `*.l10n.php`: never hand-merge. Take either side, resolve the `.po` / `.pot`, then run `php .github/scripts/ffc-compile-translations.php`.
- `*.min.js` / `*.min.css`: take either side, then `npm run build`.
- Guard registers under `tests/fixtures/`: regenerate with the command in the guard's entry in `.claude/rules/guards.md`, and read the diff before committing it.

## CI failures

- Reproduce locally first: the failing test with `--filter`, then the full suite when the cause can be order-dependent (see `.claude/rules/tests.md`). A random-order failure is replayed with its seed: `vendor/bin/phpunit --order-by=random --random-order-seed=<seed>`.
- A guard failure means the change broke a rule the guard holds; fix the change, not the guard. A register grows only with a written reason, and a baseline is never regenerated just to turn a red guard green.
- Coverage floors only rise; the one exception is the deletion re-measure in `CLAUDE.md` "CI gates".
- "Verify minified assets are up to date" failing means `npm run build` was not committed.

## Review comments

- `Claude Code Review` yellow (nit, "(optional)") and purple (pre-existing) findings never start a push: reply once and carry the correct ones into the next push. Red is never optional.

## Dependabot

- A PR opened against `main` is a security update; the workflow retargets it to `develop`. An agent's `@dependabot` comment arrives mangled and is ignored: do not retry it. Check `git diff origin/main origin/develop -- package-lock.json composer.lock` first; an empty diff means updating the branch is the whole fix.

## Done

A PR is done when CI is green on its head, it has no conflict, and it merged. Then close its issue by hand, as the `ship` skill says.
