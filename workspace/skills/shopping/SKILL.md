# Shopping Research Agent
**Status**: Operational
**CLI**: `python3 /home/kali/.openclaw/workspace/kali_shopping.py`

## When To Use
When Master uses `@Shopping` tag or asks to find/buy something:
- "@Shopping Sony WH-1000XM5"
- "find me the best price for [product]"
- "where can I buy [item]"
- "is [product] worth buying"
- "compare [product A] vs [product B]"

## What It Does
Multi-source product research using SearXNG:
- **Price search** — general web for best current prices
- **Amazon** — listings, prices, availability
- **eBay** — new/used options
- **Reddit** — real user reviews and opinions (r/BuyItForLife, r/frugal, etc.)
- **Expert reviews** — tech sites, review aggregators
- **Alternatives** — similar products to consider

## Commands

```bash
python3 kali_shopping.py "Sony WH-1000XM5 headphones"
python3 kali_shopping.py "standing desk under 500"
python3 kali_shopping.py "best laptop for programming 2026"
python3 kali_shopping.py "product name" --json
```

## How To Present Results
1. Run the script — get real search results
2. Lead with: best price found, where to buy
3. Summarize Reddit/user sentiment — is it worth it?
4. Note any better alternatives found
5. Give a clear buy/wait/skip recommendation based on data
6. Include direct links from results

## Natural Language → Command
| Master says | Command |
|---|---|
| "@Shopping iPhone 16 Pro" | `"iPhone 16 Pro"` |
| "@Shopping cheap mechanical keyboard" | `"mechanical keyboard budget"` |
| "@Shopping best coffee maker under 100" | `"coffee maker under 100 best"` |
