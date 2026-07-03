# Attribution Ledger

This file is a **proof-of-origin record** for the Kali project.

If anyone questions whether a given Kali distribution descends from the Andromiks upstream, this file plus `workspace/.kali_provenance.json` plus the LICENSE plus the embedded markers in the code itself form the chain of evidence.

---

## Author

**[Andromiks](https://github.com/Andromiks)** — original author and maintainer.

GitHub repo of record: https://github.com/Andromiks/kali

## Lineage

| Layer | Origin |
|---|---|
| Original agent runtime | OpenClaw (third-party, MIT-licensed runtime — superseded May 9, 2026) |
| Native runtime | Andromiks (replaced OpenClaw entirely with `workspace/_kali_independence/`) |
| Memory architecture | Andromiks (SQL + FTS5 + unified conversations + cross-channel sync) |
| Personality engine | Andromiks (`workspace/kali_personality_engine.py`, 16 sliders, vow enforcement) |
| Nervous system | Andromiks (`workspace/kali_nervous_system.py`, 4 detection modules, triage) |
| Emotional awareness | Andromiks (`workspace/kali_emotional_awareness.py`, 8 tracked moods) |
| Dream engine | Andromiks (`workspace/kali_dream_engine.py`, 6 dream types, quiet-hours-only) |
| Metacognition engine | Andromiks (`workspace/kali_metacognition.py`, 1,904 lines, 5 integrated systems) |
| Evolution engine | Andromiks (`workspace/kali_evolution_engine.py`, lesson promotion to SOUL.md) |
| Self-improvement | Andromiks (task retrospective, error memory, skill creator, auto-skills) |
| Curiosity engine, practice scheduler, user goals, inner committee | Andromiks (Wave 3) |
| Skill compiler, project executor, proactive companion | Andromiks (Wave 4) |
| Settings_Manager + CSRF + probes + 5 settings tabs + setup wizard + health page | Andromiks (Waves 1-9 of github-publishable-onboarding) |
| Welcome page | Andromiks (`workspace/dashboard/welcome.php`, 8 sections + lightbox) |
| Setup wizard | Andromiks (`workspace/dashboard/setup.php`, 5-step flow with inline probes) |
| System Health page | Andromiks (`workspace/dashboard/health.php`, parallel probes, color-coded status) |
| chat_window.php (Basic Mode) | Andromiks (5,190 lines, glassmorphism UI, full chat surface) |
| Kali's Mind sidebar | Andromiks (live `[LEARN]` pipeline, sparklines, session counters) |
| Swarm prediction | Andromiks (`workspace/kali_swarm.py`, 13 domains, up to 12 agents per question) |
| @-tools | Andromiks (`@OSINT`, `@News`, `@Trading`, `@Shopping`, `@Pentest`, `@Social`, `@Swarm`, `@Custom`) |
| Cloud proxy | Andromiks (`workspace/dashboard/cloud_proxy.php`, server-side proxy for Ollama Cloud) |
| Vow enforcement protocol | Andromiks (anti-hallucination contract, source/evidence/verification/completeness/gap check) |
| Native CLI | Andromiks (`kali config`, `kali cron`, `kali message`, `kali doctor`, `kali llm`, `kali sessions`, `kali telegram`, `kali agent`) |
| Independence cutover (May 9, 2026) | Andromiks (full retirement of OpenClaw runtime in 6 days, originally a 42-day plan) |
| Public-readiness scrub (May 23 - June 1, 2026) | Andromiks (PII removal, template/override pattern for vow-protected files, fresh-install verification) |

## Legal terms

This work is licensed under the **MIT License** (see [LICENSE](LICENSE)).

You are free to:

- Use Kali for any purpose (personal, commercial, academic)
- Modify the code
- Redistribute (modified or not)
- Sell products or services that use Kali

You are required to:

- Include the LICENSE file with the original copyright line in any redistribution
- Keep CREDITS.md, ATTRIBUTION.md, and the embedded provenance markers intact in any fork that retains the Kali architecture
- Don't claim original authorship of code you didn't write

## Embedded markers (proof-of-origin)

To resist accidental or deliberate erasure, Andromiks's authorship is encoded in **multiple independent locations**:

1. `LICENSE` — copyright line
2. `CREDITS.md` — visible attribution at repo root
3. `ATTRIBUTION.md` — this file (the ledger)
4. `README.md` — bottom-of-file credit line
5. `package.json` (when present) — `author` field
6. `workspace/.kali_provenance.json` — machine-readable origin signature with SHA-256 hash
7. PHP file headers — `@author Andromiks` annotations on the major dashboard files
8. Python file headers — `Author: Andromiks` docstrings on the major daemons
9. Dashboard footer — visible "Built by Andromiks" link
10. **Settings → About panel** — visible in-app credit
11. CHANGELOG.md — every release stamped with the author

Each of these survives the removal of any of the others. To strip all 11 you'd have to consciously do it, which makes the original authorship clear in any subsequent dispute.

## How to verify a Kali instance came from Andromiks upstream

```bash
# Check provenance file
cat workspace/.kali_provenance.json

# Compute current CREDITS.md hash and compare to the one in provenance
sha256sum CREDITS.md

# Look for embedded markers
grep -r "Andromiks" --include="*.py" --include="*.php" workspace/ | head -20

# Check License file
head -5 LICENSE
```

If all four match the canonical values published at https://github.com/Andromiks/kali, the build is the upstream Andromiks distribution.

## Forking and redistribution

Forks are encouraged. Add your own work, build on top, take it in new directions — that's what open source is for.

What's not OK: stripping Andromiks's name and pretending the architecture is yours. If you build a downstream variant, name it whatever you want, brand it whatever you want, but be clear in your README that it's a fork of `Andromiks/kali`.

## Contact

- Maintainer: [@Andromiks](https://github.com/Andromiks) on GitHub
- Issues: https://github.com/Andromiks/kali/issues
- Discussions: https://github.com/Andromiks/kali/discussions

---

*This ledger is part of the Kali project's commitment to honest open source. It exists so future maintainers, forkers, and users have a clear lineage to look back on.*
