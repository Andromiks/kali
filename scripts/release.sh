#!/usr/bin/env bash
#
# release.sh — Cut a new Kali release.
#
# What it does:
#   1. Validates the new version follows semver (MAJOR.MINOR.PATCH)
#   2. Confirms the working tree is clean (unless --allow-dirty)
#   3. Bumps the repo-root VERSION file
#   4. Commits the bump
#   5. Creates a git tag  (v<version>)
#   6. Prints the follow-up commands you need to publish it (push + gh release)
#
# The dashboard's api/check_updates.php watches for new tags/releases on
# GitHub every 24h. Once you push the tag + create a Release, every user's
# dashboard sees the red dot on their version pill the next time they load.
#
# Usage:
#   scripts/release.sh 10.7.6
#   scripts/release.sh 10.7.6 --allow-dirty
#
# Before running:
#   - Update dashboard/CHANGELOG.md with a block for the new version
#   - (Optional) Add a matching entry to includes/whats_new_modal.php's
#     KALI_VERSION_HISTORY array
#
# @author Andromiks (https://github.com/Andromiks)

set -euo pipefail

cd "$(dirname "$0")/.."
REPO_ROOT="$PWD"

C_CYAN=$'\033[1;36m'
C_GREEN=$'\033[1;32m'
C_YELLOW=$'\033[1;33m'
C_RED=$'\033[1;31m'
C_DIM=$'\033[0;90m'
C_BOLD=$'\033[1m'
C_RESET=$'\033[0m'

die() {
    echo "${C_RED}❌ $*${C_RESET}" >&2
    exit 1
}

# ─── Parse args ───────────────────────────────────────────────────
new_version="${1:-}"
if [[ -z "$new_version" || "$new_version" == "-h" || "$new_version" == "--help" ]]; then
    cat <<EOF
${C_BOLD}usage:${C_RESET} $0 <version> [--allow-dirty]

  version         MAJOR.MINOR.PATCH — e.g. 10.7.6
  --allow-dirty   proceed even if there are uncommitted changes

Example:
  ${C_DIM}$0 10.7.6${C_RESET}
EOF
    exit 1
fi

# Strip leading 'v' if present
new_version="${new_version#v}"

