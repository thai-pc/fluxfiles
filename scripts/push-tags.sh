#!/usr/bin/env bash
#
# Push release tags only when every publish workflow would accept them.
#
#   bash scripts/push-tags.sh [--dry-run] <tag>...
#
# Create the tags locally first (`git tag core-v1.12.0 <commit>`), then let this push
# them. It refuses, before anything leaves the machine:
#   - more than 3 tags to push: GitHub skips the push-triggered workflows of every tag
#     when one push carries more than 3, so the packages silently never publish;
#   - a tag whose commit is not on origin/master (each publish workflow refuses that too);
#   - a commit whose Tests run on master (push or workflow_dispatch) is not finished and
#     green, the same check as .github/scripts/require-green-tests.sh, minus the wait;
#   - version files at the tagged commit that disagree with the tag, as each publish
#     workflow checks: the WordPress header Version, FLUXFILES_VERSION and readme.txt
#     Stable tag; package.json for the npm packages; pyproject.toml for python. Core and
#     Laravel are versioned by the tag alone;
#   - a CHANGELOG.md at the tagged commit with no single entry whose `> Released:` line
#     names the tag (scripts/changelog-entry.sh; github-release.yml uses that entry as
#     the release body).
# A tag already on origin at the same commit is skipped; at another commit it is refused.
# --dry-run runs every check and prints the push it would make.
#
# Needs git, gh (authenticated) and node (package.json); python3 for python tags.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
REMOTE="${PUSH_TAGS_REMOTE:-origin}"
MAX_TAGS=3

dry=0
tags=()
for arg in "$@"; do
    case "$arg" in
        --dry-run) dry=1 ;;
        -h|--help) sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        -*) echo "unknown option $arg" >&2; exit 2 ;;
        *) tags+=("$arg") ;;
    esac
done
[ "${#tags[@]}" -gt 0 ] || { echo "usage: push-tags.sh [--dry-run] <tag>..." >&2; exit 2; }

fail=0
err() { echo "  ERROR: $*" >&2; fail=1; }

# The repo's GitHub slug, for gh (works from a fork checkout or a worktree too).
repo="$(git -C "$ROOT" remote get-url "$REMOTE" | sed -E 's#(git@github.com:|https://github.com/)##; s#\.git$##')"

git -C "$ROOT" fetch --quiet --no-tags "$REMOTE" master
master="$(git -C "$ROOT" rev-parse "refs/remotes/$REMOTE/master")"

# Read a file as it is at the tagged commit, not in the worktree.
at() { git -C "$ROOT" show "$1:$2" 2>/dev/null; }

# check <label> <actual> <file>   (uses $version)
check() {
    if [ "$2" != "$version" ]; then err "$1 in $3 is '${2:-<missing>}' but the tag says '$version'"; fi
}

