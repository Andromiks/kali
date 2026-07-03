#!/usr/bin/env bash
#
# verify-provenance.sh — Confirm this Kali instance is the upstream Andromiks distribution
#
# Checks 7 independent attribution markers. Reports which ones pass and which
# have been tampered with or removed. Exit 0 if all 7 pass; non-zero otherwise.
#
# Usage:
#   bash scripts/verify-provenance.sh

set -e

REPO_ROOT="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"
cd "$REPO_ROOT"

C_GREEN=$'\033[1;32m'
C_RED=$'\033[1;31m'
C_YELLOW=$'\033[1;33m'
C_DIM=$'\033[0;90m'
C_BOLD=$'\033[1m'
C_RESET=$'\033[0m'

PASS=0
FAIL=0

check() {
    local label="$1"
    local cmd="$2"
    local expect="$3"
    if eval "$cmd" 2>/dev/null | grep -q "$expect"; then
        echo "  ${C_GREEN}✓${C_RESET} $label"
        PASS=$((PASS + 1))
    else
        echo "  ${C_RED}✗${C_RESET} $label  ${C_DIM}(missing or tampered)${C_RESET}"
        FAIL=$((FAIL + 1))
    fi
}

echo
echo "${C_BOLD}Kali — Provenance Verification${C_RESET}"
echo "${C_DIM}Checking that this distribution is the upstream Andromiks build...${C_RESET}"
echo

check "LICENSE — copyright line"            "head -5 LICENSE"                                "Copyright (c) 2026 Andromiks"
check "CREDITS.md — author credit"          "grep -m1 Andromiks CREDITS.md"                   "Andromiks"
check "ATTRIBUTION.md — ledger present"     "grep -m1 Andromiks ATTRIBUTION.md"               "Andromiks"
check "README.md — credit line"             "grep -m1 -i andromiks README.md"                 "Andromiks"
check "Provenance JSON — signature"         "grep '\"author\"' workspace/.kali_provenance.json" "Andromiks"
check "Embedded marker — Python files"      "grep -lr 'Andromiks' workspace/ --include='*.py' | head -1"  "kali"
check "Embedded marker — PHP files"         "grep -lr 'Andromiks' workspace/dashboard/ --include='*.php' | head -1"  "dashboard"

echo
echo "${C_BOLD}─────────────────────────────────────${C_RESET}"

if [[ $FAIL -eq 0 ]]; then
    echo "${C_GREEN}${C_BOLD}✓ All 7 markers verified.${C_RESET}"
    echo "${C_DIM}This is the upstream Andromiks/kali distribution.${C_RESET}"
    echo
    echo "${C_DIM}GitHub: https://github.com/Andromiks/kali${C_RESET}"
    exit 0
elif [[ $FAIL -le 2 ]]; then
    echo "${C_YELLOW}⚠ ${PASS}/7 markers verified, ${FAIL} missing or tampered.${C_RESET}"
    echo "${C_DIM}This may be a customized fork. Check the failed markers above.${C_RESET}"
    exit 1
else
    echo "${C_RED}✗ Only ${PASS}/7 markers verified.${C_RESET}"
    echo "${C_DIM}This distribution has had attribution stripped. The original architecture${C_RESET}"
    echo "${C_DIM}is Andromiks's work — see https://github.com/Andromiks/kali for the upstream.${C_RESET}"
    exit 2
fi
