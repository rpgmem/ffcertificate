---
name: ship
description: Take a change in this repository from an agreed task to a merged PR on develop — issue, branch, commits, draft PR, labels, checks, ready with auto-merge, and the close-out after the merge. Use when starting work that will become a PR, or when asked to open, finish or ship one.
---

# Ship a change to `develop`

The rules behind each step are in `CLAUDE.md` "Contributing workflow"; this is the order to run them in. Everything written to GitHub is in English, whatever language the conversation is in.

## 1. Issue first

- Search for an open issue that already covers the work. If none, open one from `.github/ISSUE_TEMPLATE/task.yml` (or `bug_report.yml` / `feature_request.yml`), titled `Area: the problem in one sentence`, with acceptance criteria as `- [ ]` boxes.
- Labels: one type (`bug`, `enhancement`, `task`, `documentation`, `security`) and one `area:` label. An agent cannot create a label; a missing one is the maintainer's to create. Milestone: the open one the work belongs to.
- Exempt from an issue: a trivial docs or chore change, a Dependabot PR, the `release: X.Y.Z` bump, the CHANGELOG SHA backfill.

## 2. Branch and commits

- Branch `claude/<short-kebab-description>` from an up-to-date `develop`. Never push to `develop` or `main`.
- No `FFC_VERSION` bump. One `CHANGELOG.md` bullet at the end of its heading under `[Unreleased]`, citing the issue, about 300 characters at most. A fix to something no release has shipped joins its delivery's bullet as a reference instead of becoming a Fixed bullet.
- Strings: follow the `i18n-string` skill. JS or CSS: `npm run build`.
- Commit messages in English, ending with the attribution lines the session gives.

## 3. Prove it before the push

Delegate to the `pre-push-check` agent: it reads the diff, runs the checks the touched paths need, and returns only the failures. Fix and run it again until it is clean. The full PHPUnit suite is required evidence when the change can reach another file (a stub, a `tests/Support/` helper, a renamed identifier, anything in `includes/`); a comment-only change is exempt.

## 4. Draft PR

- `mcp__github__create_pull_request` with `base: develop`, `draft: true`, title `type(scope): summary` (`feat`, `fix`, `docs`, `test`, `refactor`, `chore`). Follow `.github/PULL_REQUEST_TEMPLATE.md`: `Closes #N`, Problem, Change, Tests, Risk.
- Apply the issue's labels and milestone to the PR right away (`mcp__github__issue_write` with the PR number); the creation call cannot set them.

## 5. Ready and auto-merge

- Only one PR is ready with auto-merge armed at a time. If another is, this one waits as a draft; when it merges, bring `develop` in by a **merge** (never a rebase), resolve `CHANGELOG.md` by keeping both bullets, recompile catalogues instead of hand-merging them, and run the touched tests again.
- A planned unit with obvious done-criteria goes straight to ready. Ad-hoc scope that grew mid-session: ask the maintainer first.
- `mcp__github__update_pull_request` with `draft: false`, then `mcp__github__enable_pr_auto_merge` with `mergeMethod: SQUASH`.
- `subscribe_pr_activity` for the PR, and one `send_later` safety-net check-in about 50 minutes out. Then end the turn; never poll.

## 6. After the merge

- Close the issue by hand (`Closes` does not fire on `develop`): tick every delivered box, naming the PR, and leave a deferred box unticked with the reason.
- Delete the pending check-in.
- List branches left without a PR for the maintainer; an agent cannot delete a ref.
- When the change shows on the testes site or a device, say what the maintainer should check there.
