# Shared by bin/test-changed and bin/browser-test: finds the test maps GitHub builds on every push to main
# (workflow tests, artifacts test-map and page-map-*), so a branch never waits for a map of its own.
# Sourced, not run. Needs the gh command signed in; without it the callers build their maps locally.

# The commit this branch started from on main: changes since then are this branch's own.
main_base() {
    git fetch --quiet origin main 2>/dev/null || true
    git merge-base HEAD origin/main 2>/dev/null || git merge-base HEAD main
}

# Prints "<run id> <commit>" of the newest main push run that kept the named artifact and whose commit is
# in this branch's history. Only runs of this repository's own main count: a pull request from a fork
# never uploads maps (the upload steps run on push only), and its runs are left out here as well.
newest_main_artifact() {
    local name="$1" run commit runs
    if ! command -v gh >/dev/null 2>&1; then
        echo "The gh command is missing, so GitHub's ${name} can't be used." >&2
        return 1
    fi

    if ! runs="$(gh api "repos/{owner}/{repo}/actions/artifacts?name=${name}&per_page=50" --jq '
        .artifacts[]
        | select(.expired | not)
        | select(.workflow_run.head_branch == "main")
        | select(.workflow_run.head_repository_id == .workflow_run.repository_id)
        | "\(.workflow_run.id) \(.workflow_run.head_sha)"' 2>/dev/null)"; then
        echo "GitHub's ${name} couldn't be looked up (is gh signed in? gh auth status)." >&2
        return 1
    fi

    while read -r run commit; do
        if git merge-base --is-ancestor "$commit" HEAD 2>/dev/null; then
            echo "$run $commit"
            return 0
        fi
    done <<<"$runs"

    return 1
}

# How many commits lie between a commit and HEAD; large when the commit isn't in HEAD's history.
commits_behind() {
    if git merge-base --is-ancestor "$1" HEAD 2>/dev/null; then
        git rev-list --count "$1..HEAD"
    else
        echo 999999
    fi
}
