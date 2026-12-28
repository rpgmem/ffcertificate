# CLAUDE.md

Project conventions for Claude (Anthropic CLI / agent sessions) working on this repository. Sessions inherit nothing across cold starts, so the durable rules live here.

**A recurring value across these conventions:** prefer the existing structure over indirection that narrows nothing — churn (renames, façades, per-module "engines", parallel counters/diagnostics) must earn its keep. Where that trade-off bites, the relevant section calls it out as the *bad-façade / namespace-churn trap*.

**Priority when anti-churn and consistency collide:** consistency wins when the inconsistency is *recurring and reader-facing* (every new reader re-pays it); anti-churn wins only when the change is *purely cosmetic* — a rename or reshuffle that removes no confusion. A persistent inconsistency is a real, compounding cost, not a cosmetic one. This leans consistency-first on purpose: the project is mature (low debt, high coverage), and churn is cheap on clean, well-tested code, so a consistency fix that disturbs the module-boundary baseline or a namespace is usually worth it.

**A name that encodes a value or a scope goes false when the value or the scope moves, and nothing reports it.** Before choosing a name, ask what would have to change for it to become false. When the answer is a number, a screen list or a sibling's spelling, the name borrows something it does not own: prefer the step over the pixel (`.ffc-mt-xl`, never `.ffc-mt-15`), the family over the screen, and the thing's own identity over its neighbour's (the table is `ffc_short_urls`; `ffc_url_shortener` is only an option-key and metabox-id prefix, and the pair costs a lookup every time).

