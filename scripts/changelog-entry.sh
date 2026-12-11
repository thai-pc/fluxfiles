#!/usr/bin/env bash
#
# Print the CHANGELOG.md entry that shipped a release tag.
#
# The `[X.Y.Z]` headings in CHANGELOG.md are the changelog's own counter, not a package
# version, so an entry is found by its `> Released:` line naming the tag in backticks
# (`core-v1.11.0`), never by the heading. Prints the entry body (the lines between its
# `## [...]` heading and the next one, outer blank lines trimmed) and exits 1 when no
# entry names the tag, 2 when more than one does.
#
#   bash scripts/changelog-entry.sh <tag> [CHANGELOG.md]
#
# Used by scripts/push-tags.sh (refuse a tag with no entry) and by
# .github/workflows/github-release.yml (the release body).
set -euo pipefail

tag="${1:?usage: changelog-entry.sh <tag> [CHANGELOG.md]}"
file="${2:-$(cd "$(dirname "$0")/.." && pwd)/CHANGELOG.md}"
[ -f "$file" ] || { echo "no changelog at $file" >&2; exit 1; }

awk -v tag="$tag" '
    function flush() {
        if (named) { hits++; out = body }
        body = ""; named = 0
    }
    /^## / { flush(); inside = 1; next }
    inside {
        body = body $0 "\n"
        if ($0 ~ /^> Released:/ && index($0, "`" tag "`") > 0) named = 1
    }
    END {
        flush()
        if (hits == 0) { print "no CHANGELOG entry has a `> Released:` line naming `" tag "`" > "/dev/stderr"; exit 1 }
        if (hits > 1)  { print hits " CHANGELOG entries name `" tag "` in their `> Released:` line" > "/dev/stderr"; exit 2 }
        sub(/^\n+/, "", out); sub(/\n+$/, "", out)
        print out
    }
' "$file"
