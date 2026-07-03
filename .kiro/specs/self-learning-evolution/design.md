# Design Document: Self-Learning Evolution

## Overview

The Self-Learning Evolution system closes Kali's "last mile" problem: high-confidence knowledge from six learning subsystems sits in SQL tables but only surfaces via FTS5 keyword matching. This design introduces four interconnected components:

1. **Promotion Pipeline** — Scans all knowledge sources, selects items above a confidence threshold, deduplicates, and injects them into SOUL.md between marker comments. Runs every 30 minutes.
2. **Conversation Learner** — Extracts insights from natural dialogue (not just task execution) using LLM analysis. Feeds into the same confidence-gated pipeline.
3. **Self-Enhancement Engine** — Identifies capability gaps from the self-model and recurring errors, generates structured improvement proposals, executes approved ones, and measures outcomes.
4. **Decay System** — Reduces confidence on stale promoted items, ensuring the SOUL_Block stays current.

All four components live in a single new module (`kali_evolution_engine.py`) running as the 10th thread in `kali_alive_daemon.py`. The context retriever gets a new always-loaded Layer 1b. The dashboard gets new configuration and visibility sections.

## Architecture

```mermaid
graph TB
    subgraph "Knowledge Sources (Existing)"
        TL[kali_task_lessons]
        EF[kali_error_fixes]
        LB[kali_learned_behaviors]
        AS[kali_auto_skills]
        AD[kali_dreams / autodream key_facts]
        SM[kali_self_model]
    end

    subgraph "New: Conversation Learner"
        CL[Conversation Learner]
        CI[kali_conversation_insights]
        CL -->|extracts| CI
    end

    subgraph "New: Evolution Engine Thread"
        PP[Promotion Pipeline]
        DS[Decay System]
        SE[Self-Enhancement Engine]
        EL[kali_evolution_log]
    end

    subgraph "New: SQL Tables"
        PI[kali_promoted_items]
        CI2[kali_conversation_insights]
        EP[kali_enhancement_proposals]
        ES[kali_enhancement_steps]
        EL2[kali_evolution_log]
    end

    subgraph "Integration Points"
        SOUL[SOUL.md EVOLVED_WISDOM block]
        CR[Context Retriever Layer 1b]
        DAE[Alive Daemon Thread 10]
        DASH[Dashboard Settings + View]
        SJ[Self-Reflection Journal]
    end

    TL --> PP
    EF --> PP
    LB --> PP
    AS --> PP
    AD --> PP
    SM --> SE
    CI --> PP

    PP -->|write| PI
    PP -->|inject| SOUL
    PP -->|log| EL
    DS -->|decay| PI
    DS -->|log| EL
    SE -->|create| EP
    SE -->|log steps| ES
    SE -->|log| EL

    PI -->|read| CR
    DAE -->|runs| PP
    DAE -->|runs| DS
    DAE -->|runs| SE
    DAE -->|runs| CL
```

### Data Flow — Promotion Cycle (Every 30 Minutes)

```mermaid
sequenceDiagram
    participant D as Alive Daemon
    participant E as Evolution Engine
    participant DB as kali_memory.db
    participant S as SOUL.md
    participant CR as Context Retriever

    D->>E: evolution_engine_thread tick
    E->>DB: Query all knowledge sources (confidence >= 0.8)
    DB-->>E: Candidate items
    E->>E: Deduplicate by normalized content
    E->>E: Rank by confidence, cap at max_promoted (20)
    E->>DB: Decay stale items (-0.05/week if unconfirmed 14+ days)
    E->>DB: Demote items below 0.6
    E->>DB: UPSERT kali_promoted_items
    E->>S: Strip old EVOLVED_WISDOM block
    E->>S: Write new block with categorized items
    E->>DB: Log to kali_evolution_log
    Note over CR: On next request, Layer 1b reads kali_promoted_items
```

## Components and Interfaces

### 1. `kali_evolution_engine.py` — Main Module

Single file at `workspace/kali_evolution_engine.py`. Contains all four subsystems.