if [[ ! "$new_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    die "Version must be MAJOR.MINOR.PATCH (e.g. 10.7.6). Got: $new_version"
fi

allow_dirty=false
for arg in "$@"; do
    [[ "$arg" == "--allow-dirty" ]] && allow_dirty=true
done

# ─── Check current state ──────────────────────────────────────────
if [[ ! -f VERSION ]]; then
    die "VERSION file not found at repo root. Are you in the right directory?"
fi

current_version=$(cat VERSION | tr -d '[:space:]')
current_version="${current_version#v}"

if [[ "$current_version" == "$new_version" ]]; then
    die "Version $new_version is already the current version. Bump it."
fi

# Semver ordering check
if ! printf '%s\n%s\n' "$current_version" "$new_version" | sort -V -C 2>/dev/null; then
    echo "${C_YELLOW}⚠️  New version ${new_version} sorts below current ${current_version}.${C_RESET}"
    read -r -p "Downgrade the VERSION file anyway? [y/N] " reply
    [[ "${reply,,}" == "y" || "${reply,,}" == "yes" ]] || die "Aborted."
fi

if [[ "$allow_dirty" != true ]] && [[ -n "$(git status --porcelain)" ]]; then
    echo "${C_RED}Working tree not clean:${C_RESET}"
    git status --short
    die "Commit / stash first, or re-run with --allow-dirty."
fi

# Check if the tag already exists locally
tag="v$new_version"
if git rev-parse "$tag" >/dev/null 2>&1; then
    die "Tag $tag already exists locally. Bump to a fresh version or 'git tag -d $tag' first."
fi

# ─── Confirm ──────────────────────────────────────────────────────
echo
echo "${C_BOLD}${C_CYAN}📦 Cutting release${C_RESET}"
echo "  ${C_DIM}Current version:${C_RESET}  v$current_version"
echo "  ${C_DIM}New version:${C_RESET}      ${C_GREEN}v$new_version${C_RESET}"
echo "  ${C_DIM}Tag to create:${C_RESET}    ${C_GREEN}$tag${C_RESET}"
echo

# Warn if CHANGELOG.md wasn't updated for the new version
if ! grep -q -e "$new_version" -e "v$new_version" workspace/dashboard/CHANGELOG.md 2>/dev/null; then
    echo "${C_YELLOW}⚠️  workspace/dashboard/CHANGELOG.md doesn't mention v$new_version yet.${C_RESET}"
    echo "${C_YELLOW}   You probably want to add release notes before publishing.${C_RESET}"
    echo
fi

read -r -p "Continue? [y/N] " reply
if [[ "${reply,,}" != "y" && "${reply,,}" != "yes" ]]; then
    echo "Aborted."
    exit 0
fi

# ─── Bump + commit + tag ──────────────────────────────────────────
echo "$new_version" > VERSION

git add VERSION
# Also stage the CHANGELOG if it was modified (common companion edit)
if [[ -n "$(git status --porcelain workspace/dashboard/CHANGELOG.md 2>/dev/null)" ]]; then
    git add workspace/dashboard/CHANGELOG.md
fi
# And the whats_new_modal in case the maintainer edited it
if [[ -n "$(git status --porcelain workspace/dashboard/includes/whats_new_modal.php 2>/dev/null)" ]]; then
    git add workspace/dashboard/includes/whats_new_modal.php
fi

git commit -m "Release v$new_version" > /dev/null
git tag "$tag"
echo "${C_GREEN}  ✓${C_RESET} Committed and tagged $tag"

# ─── Verify the verify scripts still pass ─────────────────────────
if [[ -x scripts/verify-no-hardcoded-literals.sh ]]; then
    if ! bash scripts/verify-no-hardcoded-literals.sh >/dev/null 2>&1; then
        echo "${C_YELLOW}⚠️  verify-no-hardcoded-literals.sh reports issues.${C_RESET}"
        echo "${C_YELLOW}   Re-run it manually and fix before pushing.${C_RESET}"
    fi
fi

# ─── Next steps ───────────────────────────────────────────────────
branch=$(git rev-parse --abbrev-ref HEAD)
echo
echo "${C_BOLD}${C_CYAN}────────────────────────────────────────────────${C_RESET}"
echo "${C_BOLD}Next steps to publish v$new_version:${C_RESET}"
echo
echo "  ${C_DIM}# 1. Push the branch and the tag${C_RESET}"
echo "  git push origin $branch --tags"
echo

if command -v gh >/dev/null 2>&1; then
    echo "  ${C_DIM}# 2. Create a GitHub Release from the tag${C_RESET}"
    echo "  ${C_DIM}#    (release notes auto-generated from commits since the last tag)${C_RESET}"
    echo "  gh release create $tag --title \"Kali $tag\" --generate-notes"
    echo
    echo "  ${C_DIM}# Or if you want to write custom release notes:${C_RESET}"
    echo "  gh release create $tag --title \"Kali $tag\" --notes-file /path/to/notes.md"
else
    echo "  ${C_DIM}# 2. Install gh CLI (https://cli.github.com) or use the GitHub web UI"
    echo "  #    to create a Release from tag $tag.${C_RESET}"
    echo "  ${C_DIM}#    Web: Go to https://github.com/Andromiks/kali/releases/new${C_RESET}"
fi
echo "${C_BOLD}${C_CYAN}────────────────────────────────────────────────${C_RESET}"
echo
echo "${C_DIM}Every dashboard checks GitHub every 24h. Users see the${C_RESET}"
echo "${C_DIM}red-dot 'update available' indicator within a day.${C_RESET}"
