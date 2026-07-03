# News Intelligence Agent
**Status**: Operational
**CLI**: `python3 /home/kali/.openclaw/workspace/kali_news.py`

## When To Use
When Master uses `@News` tag or asks about current events:
- "@News AI regulation Europe"
- "what's happening with [topic]"
- "latest news on [subject]"
- "brief me on [topic]"
- "what's going on with [event]"

## What It Does
Multi-angle news research via SearXNG (aggregates Google News, Bing News, etc.):
- **Latest** — breaking news, most recent articles
- **Analysis** — expert opinion, in-depth pieces
- **Background** — context and history for the topic
- **Social** — Reddit reaction and discussion

## Commands

```bash
python3 kali_news.py "AI regulation Europe"
python3 kali_news.py "Bitcoin ETF approval"
python3 kali_news.py "Ukraine war latest"
python3 kali_news.py "topic" --json
```

## How To Present Results
1. Run the script — get real articles
2. Lead with a 2-3 sentence summary of what's happening RIGHT NOW
3. Present key headlines with dates and sources
4. Add context: why this matters, what's the background
5. Note any conflicting narratives or perspectives
6. Include links to sources

## Natural Language → Command
| Master says | Command |
|---|---|
| "@News crypto market" | `"crypto market"` |
| "@News US election" | `"US election 2026"` |
| "@News tech layoffs" | `"tech layoffs 2026"` |
| "@News brief me on Gaza" | `"Gaza conflict latest"` |