```python
class EvolutionEngine:
    """Orchestrates promotion, conversation learning, self-enhancement, and decay."""

    def __init__(self, db_path=None):
        """Initialize with path to kali_memory.db. Creates tables if needed."""

    def close(self):
        """Close DB connection."""

    # ─── Promotion Pipeline ───

    def run_promotion_cycle(self) -> dict:
        """
        Main promotion loop. Called every 30 minutes.
        Returns: {promoted: int, demoted: int, unchanged: int, decayed: int}
        """

    def _gather_candidates(self) -> list[dict]:
        """
        Query all 7 knowledge sources for items with confidence >= promotion_threshold.
        Returns list of: {source_table, source_id, content, confidence, category, last_confirmed}
        """

    def _deduplicate_candidates(self, candidates: list[dict]) -> list[dict]:
        """
        Remove duplicates by normalized content comparison.
        Keeps the item with highest confidence.
        Normalization: lowercase, strip punctuation, collapse whitespace.
        """

    def _categorize_item(self, item: dict) -> str:
        """
        Assign category based on source_table:
          kali_task_lessons -> 'Critical Lessons'
          kali_error_fixes -> 'Error Prevention'
          kali_learned_behaviors -> 'Behavioral Insights'
          kali_auto_skills -> 'Proven Workflows'
          kali_conversation_insights -> category from insight
          kali_dreams -> 'Behavioral Insights'
        """

    def _write_soul_block(self, promoted_items: list[dict]):
        """
        Inject promoted items into SOUL.md between markers.
        Pattern: same as writePersonalityConfig() — strip old block, append new.
        """

    def _sync_promoted_table(self, promoted_items: list[dict]):
        """
        UPSERT kali_promoted_items to match current promoted set.
        Remove rows no longer promoted. Add new promotions.
        """

    # ─── Conversation Learner ───

    def run_conversation_learning(self) -> int:
        """
        Process unanalyzed conversations. Called every 60 seconds from realtime_learning_thread.
        Returns: number of insights extracted.
        """

    def _get_unprocessed_conversations(self) -> list[dict]:
        """
        Query unified_conversations for sessions with 3+ user messages
        that haven't been processed (learning_processed = 0 or NULL).
        Groups by session_id, returns conversation blocks.
        """

    def _extract_insights(self, conversation: list[dict]) -> list[dict]:
        """
        LLM analysis of a conversation block.
        Extracts: preferences, corrections, facts, patterns.
        Returns list of: {category, insight, confidence, evidence_ids}
        """

    def _upsert_insight(self, insight: dict):
        """
        Check for existing similar insight via LLM comparison.
        If match: bump confidence +0.15, update evidence.
        If new: insert with initial confidence.
        """

    # ─── Self-Enhancement ───

    def run_weekly_gap_analysis(self) -> list[dict]:
        """
        Weekly analysis. Reads SELF_MODEL.md, low-confidence lessons, recurring errors.
        Generates enhancement proposals. Returns list of proposals created.
        """

    def _identify_gaps(self) -> list[dict]:
        """
        Combine: self_model domains with strength_score < 0.4,
        task_lessons with confidence < 0.5 (things not learned well),
        error_fixes with times_seen >= 3 (recurring problems).
        Returns: [{gap_description, evidence, severity}]
        """

    def _generate_proposal(self, gap: dict) -> dict:
        """
        LLM generates a structured enhancement proposal.
        Returns: {gap, steps, expected_outcome, effort, risk, requires_approval}
        """

    def execute_proposal(self, proposal_id: int) -> dict:
        """
        Execute an approved proposal step by step.
        Logs each step to kali_enhancement_steps.
        Returns: {status, steps_completed, steps_failed}
        """

    def _verify_enhancement(self, proposal_id: int) -> dict:
        """
        Re-evaluate the original gap after proposal completion.
        Compare before/after metrics. Update self_model domain scores.
        Returns: {improved: bool, before_score, after_score}
        """

    # ─── Decay System ───

    def run_decay(self) -> int:
        """
        Reduce confidence on stale promoted items.
        Items not confirmed for decay_period_days lose 0.05/week.
        Master-pinned items are exempt.
        Returns: number of items decayed.
        """

    # ─── Configuration ───

    def _load_settings(self) -> dict:
        """
        Load evolution config from settings.json -> 'evolution' section.
        Merge with defaults.
        """

    def _is_feature_enabled(self) -> bool:
        """Check feature_toggles.self_learning_evolution in settings.json."""

    def _is_conversation_learning_enabled(self) -> bool:
        """Check feature_toggles.conversation_learning in settings.json."""

    # ─── Logging ───

    def _log_event(self, event_type: str, source_table: str, source_id: int,
                   item_summary: str, old_confidence: float, new_confidence: float,
                   reason: str):
        """Write to kali_evolution_log."""

    # ─── CLI ───

    def show_status(self) -> dict:
        """Current state: promoted count, active proposals, last run, etc."""

    def show_log(self, limit: int = 20) -> list[dict]:
        """Recent evolution log entries."""

    def show_promoted(self) -> list[dict]:
        """Current SOUL_Block items with confidence and source."""

    def show_proposals(self) -> list[dict]:
        """Active enhancement proposals with status."""

    def force_promote(self, source_table: str, source_id: int) -> bool:
        """Manually promote an item regardless of confidence."""
```

### 2. Integration with Alive Daemon (`kali_alive_daemon.py`)

New 10th thread added to the daemon:

```python
def evolution_engine_thread(self):
    """Evolution engine — promotion, decay, and self-enhancement."""
    time.sleep(120)  # Initial delay — let other threads settle
    while self.running:
        try:
            from kali_evolution_engine import EvolutionEngine
            ee = EvolutionEngine()

            if not ee._is_feature_enabled():
                ee.close()
                time.sleep(300)
                continue

            # Promotion + decay cycle (every 30 min, but thread checks every 5 min)
            result = ee.run_promotion_cycle()
            if result['promoted'] > 0 or result['demoted'] > 0:
                self.log(f"🧬 Evolution: +{result['promoted']} promoted, "
                         f"-{result['demoted']} demoted, {result['decayed']} decayed")

            # Weekly gap analysis (check if due)
            if ee._should_run_weekly_analysis():
                proposals = ee.run_weekly_gap_analysis()
                if proposals:
                    self.log(f"🧬 Evolution: {len(proposals)} new enhancement proposal(s)")

            # Execute approved proposals
            ee._execute_pending_proposals()

            ee.close()
        except Exception as e:
            self.log(f"Evolution engine error: {e}", level='ERROR')

        time.sleep(1800)  # 30 minutes
```

### 3. Conversation Learner Integration with Realtime Learning Thread

The conversation learner piggybacks on the existing `realtime_learning_thread` in the alive daemon, adding a call after the existing `RealtimeLearner.run_once()`:

```python
def realtime_learning_thread(self):
    """Real-time behavioral learning + conversation insight extraction."""
    learner = RealtimeLearner()
    self.log("🧠 Real-time learner active — learning from every conversation")
    while self.running:
        try:
            learned = learner.run_once()
            if learned > 0:
                self.log(f"🧠 Real-time: learned {learned} things from new messages")

            # Conversation learning (every 60s, same loop)
            try:
                from kali_evolution_engine import EvolutionEngine
                ee = EvolutionEngine()
                if ee._is_conversation_learning_enabled():
                    insights = ee.run_conversation_learning()
                    if insights > 0:
                        self.log(f"🧬 Conversation learner: {insights} new insight(s)")
                ee.close()
            except Exception as e:
                self.log(f"Conversation learning error: {e}", 'ERROR')

        except Exception as e:
            self.log(f"Real-time learning error: {e}", 'ERROR')
        time.sleep(30)
```

### 4. Context Retriever Enhancement (`kali_context_retriever.php`)

New function and Layer 1b insertion in `buildContext()`:

```php
/**
 * Layer 1b: Always-loaded evolved wisdom from promotion pipeline.
 * Reads kali_promoted_items table. Loaded on EVERY request.
 */
function queryEvolvedWisdom(int $maxChars = 2000): string {
    $db = getMemoryDb();
    if (!$db) return '';

    try {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_promoted_items'");
        if (!$check->fetchColumn()) return '';
    } catch (Exception $e) {
        return '';
    }

    try {
        $stmt = $db->prepare("
            SELECT category, content, confidence, source_table
            FROM kali_promoted_items
            WHERE active = 1
            ORDER BY confidence DESC
            LIMIT 20
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return '';
    }

    if (empty($rows)) return '';

    $context = "\n[EVOLVED WISDOM — always loaded]\n";
    $used = strlen($context);

    $byCategory = [];
    foreach ($rows as $r) {
        $byCategory[$r['category']][] = $r;
    }

    foreach ($byCategory as $cat => $items) {
        $header = "### {$cat}\n";
        if ($used + strlen($header) > $maxChars) break;
        $context .= $header;
        $used += strlen($header);

        foreach ($items as $item) {
            $line = "- {$item['content']} ({$item['confidence']}, {$item['source_table']})\n";
            if ($used + strlen($line) > $maxChars) break 2;
            $context .= $line;
            $used += strlen($line);
        }
    }

    $context .= "[END_EVOLVED_WISDOM]\n";
    return $context;
}
```

Insertion point in `buildContext()` — after Layer 1 (identity core), before Layer 2:

```php
// Layer 1b: ALWAYS load evolved wisdom (promoted knowledge)
$evolvedWisdom = queryEvolvedWisdom(2000);
if ($evolvedWisdom) {
    $context .= $evolvedWisdom;
    $charBudget -= strlen($evolvedWisdom);
}
```

### 5. SOUL.md Block Format

The injected block follows the existing `writePersonalityConfig()` pattern:

```markdown
<!-- EVOLVED_WISDOM_START -->
## 🧬 Evolved Wisdom (Auto-Generated)
**Last updated: 2026-04-20 14:30:00 EDT**
**Managed by: kali_evolution_engine.py — Do not edit manually**

### Critical Lessons
- Always use fallback engines (bing,yahoo,mojeek) when SearXNG default engines return 0 results (0.92, kali_task_lessons)
- Use sudo for nmap SYN scans — permission errors are the #1 scan failure (0.88, kali_error_fixes)

### Error Prevention
- apt install fails with "Unable to locate package" → run apt update first (0.91, kali_error_fixes)
- SpiderFoot times out after 300s → use --timeout 600 flag (0.83, kali_error_fixes)

### Behavioral Insights
- Master is most active 17:00-23:00 EST, especially Sundays (0.90, kali_learned_behaviors)
- Master prefers brief proactive messages over detailed ones (0.85, kali_learned_behaviors)

### Proven Workflows
- Person OSINT chain: maigret → holehe → ghunt for comprehensive results (0.87, kali_auto_skills)
<!-- EVOLVED_WISDOM_END -->
```

