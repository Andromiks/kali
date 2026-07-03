# Implementation Plan: Self-Learning Evolution

## Overview

Implement Kali's self-learning evolution system: a promotion pipeline that injects high-confidence knowledge into SOUL.md, a conversation learner that extracts insights from dialogue, a self-enhancement engine that identifies and addresses capability gaps, and a decay system that keeps promoted knowledge current. All components live in `kali_evolution_engine.py` and integrate with the existing alive daemon, context retriever, and dashboard.

## Tasks

- [x] 1. Create SQL schema and EvolutionEngine skeleton
  - [x] 1.1 Create `workspace/kali_evolution_engine.py` with the `EvolutionEngine` class, `__init__`, `close`, `_ensure_tables()`, and all 5 new SQL table definitions (`kali_promoted_items`, `kali_conversation_insights`, `kali_enhancement_proposals`, `kali_enhancement_steps`, `kali_evolution_log`) using `CREATE TABLE IF NOT EXISTS`
    - Include the `ALTER TABLE unified_conversations ADD COLUMN learning_processed INTEGER DEFAULT 0` with try/except for "column already exists"
    - Include all indexes from the design
    - _Requirements: 1.6, 2.1, 3.4, 5.3, 6.2, 11.1, 11.2_

  - [x] 1.2 Implement `_load_settings()` to read `settings.json` → `evolution` section with hardcoded defaults, `_is_feature_enabled()`, and `_is_conversation_learning_enabled()` checking `feature_toggles`
    - Defaults: promotion_threshold=0.8, demotion_threshold=0.6, max_promoted_items=20, decay_period_days=14, decay_rate_per_week=0.05, max_active_proposals=3, conversation_min_messages=3, promotion_cycle_minutes=30, soul_block_max_chars=3000, context_layer_max_chars=2000
    - _Requirements: 10.1, 10.2, 10.3_

  - [x] 1.3 Implement `_log_event()` to write rows to `kali_evolution_log` with all columns (event_type, source_table, source_id, item_summary, old_confidence, new_confidence, reason, created_at)
    - _Requirements: 11.1, 11.2_

- [x] 2. Implement Promotion Pipeline core
  - [x] 2.1 Implement `_gather_candidates()` — query all 7 knowledge sources (`kali_task_lessons`, `kali_error_fixes`, `kali_learned_behaviors`, `kali_auto_skills`, `kali_conversation_insights`, `kali_dreams` key facts) for items with confidence >= promotion_threshold. Each source uses its own query logic per the design's candidate gathering table.
    - _Requirements: 1.1, 1.2_

  - [x] 2.2 Implement `_deduplicate_candidates()` — normalize content (lowercase, strip punctuation, collapse whitespace), keep highest confidence per unique normalized content
    - _Requirements: 1.4_

  - [x] 2.3 Implement `_categorize_item()` — map source_table to category string per the design mapping (kali_task_lessons → 'Critical Lessons', kali_error_fixes → 'Error Prevention', etc.)
    - _Requirements: 2.3_

  - [ ]* 2.4 Write property test for promotion threshold filtering
    - **Property 1: Promotion Threshold Filtering**
    - **Validates: Requirements 1.2**

  - [ ]* 2.5 Write property test for deduplication preserving highest confidence
    - **Property 3: Deduplication Preserves Highest Confidence**
    - **Validates: Requirements 1.4**

  - [ ]* 2.6 Write property test for promoted item count cap
    - **Property 4: Promoted Item Count Cap**
    - **Validates: Requirements 1.5**

- [x] 3. Implement SOUL.md injection and promoted table sync
  - [x] 3.1 Implement `_write_soul_block()` — strip existing EVOLVED_WISDOM block between markers using regex, build new block with categorized items (category headers, confidence scores, source identifiers), write back to SOUL.md. Follow the `writePersonalityConfig()` pattern. Handle missing/unreadable SOUL.md by logging error and skipping.
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6_

  - [x] 3.2 Implement `_sync_promoted_table()` — UPSERT `kali_promoted_items` to match current promoted set, deactivate rows no longer promoted, insert new promotions
    - _Requirements: 1.5, 9.1_

  - [x] 3.3 Implement `run_promotion_cycle()` — orchestrate gather → deduplicate → cap → decay → demote → sync table → write SOUL block → log events. Return `{promoted, demoted, unchanged, decayed}`.
    - _Requirements: 1.1, 1.2, 1.3, 1.5, 1.6_

  - [ ]* 3.4 Write property test for SOUL.md block idempotence
    - **Property 5: SOUL.md Block Idempotence**
    - **Validates: Requirements 2.1, 2.2**

  - [ ]* 3.5 Write property test for SOUL block rendering completeness
    - **Property 6: SOUL Block Rendering Completeness**
    - **Validates: Requirements 2.3, 2.4**

