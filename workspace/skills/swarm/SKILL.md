# Swarm Intelligence Prediction v2
**Status**: Operational
**CLI**: `python3 /home/kali/.openclaw/workspace/kali_swarm.py`

## When To Use
When Master explicitly asks for a multi-perspective prediction, swarm analysis, or says phrases like:
- "use your prediction model"
- "run a swarm analysis on..."
- "give me a multi-agent prediction for..."
- "what does your swarm think about..."
- "predict [topic] using swarm"

Do NOT use for normal questions. Only trigger when Master explicitly requests it.

## How It Works
1. Checks feature flag + swarm model enabled in Settings → Tools
2. Optionally pulls live context from SearXNG for grounding
3. Runs 6 agents with different reasoning personas
4. Optional deliberation round (agents see each other's reasoning and can update)
5. Synthesizer agent produces calibrated final prediction with probability
6. Results saved to SQL for accuracy tracking

## Agents (7 available, 6 used by default)
| Agent | Role |
|---|---|
| 📊 The Analyst | Data-driven, quantitative evidence |
| 🔄 The Contrarian | Challenges consensus, finds what's missing |
| 📜 The Historian | Past precedents and cycles |
| 🛡️ The Risk Manager | Downside scenarios, tail risks |
| 🚀 The Optimist | Growth drivers, best-case |
| ⚠️ The Pessimist | Headwinds, worst-case |
| 🔬 The Fundamentalist | Underlying value, supply/demand |

## Domain Presets
| Domain | Optimized For |
|---|---|
| `general` | Default — all-purpose analysis |
| `crypto` | Crypto markets — on-chain metrics, whale movements, DeFi |
| `geopolitics` | International relations — sanctions, alliances, diplomacy |
| `tech` | Technology — adoption curves, competition, network effects |

## Commands

```bash
# Basic prediction — ALWAYS use --bg in Chat2 (runs in background, non-blocking)
python3 kali_swarm.py --question "Will BTC rise next week?" --search --bg

# Check if swarm is running / see result when done
python3 kali_swarm.py --status

# With deliberation (agents review each other — more accurate, 2x slower)
python3 kali_swarm.py --question "Oil price outlook" --search --deliberate --bg

# Domain-specific
python3 kali_swarm.py --question "ETH prediction" --domain crypto --search --bg
python3 kali_swarm.py --question "US-China tensions" --domain geopolitics --search --bg

# Custom agent count (3-7)
python3 kali_swarm.py --question "AI market" --agents 7 --domain tech --search

# Check status (for widget)
python3 kali_swarm.py --status

# View history
python3 kali_swarm.py --history

# View full detail of a prediction (all agent reasoning)
python3 kali_swarm.py --detail 5

# View accuracy stats
python3 kali_swarm.py --stats

# Mark prediction outcome (for accuracy tracking)
python3 kali_swarm.py --resolve 3 --correct 1
python3 kali_swarm.py --resolve 3 --correct 0

# Memory management — purge old predictions
python3 kali_swarm.py --purge --days 90

# JSON output (for programmatic use)
python3 kali_swarm.py --question "X" --search --json
```

## Configuration
- Model: Settings → Tools → 🐟 Swarm Intelligence slot
- Feature flag: Settings → Feature Flags → swarm (must be enabled)
- Recommended models: kimi-k2.5:cloud, gemma4:31b-cloud (strong reasoning)
- Agent count: 6 (default), range 3-7
- Deliberation: off by default (saves API calls), use --deliberate for higher accuracy

## Natural Language → Command Lookup
| Master says | Command |
|---|---|
| "use your prediction model for X" | `--question "X" --search` |
| "swarm analysis on X" | `--question "X" --search` |
| "deep swarm on X" | `--question "X" --search --deliberate` |
| "crypto prediction for X" | `--question "X" --domain crypto --search` |
| "quick swarm on X" | `--question "X"` (no search, no deliberation) |
| "show swarm history" | `--history` |
| "show prediction #5 details" | `--detail 5` |
| "swarm accuracy stats" | `--stats` |
| "mark prediction 3 correct" | `--resolve 3 --correct 1` |
| "clean up old swarm data" | `--purge --days 90` |