### 6. Settings.json Additions

```json
{
    "feature_toggles": {
        "self_learning_evolution": true,
        "conversation_learning": true
    },
    "evolution": {
        "promotion_threshold": 0.8,
        "demotion_threshold": 0.6,
        "max_promoted_items": 20,
        "decay_period_days": 14,
        "decay_rate_per_week": 0.05,
        "max_active_proposals": 3,
        "conversation_min_messages": 3,
        "conversation_check_interval": 60,
        "promotion_cycle_minutes": 30,
        "soul_block_max_chars": 3000,
        "context_layer_max_chars": 2000
    }
}
```


## Data Models

### New SQL Tables

All tables in `kali_memory.db`, consistent with every other Kali subsystem.

#### `kali_promoted_items` — Currently Active Promoted Knowledge

```sql
CREATE TABLE IF NOT EXISTS kali_promoted_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_table TEXT NOT NULL,          -- 'kali_task_lessons', 'kali_error_fixes', etc.
    source_id INTEGER NOT NULL,          -- FK to the source table's id
    category TEXT NOT NULL,              -- 'Critical Lessons', 'Error Prevention', 'Behavioral Insights', 'Proven Workflows'
    content TEXT NOT NULL,               -- The actual wisdom text (one-line, imperative tone)
    confidence REAL NOT NULL,            -- Current confidence score (0.0-1.0)
    last_confirmed DATETIME,             -- When this item was last confirmed by new evidence
    promoted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    master_pinned INTEGER DEFAULT 0,     -- 1 = exempt from decay
    master_override INTEGER DEFAULT 0,   -- 1 = Master removed, confidence set to 0.0
    active INTEGER DEFAULT 1,            -- 0 = demoted/removed
    UNIQUE(source_table, source_id)
);

CREATE INDEX IF NOT EXISTS idx_promoted_active ON kali_promoted_items(active);
CREATE INDEX IF NOT EXISTS idx_promoted_confidence ON kali_promoted_items(confidence DESC);
```

#### `kali_conversation_insights` — Insights Extracted from Dialogue

```sql
CREATE TABLE IF NOT EXISTS kali_conversation_insights (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category TEXT NOT NULL,              -- 'preference', 'correction', 'fact', 'pattern'
    insight TEXT NOT NULL,               -- The extracted insight (natural language)
    confidence REAL DEFAULT 0.4,         -- Initial confidence based on evidence strength
    evidence TEXT,                       -- JSON array of message IDs that support this
    source_conversation_id TEXT,         -- session_id or conversation grouping key
    source_channel TEXT,                 -- 'chat2', 'telegram', 'email'
    times_confirmed INTEGER DEFAULT 1,   -- How many conversations confirmed this
    first_extracted DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_confirmed DATETIME DEFAULT CURRENT_TIMESTAMP,
    active INTEGER DEFAULT 1,
    master_override TEXT                 -- If Master corrected this insight
);

CREATE INDEX IF NOT EXISTS idx_conv_insights_category ON kali_conversation_insights(category);
CREATE INDEX IF NOT EXISTS idx_conv_insights_confidence ON kali_conversation_insights(confidence DESC);
```

#### `kali_enhancement_proposals` — Self-Improvement Plans

```sql
CREATE TABLE IF NOT EXISTS kali_enhancement_proposals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    gap_description TEXT NOT NULL,       -- What capability gap was identified
    proposed_steps TEXT NOT NULL,         -- JSON array of step descriptions
    expected_outcome TEXT,               -- What improvement is expected
    estimated_effort TEXT,               -- 'low', 'medium', 'high'
    risk_assessment TEXT,                -- What could go wrong
    requires_approval INTEGER DEFAULT 1, -- 1 = needs Master approval, 0 = auto-approved
    status TEXT DEFAULT 'proposed',       -- 'proposed', 'approved', 'in_progress', 'completed', 'failed', 'rejected'
    source_domain TEXT,                  -- self_model domain that triggered this
    source_evidence TEXT,                -- JSON: error IDs, lesson IDs that identified the gap
    master_note TEXT,                    -- Master's feedback or rejection reason
    before_score REAL,                   -- Domain score before enhancement
    after_score REAL,                    -- Domain score after enhancement (filled on completion)
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    approved_at DATETIME,
    completed_at DATETIME
);

CREATE INDEX IF NOT EXISTS idx_proposals_status ON kali_enhancement_proposals(status);
```

#### `kali_enhancement_steps` — Execution Log for Proposals