- [x] 4. Checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 5. Implement Conversation Learner
  - [x] 5.1 Implement `_get_unprocessed_conversations()` — query `unified_conversations` for sessions with 3+ user messages where `learning_processed = 0 or NULL`, group by session_id, return conversation blocks
    - _Requirements: 4.1, 4.2, 4.5_

  - [x] 5.2 Implement `_extract_insights()` — call Ollama LLM at localhost:11434 with the conversation insight extraction prompt from the design. Parse JSON response into list of `{category, insight, confidence, evidence_ids}`. Handle LLM failure by returning empty list and not marking conversation as processed.
    - _Requirements: 3.1, 3.2, 3.3, 3.6_

  - [x] 5.3 Implement `_upsert_insight()` — call Ollama LLM with similarity comparison prompt to check against existing insights. If match: bump confidence +0.15 (cap at 1.0), increment times_confirmed, update evidence. If new: insert with initial confidence.
    - _Requirements: 3.4, 3.5_

  - [x] 5.4 Implement `run_conversation_learning()` — orchestrate get unprocessed → extract insights → upsert each → mark conversations as `learning_processed = 1`. Respect `conversation_min_messages` setting. Return count of insights extracted.
    - _Requirements: 3.1, 4.1, 4.2, 4.5_

  - [ ]* 5.5 Write property test for insight confirmation increment
    - **Property 7: Insight Confirmation Increment**
    - **Validates: Requirements 3.5**

  - [ ]* 5.6 Write property test for conversation processing idempotence
    - **Property 8: Conversation Processing Idempotence**
    - **Validates: Requirements 4.2**

  - [ ]* 5.7 Write property test for minimum message threshold
    - **Property 9: Minimum Message Threshold for Learning**
    - **Validates: Requirements 4.5**

- [x] 6. Implement Decay System
  - [x] 6.1 Implement `run_decay()` — query promoted items not confirmed for `decay_period_days`, reduce confidence by `decay_rate_per_week` per week past the decay period, skip `master_pinned = 1` items, demote items below demotion threshold, log all decay and demotion events
    - _Requirements: 8.1, 8.2, 8.3, 8.4, 8.5_

  - [x] 6.2 Implement re-confirmation logic — when new evidence from any knowledge source matches a decayed item, restore confidence by +0.15 (cap at 1.0)
    - _Requirements: 8.6_

  - [ ]* 6.3 Write property test for decay rate and timing
    - **Property 13: Decay Rate and Timing**
    - **Validates: Requirements 8.1, 8.4**

  - [ ]* 6.4 Write property test for demotion on threshold breach
    - **Property 2: Demotion on Threshold Breach**
    - **Validates: Requirements 1.3, 8.3**

  - [ ]* 6.5 Write property test for re-confirmation restoring confidence
    - **Property 14: Re-confirmation Restores Confidence**
    - **Validates: Requirements 8.6**

- [x] 7. Checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 8. Implement Self-Enhancement Engine
  - [x] 8.1 Implement `_identify_gaps()` — read self_model domains with strength_score < 0.4, task_lessons with confidence < 0.5, error_fixes with times_seen >= 3. Return list of `{gap_description, evidence, severity}`
    - _Requirements: 5.1_

  - [x] 8.2 Implement `_generate_proposal()` — call Ollama LLM with the enhancement proposal generation prompt. Parse JSON response. Set `requires_approval = 1` if any step is 'code_change', auto-approve if all learning-only and autonomy >= 7. Store in `kali_enhancement_proposals`.
    - _Requirements: 5.2, 5.3, 5.5, 5.6_

  - [x] 8.3 Implement `run_weekly_gap_analysis()` — orchestrate identify gaps → check active proposal cap → generate proposals for top gaps. Respect `max_active_proposals` limit.
    - _Requirements: 5.1, 5.4_

  - [x] 8.4 Implement `execute_proposal()` — execute approved proposal step by step, log each step to `kali_enhancement_steps`, handle failure (>50% steps failed → mark proposal 'failed', create lesson learned in `kali_task_lessons`)
    - _Requirements: 6.1, 6.2, 6.5_

  - [x] 8.5 Implement `_verify_enhancement()` — re-evaluate original gap after completion, compare before/after metrics, update `kali_self_model` domain scores, notify Master via preferred channel
    - _Requirements: 6.3, 6.4, 6.6_

  - [ ]* 8.6 Write property test for active proposal count cap
    - **Property 10: Active Proposal Count Cap**
    - **Validates: Requirements 5.4**

  - [ ]* 8.7 Write property test for approval logic based on step type and autonomy
    - **Property 11: Approval Logic Based on Step Type and Autonomy**
    - **Validates: Requirements 5.5, 5.6**

  - [ ]* 8.8 Write property test for proposal failure threshold
    - **Property 12: Proposal Failure Threshold**
    - **Validates: Requirements 6.5**

