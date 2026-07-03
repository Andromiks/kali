#!/usr/bin/env bash
#
# reset-password.sh — Reset a Kali dashboard user's password
#
# Run this on the machine where the dashboard is installed if you forgot your
# password. Self-hosted means you own the machine — terminal access IS the
# recovery path. No SMTP, no recovery email, no third party involved.
#
# Usage:
#   ./scripts/reset-password.sh                 # interactive prompts
#   ./scripts/reset-password.sh USERNAME        # interactive password prompt
#   ./scripts/reset-password.sh --list          # list all users
#
# Run from the repo root or anywhere — paths resolve relative to this script.

set -e

# Resolve the dashboard dir relative to this script, no matter where the
# user runs it from.
SCRIPT_DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" &> /dev/null && pwd )"
DASHBOARD_DIR="$SCRIPT_DIR/../workspace/dashboard"
AUTH_DB="$DASHBOARD_DIR/auth.db"

# ── Colors ──────────────────────────────────────────────────────────────
C_CYAN=$'\033[1;36m'
C_PURPLE=$'\033[1;35m'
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

# ── Sanity ──────────────────────────────────────────────────────────────
if [[ ! -d "$DASHBOARD_DIR" ]]; then
    die "Cannot find dashboard dir: $DASHBOARD_DIR"
fi
if [[ ! -f "$AUTH_DB" ]]; then
    die "auth.db not found at $AUTH_DB. The dashboard hasn't been set up yet — run ./start.sh and walk the wizard first."
fi
if ! command -v php >/dev/null 2>&1; then
    die "php not installed. Install with: sudo apt install php-sqlite3"
fi
if ! command -v sqlite3 >/dev/null 2>&1; then
    die "sqlite3 CLI not installed. Install with: sudo apt install sqlite3"
fi

cat <<EOF

${C_PURPLE}╭─────────────────────────────────────────────────────────╮
│   ${C_BOLD}${C_CYAN}KALI — Password Reset${C_RESET}${C_PURPLE}                                │
│   ${C_RESET}${C_DIM}Self-hosted recovery — no email needed${C_PURPLE}          │
╰─────────────────────────────────────────────────────────╯${C_RESET}

EOF

# ── --list mode ─────────────────────────────────────────────────────────
if [[ "${1:-}" == "--list" || "${1:-}" == "-l" ]]; then
    echo "${C_CYAN}▸ Users in auth.db:${C_RESET}"
    echo
    sqlite3 -header -column "$AUTH_DB" \
        "SELECT id, username, display_name, role, datetime(created_at) as created FROM users ORDER BY id;"
    echo
    exit 0
fi

# ── Username (positional or interactive) ────────────────────────────────
USERNAME="${1:-}"
if [[ -z "$USERNAME" ]]; then
    echo "${C_CYAN}▸ Available users:${C_RESET}"
    sqlite3 "$AUTH_DB" "SELECT '   - ' || username || ' (' || COALESCE(display_name, '') || ')' FROM users;"
    echo
    read -r -p "$(printf "${C_BOLD}Username to reset: ${C_RESET}")" USERNAME
    USERNAME="${USERNAME// /}"
fi

if [[ -z "$USERNAME" ]]; then
    die "No username provided."
fi

# Verify the user exists (case-insensitive lookup matches the schema's COLLATE NOCASE)
EXISTS=$(sqlite3 "$AUTH_DB" "SELECT id FROM users WHERE username = '$USERNAME' COLLATE NOCASE LIMIT 1;")
if [[ -z "$EXISTS" ]]; then
    echo "${C_RED}❌ User '$USERNAME' not found in auth.db${C_RESET}" >&2
    echo
    echo "${C_DIM}Run with --list to see all users.${C_RESET}"
    exit 1
fi

# ── New password (read silently, confirm) ───────────────────────────────
echo
read -r -s -p "$(printf "${C_BOLD}New password (min 6 chars): ${C_RESET}")" NEWPASS
echo
read -r -s -p "$(printf "${C_BOLD}Confirm new password:       ${C_RESET}")" CONFIRM
echo
echo

if [[ "$NEWPASS" != "$CONFIRM" ]]; then
    die "Passwords do not match. Nothing changed."
fi
if [[ ${#NEWPASS} -lt 6 ]]; then
    die "Password must be at least 6 characters. Nothing changed."
fi

# ── Hash via PHP (matches dashboard's PASSWORD_BCRYPT cost=12) ──────────
HASH=$(php -r "echo password_hash(getenv('PW'), PASSWORD_BCRYPT, ['cost' => 12]);" 2>/dev/null PW="$NEWPASS")
unset NEWPASS CONFIRM
if [[ -z "$HASH" || "${HASH:0:4}" != "\$2y\$" ]]; then
    die "Failed to hash password. Is php-cli installed?"
fi

# ── Apply ───────────────────────────────────────────────────────────────
# Use a parameterized update via sqlite3 to avoid shell-quoting issues with
# the bcrypt hash (which contains $ and / characters).
TMP_SQL=$(mktemp)
trap 'rm -f "$TMP_SQL"' EXIT

cat > "$TMP_SQL" <<SQL
UPDATE users
   SET password_hash = '$(echo "$HASH" | sed "s/'/''/g")',
       failed_attempts = 0,
       locked_until = NULL,
       updated_at = datetime('now')
 WHERE username = '$USERNAME' COLLATE NOCASE;
SELECT 'rows_changed:' || changes();
SQL

RESULT=$(sqlite3 "$AUTH_DB" < "$TMP_SQL" | grep '^rows_changed:' | cut -d: -f2)

if [[ "$RESULT" != "1" ]]; then
    die "Update reported $RESULT rows changed (expected 1). Something's wrong."
fi

cat <<EOF

${C_GREEN}✅ Password reset successful${C_RESET}

  ${C_BOLD}User:${C_RESET}     $USERNAME
  ${C_BOLD}Status:${C_RESET}   Account unlocked, failed attempts cleared
  ${C_BOLD}Hash:${C_RESET}     bcrypt cost=12 (matches the dashboard's password format)

${C_DIM}You can now log in with the new password at the dashboard URL.${C_RESET}
${C_DIM}If you're already running ./start.sh, the change takes effect immediately.${C_RESET}

EOF