```sql
CREATE TABLE IF NOT EXISTS kali_enhancement_steps (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    proposal_id INTEGER NOT NULL,        -- FK to kali_enhancement_proposals.id
    step_number INTEGER NOT NULL,        -- Ordered step within the proposal
    step_description TEXT NOT NULL,       -- What this step does
    step_type TEXT DEFAULT 'learning',   -- 'learning', 'research', 'code_change', 'practice', 'documentation'
    status TEXT DEFAULT 'pending',        -- 'pending', 'in_progress', 'completed', 'failed', 'skipped'
    result TEXT,                          -- Outcome description
    started_at DATETIME,
    completed_at DATETIME,
    FOREIGN KEY (proposal_id) REFERENCES kali_enhancement_proposals(id)
);

CREATE INDEX IF NOT EXISTS idx_steps_proposal ON kali_enhancement_steps(proposal_id);
```

#### `kali_evolution_log` — Complete Audit Trail

```sql
CREATE TABLE IF NOT EXISTS kali_evolution_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL,            -- 'promotion', 'demotion', 'decay', 'proposal_created',
                                         -- 'proposal_completed', 'proposal_failed', 'insight_extracted',
                                         -- 'master_pin', 'master_remove', 'force_promote'
    source_table TEXT,                   -- Which knowledge source
    source_id INTEGER,                   -- ID in the source table
    item_summary TEXT,                   -- Brief description of the item
    old_confidence REAL,                 -- Confidence before event
    new_confidence REAL,                 -- Confidence after event
    reason TEXT,                         -- Why this event occurred
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_evo_log_type ON kali_evolution_log(event_type);
CREATE INDEX IF NOT EXISTS idx_evo_log_ts ON kali_evolution_log(created_at);
```

#### Schema for `unified_conversations` Column Addition

```sql
-- Add learning_processed flag to existing unified_conversations table
ALTER TABLE unified_conversations ADD COLUMN learning_processed INTEGER DEFAULT 0;
CREATE INDEX IF NOT EXISTS idx_uc_learning ON unified_conversations(learning_processed);
```

### LLM Prompts

#### Conversation Insight Extraction Prompt

```
You are Kali, analyzing a conversation with Master to extract lasting insights.

CONVERSATION ({channel}, {message_count} messages):
{formatted_conversation}

Extract insights in these categories:
1. PREFERENCE — Something Master explicitly or implicitly prefers (communication style, tools, timing, topics)
2. CORRECTION — Something Master corrected about your behavior or approach
3. FACT — A new fact about Master, the environment, or the world that you should remember
4. PATTERN — A recurring pattern in how Master wants you to operate

For each insight:
- Write it as a clear, actionable one-liner
- Rate confidence: 0.7 if explicitly stated, 0.4 if implied, 0.2 if ambiguous
- List the message IDs that support it

Return as JSON array:
[
  {
    "category": "preference",
    "insight": "Master prefers security scan results summarized in bullet points, not raw output",
    "confidence": 0.7,
    "evidence_ids": [1234, 1236]
  }
]

Rules:
- Only extract genuinely useful, lasting insights — not ephemeral task details
- Skip trivial exchanges ("hello", "thanks", "ok")
- If the conversation has no extractable insights, return an empty array []
- Maximum 5 insights per conversation
```

#### Insight Similarity Comparison Prompt

```
You are comparing two insights to determine if they are semantically the same.

EXISTING INSIGHT: {existing_insight}
NEW INSIGHT: {new_insight}

Are these the same insight expressed differently? Answer EXACTLY:
SAME: yes or no
REASON: one sentence
```

#### Self-Enhancement Proposal Generation Prompt

```
You are Kali, generating a self-improvement plan for a capability gap you identified.

GAP DESCRIPTION: {gap_description}
EVIDENCE:
  - Domain: {domain}, strength_score: {score}
  - Recurring errors: {error_list}
  - Failed lessons: {lesson_list}

CURRENT SELF-MODEL EXCERPT:
{relevant_self_model_section}

Generate a concrete improvement plan. Structure:
1. STEPS — Ordered list of specific actions (research, practice, documentation review, tool configuration)
2. EXPECTED OUTCOME — What measurable improvement should result
3. EFFORT — low/medium/high
4. RISK — What could go wrong, how to mitigate
5. REQUIRES APPROVAL — true if any step modifies code/config files, false if learning-only

Return as JSON:
{
  "steps": ["Step 1: ...", "Step 2: ..."],
  "expected_outcome": "...",
  "effort": "medium",
  "risk": "...",
  "requires_approval": false
}

Rules:
- Steps must be specific and executable (not vague like "get better at X")
- Maximum 5 steps per proposal
- Prefer learning activities over code changes
- If the gap is about a tool, include "practice with the tool on a safe target" as a step
```

### Key Algorithms

#### Candidate Gathering (`_gather_candidates`)

Queries each knowledge source with source-specific logic:

| Source Table | Query Logic | Category Mapping |
|---|---|---|
| `kali_task_lessons` | `confidence >= threshold AND active = 1` | Critical Lessons |
| `kali_error_fixes` | `confidence >= threshold AND active = 1 AND times_fix_worked >= 2` | Error Prevention |
| `kali_learned_behaviors` | `confidence >= threshold AND active = 1` | Behavioral Insights |
| `kali_auto_skills` | `confidence >= threshold AND times_used >= 1` | Proven Workflows |
| `kali_conversation_insights` | `confidence >= threshold AND active = 1` | Maps from insight category |
| `kali_dreams` (key facts) | Extracted via autodream `key_facts_*.md` files, parsed | Behavioral Insights |

#### Deduplication (`_deduplicate_candidates`)

```python
def _deduplicate_candidates(self, candidates):
    """Normalize and deduplicate. Keep highest confidence per unique content."""
    seen = {}  # normalized_content -> candidate
    for c in candidates:
        norm = self._normalize(c['content'])
        if norm in seen:
            if c['confidence'] > seen[norm]['confidence']:
                seen[norm] = c
        else:
            seen[norm] = c
    return list(seen.values())

def _normalize(self, text):
    """Lowercase, strip punctuation, collapse whitespace."""
    import re
    text = text.lower()
    text = re.sub(r'[^\w\s]', '', text)
    text = re.sub(r'\s+', ' ', text).strip()
    return text
```

#### SOUL.md Injection (`_write_soul_block`)

Follows the exact pattern from `writePersonalityConfig()` in `settings.php`:

```python
def _write_soul_block(self, promoted_items):
    soul_path = WORKSPACE / 'SOUL.md'
    if not soul_path.exists():
        self._log_event('error', '', 0, 'SOUL.md not found', 0, 0, 'File missing')
        return

    soul = soul_path.read_text()
    marker_start = '<!-- EVOLVED_WISDOM_START -->'
    marker_end = '<!-- EVOLVED_WISDOM_END -->'

    # Strip old block (same regex pattern as settings.php)
    import re
    pattern = re.escape(marker_start) + r'.*?' + re.escape(marker_end)
    soul = re.sub(pattern, '', soul, flags=re.DOTALL)
    soul = soul.rstrip()

    # Build new block
    block = f"\n\n{marker_start}\n"
    block += "## 🧬 Evolved Wisdom (Auto-Generated)\n"
    block += f"**Last updated: {datetime.now().strftime('%Y-%m-%d %H:%M:%S EDT')}**\n"
    block += "**Managed by: kali_evolution_engine.py — Do not edit manually**\n\n"

    # Group by category
    by_cat = {}
    for item in promoted_items:
        cat = item['category']
        by_cat.setdefault(cat, []).append(item)

    category_order = ['Critical Lessons', 'Error Prevention', 'Behavioral Insights', 'Proven Workflows']
    for cat in category_order:
        items = by_cat.get(cat, [])
        if not items:
            continue
        block += f"### {cat}\n"
        for item in items:
            block += f"- {item['content']} ({item['confidence']:.2f}, {item['source_table']})\n"
        block += "\n"

    block += f"{marker_end}\n"
    soul_path.write_text(soul + block)
```

#### Decay Algorithm

```python
def run_decay(self):
    """Decay stale promoted items. Returns count of items decayed."""
    settings = self._load_settings()
    decay_days = settings.get('decay_period_days', 14)
    decay_rate = settings.get('decay_rate_per_week', 0.05)
    demotion_threshold = settings.get('demotion_threshold', 0.6)

    cutoff = datetime.now() - timedelta(days=decay_days)
    decayed = 0

    with self._db() as conn:
        rows = conn.execute('''
            SELECT id, content, confidence, last_confirmed, source_table, source_id
            FROM kali_promoted_items
            WHERE active = 1 AND master_pinned = 0
              AND (last_confirmed IS NULL OR last_confirmed < ?)
        ''', (cutoff.isoformat(),)).fetchall()

        for row in rows:
            old_conf = row['confidence']
            # Calculate weeks since last confirmation
            if row['last_confirmed']:
                weeks = (datetime.now() - datetime.fromisoformat(row['last_confirmed'])).days / 7
            else:
                weeks = (datetime.now() - datetime.fromisoformat(row['promoted_at'])).days / 7
            new_conf = max(0.0, old_conf - (decay_rate * max(1, int(weeks - (decay_days / 7)))))

            if new_conf != old_conf:
                conn.execute('UPDATE kali_promoted_items SET confidence = ? WHERE id = ?',
                             (new_conf, row['id']))
                self._log_event('decay', row['source_table'], row['source_id'],
                                row['content'][:100], old_conf, new_conf,
                                f'No confirmation for {int(weeks)} weeks')
                decayed += 1

                # Demote if below threshold
                if new_conf < demotion_threshold:
                    conn.execute('UPDATE kali_promoted_items SET active = 0 WHERE id = ?',
                                 (row['id'],))
                    self._log_event('demotion', row['source_table'], row['source_id'],
                                    row['content'][:100], new_conf, 0.0,
                                    f'Decayed below demotion threshold {demotion_threshold}')

        conn.commit()
    return decayed
```