- [x] 9. Implement CLI interface and evolution logging extras
  - [x] 9.1 Implement CLI commands: `--status`, `--log`, `--promoted`, `--proposals`, `--force-promote <source> <id>`, `--run-cycle`, `--run-learning`, `--run-gaps` with `if __name__ == '__main__':` argparse block
    - _Requirements: 11.4_

  - [x] 9.2 Implement log archival — when `kali_evolution_log` exceeds 10,000 rows, move rows older than 90 days to `kali_evolution_log_archive`
    - _Requirements: 11.5_

  - [x] 9.3 Implement weekly evolution summary — write to `kali_self_journal` with items promoted, decayed, proposals completed, and knowledge growth metrics
    - _Requirements: 11.3_

  - [ ]* 9.4 Write property test for evolution log archival
    - **Property 16: Evolution Log Archival**
    - **Validates: Requirements 11.5**

- [x] 10. Checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 11. Integrate with Alive Daemon
  - [x] 11.1 Add `evolution_engine_thread()` as the 10th thread in `workspace/kali_alive_daemon.py` — import EvolutionEngine, check feature toggle, run promotion cycle every 30 minutes, run weekly gap analysis when due, execute pending proposals. Follow existing thread pattern (while self.running, try/except, sleep).
    - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5_

  - [x] 11.2 Modify `realtime_learning_thread()` in `workspace/kali_alive_daemon.py` — add conversation learner call after existing `RealtimeLearner.run_once()`, check conversation_learning toggle, log insight count
    - _Requirements: 4.1, 4.3, 4.4_

  - [x] 11.3 Add the `evolution_engine` thread to the `start()` method's thread list and add quiet hours respect — skip LLM-intensive operations during quiet hours, allow lightweight SQL operations
    - _Requirements: 7.1, 7.6_

- [x] 12. Integrate with Context Retriever and Dashboard
  - [x] 12.1 Add `queryEvolvedWisdom()` function to `workspace/dashboard/kali_context_retriever.php` — query `kali_promoted_items` where `active = 1`, group by category, format as `[EVOLVED WISDOM — always loaded]` block, cap at configurable character budget (default 2000). Handle missing/empty table gracefully.
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.5_

  - [x] 12.2 Insert Layer 1b call in `buildContext()` in `workspace/dashboard/kali_context_retriever.php` — after Layer 1 (identity core), before Layer 2, call `queryEvolvedWisdom()` and append to context
    - _Requirements: 9.1, 9.4_

  - [ ]* 12.3 Write property test for context layer character budget
    - **Property 15: Context Layer Character Budget**
    - **Validates: Requirements 9.3**

- [x] 13. Update Settings and Dashboard configuration
  - [x] 13.1 Add `self_learning_evolution` and `conversation_learning` feature toggles to `feature_toggles` section in `workspace/dashboard/settings.json`
    - _Requirements: 10.1_

  - [x] 13.2 Add `evolution` configuration section to `workspace/dashboard/settings.json` with all tunable parameters (promotion_threshold, demotion_threshold, max_promoted_items, decay_period_days, decay_rate_per_week, max_active_proposals, conversation_min_messages, conversation_check_interval, promotion_cycle_minutes, soul_block_max_chars, context_layer_max_chars)
    - _Requirements: 10.2_

  - [x] 13.3 Add evolution dashboard section to `workspace/dashboard/settings.php` — display promoted items with confidence, active proposals with status, recent evolution log entries, eligible item counts. Include pin/remove/approve/reject API endpoints.
    - _Requirements: 10.3, 10.4, 10.5, 10.6_

- [x] 14. Final checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate the 16 universal correctness properties from the design
- Unit tests validate specific examples and edge cases
- The implementation language is Python for the engine and PHP for the context retriever, matching the existing codebase
- All SQL uses `IF NOT EXISTS` and `ALTER TABLE` with try/except per existing codebase patterns
- LLM calls use Ollama API at localhost:11434 per existing codebase patterns
- Alive daemon threads use `while self.running` with `try/except` per existing patterns
