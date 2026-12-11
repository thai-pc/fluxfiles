#!/usr/bin/env bash
# Publish only what CI passed: wait for the "Tests" workflow run on master for this
# exact commit (push or manual dispatch) and refuse unless it concluded "success".
# Tags are usually pushed right after the merge, while that run is still going, so
# this waits (default 40 min) instead of failing at once.
#
#   bash .github/scripts/require-green-tests.sh <commit-sha>
# Needs: GH_TOKEN with actions:read, GITHUB_REPOSITORY, gh and jq (both on GitHub runners).
set -euo pipefail

sha="${1:?commit sha}"
repo="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY}"
deadline=$(( $(date +%s) + ${WAIT_SECONDS:-2400} ))

while :; do
  line="$(gh api "repos/${repo}/actions/workflows/test.yml/runs?head_sha=${sha}&per_page=30" \
    --jq '[.workflow_runs[] | select(.event == "push" or .event == "workflow_dispatch")]
          | sort_by(.created_at) | last
          | if . == null then "none - -" else "\(.status) \(.conclusion // "-") \(.html_url)" end')"
  read -r status conclusion url <<<"$line"
  if [ "$status" = "completed" ]; then
    if [ "$conclusion" = "success" ]; then
      echo "Tests passed on ${sha}: ${url}"
      exit 0
    fi
    echo "::error::Tests concluded '${conclusion}' on ${sha} (${url}); refusing to publish. Fix master, or re-run Tests on this commit."
    exit 1
  fi
  if [ "$(date +%s)" -ge "$deadline" ]; then
    echo "::error::no finished Tests run on master for ${sha} (last status: ${status}). Run the Tests workflow on this commit (workflow_dispatch), then re-run this job."
    exit 1
  fi
  echo "Tests on ${sha}: ${status}; waiting…"
  sleep 30
done