### CLI Interface

```bash
python3 kali_evolution_engine.py --status          # Current state overview
python3 kali_evolution_engine.py --log             # Recent evolution log (last 20)
python3 kali_evolution_engine.py --log --limit 50  # More log entries
python3 kali_evolution_engine.py --promoted        # Current SOUL_Block items
python3 kali_evolution_engine.py --proposals       # Active enhancement proposals
python3 kali_evolution_engine.py --force-promote kali_task_lessons 42  # Manual promotion
python3 kali_evolution_engine.py --run-cycle       # Force a promotion cycle now
python3 kali_evolution_engine.py --run-learning    # Force conversation learning now
python3 kali_evolution_engine.py --run-gaps        # Force gap analysis now
```

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Promotion Threshold Filtering

*For any* set of learned items across all knowledge source tables with varying confidence scores, and *for any* configurable promotion threshold, the promotion pipeline shall return only items with confidence >= threshold, and no item below the threshold shall appear in the promoted set.

**Validates: Requirements 1.2**

### Property 2: Demotion on Threshold Breach

*For any* set of promoted items in `kali_promoted_items`, when any item's confidence score is below the configurable demotion threshold, running the promotion cycle shall mark that item as `active = 0`, removing it from the SOUL_Block.

**Validates: Requirements 1.3, 8.3**

### Property 3: Deduplication Preserves Highest Confidence

*For any* set of candidate items where two or more items share the same normalized content (lowercase, stripped punctuation, collapsed whitespace), the deduplication step shall retain exactly one item per unique normalized content, and that item shall be the one with the highest confidence score.

**Validates: Requirements 1.4**

### Property 4: Promoted Item Count Cap

*For any* number of eligible candidates (0 to unbounded), the promotion pipeline shall never produce more than `max_promoted_items` active entries in `kali_promoted_items`, and the retained items shall be those with the highest confidence scores.

**Validates: Requirements 1.5**

### Property 5: SOUL.md Block Idempotence

*For any* SOUL.md file content (with or without an existing EVOLVED_WISDOM block) and *for any* set of promoted items, writing the SOUL block shall produce a file containing exactly one block between `<!-- EVOLVED_WISDOM_START -->` and `<!-- EVOLVED_WISDOM_END -->` markers, all content outside the markers shall be preserved unchanged, and writing the same promoted items twice shall produce identical file content.

**Validates: Requirements 2.1, 2.2**

### Property 6: SOUL Block Rendering Completeness

*For any* promoted item, the rendered line in the SOUL_Block shall appear under the correct category header (based on source_table mapping) and shall contain both the item's confidence score and source table identifier.

**Validates: Requirements 2.3, 2.4**

### Property 7: Insight Confirmation Increment

*For any* existing insight in `kali_conversation_insights` with confidence C, when a semantically matching new insight is extracted, the existing insight's confidence shall become C + 0.15 (capped at 1.0), its `times_confirmed` shall increment by 1, and no duplicate row shall be created.

**Validates: Requirements 3.5**

### Property 8: Conversation Processing Idempotence

*For any* conversation that has been processed by the Conversation_Learner (marked `learning_processed = 1`), running the learner again shall not re-process that conversation and shall not create duplicate insights.

**Validates: Requirements 4.2**

### Property 9: Minimum Message Threshold for Learning

*For any* conversation with fewer than the configurable minimum user messages (default: 3), the Conversation_Learner shall skip analysis for that conversation and not extract any insights from it.

**Validates: Requirements 4.5**

### Property 10: Active Proposal Count Cap

*For any* number of identified capability gaps, the self-enhancement engine shall never create more active proposals (status in 'proposed' or 'in_progress') than the configurable `max_active_proposals` limit.

**Validates: Requirements 5.4**

### Property 11: Approval Logic Based on Step Type and Autonomy

*For any* enhancement proposal, if any step has type 'code_change', the proposal shall have `requires_approval = 1` and status 'proposed'. If all steps are learning-only and the autonomy level in settings is >= 7, the proposal shall be auto-approved. If all steps are learning-only but autonomy < 7, the proposal shall remain in 'proposed' status.

**Validates: Requirements 5.5, 5.6**

### Property 12: Proposal Failure Threshold

*For any* enhancement proposal where more than half of its steps have status 'failed', the proposal shall be marked with status 'failed' and a lesson learned entry shall be created in `kali_task_lessons`.

**Validates: Requirements 6.5**

### Property 13: Decay Rate and Timing

*For any* promoted item that is not master-pinned and whose `last_confirmed` date is older than `decay_period_days`, the decay system shall reduce its confidence by `decay_rate_per_week` (default 0.05) for each week past the decay period. Items within the decay period or marked as `master_pinned = 1` shall have their confidence unchanged.

