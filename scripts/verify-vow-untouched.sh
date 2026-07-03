#!/usr/bin/env bash
# verify-vow-untouched.sh — fail if any vow-protected file is in the diff
#
# Wave 8 of github-publishable-onboarding.
#
# Usage:
#   scripts/verify-vow-untouched.sh                 # check diff against HEAD~1
#   scripts/verify-vow-untouched.sh staged          # check staged changes
#   scripts/verify-vow-untouched.sh against main    # check diff vs main
#
# Exit 0: clean. Exit 1: vow-protected file modified.

set -euo pipefail

cd "$(dirname "$0")/.."

PROTECTED=(
    "workspace/SOUL.md"
    "workspace/PERSONALITY_CONFIG.md"
    "workspace/VOW_ENFORCEMENT.md"
    "workspace/kali_personality_engine.py"
)

MODE="${1:-HEAD~1}"
case "$MODE" in
    staged) DIFF_CMD="git diff --cached --name-only" ;;
    against) DIFF_CMD="git diff --name-only ${2:-main}" ;;
    *)       DIFF_CMD="git diff --name-only ${MODE}" ;;
esac

CHANGED=$($DIFF_CMD 2>/dev/null || echo "")

FAILED=0

for f in "${PROTECTED[@]}"; do
    if echo "$CHANGED" | grep -qx "$f"; then
        echo "❌ vow-protected file in diff: $f" >&2
        FAILED=1
    fi
done

# Check for vow-marker changes inside IDENTITY_CORE.md
if echo "$CHANGED" | grep -qx "workspace/IDENTITY_CORE.md"; then
    DIFF_CONTENT=$(git diff "$MODE" -- workspace/IDENTITY_CORE.md 2>/dev/null || echo "")
    if echo "$DIFF_CONTENT" | grep -E '^[+-].*<vow>|^[+-].*</vow>|^[+-].*VOW_BLOCK' >/dev/null; then
        echo "❌ vow block in IDENTITY_CORE.md modified" >&2
        FAILED=1
    fi
fi

if [ "$FAILED" -eq 0 ]; then
    echo "✅ vow-protected files unchanged"
    exit 0
else
    echo
    echo "These files protect Kali's identity, vows, and personality." >&2
    echo "If you are intentionally changing them, this script should fail loud." >&2
    exit 1
fi
