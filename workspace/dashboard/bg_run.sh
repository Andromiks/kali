#!/bin/bash
# Background task runner — called by bg_task.php
# Usage: bg_run.sh <task_id> <task_dir> <command>
TASK_ID="$1"
TASK_DIR="$2"
shift 2
COMMAND="$*"

OUT_FILE="${TASK_DIR}/${TASK_ID}.out"
STATUS_FILE="${TASK_DIR}/${TASK_ID}.status"
PID_FILE="${TASK_DIR}/${TASK_ID}.pid"

# Write our PID
echo $$ > "$PID_FILE"

# Run the command, capture output
eval "$COMMAND" > "$OUT_FILE" 2>&1
EXIT_CODE=$?

# Write exit code
echo "$EXIT_CODE" > "$STATUS_FILE"
