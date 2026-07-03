# Trading Analysis Agent
**Status**: Operational
**CLI**: `python3 /home/kali/.openclaw/workspace/kali_trading.py`

## When To Use
When Master uses `@Trading` tag or asks about market data:
- "@Trading BTC"
- "@Trading AAPL"
- "what's the price of ETH"
- "analyze TSLA stock"
- "how is SOL doing"

## What It Does
Fetches REAL live market data — no hallucination:
- **yfinance** — stocks: price, change, RSI, SMA20/50, 52-week range, analyst targets, P/E
- **ccxt** — crypto: live price from YourExchange (fallback: Binance), 24h change, volume, bid/ask, RSI
- **SearXNG** — latest news for the symbol

## Commands

```bash
# Crypto
python3 kali_trading.py BTC
python3 kali_trading.py ETH
python3 kali_trading.py SOL

# Stocks
python3 kali_trading.py AAPL
python3 kali_trading.py TSLA
python3 kali_trading.py NVDA

# JSON output
python3 kali_trading.py BTC --json
```

## How To Present Results
1. Run the script — get live data
2. Report: current price, 24h/daily change, RSI signal, trend vs SMA
3. Add news context from the results
4. Give a brief technical read: overbought/oversold, trend direction
5. For stocks: include analyst recommendation and target if available
6. NEVER make up prices — only use what the script returns

## RSI Interpretation
- RSI > 70 → Overbought (potential pullback)
- RSI < 30 → Oversold (potential bounce)
- RSI 40-60 → Neutral

## SMA Interpretation
- Price > SMA20 → Short-term uptrend
- Price < SMA20 → Short-term downtrend
- Price > SMA50 → Medium-term uptrend

## Natural Language → Command
| Master says | Command |
|---|---|
| "@Trading BTC" | `kali_trading.py BTC` |
| "@Trading Apple stock" | `kali_trading.py AAPL` |
| "@Trading ETH/USDT" | `kali_trading.py ETH` |
| "@Trading Nvidia" | `kali_trading.py NVDA` |
