#!/usr/bin/env bash
# Turns a red random-order run into tracked work (#3296): one issue per
# failing test, or a comment on the open issue with the same title, so each
# dependency is fixed later in its own pull request. Nothing is fixed here.
#
# Reads the PHPUnit output from $LOG and needs GH_TOKEN (issues: write),
# GITHUB_REPOSITORY, SEED, RUN_URL and REPLAY (the replay command).
set -euo pipefail

log="${LOG:-phpunit-random.log}"
failed=()
if [ -f "$log" ]; then
	# PHPUnit lists each failure and error as "N) Class::method[ with data set …]".
	mapfile -t failed < <(grep -E '^[0-9]+\) [A-Za-z0-9_\\]+::[A-Za-z0-9_]+' "$log" | sed -E 's/^[0-9]+\) //; s/ .*//' | sort -u)
fi
if [ "${#failed[@]}" -eq 0 ]; then
	# A fatal error or a timeout stops the run before it names a test.
	failed=("")
fi

open_issues="$(gh api --paginate "repos/${GITHUB_REPOSITORY}/issues?state=open&per_page=100" --jq '.[] | select(.pull_request == null) | "\(.number)\t\(.title)"')"

for test in "${failed[@]}"; do
	if [ -n "$test" ]; then
		title="Suite order: ${test} fails in a random order"
	else
		title="Suite order: a random-order run stops before naming a test"
	fi
	# ENVIRON, not -v: awk would read the namespace's backslashes as escapes.
	number="$(printf '%s\n' "$open_issues" | TITLE="$title" awk -F '\t' '$2 == ENVIRON["TITLE"] { print $1; exit }')"
	details="- Seed: \`${SEED}\`
- Run: ${RUN_URL}
- Commit: \`${GITHUB_SHA:0:7}\`
- Replay:

\`\`\`
${REPLAY//<seed>/${SEED}}
\`\`\`"
	if [ -n "$number" ]; then
		gh api "repos/${GITHUB_REPOSITORY}/issues/${number}/comments" -f body="Failed again in a random order.

${details}" --jq '.html_url'
	else
		gh api "repos/${GITHUB_REPOSITORY}/issues" -f title="$title" -f body="The random-order alarm (\`suite-order.yml\`) found a test that depends on state another test leaves behind, or that fails when its own state is missing.

${details}

Fix the test that reads state it did not set, resetting what it needs in its set-up, in a pull request of its own." -f 'labels[]=bug' -f 'labels[]=area:infra' --jq '.html_url'
	fi
done