**Two hard limits.** A name that is a **stored value** does not rename — `sindicato`, `rf_encrypted` and every `field_key` live in rows, and the language criterion below governs. And a rename rides a PR that already touches the file, because it is the most expensive change here to get wrong (the module-boundary baseline, `@covers`, alias mocks, the autoloader); a rename-only sweep is the churn the rule above refuses. **A move that removes an edge or a cycle the module-boundary guard measures is not a rename-only sweep** (#3028): the guard's baseline shrinks, which is the gain the rule asks a churn to show, so it ships as its own PR, with the old name kept through a deprecation bridge ("Deprecation cycles").

**A number in this file is a claim about a value something else owns, and it goes stale in silence**: the PR that changes the value edits the constant, never the paragraph here, and no gate reads this file. So **state the invariant, not the reading** — "the baseline blocks at zero" survives a shrink, "the baseline holds 3 entries" does not. Where a count carries the lesson, write it as history, in the past tense. Where a number stays, say what was counted, so the next reader can re-measure it. A count that drifts with every edit and carries nothing — a line count, a selector count — is deleted, not refreshed. When a figure looks stale, read the whole sentence: the damage is usually the conclusion built on it, and the fix is often to rewrite the claim and delete the figure.

**A cross-reference names the section, never numbers it** (`CLAUDE.md "Security & PII conventions"`), in the code and in this file alike, so a reordering breaks nothing. The audits behind these rules on names and numbers are in `docs/engineering/claude-md-maintenance.md`.

**Where a section lives.** A section goes in `.claude/rules/<topic>.md`, with a `paths:` list, when only work on files under those paths needs it: Claude Code loads the file when a session reads or edits a matching file, and `CLAUDE.md` keeps a short pointer that names the file and says to read it before that work starts from anywhere else. It stays here when it must be known before code is written anywhere: a prohibition, a rule a push can break, a convention that spans modules. A rule file without `paths:` loads in every session like this one, so its text belongs here instead. A reference to a section in another file names the file (`` `.claude/rules/stylesheets.md` "Theme" ``); `ClaudeRulesReferenceTest` holds every such reference, and every pointer and glob, to what exists.

**Language: every versioned artifact is in English; the conversation is not.** Code, comments, docblocks, assertion messages, `CHANGELOG.md`, commit messages, issue and PR titles and bodies, and the i18n source strings are English, with the translation in `languages/`, which is what keeps the plugin translatable into any language. The conversation with the maintainer is primarily Brazilian Portuguese, and that does not decide the language of what stays in the repository. `CommentLanguageTest` enforces the comment and source-string halves ("Quality gates and testing" → "Comment-language guard"); what it cannot reach is named there.

**Issue and PR bodies are the half nothing catches.** A body is composed in the flow of the conversation and inherits its language unless something interrupts, so the discipline belongs at the moment of writing it, not at review. Merged PR bodies stay as they are: each is a record of a moment, and editing them would make a PR title disagree with its own squash subject on `main`.

**When scanning for Portuguese, filter by what a word indicates.** A domain acronym inside an English sentence ("Search by name, email, ID or CPF/RF") is correct — `CPF` is a proper noun here, like `VAT` — while a functional word (`não`, `são`, `pelo`, `uma`) only appears in a Portuguese sentence. A narrow word list reports a tree clean when it is not.

**`ficha` is settled on Record** (#1280). Exactly two source strings keep "ficha" on purpose — one names the template kind, which is a stored value, and one records the hook family the rename came from — so grep for a third before assuming debt. The history of the language cleanup is in `docs/engineering/i18n-and-language.md`.

**The exception is a criterion, not a list: a domain term stays in Portuguese when renaming it would break the database or require a migration.** `rf_encrypted` / `rf_hash` / `rf_normalized` are real columns in a `CREATE TABLE`; `sindicato`, `acumulo_cargos`, `endereco_numero`, `email_institucional`, `termo_ciencia` and `nome_completo` are `field_key` values written into `ffc_custom_fields` *and* keys of the `data` JSON of every stored submission. Renaming those means migrating every install's rows, for a term like `RF` (*Registro Funcional*) that has no English equivalent an SME operator would recognise. Everything else renames — a method name, a class, a local variable touch no stored row, so `get_sindicato_options()` is not covered by the exception even though the field key it serves is. Expect that split to look odd in the diff (`get_union_options()` feeding `'field_key' => 'sindicato'`) and to need one line saying the key is the stored value; that is the honest shape, not an oversight.

## Table of contents

1. **[Contributing workflow](#1-contributing-workflow)** — git / PR / release: pull-request workflow, branch naming, develop-branch workflow (the release, hotfix, sync and deploy recipe is in `.claude/rules/release-and-deploy.md`), versioning, CHANGELOG conventions, what not to do.
2. **[Quality gates and testing](#2-quality-gates-and-testing)** — the CI gate list + coverage floors, the guards (what each enforces; how each works is in `.claude/rules/guards.md`), the running and idiom rules of test infrastructure, build & assets; config-level exclusions and the test-writing rules are in `.claude/rules/lint-config.md` and `.claude/rules/tests.md`.
3. **[Architecture and patterns](#3-architecture-and-patterns)** — repository pattern, module bootstrap (loaders), shared-service directories, email pipeline, CSV export (in `.claude/rules/csv-export.md`), batched migrations, captcha (in `.claude/rules/captcha.md`), the Site PWA contract (in `.claude/rules/pwa-contract.md`), the WaitCast contract (in `.claude/rules/waitcast-contract.md`).
4. **[Stylesheets and theme](#4-stylesheets-and-theme)** — the icon registry, controls, buttons, admin layout, inline CSS (detailed in `.claude/rules/components.md`); how many sheets and why, naming, page scope and the palette are in `.claude/rules/stylesheets.md`.
5. **[Domain conventions](#5-domain-conventions)** — date/time storage, settings reads and writes, admin number inputs, concurrency and single-use keys, capability naming, security & PII.
6. **[Legacy and tech debt](#6-legacy-and-tech-debt)** — compat shims + evidence-gating, deprecation cycles and the `@removal` marker.

---

## 1. Contributing workflow

### Pull-request workflow

The repository has **"Allow auto-merge"** enabled in Settings → General.
Use it on every PR — no manual squash + merge unless auto-merge fails.

**PR base branch:** by default, target `develop`, not `main`. The only PRs that target `main` are (1) the periodic release PR `develop → main` that consolidates the accumulated batch with a single version bump, and (2) hotfix PRs from `hotfix/*` branches when a critical bug needs to ship without waiting for develop's queue to consolidate. See "Develop branch workflow" below for the full mapping.

After `mcp__github__create_pull_request`:

1. `mcp__github__update_pull_request` with `draft: false` (auto-merge only fires on non-draft PRs).
2. `mcp__github__enable_pr_auto_merge` with `mergeMethod: SQUASH`. 
3. End your turn. GitHub merges as soon as every required check passes; `<github-webhook-activity>` fires the merge event back to the session.

Don't poll CI manually after step 2 unless the user asks. The webhook subscription delivers **failures + comments + the final merge event**; green completion is silent by design.

**Batch related work; gate the draft→ready flip.** Group trivially-related changes — especially docs-only (CHANGELOG / CLAUDE.md / comments) — into one PR; they gain nothing from the per-PR testes deploy and only multiply CI runs and rebase churn. Use **draft** to accumulate commits and keep the window short: open the PR late (work essentially done + locally green), rebase if `develop` moves under it, and treat a second forced rebase as the signal to finish or split. **Before flipping draft→ready + auto-merge:** if the PR completes a pre-agreed unit (a planned sprint/roadmap item with obvious done-criteria), go straight to ready + auto-merge; if the scope is ad-hoc or emerged mid-session — completeness not obvious from a plan — **confirm with the user first**, so follow-ups stay batched in the same PR instead of spawning a trickle of tiny PRs. No calendar deadline on drafts — the signal is drift (develop moving under the branch), not elapsed time.

**Split by diff size, then stop.** The reviewable unit is the diff, so split only when one diff would genuinely be unreadable. Where the work is one mechanical pass over many files, two large PRs beat four comfortable ones, because every extra PR on `[Unreleased]` costs a `CHANGELOG.md` conflict.

**Documentation travels with the change, in the same PR.** A PR that changes what an operator sees or configures — a screen, a setting, a default, a capability, a menu, an e-mail — updates the topic under `includes/settings/views/documentation/` that describes it, with its strings in the three catalogues. This is where drift is cheapest to prevent, while the author still knows what changed; the release cross-check below catches it after the fact. `DocumentationCoverageTest` guards the mechanical half (every tab and module has a topic, the index and the topic files agree); whether a topic tells the truth is not reachable by a test.

**The translated readme travels with `readme.txt`, in the same PR.** `languages/readme-pt_BR.txt` is what "View details" shows a pt_BR administrator. `PluginDetailsAssetsTest` holds it to `readme.txt` by structure only — the same tab sections, the same count of other sections, the same screenshot captions — and cannot see a sentence, so the discipline belongs to the PR that changes the English, and the release cross-check below reads the two side by side.

**Closing an issue — leave no false-positive checkboxes.** When an issue closes as `completed`, either tick every delivered box (`- [x]`) **or** leave a short closing comment that maps each delivered item to the PR that shipped it; an unticked box for shipped work reads as pending to a later scan. Legitimately-deferred boxes stay unticked, and the closing comment names them as deferred, so "unticked" is never ambiguous between *done* and *dropped*.

**`Closes #NNN` does not auto-close in this workflow — close feature issues by hand.** GitHub auto-closes a linked issue only when the PR merges into the repository's **default branch**, which is deliberately `main`, not `develop`. Close the issue manually, with the checkbox reconciliation above, as soon as its work lands on `develop`; do **not** wait for the release PR. Genuinely-future work (a removal scheduled releases out) correctly stays open.

**Agent tooling for this workflow lives in `.claude/`.** The `ship` skill runs the steps below in order, from the issue to the close-out; the `steward` skill holds this repository's conventions for CI failures, conflicts and the merge queue, and is read on every PR event; the `i18n-string` skill covers a translatable string end to end.

**Route each piece of work to the cheapest model that can do it right.** The main session cannot switch its own model by rule, so it classifies the work and delegates; each agent fixes its own model in `.claude/agents/`.

| Work | Who | Model |
| --- | --- | --- |
| Design, architecture, security and PII, encryption, migrations and schema, business rules, debugging a cause, reviewing any delegated result | the main session | the session's (Opus) |
| A search across many files, names or directories, where only the conclusion and the locations are needed | `code-search` | Haiku |
| One fully specified change repeated across many files (a reference rename, a repeated comment fix, a catalogue entry swap) | `mechanical-edit` | Sonnet |
| The checks a diff needs before a push, with the long output kept out of the conversation | `pre-push-check` | Sonnet |

Delegate only above a threshold: a lookup whose target is known, an edit of two or three files, or a single test run is done inline, because the brief, the summary and the round trip cost more than they save. Nothing delegated is trusted unread: the main session reads `git diff` after `mechanical-edit` and opens the locations `code-search` names before acting on them. A change that touches encryption, PII masking, capabilities, SQL or a migration is never `mechanical-edit` work, however repetitive.

### Issues, pull requests and the merge queue

The shape of an issue and a PR lives in the templates — `.github/ISSUE_TEMPLATE/` (bug, feature, task) and `.github/PULL_REQUEST_TEMPLATE.md` (plus `PULL_REQUEST_TEMPLATE/release.md`, reached with `?template=release.md`). They are the layout; this section is the rules around them, and it is not repeated there. The same standard holds in Total Mail Queue, Email Signature Generator and Institutional Email.

- **An issue before the PR.** Every PR names the issue it closes. Exempt, and only these: a trivial docs or chore change, a Dependabot PR, the `release: X.Y.Z` bump and the CHANGELOG SHA backfill. An agent opens the issue itself, in English, from the task template — the issue is where the problem and the acceptance criteria are written down before the diff argues for one answer.
- **Titles.** Issue: `Area: the problem in one sentence`. PR: `type(scope): summary`, with `type` one of `feat`, `fix`, `docs`, `test`, `refactor`, `chore` and `scope` the area — it becomes the squash subject on `develop`, so it is written for the log. Release titles keep their own shape (`.claude/rules/release-and-deploy.md` "Release PR").
- **Labels: one type, one area.** Type is `bug`, `enhancement`, `task`, `documentation` or `security`; area is an `area:` label mirroring `Core\PluginAreas`, plus `area:identity` and `area:infra`. `duplicate`, `invalid` and `wontfix` say why something closed unmerged, and `dependencies` / `composer` / `npm` / `github-actions` belong to Dependabot — its config applies them, so deleting one only makes it come back. **An agent cannot create a label**, only apply one that exists: a missing label is the maintainer's to create.
- **A PR carries the labels of the issue it closes.** The agent's tool opens a PR with no labels and cannot set them at creation, so the agent applies them as the next step, before marking it ready. Every issue and every PR carries its type and its area.
- **One merge at a time.** Only one PR is ready with auto-merge armed; every other one waits as a draft. After a merge the next PR takes `develop` by a **merge**, never a rebase, its conflicts are resolved — `CHANGELOG.md` keeps both bullets in heading order, `.mo` / `.l10n.php` are recompiled with `php .github/scripts/ffc-compile-translations.php`, never hand-edited — its touched tests run again, and only then is it flipped to ready and armed. PRs editing `[Unreleased]` and the catalogues conflict on every merge, and resolving each against the `develop` that has already moved is what keeps the resolution checkable.
- **After each merge.** The agent closes the issue by hand (`Closes` does not fire on `develop`, see above), ticking or naming each acceptance criterion.
- **Branches.** With Settings → General → "Automatically delete head branches" on, GitHub deletes a merged PR's branch. Whatever survives — a branch without a PR, a release or sync branch — the agent lists at the end of the batch for the maintainer to delete, since an agent cannot delete a ref ("Branch naming"); local worktrees the agent removes itself.

### Branch naming

Use `claude/<short-kebab-description>` for feature branches that target `develop`. Examples in main history: `claude/js-coverage-sprint-B-audience-smoke`, `claude/csv-import-normalize-cpf-rf`. Use `hotfix/<short-kebab-description>` when cutting an urgent fix from `main` (see `.claude/rules/release-and-deploy.md` "Hotfix flow"). Always go through a PR — the PR is what gets the commit through CI, which a direct push does not.

**What an agent's credential can do.** It creates and updates refs, including by force: the rulesets carry an admin bypass that the credential uses (`.claude/rules/release-and-deploy.md` "Branch protection"). So "go through a PR" is a rule to follow, never a wall that stops you.

**An agent cannot delete a ref at all.** `git push --delete` returns **HTTP 403** on any branch, feature branches included. Deleting a merged feature branch is the maintainer's to do.

### Develop branch workflow

Adopted v6.7.7 to decouple iteration cadence from production. Source domain (prod) only sees one version bump per batch; the testes domain runs `develop` HEAD and absorbs the per-PR churn.

#### Branch topology

```
main      ─o──────────────────────o────────────  ← PROD (source domain)
                                  ↑
                                  release PR
                                  with consolidated bump
develop   ─o─o─o─o─o─o─o─o─o─o─o─/             ← TESTES (testes domain)
           PR1 PR2 PR3 …                         each merge auto-deploys
```

- **`main`** — the production branch. Updated only by (1) the release PR `develop → main` (squash merge with the final bump + consolidated CHANGELOG entry) and (2) hotfix PRs `hotfix/* → main` when a critical bug bypasses the queue.
- **`develop`** — the integration branch. Default base for every feature PR. Each merge into `develop` triggers `.github/workflows/deploy-develop.yml`, which rsyncs the working tree to the testes server.
- **`hotfix/*`** — short-lived. Cut from `main`, merge back to `main`, then rebase `develop` on top of the new `main` (see `.claude/rules/release-and-deploy.md` "Hotfix flow").

#### Per-PR flow (the common case)

1. Feature branch `claude/<desc>` cut from `develop`.
2. PR targets `develop`. CI gates run identically to PRs against main.
3. **No `FFC_VERSION` bump in the feature PR.** Develop accumulates work under the existing `FFC_VERSION` until release time.
4. CHANGELOG entries go under the `[Unreleased]` section at the top of `CHANGELOG.md` — they stay there across multiple PRs.
5. Auto-merge enabled (SQUASH). Once merged, `deploy-develop.yml` pushes the new HEAD to the testes server within ~1 minute.

#### Dependabot PRs

Dependabot is configured with `target-branch: develop` for all three ecosystems (`composer`, `npm`, `github-actions`) in `.github/dependabot.yml`, so **version updates** open against `develop` correctly.

**Security updates are the exception:** GitHub always raises Dependabot *security* updates against the repository's default branch (`main`), ignoring `target-branch` — this is not configurable. The default branch is intentionally kept as `main` (changing it would have repo-wide side effects), so security-update PRs will keep being born against `main`.

**Rule — retarget to `develop`, and it is automatic (#2515):** whenever a Dependabot PR opens against `main` (in practice, always a security update), its base moves to `develop` with a one-line comment stating the reason (*every change funnels through `develop` and ships in the consolidated release PR, never as an out-of-band `main` commit*). `dependabot-automerge.yml` does it, in a step that runs **before** the one that turns on auto-merge: changing the base turns auto-merge off, so an auto-merge armed before the retarget would merge the PR straight into `main` and make the next release PR conflict on `package-lock.json`. **The step runs from `main`'s copy of the workflow**, because a `pull_request` workflow runs as the file stands on the PR's merge commit, which for a security update branched from `main` is `main`'s copy: a change to the step takes effect only once it ships in a release. The PR then rides the normal develop batch with auto-merge like any other; if its lockfile conflicts with `develop`, Dependabot rebases it.

**An agent cannot post a `@dependabot` command, and the failure is silent.** The agent's GitHub tooling injects separator characters into bot mentions, so the comment arrives mangled, Dependabot ignores it and nothing reports an error. **Do not retry the comment.**

What works instead, in this order:

1. **Check whether a rebase is needed at all.** It is only needed when the lockfile actually differs between `main` and `develop`: `git diff origin/main origin/develop -- package-lock.json composer.lock`. An empty diff means the PR's hunks apply to `develop` unchanged.
2. **If the PR is merely `behind`**, update the branch (`update_pull_request_branch`, the "Update branch" button). That is the whole fix in the common case.
3. **Only if the lockfile genuinely conflicts** does the rebase matter — ask the user to post `@dependabot rebase`, since `@dependabot recreate` from a mangled comment is not an option either.

**`develop` requires a branch to be up to date before merging.** So `behind` is the expected state for any PR that `develop` moved under: read `mergeable_state`, and treat `behind` as a step to take (step 2 above), never a state to wait out. This holds for every PR here, not only Dependabot's.

**Exception — genuine hotfix:** if the security fix is in a **runtime dependency** (shipped inside the plugin, not dev/CI tooling) *and* is severe enough to ship to production immediately, treat it as a hotfix (`hotfix/* → main`) instead of retargeting, then sync develop per `.claude/rules/release-and-deploy.md` "Sync `develop` with `main`". Dev/CI-only deps (`vitest`, `@vitest/coverage-v8`, `undici`, `js-yaml`, PHPStan, etc.) never qualify — they always ride the develop batch.

**That exception is unreachable through Dependabot today.** The plugin ships **zero** managed third-party runtime dependencies: `composer.json`'s `require` is `php` alone, `package.json`'s `dependencies` is empty, and `.distignore` drops both `/vendor` and `/node_modules` from the zip. So every package Dependabot can see is dev/CI-only, and the decision is mechanical — check `require` / `dependencies` and the answer falls out.

The flip side is the part that matters: **the code that actually ships is invisible to Dependabot.** The hand-vendored bundles in `libs/js/` — each named `<library>-<version>.<ext>` with its licence beside it as `<library>-<version>.LICENSE.txt`, and listed in `VendoredBundleInventoryTest` — are enqueued at runtime, inside the distributable, and in no manifest. A CVE in any of them will never open a PR here; it has to be noticed by a person, so what is running has to be readable off the tree (#1202).

**That is why the version lives in the filename and the path is built from the constant**, never from a literal: `FFC_PLUGIN_URL . 'libs/js/jspdf-' . FFC_JSPDF_VERSION . '.umd.min.js'`. The two halves then cannot drift — bumping `FFC_JSPDF_VERSION` without renaming the file 404s the script, which breaks PDF generation loudly. With a literal path the constant is only the `?ver=` argument, so the same bump silently serves the **old** bundle under a new cache key. One thing deliberately stays untouched: a vendored bundle's own `//# sourceMappingURL=` comment still names the upstream filename, because editing it would break byte-for-byte verification against upstream, which is the reason to vendor at all.

#### Release, hotfix, sync and deploy — `.claude/rules/release-and-deploy.md`

The release PR (`develop → main`), the hotfix flow, syncing `develop` with `main`, the branch rulesets, the testes deploy and its post-deploy smoke are in `.claude/rules/release-and-deploy.md`. It loads by itself when a session reads or edits a file under `.github/workflows/` or `.github/scripts/`; **read it before any release, hotfix, sync of `develop`, tag or deploy work**, which usually starts from a request rather than from one of those files. Two rules hold before you open it: **an agent never pushes a release tag** — it surfaces the tagging sequence for the maintainer to run, because the tag publishes the production zip — and **the `develop → main` PR stays draft until the maintainer confirms the production deploy**.

### Versioning

Three places carry the plugin version and must stay in sync:

1. `ffcertificate.php` plugin header — `* Version: X.Y.Z`. Parsed by WordPress core BEFORE PHP runs, so it must be a literal string.
2. `ffcertificate.php` PHP constant — `define( 'FFC_VERSION', 'X.Y.Z' )`. Source of `?ver=…` on every `wp_enqueue_*` call.
3. `readme.txt` `Stable tag: X.Y.Z`. Parsed by WordPress.org before PHP runs; also a literal string.

When changing the version, update all three in the same commit. `PluginIdentityTest` fails when they disagree, when the released version has no `## [X.Y.Z]` section in `CHANGELOG.md`, and when the PHP or WordPress floor in the header differs from `readme.txt`, `composer.json` (`require` and `config.platform`) or the `testVersion` / `minimum_wp_version` that `phpcs.xml.dist` judges the code against.

#### Patch vs. cache-bust-only releases

- A "real" patch release (any source-code change) consumes the next patch number: `6.6.2 → 6.6.3`.
- A **cache-bust-only release** (no functional change — exists purely to rotate the `?ver=…` asset cache key after a prior PR shipped an updated `.min.js` / `.min.css` without bumping the version) uses a 4th segment appended to the prior version: `6.6.2 → 6.6.2.1`. The next cache-bust sibling of the same minor would be `6.6.2.2`, and so on. WordPress's `version_compare()` and the plugin update flow both handle 4-segment versions without special-casing.
- Reason for the convention: a cache-bust release carries no new user-visible behavior, only a key rotation. Burning a real patch number on it would imply meaningful changes that aren't there.

#### When to bump

The trigger has not changed — bundled-asset changes still rotate the cache key. What changed with the develop branch workflow is **where the bump lands**:

- **PRs targeting `main`** (release PR `develop → main`, hotfix PR `hotfix/* → main`): bump `FFC_VERSION` in the same PR. The release PR consolidates every `assets/**/*.min.js`, `assets/**/*.min.css`, `templates/**.php`, and `languages/*.l10n.php` / `.mo` change from the develop batch under one version. Hotfix PRs bump their own patch number.
- **PRs targeting `develop`**: do **not** bump. Develop sits at the last released version (the cache key on the testes domain stays stable across the batch), and the testes site sidesteps it through the file-time versioning `SCRIPT_DEBUG=true` turns on (see `.claude/rules/release-and-deploy.md` "Deploy to testes"). Bumping per-PR on develop would consume version numbers that have no production analog.

The "Verify minified assets are up to date" CI job catches build freshness on both bases but does NOT enforce the version bump — that's still a human discipline on the release PR.

### CHANGELOG conventions

`CHANGELOG.md` follows Keep a Changelog. Per change:

- One entry under the top `[Unreleased]` section, grouped by heading (`Added` / `Changed` / `Fixed` / `Security` / `Removed` / `Deprecated`). Entries stay in `[Unreleased]` across PRs until the release PR renames the heading (`.claude/rules/release-and-deploy.md` "Release PR").
- **Always cite the issue/PR** (`(#NNN)` / `#NNN`). Every `[Unreleased]` bullet must carry a reference — the linked PR holds the granular detail.
- **Append the bullet at the END of its heading's list, never at a fixed point inside it.** Two concurrent branches still collide on `[Unreleased]` — two appends land on the same line — but the resolution is then always *keep both, in either order*, with nothing to judge. Order of arrival has no value anyway, because the release PR condenses the section by story.
- **No internal roadmap codenames** in the prose — no "Sprint N", "phase N", or letter-codes (`A6`, `B3`, `E5`, …). Describe the change itself and keep entries concise (one tight paragraph, not a wall of class-by-class text).
- Ordinary words that happen to look like codes — "A4" (paper size), "four-phase flow" (literal steps) — are fine; the rule targets roadmap taxonomy only.
- **Aim for ≤300 characters per bullet.** A *soft* target, not a CI gate — a bullet may exceed it when the detail genuinely earns the length (a breaking-change banner, a subtle regression), but prefer trimming first: the linked PR holds the granular detail.

  **Condense the section before the release PR when it needs it.** Two cheap signals say it does: a median bullet length well above the 300 target, and duplicate headings (`### Added` twice), the tell that batches were appended without anyone re-reading the section. Condense **by story, not by PR**, then prove nothing was lost by checking programmatically that every issue that delivered work is still cited; references that leave should only be precedents quoted in prose. `release.yml` publishes that section verbatim as the **public Release notes**, so it is what the user reads. The measurements behind this are in `docs/engineering/workflow-history.md`.

  **Three rules for the condensed section** (#2989, the 7.0.0 condensation took 121 bullets to 27):

  - **A large delivery gets its own `####` heading under Added**, and its bullets do not restate the context the heading already gives.
  - **A fix to something no release has shipped is part of its delivery, not a Fixed bullet.** Its reference joins the delivery's bullet. Fixed holds only fixes to what a release shipped, and ⚠ marks only what breaks something a release shipped.
  - **A published section is a record.** `release.yml` published it as a Release body an agent cannot edit, so an older version's section changes only to correct a fact, never to condense it.

### What not to do

- Do not amend or rewrite published commits on `main`. On `develop`, force-push is permitted only for the documented sync-with-main rebase (`.claude/rules/release-and-deploy.md` "Sync `develop` with `main`") — never to rewrite arbitrary history.
- Do not skip hooks (`--no-verify`) or signing.
- Do not bypass the coverage floor — bump it forward or restore the lost coverage. Never lower it — the sole exception is an honest re-measure after deleting covered **product** code (never tests); see "CI gates".
- Do not add new untested code paths in a coverage-aware PR; either cover them in the same PR or document the deferral.
- Do not target `main` directly from a feature PR. The only PRs that base on `main` are the release PR (`develop → main`) and hotfix PRs (`hotfix/* → main`).
- Do not bump `FFC_VERSION` in a **feature** PR that targets `develop` — the bump belongs to the release. (The lone exception is the dedicated `release: X.Y.Z` bump PR an agent uses to land the bump on `develop` when it can't direct-push; see `.claude/rules/release-and-deploy.md` "Release PR" → "Landing the bump on `develop`".)

---

## 2. Quality gates and testing

### CI gates (all gating, enforced on `main` and `develop`)

- PHP: PHPStan (level 8) · Row shapes (PHPStan level 9, reported for the classes that read `$wpdb` rows) · WPCS · PHPUnit (8.3/8.4) · PHPUnit in reverse order (8.4, see below) · Coverage ≥ floor (clover, env `COVERAGE_FLOOR_LINES` in `.github/workflows/ci.yml`).
- JS / CSS: ESLint (zero-error) · Stylelint (zero-error) · Vitest + coverage ≥ floor (env `JS_COVERAGE_FLOOR_LINES` in `.github/workflows/lint.yml`).
- Misc: CodeQL (javascript) · Composer audit · Review dependency changes · Verify minified assets are up to date · **Fresh install (PHP 8.3)**, on the latest WordPress and on the declared floor — see below.

**The browser smoke is an alarm until it has a clean record (#3311).** `.github/workflows/browser-smoke.yml` seeds a fresh WordPress with `.github/scripts/browser-smoke/seed.php` and drives Chromium through `smoke.mjs`: a certificate form must produce a PDF, the certificate must verify from the success card's link, a slot must book, and an uncaught exception or a console error from a script under `wp-content/plugins/ffcertificate/` fails it. It runs on every pull request and is not a required check, because a browser job can fail for reasons of its own; make it required here and in the ruleset together. The visitor pre-flight baseline (`.github/scripts/preflight-e2e/`) is a different thing: a record for one install, run by hand.

**The suite runs in three orders, and only two of them gate (#2197).** The shards run it in the declared order. `PHPUnit (PHP 8.4, reverse order)` runs the whole suite in one process with `--order-by=reverse` and gates, because the suite must pass reversed (#2123). It is one process, not a shard, because reversing a subset only reorders within it. `.github/workflows/suite-order.yml` runs it with `--order-by=random` on every push to `develop`, weekly and on demand, and never on a pull request: it is an **alarm, not a gate**, because a fixed order can only ever show the dependencies it happens to break, while a random one finds new ones at a moment unrelated to the change in front of it. A failure opens an issue carrying the seed; replay it with `vendor/bin/phpunit --order-by=random --random-order-seed=<seed>`, find the pair, and fix the test that reads state it did not set. Whether the random run should gate is decided later, from its record. **A scheduled alarm runs weekly, on Saturday at 04:00 Brasília** (`0 7 * * 6`, #3296), an hour nobody is likely to be changing code, so it never lands on someone's work. **Its failures become issues, never fixes:** the alarm opens one per failing test, or comments on the open one, and each is fixed later in its own pull request, one at a time.

The same gates run on PRs to `develop` and on the release PR `develop → main`. Develop must stay deployable to the testes site, so we don't relax gates there — a green develop is the precondition for opening the next release PR.

The coverage floors are ratcheted upward in the PR that delivers the gain — never lowered. The comment block above each `*_FLOOR_LINES` keeps the audit trail.

**One exception — code deletion.** Removing well-covered **product** code (never tests) can legitimately drop the line-% because high-coverage lines left the denominator — that is not a regression to restore. When a deletion PR lowers the measured coverage, an honest re-measure of the floor down to the new figure is allowed, provided the `*_FLOOR_LINES` comment block records the deleting PR and the new baseline. This is the *only* case the floor may move down; deleting or weakening tests to relax it never qualifies.

**The floor rule is shared by the four plugins** (Free Form Certificate, Total Mail Queue, Email Signature Generator, Institutional Email) and by Site PWA: **a floor is the highest of 90%, the measured figure minus 5 points, and its current value.** So it is never below 90%, never more than 5 points behind what is measured, and never lowered except by the deletion re-measure above. The 5-point buffer absorbs v8/clover run-to-run jitter and the sharded phpcov merge, which runs a little under a single-process measure, so the gate does not flake on fractional swings. Raise the floor in the PR that delivers the gain, and only once the figure CI measured is above it — never above the lowest run actually observed. It applies to both `COVERAGE_FLOOR_LINES` (PHP) and `JS_COVERAGE_FLOOR_LINES` (JS).

### The guards

Every guard below runs inside the PHPUnit gate above, except the two that need a database and live in the `fresh-install` job. Each exists because a defect had already shipped. What each one cost to find, and the measurements behind its design, are in `docs/engineering/guards.md` (schema guards: `docs/engineering/schema-and-migrations.md`); read a guard's entry there before changing its scan.

Two properties they share, and both are load-bearing. Every one carries a **self-check that fails when its own scan collapses** — an empty result must never read as clean (#1071 / #1094). And every one **sees presence, never truth**: a wrong reason in an allowlist passes, an assertion against the mock that supplies the value passes. Crossing the boundary a guard mocks is what the `fresh-install` job does for schema, and what a render does for CSS.

**A seam is worth a guard by what its contract is made of, not by how much it hurts (#1525).** A number or a name declared on both ends — an `accepted_args`, an AJAX action, an option key — is cheap to guard and worth it (`ZeroArgHookArityTest`, `AjaxWiringTest`). The shape of an object crossing PHP and JavaScript is not: a regex cannot follow JS scope, and a scan at that false-positive rate gets allowlisted into silence. The localized-payload and `data-ffc-*` seams were both measured and came back with no live defect; do not re-run either census on a hunch.

**A self-check is worth what it is tight to, and a floor loosens on its own as the population grows (#1428).** Reach for these shapes in this order:

1. **PREFERRED, when a non-empty frozen register exists — an exact comparison against it** (`assertSame` against the baseline). A shrink-only ratchet is itself the detector: a scan that loses files loses a baselined entry. A register driven to zero gives this up and owes an explicit self-check instead.
2. **PREFERRED, when there is no register — an independent recount** by a different traversal (`scandir` against `RecursiveIteratorIterator`, or against `glob`), as `ActivatorSqlTest` does. Where the scan filters, the recount repeats the filter and the two can drift; prefer it anyway, because a drifting recount fails while a decaying floor goes quiet.
3. **ACCEPTABLE, only when repeating the filter would be dishonest — a floor stated as a share of an independently counted population.** It has constant slack rather than growing slack; never use it to soften a comparison that could have been exact.
4. **LAST RESORT — naming a single deep member** the scan can least afford to miss (`PhpcsSuppressionTest` names `uninstall.php`). When that member legitimately leaves, the guard fails and asks to be re-pointed.

**NEVER a bare floor.** An absolute floor decays as the population grows past it. A share derived from the scan's own count detects nothing, because halving the scan halves numerator and denominator together. An audit that halves a population to test any of this must prove the population actually shrank: a one-element `glob` halved is still itself. Re-run that census as a one-off when the guard population grows, never as a gate.

**What each guard enforces** — the rule only. How each scan works, its traps, its self-check and how to regenerate its register are in `.claude/rules/guards.md`, which loads with any file under `tests/` or `.github/scripts/`; **read the guard's entry there before changing its scan or its register, or when it fails**.

- **Module-boundary guard** (`ModuleBoundaryTest`) — the cross-module dependency graph of `includes/` only shrinks; a new edge is justified or routed through a facade, two modules that depend on each other are a cycle frozen in their own register, which only shrinks too (#3025), and Core, the bottom layer, depends on no module but the listed ones (#3028).
- **Fresh-install gate** (CI job `fresh-install`) — activation into an empty database creates exactly what `uninstall.php` declares, both ways, and uninstall leaves nothing. **Never run the job's uninstall step against a symlinked checkout**: it deletes the repository.
- **dbDelta idempotence gate** (same job) — every `CREATE TABLE` replays through `dbDelta()` with no change: write display widths (`int(10) unsigned`), declare `longtext` never `json`, and declare the index the code actually creates. It blocks at zero.
- **Schema-agreement guard** (`SchemaAgreementTest`) — a table's `CREATE TABLE` and its `add_columns_if_missing()`, and every class declaring the same table, name the same columns and keys.
- **Vacuous-test ratchet** (`AssertionCoverageTest`) — a new test method verifies something.
- **Data-layer ratchet** (`DataLayerWpdbTest`) — a file outside the data layer (a `*Reader`, `*Writer`, `*Repository`, `*Query`, `*Activator` or a migration) that uses `$wpdb` is frozen in a register that only shrinks, each entry with its reason of a known kind; a new query goes to the Reader, and a transaction goes through `Core\DatabaseTransaction` (#3030, #3050).
- **AJAX wiring guard** (`AjaxWiringTest`) — every registered handler is referenced, every requested action is registered, every `ffc_*` option read has a write path; an action that lost its caller is deleted, not allowlisted.
- **CSS namespace ratchet** (`CssNamespaceAnchorTest`) — every selector names something the plugin owns; a name that must be unique is renamed, not anchored.
- **Page-scope guard** (`AdminPageScopeTest`) — every `div.wrap` of ours carries `ffc-admin-page` and one registered `ffc-page-<slug>`.
- **Component-ownership guard** (`StylesheetOwnershipTest`) — a class declared bare in two sheets needs a dependency edge between them; the fix for a collision is a module-specific name.
- **Suppression guards** (`PhpstanSuppressionTest`, `PhpcsSuppressionTest`) — `@phpstan-ignore <id>` with a reason, never `-next-line`; a `phpcs:` annotation names its sniff and carries `-- reason`; a file-level `DirectDatabaseQuery` disable covers only `ffc_*` tables.
- **Comment-language guard** (`CommentLanguageTest`) — no Portuguese comment or i18n source string.
- **Catalogue-agreement guard** (`TranslationCatalogueAgreementTest`) — the `.po`, `.mo` and `.l10n.php` agree; recompile with `php .github/scripts/ffc-compile-translations.php`, never hand-edit.
- **Source-coverage guard** (`TranslationSourceCoverageTest`) — every source string has a translated entry in the `.po` and the `.pot`, and every entry has a call site.
- **Schema-reachability guard** (`ActivatorSchemaGuardTest`) — every table has a declarer the `Loader` reaches, because activation runs on activation only.
- **Schema-revision register** (`SchemaRevisionRegisterTest`) — a schema change ships with a `SCHEMA_REVISION` bump.
- **Inline-style ratchet** (`InlineStyleTest`) — no new CSS outside a stylesheet without a listed reason ("Inline CSS" below).
- **Core-button-class ratchet** (`CoreButtonClassRatchetTest`) — no WordPress core button class or `submit_button()` in our markup ("Buttons" below).
- **Native-dialog guard** (`NativeDialogGuardTest`) — no `alert()` / `confirm()` / `prompt()`: `FFC.confirmDialog()`, `FFC.adminNotice()`, `FFC.say()`, `FFC.reloadWithNotice()`, or `data-confirm`.
- **Documentation-coverage guard** (`DocumentationCoverageTest`) — every Settings tab and module has a documentation topic in the index.
- **Deprecation-due guard** (`DeprecationDueTest`) — every deprecation call carries `@removal X.Y.Z`, and the build fails when the version reaches it ("Deprecation cycles" below).
- **Asset-handle guard** (`AssetHandleUniquenessTest`) — one file, one handle; one handle, one declaring class.
- **Process-isolation guard** (`ProcessIsolationScopeTest`) — a test that runs in its own process says why beside the annotation, and the registers only shrink.
- **Bootstrap-constant guard** (`BootstrapConstantRedefinitionTest`) — no test file redefines a constant the bootstrap defines.
- **Fake-credential guard** (`FakeCredentialStandardTest`) — every credential-like literal in tests, scripts and workflows starts with `fake-`.
- **Instruction-file reference guard** (`ClaudeRulesReferenceTest`) — every rule file is path-scoped to files that exist, `CLAUDE.md` names every rule file, skill and agent, an agent's model is a valid one, and every `` `file` "Section" `` reference resolves, the skills' and agents' included.
- **Naming-convention guard** (`NamingConventionTest`) — hooks, options, shortcodes, meta keys and the REST namespace are `ffc_` / `ffc/v1`; the one browser global is `window.FFC`; `ffcertificate` stays only where it names the plugin itself.
- **Inline-handler guard** (`InlineEventHandlerTest`) — no `onclick=`-style attribute: a `data-ffc-*` attribute and one delegated listener.
- **File-naming guard** (`FileNamingTest`) — one declaration per file, named `class-ffc-<kebab>.php` (or `interface-…`), loaded only by the autoloader.
- **Template-loader guard** (`TemplateLoaderTest`) — every file under `templates/` has a loader.
- **Distribution-root guard** (`DistributionRootTest`) — the root entries that survive `.distignore` are exactly the listed ones, and the release workflow's staging directory is excluded; a new root file is either listed or excluded.

### Config-level exclusions — `.claude/rules/lint-config.md`

The audited verdicts on rules switched off in `phpcs.xml.dist`, `phpstan.neon.dist`, `phpunit.xml.dist` and `.stylelintrc.json` (why `UnusedFunctionParameter`, `CommentedOutCode` and two Stylelint rules stay off, and why the `views/` carve-out is markup-only) are in `.claude/rules/lint-config.md`. It loads by itself when a session edits one of those files; **read it before switching a rule back on or widening an exclusion**.

### Test infrastructure

The rules for writing and debugging tests — the PHP and JS harness, jsdom, Patchwork and Brain\Monkey stubs and the order-dependence they cause, the pcov preload, clock reads, the coverage scope of `templates/` and the tab-indented `tests/` — are in `.claude/rules/tests.md`. It loads by itself when a session reads or edits a file under `tests/`; **read it before writing a test from anywhere else**. The rules below stay here because they apply before every push and to product code.

- **Running the suite locally.** The full suite runs in CI, not here. Before a push, run the touched tests with `vendor/bin/phpunit --filter <Test>`, the guards the touched paths name, `vendor/bin/phpstan analyse --no-progress <path>` and `vendor/bin/phpcs --standard=phpcs.xml.dist -q <files>` (auto-fix with `vendor/bin/phpcbf`). The whole suite (~10 min) is CI's job: its shards and the reverse-order run gate the merge, so a local copy adds minutes and no evidence, and in a worktree whose `vendor/` is a symlink it loads files from two checkouts and fails for reasons of its own. Run it locally only to reproduce a failure CI reported — an order-dependent one is diagnosed as `.claude/rules/tests.md` describes. pcov (`apt-get install -y --no-install-recommends php8.4-pcov`) is needed only to measure coverage.
- **PHPStan/phpdoc idioms.** Put `@phpstan-type` on the **class** docblock (not the file docblock); consumers use `@phpstan-import-type X from Y` on their own class docblock. Avoid `@todo (` and other `@tag (` openings — phpdoc parses the `(` and errors; use prose instead.

**A test is seen to fail before it is trusted.** A new test is checked against the code it covers: break that line (drop the guard, flip the comparison, change the constant), run the test and see it fail, then restore the code and see it pass. The PR's Tests section says what was broken and which test caught it. When a change touches existing code, break the changed lines the same way, and a test that stays green is fixed in the same PR; the rest of the suite is not rewritten for its own sake. Two judgements keep this honest: a change that alters no behaviour (an equivalent mutant) is not a gap, and a value is pinned as a literal only when the number is a decision someone made (a 5-minute window, a 25-second timeout), never to freeze an incidental one.

### Build & assets

When editing assets that ship to the browser, rebuild the minified bundles so the matching `*.min.*` files stay in sync — the `Verify minified assets are up to date` CI job fails otherwise, including for a new `.min` that was never committed. No source map is built: none ships (`.distignore`), and `SCRIPT_DEBUG` serves the readable source, so a `sourceMappingURL` comment only pointed browsers at a file that is never there (#2344):

- **JS** → `npm run build:js` (regenerates `assets/js/*.min.js`).
- **CSS** → `npm run build:css` (regenerates `assets/css/*.min.css`).
- Both at once → `npm run build`.

---

## 3. Architecture and patterns

### Repository pattern (Reader/Writer split)

Data-access classes are split read-side vs write-side. Two shapes — pick by whether the repo needs multi-statement transactions:

- **Static repos (the common case).** Reads live in `*Reader`, writes in `*Writer`; both `use \FreeFormCertificate\Core\StaticRepositoryTrait` and return the **same** `cache_group()`, so a write invalidates the caches a read populated. **Callers call `*Reader::` / `*Writer::` directly — there is no façade.** The nine static façades (`CustomField`, `Audience`, `AudienceBooking`, `RecruitmentCall`/`Candidate`/`Notice`/`Adjutancy`/`Reason`, `ReregistrationSubmission`) were retired in #563 B3-A (#594). The row-shape `@phpstan-type` and any public constants (field-type lists, status sets, default colors, …) live **on the Reader** as the canonical home; consumers do `@phpstan-import-type … from …Reader`.
- **Instance repos.** `AppointmentRepository`, `SubmissionRepository`, `UrlShortenerRepository` are kept as thin façades that `extend AbstractRepository`, compose a `*Reader` + `*Writer` in the constructor, and expose the inherited generic CRUD. They are the **transactional aggregate root**: `begin_transaction()` → `FOR UPDATE` read → write → `commit()` run on the one shared global `$wpdb` the façade/reader/writer all bind. **Do NOT retire these into separate call sites** — that coherence is the whole point (deliberate B3-A decision; reiterated in each class's docblock).

**Legacy third shape — single-class instance repos (not a template for new code).** Four older classes `extend AbstractRepository` directly for the inherited generic CRUD + cache helpers (implementing only `get_table_name()` / `get_cache_group()`), with **no** `*Reader`/`*Writer` split and **no** transactions: `CalendarRepository`, `BlockedDateRepository` (`ffc_self_scheduling_*`), `FormRepository` (`wp_posts` metadata), `UserProfileRepository` (`ffc_user_profiles`, extracted from `UserManager`/`UserCreator` in #340). They are neither the static pattern nor transactional aggregate roots — they predate the static-default guidance and are **left as-is** (converting them to static would be pure namespace churn against the module-boundary baseline for zero functional gain). So the `extends AbstractRepository` census is 13 classes = these 4 + the 3 transactional façades + their 6 composed `*Reader`/`*Writer` halves. Don't cite these four as examples of the instance-façade pattern, and don't add new ones — new data-access code still follows the static default below.

When splitting or adding a repo, default to static; reach for the instance-façade only when callers need a read-modify-write transaction. A service that keeps several static Writers consistent opens its transaction with `Core\DatabaseTransaction::begin()` / `commit()` / `rollback()` instead of sending the statements itself, and the instance façades' `begin_transaction()` / `commit()` / `rollback()` delegate to it (#3030). It counts nested calls per connection, because `START TRANSACTION` inside an open transaction commits it silently in MySQL and MariaDB: only the outermost level opens and closes, and an inner `rollback()` makes the outer `commit()` roll back and return false. **Test note:** a caller's alias mock that stubs both reads and writes must become **two** alias mocks — one on the `*Reader`, one on the `*Writer` — or the write call hits the real (un-mocked) class.

### Module bootstrap (per-module loaders)

Each feature module exposes a single bootstrap entry point — a `*Loader` class whose `init()` wires the module's runtime classes — so the orchestrator (`Loader::init_plugin()`) touches **one symbol per module** instead of newing-up its internals inline. This keeps `Loader` a thin composition root and narrows the `Root → <module>` dependency surface (#563 B3 coupling reduction). Current loaders: `AdminLoader`, `AudienceLoader`, `RecruitmentLoader`, `UrlShortenerLoader`, `ReregistrationLoader`, `SelfSchedulingLoader`, `DateMessagesLoader`.

Pattern: `init()` runs the module's wiring in its original order, gating admin-only pieces behind `is_admin()`; held-alive instances are kept as `protected` properties (so PHPStan doesn't flag them write-only); fire-and-forget `::init()` / one-shot `new` calls need no property. Pin the wiring with a `*LoaderTest` (overload/alias-mock the wired classes; assert each is constructed / `::init()`-ed) carrying `@covers`. The existing loader tests also carry a `class_exists()` pcov-preload in `setUp()`; a new one does not need it — see the pcov `class_exists()` preload rule in `.claude/rules/tests.md`.

**Only extract genuine module bootstrap.** A loader is worth it when the `Root → module` edge is *bootstrap wiring* (instantiating the module's runtime classes). It is NOT worth it when the edge is *orchestrator-level lifecycle* — role/capability registration & migration (`RoleRegistrar` / `CapabilityManager` / `CapabilityMigrator`), cron-event registration, or activation/upgrade `maybe_migrate()` — which legitimately belongs to the orchestrator. Extracting those into a "loader" would be indirection that narrows nothing (the bad-facade trap; see "Repository pattern" for the same principle).

**Shared script registration is not the orchestrator's either** (#1924). `Core\AssetRegistry` registers `ffc-core` (with `ffcCoreConfig`), the field behaviours, the front-end helpers (`ffc-rate-limit`), the captcha and the dynamic fragments, on the front end and at priority 1 of every admin request; `Loader` only calls its `init()`. **Every script more than one site enqueues lives in its `SCRIPTS` map too** (#1931) — path and dependencies, once — and a site names it with `AssetRegistry::enqueue_scripts( 'handle' )`, which registers the handle and the shared scripts it depends on before enqueuing, so it works before the registration hook has fired. WordPress keeps whichever registration comes first, so a source restated at each call site drifts in silence. A dependency only one screen needs (the form editor's field builder ahead of `ffc-admin-js`) is enqueued first by that screen, never added to the map. **Shared stylesheets follow the same rule** through `AssetRegistry::enqueue_styles( 'handle' )`, whose cases are literal `wp_enqueue_style()` calls rather than a map, because the stylesheet guards read the dependency graph off those calls. The palette stays `AssetHelper::enqueue_common_style()`, its single declaration, which the caller enqueues first. A stylesheet does not share a handle with a script of the same name — it takes a `-css` suffix (`ffc-audience-css`): the registries are separate, but one name for two files costs a lookup at every site.

**Documented exception — UserDashboard has no loader (deliberate, B3 phase 2).** Its only bootstrap wiring is a few `::init()` calls (`AccessControl`, `IdentifierLogin`, `UserCleanup`), left inline in `Loader`. The bulk of its `Root → UserDashboard` surface is capability/role lifecycle (`RoleRegistrar` / `CapabilityManager` / `CapabilityMigrator`) invoked from `Loader::register_ffc_roles_safe()` / `ensure_*_caps()` — orchestrator responsibility, not module bootstrap. A `UserDashboardLoader` would move those lines without shrinking the edge, so it was intentionally skipped.

### Shared-service module directories

A few `includes/` modules are small, single-purpose service buckets whose names are generic enough to invite drift. Keep each scoped to its stated purpose — do NOT let it become a "misc" drawer, since renaming to a crisper namespace later would ripple through the module-boundary baseline, every `use` / `@covers` / alias-mock and the autoloader for only a cosmetic gain (the same namespace-churn cost as any cross-module move). The guard is scope discipline, not a rename:

- **`services/` (`\Services`)** — user-centric query/identity services only (`UserService`, `UserIdentifiersQueryService`). A service that isn't about users belongs in its own domain module, not here.
- **`integrations/` (`\Integrations`)** — adapters to *external* systems (`EmailHandler` → SMTP, `IpGeolocation` → geolocation API). A class with no outbound/external dependency is not an integration.
- **`scheduling/` (`\Scheduling`)** — cross-cutting scheduling-domain services shared by the self-scheduling and audience features (`DateBlockingService`, `WorkingHoursService`, `IcsGenerator`, `SchedulingMailer`, and `CalendarSessions`, which the receipts, the verification page and the REST API read too). Distinct from the `self-scheduling/` and `audience/` feature modules and from the "Scheduling" admin menu: feature UI/handlers go in those modules; only shared scheduling logic lives here.

### Form settings come from post meta — no plugin cache in front (#2241)

A form's settings (`_ffc_form_config`, `_ffc_form_fields`, the background) are read with `get_post_meta()`, through `FormRepository::getConfig()` / `getFields()` where a repository is in hand. **Do not put a plugin cache in front of them.** WordPress already caches post meta for the request and, with a persistent object cache, across requests, so a second copy saves no query and adds an invalidation duty: the plugin's own settings cache in `FormCache` was retired for exactly that (#2241, #2552). What stays in `FormCache` is the page-cache purge (`purge_page_cache()`, `purge_external_caches()`, `purge_all_pages()`), which is a different job: telling third-party page caches that the page embedding a form changed. The class keeps its name because a rename would ride every call site for nothing; the name is the known lie, recorded here.

### Email architecture (one pipeline — #662)

Every plugin-composed email flows through **one shared pipeline**; never hand-roll a chrome, a transport, or an inline body. When adding or touching an email:

1. **Compose the email body only** (the inner content). Resolve placeholders with `Core\TokenResolver::resolve()` (`{{token}}`) — never hand-rolled `str_replace`.
2. **Wrap in the single configurable chrome**: `EmailHelperTrait::ffc_email_document( $body, array( 'recipient' => $to ) )`. The chrome (header/body/footer/wrapper) is admin-configurable via `Core\EmailTemplateOptions` (the "Email Model" box, Settings → SMTP) and rendered by `templates/emails/layout.php` (table-based, inline styles for Gmail/Outlook). There is exactly **one** chrome — `SchedulingMailer::wrap_html` and the per-email cards were retired.
3. **Send through the chokepoint** `Core\EmailService::send()` (or `EmailHelperTrait::ffc_send_mail()`, which sets `text/html`). Never call `wp_mail()` directly. The global "disable all emails" kill-switch is enforced **inside** `EmailService::send()` — do **not** re-gate it caller-side.
4. **Default bodies live in files**, one per case, under `templates/emails/`. Return-array files (`return array( 'body' => __( … ) )`, loaded via the allowlisted `Core\EmailTemplates::load()` / `::body()`) for token/editable-default bodies; echo partials (via `ffc_render_email_partial()`) for handler-built ones. **Never build email HTML inline in a handler class** — extract it to a `templates/emails/*.php` file.
5. **Editable emails edit the body only, never the chrome.** Use `wp_editor` (TinyMCE) + a "Restore Default Text" button wired by the generic `assets/js/ffc-email-restore-default.js` (`data-editor` + `data-default-key`; default supplied via `wp_localize_script['ffcEmailRestoreDefaults']`). A message may still style its own **body cell** (background image, fallback and text colours, a text column) by passing `body_appearance` from `Core\EmailBodyAppearance::document_args()` to the layout (#1660); an empty appearance renders byte-for-byte as before, and the header and footer never take it.
6. **Surface the P5 notice**: `Core\EmailDisabledNotice::render()` at the top of any admin surface that edits an email.

**When consolidating or auditing, grep every send site** (`EmailService::send` / `ffc_send_mail` / `wp_mail(`) and confirm none bypasses `ffc_email_document` — the #662 audit found emails the roadmap table had missed (a plain-text calendar-deletion cancellation, two admin notifications). WordPress-core emails (`wp_new_user_notification`, password resets) are out of scope — they use WP templates, not our chrome.

### CSV export architecture — `.claude/rules/csv-export.md`

Every plugin CSV export goes through one source contract with two delivery adapters (#772): never hand-roll `header()` / `fopen('php://output')` / `exit`, an AJAX job loop or a temp-file scheme. A bounded output implements `SyncSourceInterface`; a data export of unknown size implements `BatchedExportSourceInterface` and registers in `Core\SourceRegistry` from the module's bootstrap. The contract, the keyset rule, the front-end driver and the PII-on-disk decision are in `.claude/rules/csv-export.md`, which loads with the export sources, the two engines and `ffc-batched-export.js`; **read it before adding or changing an export from anywhere else**.

### Batched migrations — what makes a batch stop (#1378)

A migration card runs its batch again and again until the batch reports it did nothing. So **termination is a property of what `execute()` counts**, and counting the wrong thing produces a loop that no test sees and no gate catches, because everything involved is individually correct. The incident that set this rule (a card that processed the same ten accounts about 185 times) is in `docs/engineering/schema-and-migrations.md`.

**Count what changed, never what was selected.** A cursor-free batch terminates only when its processing provably negates its own pending predicate, and nobody can keep proving that for every future edit. With the counter on changes, a batch that changes nothing returns zero and stops, whatever the predicate later drifts into. The trap that defeated the predicate is worth knowing: a role's capabilities live in the `wp_user_roles` option, while a user's `wp_capabilities` meta carries only the role name plus per-user grants, so a `LIKE` over that meta cannot see a capability `has_cap()` resolves through a role.

Every strategy must be safe by one of three means, and they are not interchangeable:

- **A cursor or keyset** (`identity_normalization`, the key rotations, `identity_index_backfill`) — advances whatever the work does.
- **A write that negates the predicate, counted only on a successful write** — the retired `cpf_rf_split` filtered on `cpf_rf_hash IS NOT NULL`, wrote `NULL` into that column, and incremented only when `update()` succeeded. Both halves are needed.
- **An explicit visited register** — the key is recorded even when the item fails, so progress does not depend on success.

**A scan that read nothing must never render as clean.** `IdentityCheckDigitScan::check_digit_failures()` returns failures only, and returns none both when no store carries the columns it needs and when nothing decrypts — the ordinary state of a staging site whose key does not match the data. A screen that reports an absence off an empty list is claiming something it never measured. The rule binds any surface that reports an absence, not only CI.

### Captcha architecture — `.claude/rules/captcha.md`

Every public form is guarded by a honeypot plus an ALTCHA challenge, which runs only in a secure context: a site not served over HTTPS (or from `localhost`) has no challenge, and its public forms refuse with a message (#1053, #3300, #3304). **Never verify or render a challenge directly**: go through `Core\Captcha\CaptchaProviderInterface`, whose `verify()` spends the challenge and `peek()` only checks it, and bind every challenge to a `CaptchaContext` taken from what the request acts on, never from the proof. The contract, the HTTPS refusal, the ALTCHA facts that cost time to rediscover and the bounded settings are in `.claude/rules/captcha.md`, which loads with `includes/core/captcha/` and the captcha scripts; **read it before touching a form's security fields from anywhere else**.

### The Site PWA contract — `.claude/rules/pwa-contract.md`

This plugin is the first consumer of Site PWA (`rpgmem/site-pwa`), and the two meet in PHP: this plugin hooks into the app's `site_pwa_*` action and filters to register its screens and to offer its look (`Shortcodes\AppLook`, #2873). Both sides are defensive, so **a rename here breaks the app in silence**. The contract, the `$api` versioning rule and what a change on this side requires are in `.claude/rules/pwa-contract.md`, which loads when a session works in the files on this side; **read it before renaming anything it names from anywhere else**. `SitePwaContractTest` pins this side and cannot see the other repository; `.github/scripts/site-pwa-integration-check.php` runs both plugins together, in both repositories' CI and after both testes deploys.

### The WaitCast contract — `.claude/rules/waitcast-contract.md`

WaitCast (`rpgmem/waitcast`) meets this plugin through hooks in both directions: it reads Personal Calendars bookings through the `ffc` booking source, receives Date Messages announcements on its panels, resolves accounts through `ffc_resolve_identity_user`, writes its audit entries into the activity log, reads the public audience schedules, the holidays and Dark Mode, and copies `Core\Icons`. Both sides are defensive, so **a rename on either side breaks the other in silence**. The inventory of every contract point and what a change requires are in `.claude/rules/waitcast-contract.md`, which loads with the files on this side; **read it before renaming anything it names from anywhere else**. `WaitCastContractTest` pins this side; `.github/scripts/waitcast-integration-check.php` runs both plugins together in both repositories' CI (#3290).

---

## 4. Stylesheets and theme

The plugin is a **guest in someone else's document** — the site's theme owns `<html>` on the frontend, WordPress owns it in wp-admin — and almost everything below follows from that one fact. It is its own section because "Architecture and patterns" is about how the PHP is composed and this is about what reaches the browser; a reader answering a question about repositories, email or CSV does not need the stylesheets, and a reader answering one about a selector should not have to find it inside a section named for something else.

The rules that only matter while writing CSS — **how many sheets there are and why**, **how a class is named**, **how a rule is scoped to a screen** and **how colour works** — are in `.claude/rules/stylesheets.md`, which loads when a session works in `assets/css/`. The rules that also govern markup written in PHP and JS — **how an icon is drawn**, **how a choice is drawn**, **how an action is drawn**, **how an admin screen is laid out**, and **when CSS may stay inline** — are summarised below and detailed in `.claude/rules/components.md`. Each states a standing decision; the two most often re-proposed, "adopt BEM" and "collapse the sheets into a bundle", are answered in `.claude/rules/stylesheets.md` from what was measured rather than from scratch. The measurements and renders behind them are in `docs/engineering/css-measurements.md`.

### The CSS-only rules live in `.claude/rules/stylesheets.md`

**Stylesheet architecture** (one sheet per screen, no reset, no bare element selectors, how sheets depend on `ffc-common`), **naming and composition** (the `ffc-` prefix, states as `is-`/`has-`, renaming a class only as far as its emitters can be found), **page scope on the admin `wrap`** (`ffc-admin-page` + `ffc-page-<slug>`) and the **theme** (one palette in `ffc-common.css`, dark mode as an override, zero `prefers-color-scheme`, the contrast guards) are in `.claude/rules/stylesheets.md`. It loads by itself when a session reads or edits a file under `assets/css/`; **read it before changing a selector, a token or a colour from anywhere else**.

**What each component family requires** — the rule only. The helpers, the categories, the states and the reasons are in `.claude/rules/components.md`, which loads with any file under `includes/`, `templates/` or `assets/`; **read it before drawing an icon, a choice, a button or an admin screen from anywhere else**.

- **Icons** — every icon comes from `Core\Icons` (`Icons::svg()` or a `.ffc-icon-<class>` class); a new one joins the registry first. No inline one-off `<svg>`, emoji, new dashicon in our component, icon font or vendored icon bundle.
- **Controls** — a setting with a few values is a toggle (`AdminUI::render_toggle()`), steps (an ordered scale), a segmented control (2 to 6 with no order) or a `<select>`, chosen by what the values are.
- **Buttons** — every action is a `.ffc-btn` of a category (`primary`, `neutral`, `create`, `caution`, `danger`) with a `Core\Icons` class, through `Core\Button` or `FFC.button()`; no WordPress core button class in our markup, and on/off is a toggle, not a pair of buttons.
- **Admin layout** — every admin screen is a module dashboard, a section page, an editor or settings screen, or a simple edit screen, reading the layout tokens; content takes the width left beside the menus.
- **Inline CSS** — a rule belongs in the sheet the screen enqueues, never in `style=""`, except the short list `InlineStyleTest` freezes.

## 5. Domain conventions

### Date / time storage convention

Two categories. Pick the right one when adding a new column or touching an existing one — see #249 for the migration roadmap that retires the mixed pre-#244 patterns.

#### Category A — **Instants** (a moment in physical time)

Things like "the user submitted this form at X", "the admin called this candidate at Y", "this audit row was written at Z". Use these rules:

- **Schema**: `BIGINT UNSIGNED`.
- **Write**: store `time()` (PHP) — returns UTC unix seconds by construction, independent of `date.timezone` or the WP TZ setting. Never `current_time('mysql')`, which respects WP TZ and produces a string that drifts when the admin changes their site timezone.
- **Read**: pass straight to `DateFormatter::format_datetime($ts)` or `wp_date($fmt, $ts)`. Both apply `wp_timezone()` to render. Changing the WP TZ re-renders correctly with no data migration.
- **Compare**: ints compare directly — `WHERE ts > UNIX_TIMESTAMP(NOW())`, `BETWEEN ? AND ?`, `ORDER BY ts DESC`. No `STR_TO_DATE`, no `FROM_UNIXTIME` in the predicate.
- **PHPDoc**: `@var int Unix UTC timestamp (seconds since epoch).`

Existing examples: the Public Operator Access audit ring buffer (`entry['ts']`) was unix int from day one — that's why the only TZ bug that ever appeared there (#247) was a rendering choice (`gmdate` → `wp_date`), never a storage issue.

##### Category A exception — housekeeping timestamps

`created_at` / `updated_at` columns that are (1) MySQL auto-managed via `DEFAULT CURRENT_TIMESTAMP` (and `ON UPDATE CURRENT_TIMESTAMP`), or (2) PHP-managed but never rendered to end users, stay as DATETIME.

Rationale: these are audit / sort columns only — they never reach a display path that would surface TZ drift. BIGINT UNSIGNED would force PHP responsibility for every INSERT/UPDATE site (MySQL cannot `DEFAULT CURRENT_TIMESTAMP` on BIGINT) with no user-facing benefit.

Current inventory (point-in-time snapshot — re-verify a column against the live schema before relying on its row here):

| Table | Pattern | Notes |
| --- | --- | --- |
| `ffc_reregistration_submissions` | P1 (MySQL auto) | `ORDER BY created_at` in repository |
| `ffc_recruitment_*` | none: Category A since #2679 | every timestamp column of the module (`created_at` / `updated_at` on the seven tables that have them, the notice's `opened_at` / `closed_at`) is an instant; the list tables and the candidate edit page show them |
| `ffc_audience_*` | P1 (MySQL auto) | `ffc_audience_bookings` left this category in #2243: its `created_at` and `cancelled_at` are Category A instants |
| `ffc_short_urls` | none: Category A since #2337 | `created_at` and `updated_at` are instants (the duplicates alert and the CSV show them, the cleaner compares them); table name is `ffc_short_urls` (not `ffc_url_shortener`, which is only an option-key/meta-box id prefix) |
| `ffc_rate_limit_*` (3 tables) | P1 (MySQL auto) | — |
| `ffc_custom_fields*` (3 tables) | P1 (MySQL auto) | — |
| `ffc_self_scheduling_*` | P3 (hybrid: `created_at` auto, `updated_at` PHP) | `ffc_self_scheduling_appointments` left this category in #2679: its `created_at` and `updated_at` are Category A instants (the receipt, its PDF, the verification page, the admin list and the CSV show them) |
| `ffc_activity_log` | none: Category A since #2340 | `created_at` is an instant (the log screen, the CSV and the privacy export show it; retention and the stats compare it); existing rows were converted from the site timezone by `ActivityLogInstants`, one statement per offset stretch |

If a future feature renders one of these columns to a user, that column must be migrated to Category A storage at that point — not left as a hidden TZ-drift trap.

#### Category B — **Wall-clock** (a human commitment, no TZ semantics)

Things like "the appointment is on May 20", "the doctor sees the patient at 09:00". The value means the same thing if the user travels or the server changes TZ — converting to UTC introduces DST/ambiguity bugs.

- **Schema**: `DATE`, `TIME`, or `DATETIME` (the combined form). Stored literally, no conversion at read or write.
- **Write**: store what the user picked — `'2026-05-20'`, `'09:00:00'`.
- **Read**: render via `DateFormatter::format_date()` / `format_time()` / `format_datetime()` directly. `wp_date()` applies the site TZ when given a unix int, but with a `DATE` / `TIME` string source you feed the value as-is.
- **PHPDoc**: `@var string Wall-clock DATE in 'Y-m-d' (no timezone semantics).`

Existing examples: `appointment_date` (DATE), `start_time` / `end_time` (TIME), `date_to_assume` (DATE), `time_to_assume` (TIME).

#### Always

- Display goes through `DateFormatter::format_*()`. No `gmdate()`, no `date_i18n()`, no `wp_date()` outside the helper unless there's a documented reason (e.g. building an iCal `DTSTAMP` per RFC 5545).
- **In the browser, the same rule holds through `FFC.formatDate()` / `FFC.formatTime()`** (#2676), which read the plugin's formats from `ffcCoreConfig.dates` (`DateFormatter::script_config()`). Prefer sending the value already formatted from PHP when the server builds it; format in JS only what JS builds. Two exceptions, both deliberate: a calendar day heading writes the month by name in the WordPress locale (`FFC.formatDate( ymd, 'long' )`), and `ffc-signed-qr.js` carries its own date-token reader, because the standalone verifier inlines that file alone and cannot reach `ffc-core`.
- **A weekday is a number from 0 to 6, Sunday = 0** — PHP's `'w'`, JavaScript's `getDay()`, `Core\Utils::get_day_of_week_number()` — wherever it is stored, compared or keyed. Never `'N'` (1 to 7, Sunday = 7): the two agree on six days, so a mix-up passes every test that does not run on a Sunday (waitcast#623). Read the weekday on the site's clock (`wp_date( 'w', $ts )`) for an instant, and from the date itself for a Category B value.
- Filenames / log keys / API contracts that need a stable ISO format may use `gmdate('Y-m-d\TH:i:s\Z', $ts)` — but the column those filenames represent should still follow Category A or B.

### Settings reads

Read `ffc_settings` via `FreeFormCertificate\Core\SettingsReader` (in Core since #3028, beside `RateLimitSettingsReader` and `GeolocationSettingsReader`, because every module reads it and Core may not depend on Settings), not `get_option('ffc_settings')` directly:

- Use typed accessors when one exists (`SettingsReader::emails_disabled()`, `SettingsReader::activity_log_retention_days()`, etc.).
- Fall back to `SettingsReader::get($key, $default)` for keys without a dedicated typed accessor.
- Use `SettingsReader::all()` when a caller reads 5+ keys (SMTP block, DateFormatter format catalog) and array-style access stays clearer than repeated method calls.

The debug-area toggles (the `Debug::AREA_*` constants own the list) continue to be read via `Debug::is_enabled($area)` — that helper has the canonical `function_exists('get_option')` defensive check and is the typed reader for that subset.

Classes that already encapsulate `get_option('ffc_settings')` in their own private helper (e.g. `UrlShortenerService::get_settings()`) do NOT need to migrate — they're already centralized.

### Settings writes — autosave toggles (the no-clobber invariant)

On/off **toggle switches** (`.ffc-control-toggle`, rendered via `AdminUI::render_toggle()`) auto-save on flip: mark the input `data-ffc-autosave-key="<key>"`, add the key to `SettingsAjaxEndpoint::allowlist()` (`{option, path?, type, cap}`), and have the tab call `enqueue_autosave_infra()`. This is the standard for atomic, side-effect-free boolean settings. **Two autosave endpoints exist and stay separate on purpose** (do NOT unify — bad-façade trap): `SettingsAjaxEndpoint` (`ffc_update_setting`) writes WP **options** under a global cap; `FormMetaAjaxEndpoint` (`ffc_update_form_meta`, attribute `data-ffc-autosave-form-key`) writes per-post **meta** gated on `edit_post` of that exact form. **The JS is one widget serving both** (#1116) — `FFC.Admin.autoSaveField` in `assets/js/ffc-admin-autosave.js`, wired by `bootAutoSaveFields()`, which scans **both** attributes and takes `action` / `payload` / `request` / `strings` per endpoint. The endpoints stay separate; their client is one, so a change to autosave behaviour is one edit; **a screen that renders either attribute must enqueue `ffc-admin-autosave`** (settings tabs get it from `enqueue_autosave_infra()`, the form editor enqueues it directly), or its fields silently have no listener.

`bootAutoSaveFields()` binds at page load (`change` + `input`, debounced per field), is idempotent and is exported, so DOM inserted later is covered by calling it again.

**Invariant that keeps autosave and the form Save from clobbering each other — hold it whenever you add an autosave toggle:**

- The autosave toggle must ALSO be a **named field inside its tab's `<form>`**, so the form's rebuild-save writes the toggle's *current* (auto-saved) state, not a stale/absent one. An autosave-only key that a rebuild-save omits gets silently reset on the next Save.
- Tabs that share `ffc_settings` save through the central `SettingsSaveHandler`, which is **merge-based** (`$clean = get_option(...)`) and gates each section on the hidden `_ffc_tab` marker — so saving tab X only rebuilds tab X's toggles, preserving every other tab's auto-saved keys. Keep both properties (merge base + `_ffc_tab` guard) when touching that handler.
- Tabs with their own option (geolocation, rate-limit, user-access, ip-diagnostics) full-rebuild that option from their own form; every toggle in the option must be read back from `$_POST` there.

### Admin number inputs — `required`, and the three times it is wrong

Every `<input type="number">` in the admin carries `required`, enforced by `tests/Unit/RequiredNumericInputTest.php` — an unlisted one without it fails, and a listed exception that gained it (or vanished) fails too. The reason is the #1114 class: a cleared number field posts the empty string, `absint( '' )` is `0`, and what that `0` means is per-consumer and was never uniform — on the Rate Limit tab it read as "limit already reached" and barred every submission from every address; on a reregistration campaign it collapsed the reminder onto the campaign's last day. The attribute is only the cheap half: **the save handler still has to treat empty as "not supplied"**, because the browser is not the guard (`RequestInput::get_post_string( $k, '' )` then an explicit `'' === …` branch; `ArrayValue::int()` already does this, since `is_numeric( '' )` is false).

Three shapes make `required` a **bug** rather than a missing safeguard, and each is in the guard's `KNOWN_OPTIONAL` with its reason:

1. **Empty is a documented value.** The device-limit and public-CSV fields say "Inherit from global" and their save handler *deletes the meta* so the read side falls back; the audience calendar's says "Leave empty for no limit". `required` removes the only way to express it.
2. **The control is not a form field.** `ffc_qty_codes` has no `name` — it is the argument to an AJAX button. A control without a name is still a candidate for constraint validation, so `required` there blocks the surrounding form while never being submitted. Same for an empty "add a new row" line inside a shared `<form>` (`ffc_location_new[…]`, caught in #1115 before it shipped).
3. **Requiredness belongs to the field's definition.** User-defined custom fields carry `is_required`; the markup must emit the attribute from that flag, never hardcode it. Both renderers do (#1120 closed the user-profile side, where the flag had only ever drawn an asterisk). Two types stay out on purpose: a **checkbox** would have to be *ticked* to satisfy `required`, a different promise from "fill this in"; and a value posted through a **hidden** input is barred from constraint validation outright, so marking it required does nothing.

**A `required` field inside a JS-hidden block blocks the submit against a control nobody can see** — constraint validation ignores visibility, and only `disabled` bars a control (which would drop it from the POST). So the attribute travels with the block: `FFC.setRequiredWithin( $container, visible )` strips it and puts it back, using a marker attribute so a re-show never *promotes* fields that were never required. Call it wherever a block is shown or hidden — the calendar editor's four blocks, the quiz rows, and the collapsible audience sections on the user-profile screen all do. This was not hypothetical: the working-hours rows had carried `required` inside `.ffc-regular-only` since 4.1.0, so a stored row with an empty time jammed the save of any calendar switched to custom mode.

### Concurrency and single-use keys (#3274)

Two requests run the same code at the same moment far more often than it looks: a terminal resending a reading, two cron triggers, a double tap. Two rules hold wherever something must happen once.

- **Claim in one statement, or check again after the lock.** A read made before the lock decides nothing: two requests both pass it before either locks. Either let one statement decide — an `UPDATE … WHERE status = %s`, an `INSERT` a unique key refuses — and act only when `rows_affected` says it changed a row, or re-read the state after taking the lock and stop if another request got there first (`CertificateFormTarget::issued_meanwhile()`, #3270). Writing a value and reading it back is not a claim: a request that read before the write can still write after it and read its own value back.
- **A single-use key is not a transient.** Without a persistent object cache a transient is two `wp_options` rows, and one nobody reads again is removed only by WordPress's daily sweep, so a key spent on every request fills the table. Spend it in the object cache when `wp_using_ext_object_cache()`, otherwise as a file created with `fopen( …, 'x' )` in a directory per time bucket, deleted as the buckets age, with the transient only as the last resort (`AudienceTerminalNonces`, #3272). A transient stays right for a value that is read again: a counter, a cached answer.

The failures behind both rules, the measurements and the Total Mail Queue case (total-mail-queue#258) are in `docs/engineering/architecture-and-domain.md`.

### Capability naming

All FFC capabilities follow one grammar (ratified in #488, applied plugin-wide):

```
ffc_<action>_[own_]<domain>[_<qualifier>]
```

- **Actions (closed vocabulary):** `view` (read-only) · `manage` (read-write: create/edit/delete/configure) · `export` · `import` · `edit` (modify existing records — narrower than `manage`) · `delete`. Flow-specific verbs: `book`, `cancel`, `download`, `call`, `bypass`, `submit` (create a record through an authenticated API on behalf of the public flow — `ffc_submit_forms_api`, #1861), `test` (send a sample to the operator's own address without being able to change what is sent — `ffc_test_date_messages`, `ffc_test_settings_smtp`, #1860; the matching `manage` cap allows it too), `purge` (delete by criteria, a whole calendar's past, cancelled or every record at once — `ffc_purge_appointments`, #1872; narrower than the single-record `delete`, and held only by the module's Administrator tier), `checkin` (run a booking day's attendance check-in: open and close it, project its QR, mark attendance by hand — `ffc_checkin_audiences`, #1947; on the Audience Calendars Operator tier, while the participant checking in needs no capability, only a place on the booking).
- **`own_`** marks a self-scoped end-user cap (frontend; the user's own data).
- **Domains (canonical):** `certificates`, `appointments`, `audiences`, `reregistration`, `custom_fields`, `activity_log`, `settings`, `recruitment`, `url_shortener`, `forms_api`.
- **Qualifiers:** `_pii`, `_settings`, `_reasons`, `_history`, `_smtp`, `_dangerzone`, `_presence`, `_terminals`. `_presence` and `_terminals` name the app's presence devices and the check-in terminals inside a domain (`ffc_manage_audiences_presence`, #2743; `ffc_manage_audiences_terminals`, #2744). `_smtp` and `_dangerzone` carve the two most sensitive Settings surfaces out of the blanket `ffc_manage_settings` (#711): `ffc_manage_settings_smtp` gates the SMTP transport + Email Model save, and `ffc_manage_settings_dangerzone` gates every destructive maintenance action (delete-all, cleanups, public-access disabler, submission-link audit, migration execution). A dedicated `ffc_export_activity_log` (export tier) was also split out of the read-only `ffc_view_activity_log` so a view-only operator cannot bulk-extract the audit trail. All three ship with one-shot grant migrations that seed the new cap onto current holders, so no one loses access on upgrade.

**Settings-write auth — WP-standard, no engine (deliberate, #711).** Settings-write authorization uses the **WordPress-standard inline pattern**: native nonce funcs (`wp_verify_nonce` / `check_admin_referer` / `check_ajax_referer`) + the existing capability chokepoint `Capabilities::current_user_can_admin_or()`. Do **not** wrap this in a settings persistence/authorize "engine" — one was tried and removed as net-negative indirection (it fit none of the real writers and only hid the nonce from the WPCS sniff).

#### 3-state permission model

Every admin domain exposes a `view`/`manage` pair so each surface has three states — *hidden* / *view only* / *view and edit* — with the WP admin (`manage_options`) above all:

```
canView = current_user_can('manage_options') || view_cap || manage_cap
canEdit = current_user_can('manage_options') || manage_cap
```

A `manage` role does **not** need to also carry the `view` cap — `canView` already includes `manage`. Hidden when neither; read-only render (disabled inputs, no save, row/bulk actions hidden) when only `view`. Use `Capabilities::current_user_can_admin_or($cap)` for inline gates; menu/tab caps take the slug directly (admins hold every FFC admin cap via the activation/`ensure_admin_capabilities` grant).

#### Roles — one label pattern, four tiers (#1860)

Every module role is labelled `FFC <Module> [- <Part>] - <Tier>`, the module named as the menu names it (`Core\PluginAreas`; the Scheduling area is its two modules, Personal Calendars and Audience Calendars; FFC Settings already carries the prefix). A module whose screens split names the part in **every** one of its roles — Certificates - Submissions / Forms, Personal Calendars - Bookings / Setup — so a part's roles sort and read as one ladder. Slugs are stored values and never rename: `ffc_appointments_*` is Personal Calendars - Bookings, `ffc_calendars_*` Setup, `ffc_forms_*` Certificates - Forms, `ffc_audiences_*` Audience Calendars.

Every module has four tiers, each holding the one below it: **Viewer** (screens, personal data masked) → **Operator** (+ the day-to-day actions) → **Manager** (+ manage, export, delete, reveal PII) → **Administrator** (+ bypass and module settings where the module has them, otherwise equal to the Manager). Certificates - Forms and Personal Calendars - Setup keep Viewer and Manager only. `ffc_administrator` holds everything; `ffc_readonly` holds view caps only, never a `_pii` one. The activity log and identity resolution (`CapabilityManager::ADMINISTRATOR_ONLY_CAPABILITIES`) are `ffc_administrator`'s alone among the roles. `RoleNamingTest` holds all of it; a new module joins `PluginAreas` and ships its four roles in the same PR.

**A role only ever gains caps on its own.** `RoleRegistrar::register_module_roles()` adds what a definition grants and never removes, so taking a cap off a shipped tier — or renaming the stored label — needs a one-shot step in `CapabilityMigrator` (`migrate_role_tiers()` is the #1860 one). Beware the seeding migrations: they walk every role, so on a fresh install a role holding a seed's source receives its targets whether or not its tier owns them; `role_tier_removals()` follows those edges for exactly that reason.

#### Registry, catalog, migration

- Machine list: `CapabilityManager` (`*_CAPABILITIES` consts + `module_roles_definition()`).
- Human metadata: `CapabilityCatalog::groups()`. **Invariant** (enforced by `CapabilityCatalogTest`): `CapabilityCatalog::all_slugs()` must equal `CapabilityManager::get_all_capabilities()` as a set — adding a cap to one without the other fails CI.
- Renames ship with a one-shot, option-flagged migration that rewrites grants on every user (`user_meta`) **and** every role definition (see `CapabilityMigrator::migrate_taxonomy_renames()` + `Loader::ensure_taxonomy_renamed()`; the one-shot migrations live in `CapabilityMigrator` and role lifecycle in `RoleRegistrar` since #563 Sprint 2). Renames are a **breaking change** for external integrations referencing old slugs — call it out in the CHANGELOG.

### Security & PII conventions

A full security audit confirmed these hold plugin-wide — keep them that way (the #596 IP-hash fix was the only gap found):

- **Output escaping.** Escape every echoed value at the output point (`esc_html` / `esc_attr` / `esc_url` / `esc_textarea`, or `wp_kses_post` for rich HTML). The WPCS `EscapeOutput` gate enforces it; a `phpcs:ignore` must be justified (the value is provably pre-escaped). DB-stored data rendered on a higher-privileged screen is still untrusted — escape it (see the #564 stored-XSS).
- **SQL.** All queries go through `$wpdb->prepare()` with `%d` / `%s` / `%i` (identifiers), `esc_like()` for `LIKE`, and an allowlist (or `sanitize_sql_orderby()`) for any request-derived `ORDER BY` / column. Never interpolate request data into SQL.
- **Request entry points.** Every AJAX / REST / `admin_post` handler that mutates or exposes PII checks **both** a capability (`current_user_can` / `Capabilities::current_user_can_*` / a non-`__return_true` `permission_callback`) **and** a CSRF nonce (`check_ajax_referer` / `wp_verify_nonce` / `check_admin_referer`). Destructive actions take a narrower cap (e.g. `ffc_delete_*`). For per-user data, derive the user from `get_current_user_id()` and gate any `viewAsUserId`-style override on `manage_options` — never trust a request-supplied user/owner id (IDOR).
- **PII at rest & display.** CPF / RF / email are stored via `Encryption` (AES-256-CBC, per-record CSPRNG IV, encrypt-then-HMAC, `hash_equals` verify); searchable copies use a salted hash. Display goes through `DocumentFormatter` **masked**, for every member of staff: one shape per kind (`DocumentFormatter::mask( MASK_*, $value )`), one key-to-kind map (`kind_for_key()`, which `mask_any()`, `mask_field_value()` and `PiiExport` read), and no mask ever returns its input — a value that does not fit its shape masks as generic (#1920). A mask written anywhere else fails `MaskLiteralTest`; a value shown masked before it is decrypted takes `mask_placeholder()`. Tokens use `random_bytes` / `wp_generate_password`, never `rand`/`mt_rand`.
- **One reveal policy (#1863).** Every surface that shows, exports or mails another person's data asks `Core\PiiAccessPolicy::resolve( 'ffc_view_<module>_pii', $owner )`, which has three answers and no role list: `unmasked` is the **owner** reading their own record — what a PDF, a receipt or an e-mail the owner asks for prints; on a screen the owner asks `resolve_on_screen()` instead, whose `owner_reveal` draws the data masked behind the same Reveal with **no** activity-log row, so a shared or projected screen does not show it (#1897); `reveal` is a holder of the module's `_pii` cap or `manage_options` — masked first, then an audited Reveal (one value through `ffc_reveal_pii`, or a list page through `ffc_reveal_pii_page`, one activity-log row naming the records); `masked` is everyone else, FFC Read-only included. There is **no staff unmasked tier** any more: the module `_admin` roles and WordPress administrators reveal like the Manager does, so a new screen never draws a clear value for staff. The rest follows from that: a list draws `Core\PiiReveal::page_button()` and enqueues `PiiReveal::enqueue_assets()`; a CSV source freezes `Core\PiiExport::allowed()` in its context, masks through `PiiExport::cell()` without it and calls `PiiExport::log()` when it wrote clear values; a REST read stays masked unless the caller asks `reveal=1` and may reveal (audited); "view as user" is not the owner and reveals like staff; an e-mail to staff carries the data masked with a link to the screen. The public CSV download is the one surface that hands personal data in clear to a caller with no account: the file carries CPF, e-mail and RF behind the per-form access hash, by design, so every delivery, the batched one included, writes a `pii_exported` entry naming the form (#2341). A certificate signer's RF is the second surface that prints personal data in clear for others to read (#2582): it prints in full on the certificates that person signs, because the RF is what identifies the signer on the document. What is audited is listing them on Certificates → Signers, since that is what authorises it; the RF is read from the profile at generation time, without the `UserProfileService` full-read audit, which would write one entry per certificate. Previews, staff screens and the verification page show it masked, with the audited Reveal on the signer list. The one exception on staff screens is identity resolution, restricted to FFC Administrator, which shows what it needs unmasked; the activity log was the second until #2109, and now draws a client address and the personal values of an entry's details masked behind a Reveal through `ffc_view_activity_log_pii`, which writes no row there (#2340: each reveal would add an entry to the log being read; a type with an empty `audit_action` is not logged, and `ActivityLogActionLabelsTest::UNLOGGED_REVEAL_TYPES` names it), as the Rate Limit tab's top blocked addresses do, audited, through `ffc_view_settings_pii`. A new reveal type joins `AdminAjax::pii_reveal_configs()` (`PiiTierConsistencyTest` measures every role against every type); a new module with personal data ships its `_pii` cap on its Manager and Administrator tiers.
- **Never log raw PII.** Debug logs hash IPs / CPF — a truncated **keyed** hash, never the value — and stay behind the off-by-default debug toggles regardless. See `IpGeolocation` and `ClientIpResolver` (16 hex chars of `Encryption::keyed_hash()`) and `PreflightTelemetry` (12 of `IpAddress::fingerprint()`) (#596, #2109). A bare `hash( 'sha256', $ip )` is not a hash here: the IPv4 space is 2^32 addresses, so a table reverses it. **The truncation length is the call site's, not a plugin-wide constant**; what is plugin-wide is the rule: a keyed hash before logging.
- **Outbound HTTP.** Validate any request-derived IP/URL before `wp_remote_*` (e.g. `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` to block SSRF); prefer `wp_safe_redirect` for redirects.
- **User-deletion integrity is two layers over a *deliberate subset*, not every user-reference column.** The primary is the app-layer `UserCleanup` hook (`deleted_user`), which handles `user_id` on the user-owned tables: **SET NULL** (retain the row, drop the link) for `submissions` / `appointments` / `activity_log` (the last via `ActivityLogQuery::redact_user_id`), **DELETE** (purge the row) for the pure-relationship audience tables (`audience_members` / `audience_booking_users` / `audience_schedule_permissions` / `audience_form_invites` / `audience_presence_devices` / `audience_presence_requests`, the last three outside the footprint short-circuit) and `user_profiles`. `MigrationForeignKeys` adds a DB-level `user_id → wp_users` FK backstop on *those same* tables plus `audience_attendance` — `ON DELETE SET NULL` where the hook nulls, `ON DELETE CASCADE` where it deletes; its `CONSTRAINTS` map is the list — so integrity holds even if the hook is bypassed. This FK migration is **not** legacy: `dbDelta()` cannot emit FKs, so it is the sole path that creates them (absent on a fresh install until it runs), guarded by `ffc_foreign_keys_db_version`. **Beyond `user_id` (#834):** the hook also runs an **authorship sweep** (`UserCleanup::anonymize_authorship()`) that SET-NULLs the **nullable** actor-attribution columns (`submissions.edited_by`; `appointments.approved_by`/`cancelled_by`; `self_scheduling_calendars.created_by`/`updated_by`; `blocked_dates.created_by`; `audience_bookings.cancelled_by`; `reregistration_submissions.reviewed_by`; `recruitment_call.cancelled_by`; `short_urls.created_by`; `date_message_runs.created_by`; `audience_attendance.marked_by`/`checkout_by`; `audience_checkin_windows.opened_by`/`closed_by`; `audience_presence_devices.revoked_by`/`released_by`; `audience_presence_requests.decided_by`; `audience_terminals.paired_by`/`revoked_by`; `audience_terminal_pairings.created_by`) **and** the record links `recruitment_candidate.user_id`, `date_message_log.user_id` and `audience_attendance.user_id` — `UserCleanup::anonymize_authorship()`'s map is the list. The sweep runs on **every** deletion (an actor/candidate need not have data-subject footprint, so it sits *outside* the #322 footprint short-circuit that still gates the `user_id` blocks) — cost is extra unindexed UPDATEs on the cold deletion path. It is **app-layer only**: no FK backstop is added for attribution columns (they are low-risk actor refs, not primary user-owned records), and the `NOT NULL` attribution columns are left as accepted orphans (see the gaps note).
  - **The governing principle** (apply it when adding any user-linked table): *retain records, drop relationships.* A row that is a **record** (a submission, an appointment, an audit line, a reregistration) is retained and its user link anonymised — SET NULL when the column is nullable, or left as an **accepted orphan** when it is `NOT NULL` and the row is a retained/legal record (the `activity_log` precedent). A row that is a pure **relationship** (a membership, a permission grant) is deleted with the user. Both layers key **only on `user_id`** — see the gap inventory below before assuming a new column is covered.
  - **Recruitment candidate:** `ffc_recruitment_candidate.user_id` is `DEFAULT NULL` (a candidate isn't a WP user until promotion; documented in its activator). Pre-promotion there's nothing to null; **post-promotion the link is now SET NULL by the authorship sweep (#834)** — the candidacy record + its PII are retained, only the WP-user link drops.
  - **`ffc_reregistration_submissions` — accepted orphan (#822, decided).** Its `user_id` (`NOT NULL`) is covered by neither layer *on purpose*: a reregistration is a retained record, and the identifying PII lives in the `data` JSON body (partly `Encryption`-encrypted, partly plaintext), so nulling the FK alone would be a half-measure. The row is retained; the `user_id` is an accepted orphan; JOIN consumers degrade to "—". There is **no separate custom-field value table** — those values are the `data` column (and `wp_usermeta` under `ffc_%`, which WP core + the manual `PrivacyErasers` clean, but the automatic `deleted_user` hook does not).
  - **`ffc_bulk_issue_jobs.user_id` — accepted orphan (#1945).** The operator who started a bulk issue, `NOT NULL`, covered by neither layer on purpose: the job row is an audit record of counters and dates (total, issued, skipped) with no personal data, and its staged rows — the only personal data — are deleted when the job ends or expires. Deleting the operator leaves the counters attributed to an id with no account, the `activity_log` precedent; nulling it would need an `ALTER … MODIFY … DEFAULT NULL` for nothing a reader uses.
  - **`ffc_recruitment_import_jobs.user_id` and `ffc_reregistration_import_jobs.user_id` — accepted orphans (#2343).** The operator who started an import, `NOT NULL DEFAULT 0`, covered by neither layer, for the `ffc_bulk_issue_jobs` reason: a job row carries counters and dates, its staged rows are the only personal data, and the daily cleanup deletes both once the job is stale (`STAGING_JOB_TTL_SECONDS`).
  - **`ffc_identity_accepted` — accepted orphan, and the first one that is not a column (#1536).** The identity-acceptance record (#1532) is an **option**, keyed `check|field|subject`, and for `cross_store_multiple_identities` that subject is a **`user_id`**. Neither layer can reach it: the hook knows tables, and an option has no FK. It stays that way on purpose, by the governing principle above — an acceptance is a **decision record**, like an activity-log line, and the id is the identity of its key rather than a nullable column, so there is no link to drop without destroying the record. Deleting the account makes it **inert** rather than wrong: the checks read the live stores, so the finding it suppresses leaves the next scan, and the audit card's count joins in the scan's direction and stops counting it. It stays listed and withdrawable on the screen, because a row that vanishes is a suppression nobody can withdraw. **The generalisation worth keeping: the principle is about records and relationships, not about columns** — ask it of a new option or transient that keys on a user, not only of a new table.
  - **#834 resolution (was "known remaining gaps"):** (1) **attribution columns** — the *nullable* ones are now nulled by the authorship sweep above; the six `NOT NULL` ones (`audiences`/`audience_schedules`/`audience_holidays`/`audience_bookings.created_by`, `reregistrations.created_by`, `recruitment_call.created_by`) stay **accepted orphans** (a plain `SET NULL` would be rejected; they're retained-record actor refs) — nulling them would need an `ALTER … MODIFY … DEFAULT NULL` first, not worth it. (2) `recruitment_candidate.user_id` post-promotion — **now covered** (SET NULL). (3) **Row-body PII on account deletion — decided policy, not a gap:** the automatic `deleted_user` hook anonymises the *link* (`user_id` + nullable attribution) but deliberately does **not** scrub the encrypted PII columns in the row body (`*_encrypted`/`*_hash`). Account deletion ≠ an erasure request: the **manual `PrivacyErasers`** (WP GDPR eraser) is the path that additionally clears `email_encrypted`/`cpf_encrypted`/`rf_encrypted`/… so certificates/appointments stay verifiable records until a subject actually exercises erasure. The only residual is the app-layer-only nature of the attribution sweep (no FK backstop) — an accepted design choice, not a follow-up.

---

## 6. Legacy and tech debt

### Legacy compat shims — audit log

Inventory of the legacy compatibility shims that remain in the code by design (snapshot — re-confirm the location in code before removing; paths and lines change with every refactor, so the table cites files/methods, never line numbers). Removing them requires evidence that no production installation depends on them.

**Shim · `ffc-pdf-core.css` sections 7 and 13 — the four legacy PDF-stage classes** (`ffc-pdf-stage`, `ffc-pdf-bg-img`, `ffc-pdf-user-content`, `ffc-pdf-temp-wrapper`). *Risk if removed:* a certificate body saved before the rename renders unstyled — each has a live sibling the JS emits today (`wrapper`, `bg`, `content`, `temp-container`), so the pairs name the rename. *Why it stays:* the sheet declares section 13 "Backward compatibility", and **`git log -S` over `assets/js`, `includes` and `templates` finds no emitter at any point in the repository's history** — meaning what depends on them is admin-authored HTML in the database, which is install state and not visible to any scan. *Exit condition:* a migration or a report that counts stored certificate bodies still carrying these classes, reading 0 pending on a real install — the `cpf_rf_encrypted` shape, never a code scan. Logged in #1182; frozen in `CssClassEmissionTest::LEGACY_SHIM`, which is what stops them from being read as dead code again.

**Shim · `assets/img/certificate-defaults/default_background_certificate_3.png` — the background the redrawn model 3 stopped using (#1956).** *Risk if removed:* a form or a user template that still names the file prints with no background, with nothing reporting it — the shipped defaults refresh on reseed, but a form's `_ffc_form_config['bg_image']` and a user template's `_ffc_template_bg_image` copied the URL and are install state. *Why it stays:* #1956 deleted it in the same batch that stopped using it, and no scan can see which installs still point at it. *Exit condition:* a count of forms and pool templates whose background names the file, reading 0 on a real install — the `cpf_rf_encrypted` shape. `CertificateDefaultsShimTest` keeps the file in the tree until then.

**Shim · `assets/img/certificate-defaults/default_assinagture_{1,2}.png` — a misspelled Portuguese name that is a stored URL (#2992).** *Risk if renamed:* every certificate body copied from an earlier default embeds `…/default_assinagture_1.png` as an absolute plugin URL (the archived bodies under `templates/certificate-defaults/previous/` show the shape), so a rename prints those certificates with no signature and nothing reports it. *Why it stays:* the bodies are install state, and the name is the one #2990's audit left on purpose. `CertificateSigners::SAMPLES` uses the same files for the template preview, which is the only reason they are still read by code. *Exit condition:* a count of stored certificate bodies and form layouts naming either file, reading 0 on a real install; then rename the files and the two `SAMPLES` entries in one change.

**Shim · `SubmissionReader::findForReprint()` — a ticket read by a LIKE over the plaintext `data` (#2241).** *Risk if removed:* on an install without encryption keys no `ticket_hash` is ever written, so a ticket could no longer reprint its certificate, and the spent-ticket check would answer "already used" to the person it was issued to. *Why it stays:* encryption is configured on every install that has the WordPress salts, but nothing in the plugin requires it, and the old lookup ran the scan everywhere. Since #2241 it runs only where `Encryption::is_configured()` is false: with a key every ticket is hashed, and the scan only ever reached rows written before encryption. That narrowing was decided in #2241, and `ReprintLookupParityTest` pins it beside the scenarios where old and new agree. *Exit condition:* encryption becomes a requirement of activation, the way the schema is.

**Shim · `Encryption::try_decrypt()` — the unauthenticated v1 ciphertext read (#2339).** *Risk if removed:* a value written before encrypt-then-MAC (`base64(IV || CT)`, no `v2:` prefix) becomes unreadable — a certificate, an appointment or a profile shows an empty CPF/RF or e-mail, and nothing reports which. *Why it stays:* v1 values can sit in any of the plugin's encrypted columns, options and meta, and the key-rotation migrations re-encrypt only the areas they walk, so no scan can say none remain. *Exit condition:* `Encryption::legacy_v1_reads()` (the `ffc_encryption_v1_reads` option, shown on Settings → Advanced → Encryption Key Health) reads 0 on a real install, or its last read is long past — evidence the old format is no longer read, the `cpf_rf_encrypted` shape. The derivation of the active key from a truncated `FFC_ENCRYPTION_KEY` was weighed in the same pass and deferred by the maintainer: 32 characters are already a strong key, and changing the derivation changes the key every stored value was written with.

_Retired shims and how each was retired — among them the `html/` layout fallback and its directory — are in `docs/engineering/legacy-decisions.md`._

When a new shim is added, log it here (Shim · Location · Risk if removed · Why it stays), and when a new feature makes one unsafe or inadequate, open a specific sub-issue + a breaking-change banner in the CHANGELOG.

### Deprecation cycles — `@removal` is the date, and it fires (#1309)

A shim in the log above is retired by **evidence**; a *deprecation cycle* is retired by a **release**, and that release has to be written somewhere a machine reads. None of the WordPress deprecation functions carries it — `apply_filters_deprecated( $hook, $args, '6.26.0', $replacement )` and `_deprecated_function( __METHOD__, '6.25.0' )` both take the version the thing was **deprecated in**, which is the string WordPress prints to whoever is still listening. The removal release has no field at all, so before #1309 it lived in prose and depended on somebody re-reading the issue at the right moment.

**Write `@removal X.Y.Z` on the surviving code** — a docblock tag on the method or the documented hook, a `// @removal X.Y.Z -- <why>.` line where the thing is a bare registration with no docblock of its own. `DeprecationDueTest` reads it and fails when `FFC_VERSION` reaches that release, naming every site; a second direction refuses any `apply_filters_deprecated()` / `_deprecated_*()` call that carries no marker, which is what stops the first from measuring only what somebody remembered to mark. Deferring a cycle on purpose means **moving the date in the file** — that is the decision, and the code is where it is worth arguing.

**The prose must not restate the number.** The marker is the one place; a sentence saying the same thing is the #1261 class, and one such sentence lives in a *translated* string on the hooks documentation page, which is why that line carries its own marker.

**And prose cannot be the source.** `until 6.24.0` in a docblock is a live promise or a finished story depending on the tense of a verb several clauses away, and no classifier tells those apart reliably. History in the past tense is *correct* and stays; it simply is not a field.

Two mechanics worth not re-deriving. The scan reads **comment tokens**, never raw lines, so a version inside a string literal or a piece of markup can never be mistaken for a marker. And it resolves `T_NAME_FULLY_QUALIFIED` beside `T_STRING`, because `\_deprecated_function(` is one token carrying the backslash — the #1284 trap, pinned here by a canary over synthetic source rather than by what the tree happens to contain.

**A class moved to another module keeps its old name through a deprecation bridge** (#3026). `Core\LegacyClassNames` was that bridge for the 7.0.0 moves until it left in 7.2.0 (#3194): the autoloader handed it a name it found no file for, and it loaded the new class, aliased the old name to it and called `_deprecated_class()`, under the same `@removal` marker. A future move restores it from git history rather than inventing another shape; its map wrote names with doubled backslashes, so `ModuleBoundaryTest` did not read a bridge entry as Core depending on the module.

#### How a shim is retired — evidence or a deprecation cycle

**Retire a shim by evidence when what depends on it is install state; by a deprecation cycle when it is a surface a code scan cannot see** (a public method an external integration might call). Three lessons from retiring the `html/` fallback generalise:

- **Re-measure the surface before retiring a shim.** The inventory records what was known when the shim was logged, not what is true when it is removed; the `html/` removal found twice the sites and one more exit condition than were written down.

- **Keep exit conditions apart that measure different things** — "every install seeds the pool" and "no pending import" are not the same reading, and conflating them nearly retired the shim early.

- **Ship the repair and the removal in different releases**, so an install that needs the repair receives it, and is seen to take it, before it loses the safety net.

The full account is in `docs/engineering/legacy-decisions.md`.

#### Gathering the evidence to remove a **High**-risk shim

Not every High shim is provable by data. Before proposing to build a diagnostic, check whether the evidence already exists:

- **A surface no diagnostic can see is retired by a versioned deprecation cycle**, never by an evidence scan: a public static method with no hook, filter or database trace can have an external consumer nothing reads. Announce it, carry a ⚠ breaking-change banner in the CHANGELOG, and remove it at the second feature release after the notice.
- **Look for evidence that already exists before building a diagnostic.** A migration card's **Pending** count is often the signal already (the `cpf_rf_encrypted` reads went once their migration card read 0 pending on a production install); a parallel counter keyed on the same state is redundant indirection — the façade trap that narrows nothing.

### Parked architecture decisions

- **Import consolidation (recruitment ↔ audience) — parked / not planned (#788).** The #772 export contract deliberately does **not** extend to import: they share only cheap scaffolding, while store, arity and direction diverge, so unifying would be the bad-façade trap. Revisit **only** on a trigger — real audience-import timeouts in production, or a third server-side import duplicating the stage-all→validate→promote shape — then extract from the proven duplication, not on spec.
- **Client-IP default flip (legacy → secure) — parked / not planned (#902, epic #899).** `Core\ClientIpResolver`'s `secure` strategy stays an **admin opt-in** on the IP Diagnostics tab, with a notice recommending it. A forced flip risks collapsing rate-limit and geofence into one bucket on shared hosts, while the non-IP layers (device fingerprint, nonce + capability + per-user rate limit) already carry the load. Revisit **only** on a trigger — concrete evidence of an exploitable IP spoof, or a consumer that genuinely needs the strong signal.
- **Declarative settings registry — parked / not planned (#993).** One `ffc_settings` key is known in up to six places, and a single declaration every consumer derives from would make divergence unrepresentable — at the cost of touching `Settings`, `SettingsReader`, `SettingsSaveHandler`, `SettingsAjaxEndpoint` and many read sites. The cheaper guard is what holds instead: `tests/Unit/SettingsDefaultsTest.php` fails when a read-site default disagrees with the declared one, and its undeclared-key ratchet blocks at zero. Revisit **only** on a trigger — a divergence that cannot be fixed by aligning a literal, or a third consumer of the key list.
- **Vendored runtime bundles vs. Dependabot — parked / not planned (#1208).** Everything Dependabot can see is dev/CI and never ships; everything that ships in `libs/js/` is invisible to it. The decision is the **manual audit**, made cheap by the version in the filename, with `tests/Unit/VendoredBundleInventoryTest.php` freezing the directory so the inventory cannot change without somebody saying so (it cannot see a CVE or verify bytes against upstream). Declaring the bundles in `package.json` only so Dependabot sees them would produce PRs that touch only the lockfile and read as "updated" when nothing was; building them from npm adds the build step the project deliberately lacks and breaks byte-for-byte verification against upstream. Two standing facts: **`ffc-device-signals.js` sets thumbmark's `logging: false`, and that one line is what closes the bundle's remote-`eval` path** (`DeviceSignalsLoggingOffTest` pins it — removing it is a security regression, not a cleanup); and the `html2canvas` handle names the API a third-party script may depend on, while the file and constant carry the maintained fork's name (`html2canvas-pro`). Revisit **only** on a trigger: a published CVE in a bundle, or the next bundle landing in `libs/js/`. jsQR (#3169) landed and left before any release: the terminal reads codes through Site PWA's device library since #3173, and Site PWA vendors the decoder, so the plugin keeps no copy. **Every bundle ships minified** (#3320): upstream's own minified build when it publishes one, otherwise minified here with terser (`--compress --mangle`), as qrcodegen is, with the SHA-256 before and after the minifier recorded in `VendoredBundleInventoryTest`, so the file can be rebuilt and compared. The full audit, the thumbmark and html2canvas decisions, and the `qrcodegen` verdict are in `docs/engineering/legacy-decisions.md`.
- **Booking outside the rules on personal calendars — parked / not planned (#1870).** Audience calendars let a bypass holder pick a closed day; personal calendars do not, by decision. Their picker disables closed days for everyone, so the server-side bypass is reachable only for a time-range block inside a working day, and it stays because removing it touches the editor toggle, `ffc_bypass_appointments`, the validator and the role tiers for no present gain. Revisit **only** on a trigger — a real need to book a personal calendar on a closed day, or a change already touching those files (then remove the personal-calendar bypass, with a `CapabilityMigrator` step and a ⚠ CHANGELOG entry if the capability goes).
- **The QR encoder is chillerlan/php-qrcode, vendored and prefixed in `libs/php/php-qrcode/` (#3327).** It replaced phpqrcode 1.1.4, unmaintained since 2010 and calling `imagedestroy()`, which PHP 8.5 deprecates. Only the encoder ships, its namespace prefixed with Strauss to `FreeFormCertificate\Vendor\` so another plugin's copy cannot collide, and the plugin reaches it through `Generators\QrEncoder` alone, which splits the text into numeric, alphanumeric and byte runs, so no code grew past phpqrcode's version. Three checks hold it, each blind where another sees: `QrEncoderTest` against ISO/IEC 18004's capacities and a fixture of real payloads, `qr-encoder-parity.test.js` drawing the same matrices with Nayuki's qrcodegen (a reader corrects errors; an identical matrix has none to correct), and `QrRoundTripTest` reading every code back with chillerlan's reader and with zbar, which the `QR read-back (zbar)` job installs. The update recipe is in `VendoredBundleInventoryTest`'s docblock, which freezes the directory. **Every design the editor offers must read with a margin** (#3330): `QrDesignReadabilityTest` reads each combination of dots, eyes, logo and frame as drawn, with the ink spread and thinned by 5% of a module, and at 3 pixels a module, and a design that fails any of the four is fixed in the drawing, not allowed. The figures are that test's constants; change them only with a measurement behind the change. Two rules came from the measurement: alignment, timing and format modules stay square whatever the dots (`QrEncoder::structure()`), and an eye or a dot shape is tuned until it holds the margin, as the circle frame (2.6 modules), the leaf frame (2) and the `x` dot (arms a quarter module wide) were.