to_push=()
for tag in "${tags[@]}"; do
    echo "== $tag"
    pkg="${tag%%-v*}"
    version="${tag#"$pkg"-v}"
    if [ "$pkg" = "$tag" ] || ! printf '%s' "$version" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$'; then
        err "expected <package>-vX.Y.Z, got $tag"; continue
    fi
    case "$pkg" in
        core|laravel|wordpress|python|sdk|react|vue|ckeditor4|ckeditor5|tinymce|summernote|node|mcp) ;;
        *) err "unknown package '$pkg' (no publish workflow takes $tag)"; continue ;;
    esac

    if ! sha="$(git -C "$ROOT" rev-parse --verify --quiet "refs/tags/$tag^{commit}")"; then
        err "no local tag $tag (create it first: git tag $tag <commit>)"; continue
    fi
    echo "   commit $sha"

    # The commit the tag points at on the remote: the peeled ref for an annotated tag.
    remote_sha="$(git -C "$ROOT" ls-remote --tags "$REMOTE" "refs/tags/$tag*" \
        | awk -v plain="refs/tags/$tag" -v peeled="refs/tags/$tag^{}" \
            '$2 == plain { p = $1 } $2 == peeled { c = $1 } END { print (c != "" ? c : p) }')"

    if ! git -C "$ROOT" merge-base --is-ancestor "$sha" "$master"; then
        err "$sha is not on $REMOTE/master (publish workflows refuse a tag cut from another branch)"
    fi

    # The Tests gate the publish workflows apply, without waiting: the newest push or
    # dispatch run of test.yml for this exact commit must be completed and green.
    run="$(gh api "repos/$repo/actions/workflows/test.yml/runs?head_sha=$sha&per_page=30" \
        --jq '[.workflow_runs[] | select(.event == "push" or .event == "workflow_dispatch")]
              | sort_by(.created_at) | last
              | if . == null then "none - -" else "\(.status) \(.conclusion // "-") \(.html_url)" end' 2>/dev/null)" \
        || run="error - -"
    read -r status conclusion url <<<"$run"
    if [ "$status" = "completed" ] && [ "$conclusion" = "success" ]; then
        echo "   Tests green: $url"
    elif [ "$status" = "none" ]; then
        err "no Tests run on master for $sha (merge first, or dispatch Tests on master)"
    elif [ "$status" = "error" ]; then
        err "could not read the Tests runs for $sha (is gh authenticated for $repo?)"
    else
        err "Tests on $sha: status '$status', conclusion '$conclusion' ($url); push once it is green"
    fi

    case "$pkg" in
        wordpress)
            header="$(at "$sha" packages/wordpress/fluxfiles.php | sed -n 's/^ \* Version: *//p' | head -1)"
            const="$(at "$sha" packages/wordpress/fluxfiles.php | sed -n "s/^define('FLUXFILES_VERSION', '\([^']*\)');/\1/p" | head -1)"
            stable="$(at "$sha" packages/wordpress/readme.txt | sed -n 's/^Stable tag: *//p' | head -1)"
            check "Plugin header Version:" "$header" packages/wordpress/fluxfiles.php
            check "FLUXFILES_VERSION" "$const" packages/wordpress/fluxfiles.php
            check "Stable tag:" "$stable" packages/wordpress/readme.txt
            ;;
        python)
            pyver="$(at "$sha" packages/python/pyproject.toml \
                | python3 -c 'import sys, tomllib; print(tomllib.loads(sys.stdin.read())["project"]["version"])' 2>/dev/null || true)"
            check "version" "$pyver" packages/python/pyproject.toml
            ;;
        core|laravel) ;;   # versioned by the tag
        *)
            jsver="$(at "$sha" "packages/$pkg/package.json" \
                | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>console.log(JSON.parse(s).version))' 2>/dev/null || true)"
            check "version" "$jsver" "packages/$pkg/package.json"
            ;;
    esac

    if changelog="$(at "$sha" CHANGELOG.md)"; then
        tmp="$(mktemp)"
        printf '%s\n' "$changelog" > "$tmp"
        if bash "$ROOT/scripts/changelog-entry.sh" "$tag" "$tmp" >/dev/null 2>"$tmp.err"; then
            echo "   CHANGELOG entry found"
        else
            err "CHANGELOG.md at $sha: $(cat "$tmp.err")"
        fi
        rm -f "$tmp" "$tmp.err"
    else
        err "no CHANGELOG.md at $sha"
    fi

    if [ -n "$remote_sha" ]; then
        if [ "$remote_sha" = "$sha" ]; then
            echo "   already on $REMOTE at this commit; skipped"
        else
            err "$tag is already on $REMOTE at $remote_sha, not $sha (never move a release tag)"
        fi
    else
        to_push+=("$tag")
    fi
done

if [ "${#to_push[@]}" -gt "$MAX_TAGS" ]; then
    err "${#to_push[@]} tags to push; GitHub skips the publish workflows when one push carries more than $MAX_TAGS. Push them in batches."
fi

if [ "$fail" != 0 ]; then
    echo "Refusing to push." >&2
    exit 1
fi
if [ "${#to_push[@]}" -eq 0 ]; then
    echo "Nothing to push."
    exit 0
fi

refs=()
for tag in "${to_push[@]}"; do refs+=("refs/tags/$tag"); done
if [ "$dry" = 1 ]; then
    echo "Dry run, would run: git push --atomic $REMOTE ${refs[*]}"
    exit 0
fi
git -C "$ROOT" push --atomic "$REMOTE" "${refs[@]}"