**Validates: Requirements 8.1, 8.4**

### Property 14: Re-confirmation Restores Confidence

*For any* promoted item that has been decayed, when new evidence from any knowledge source re-confirms it, the item's confidence shall increase by exactly 0.15 (capped at 1.0).

**Validates: Requirements 8.6**

### Property 15: Context Layer Character Budget

*For any* number of promoted items with any content length, the `queryEvolvedWisdom()` function shall return a string whose length does not exceed the configurable character budget (default: 2000).

**Validates: Requirements 9.3**

### Property 16: Evolution Log Archival

*For any* state of the `kali_evolution_log` table with more than 10,000 rows, the archival process shall move rows older than 90 days to `kali_evolution_log_archive`, and the main table shall contain fewer than 10,000 rows after archival.

**Validates: Requirements 11.5**

## Error Handling

### Evolution Engine Thread Resilience

The evolution engine thread follows the same pattern as all alive daemon threads: `while self.running:` with a top-level `try/except` that catches all exceptions, logs them, and continues. The thread never crashes the daemon.

```python
def evolution_engine_thread(self):
    time.sleep(120)
    while self.running:
        try:
            # ... all work ...
        except Exception as e:
            self.log(f"Evolution engine error: {e}", level='ERROR')
        time.sleep(1800)
```

### SOUL.md Write Safety

- If `SOUL.md` doesn't exist: log error to `kali_evolution_log`, skip injection, continue cycle
- If `SOUL.md` is unreadable (permissions): same — log and skip
- Write uses atomic pattern: read → modify in memory → write. No partial writes.
- If write fails: log error, the old SOUL.md content is preserved (no data loss)

### LLM Call Failures

- Conversation insight extraction: if LLM fails, the conversation is NOT marked as `learning_processed`, so it will be retried next cycle
- Enhancement proposal generation: if LLM fails, the gap is logged but no proposal is created. Will be retried on next weekly analysis.
- Insight similarity comparison: if LLM fails, treat as "not similar" — creates a new insight rather than risking a missed dedup. Slightly more duplicates is safer than lost insights.

### Database Errors

- All DB operations use `with sqlite3.connect()` context managers for automatic rollback on error
- Table creation uses `IF NOT EXISTS` — safe to run multiple times
- `ALTER TABLE` for adding `learning_processed` column uses try/except to handle "column already exists"

### Configuration Errors

- If `settings.json` is missing or malformed: use hardcoded defaults for all evolution parameters
- If feature toggle is missing: default to `False` (disabled) — safe default
- If evolution section is missing: use all defaults (threshold 0.8, max 20, etc.)

### Quiet Hours Respect

- During quiet hours: skip LLM-intensive operations (conversation analysis, gap identification)
- Allow lightweight operations: promotion checks (SQL-only), decay (SQL-only)
- This prevents unnecessary model loading during sleep hours

## Testing Strategy

### Property-Based Tests

Use `hypothesis` (Python) for property-based testing. Each property test runs minimum 100 iterations.

The evolution engine's core logic is pure functions operating on data structures (candidate gathering, deduplication, threshold filtering, decay calculation, cap enforcement). These are ideal for PBT because:
- Input space is large (varying confidence scores, item counts, timestamps, categories)
- Properties are universal (thresholds, caps, idempotence)
- Functions are deterministic given the same inputs
- No external dependencies needed (mock the DB, test the logic)

**Test file:** `workspace/tests/test_evolution_engine_properties.py`

Each test tagged with: `# Feature: self-learning-evolution, Property N: <property_text>`

**PBT Library:** `hypothesis` with `@given` decorators and custom strategies for:
- `PromotedItem` — random source_table, source_id, content, confidence, category, timestamps
- `Candidate` — random knowledge source items with varying confidence
- `SOULContent` — random markdown content with optional existing EVOLVED_WISDOM block
- `Conversation` — random message sequences with varying user message counts

### Unit Tests

**Test file:** `workspace/tests/test_evolution_engine.py`

Focus on:
- SQL table creation and schema validation
- CLI command execution (--status, --log, --promoted, --proposals)
- SOUL.md marker injection with known content
- Feature toggle behavior (enabled/disabled)
- Error handling (missing SOUL.md, LLM failure, DB errors)
- Dashboard API endpoints (pin, remove, approve, reject)
- Category mapping from source tables
- Settings loading with defaults

### Integration Tests

**Test file:** `workspace/tests/test_evolution_integration.py`

Focus on:
- Full promotion cycle with real data across all knowledge source tables
- Conversation learning with mocked LLM responses
- Context retriever Layer 1b loading promoted items
- Alive daemon thread startup and feature toggle respect
- End-to-end: insert high-confidence lesson → promotion cycle → appears in SOUL.md → appears in context retriever output
