# Swarm Intelligence

Multi-agent prediction engine. Master triggers it with `@Swarm predict X` or via the swarm widget in Chat2.

## Domains

| Domain | Keyword Examples | Search Focus |
|--------|-----------------|--------------|
| **Financial** | price, crash, bullish, crypto, stock, halving, inflation, oil | Live prices + financial news |
| **Geopolitical** | war, invade, sanctions, military, escalation, ceasefire, coup | Targeted news + conflict analysis |
| **OSINT** | disappear, whistleblower, surveillance, leaked, assassinate | Investigation + news searches |
| **Political** | election, congress, impeach, protest, executive order, vote | News + polling data |
| **Technology** | AI, quantum, cybersecurity, semiconductor, self-driving, blockchain | Tech news + IT sources |
| **General** | anything that doesn't match the above | General news |

**Auto-Detect** (default) — classifies the question and picks the best domain automatically.
Keywords are concept/action words only — no country names, company names, or people names.
This keeps classification universal (works for any country, any asset, any person).

## How to Use

### In Chat2
Type `@Swarm predict silver prices` — the pipeline runs automatically.

### Manual CLI
```bash
python3 /home/kali/.openclaw/workspace/kali_swarm.py --question "Will XRP hit $5?" --search --bg
```

### Widget
Select domain, number of agents, and options from the Swarm widget in Chat2.
- **Rerun**: 🔄 button on each history row — click twice to relaunch same question
- **Delete**: 🗑 button — click twice to confirm deletion
- **Domain display**: shows auto-detected domain while running, resets when done

## Architecture

1. **Classify** — keyword matching assigns domain
2. **Search** — SearXNG queries tailored to domain
3. **Gather Evidence** — route search results by domain
4. **Debate** — agents argue for/against using evidence
5. **Synthesize** — produce final prediction with confidence

## Key Files

| File | Purpose |
|------|---------|
| `kali_swarm.py` | Main swarm engine |
| `widgets/swarm_widget.html` | Chat2 widget UI |
| `skills/swarm.md` | This documentation |

## Settings
- SearXNG rate limit: max 5-6 queries per task
- Default agents: 6 (range: 3-12)
- Default domain: auto
- Quiet hours respected
