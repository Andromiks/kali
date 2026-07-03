#!/usr/bin/env bash
# verify-no-hardcoded-literals.sh — fail if forbidden literals appear
# in any git-tracked file outside allowed exceptions (*.example.json,
# the .kiro/specs docs, chat2.php).
#
# Scans only git-tracked files — files ignored by .gitignore never
# ship to GitHub and are not checked.

set -euo pipefail

cd "$(dirname "$0")/.."

# Patterns that should NEVER appear in a tracked file.
# Escape regex metacharacters (grep -E).
FORBIDDEN=(
    "192\\.168\\.0\\.10"
    "/home/kali/\\.npm-global/bin/agent-browser"
)

# Path prefixes we care about (tracked files under these paths).
# We check tracked PHP and Python source, plus any tracked shell scripts.
INCLUDE_REGEX='\.(php|py|sh|json)$'

# Files that are allowed to contain the literals (examples, docs, phasing-out).
EXCLUDE_REGEX='\.example\.(json|md)$|^\.kiro/specs/|^MDFiles/|^docs/|chat2\.php$'

FAILED=0
for pattern in "${FORBIDDEN[@]}"; do
    echo
    echo "── checking tracked files for: $pattern ──"

    # Get list of tracked files that match the include regex
    tracked_files=$(git ls-files | grep -E "$INCLUDE_REGEX" | grep -vE "$EXCLUDE_REGEX" || true)

    if [ -z "$tracked_files" ]; then
        continue
    fi

    HITS=$(echo "$tracked_files" | xargs -I{} grep -HEn "$pattern" "{}" 2>/dev/null || true)
    if [ -n "$HITS" ]; then
        echo "❌ matches in tracked files:" >&2
        echo "$HITS" | head -30 >&2
        FAILED=1
    fi
done

echo
if [ "$FAILED" -eq 0 ]; then
    echo "✅ no forbidden literals in tracked source"
    exit 0
else
    echo "❌ migration incomplete — forbidden literals found above" >&2
    echo "(files in .gitignore are not checked; chat2.php is excluded per the phasing-out directive)" >&2
    exit 1
fi
