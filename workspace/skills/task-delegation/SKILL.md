---
name: task-delegation
description: Delegate tasks to subagents for parallel execution. Run multiple research threads, background tasks, or independent operations simultaneously. Up to 8 concurrent subagents.
---

# Task Delegation & Subagent Skill

Run multiple tasks in parallel using OpenClaw subagents. Up to 8 concurrent subagents can work simultaneously.

## CORE CONCEPT

When Master gives you a complex task, break it into independent subtasks and run them in parallel instead of doing everything sequentially. This is faster and more thorough.

## SPAWNING SUBAGENTS

### Method 1: Background shell tasks (Simple)
```bash
# Run multiple commands in parallel
(curl -sL "https://site1.com" > /tmp/research_1.txt) &
(curl -sL "https://site2.com" > /tmp/research_2.txt) &
(curl -sL "https://site3.com" > /tmp/research_3.txt) &
wait  # Wait for all to finish

# Read results
cat /tmp/research_1.txt /tmp/research_2.txt /tmp/research_3.txt
```

### Method 2: OpenClaw agent subturns (Full AI reasoning)
```bash
# Spawn a subagent for a specific task
openclaw agent --message "Research Twilio voice API pricing and features. Write findings to /tmp/twilio_research.md" \
  --session-id "subtask-twilio-$(date +%s)" \
  --local --json 2>/dev/null

# Spawn another subagent for a different task
openclaw agent --message "Research Vonage voice API pricing and features. Write findings to /tmp/vonage_research.md" \
  --session-id "subtask-vonage-$(date +%s)" \
  --local --json 2>/dev/null
```

### Method 3: Parallel subagents with results collection
```bash
# Launch multiple subagents in parallel
(openclaw agent --message "TASK 1 DESCRIPTION. Save results to /tmp/subtask_1.txt" \
  --session-id "sub1-$(date +%s)" --local --json 2>/dev/null && echo "TASK1_DONE") &
PID1=$!

(openclaw agent --message "TASK 2 DESCRIPTION. Save results to /tmp/subtask_2.txt" \
  --session-id "sub2-$(date +%s)" --local --json 2>/dev/null && echo "TASK2_DONE") &
PID2=$!

(openclaw agent --message "TASK 3 DESCRIPTION. Save results to /tmp/subtask_3.txt" \
  --session-id "sub3-$(date +%s)" --local --json 2>/dev/null && echo "TASK3_DONE") &
PID3=$!

# Wait for all
wait $PID1 $PID2 $PID3

# Compile results
echo "=== COMPILED RESULTS ==="
cat /tmp/subtask_1.txt /tmp/subtask_2.txt /tmp/subtask_3.txt
```

## TASK BREAKDOWN PATTERNS

### Research Task
Master says: "Research the best VPN services"
1. Subagent 1: Search and summarize top 5 VPN services
2. Subagent 2: Research VPN pricing comparisons
3. Subagent 3: Research VPN security/privacy reviews
4. Main agent: Compile all findings into a report

### Multi-Site Scan
Master says: "Check all our services"
1. Subagent 1: Check web server status
2. Subagent 2: Check email server
3. Subagent 3: Check network devices
4. Main agent: Compile status report

### Investigation Task
Master says: "Find out everything about [topic]"
1. Subagent 1: Web search for recent news
2. Subagent 2: Search technical documentation

<!-- Full reference in skill_references_archive -->
