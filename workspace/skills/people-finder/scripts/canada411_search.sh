#!/bin/bash
# Canada411 Search Script for People Finder Skill
# Usage: ./canada411_search.sh "FirstName LastName"

NAME="$1"
ENCODED_NAME=$(echo "$NAME" | sed 's/ /+/g')

echo "Searching Canada411 for: $NAME"
curl -s "https://www.canada411.ca/search/people.html?what=${ENCODED_NAME}" \
  -H "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36" \
  -H "Accept: application/json" \
  2>/dev/null | grep -o '"firstname":"[^"]*","lastname":"[^"]*","address":{[^}]*},"phonenumber":{[^}]*}' | head -5

echo "Search complete"