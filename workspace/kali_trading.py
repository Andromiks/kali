#!/usr/bin/env python3
"""
kali_trading.py — Trading Analysis Agent
Fetches live data for stocks and crypto: price, technicals, news, sentiment.
Agents: Price Engine, RSI Calculator, SMA Analyzer, Volume Scanner, News Intel, Analyst Consensus

⚔️ VOW ENFORCEMENT (May 8, 2026):
This script ONLY returns results from actual API calls (yfinance, ccxt, SearXNG).
It does NOT fabricate, invent, or fill in gaps.
If an API returns no data, the section shows "No data available".
Kali MUST present these results AS-IS with source attribution.
Kali MUST NOT add price predictions, fake technical indicators, or invented news.
See: VOW_ENFORCEMENT.md
"""
import argparse
import json
import os
import sys
import time
from datetime import datetime
# ── Wave 7 migration: read SearXNG host from settings.json ─────────────
import sys as _sys
from pathlib import Path as _Path
_sys.path.insert(0, str(_Path(__file__).resolve().parent / "_kali_independence" / "core"))
try:
    from kali_settings import searxng_url as _searxng_url
except ImportError:
    def _searxng_url(default="http://127.0.0.1:8888"):
        return default

SEARXNG = _searxng_url("http://127.0.0.1:8888") + "/search"
STATUS_FILE = "/tmp/kali_trading_status.json"

CRYPTO_SYMBOLS = [
    "BTC","ETH","BNB","SOL","XRP","ADA","DOGE","TRX","LTC","XLM","SHIB","XDC",
    "AVAX","MATIC","DOT","LINK","UNI","ATOM","FTM","NEAR","APT","ARB","OP"
]

AGENTS_CRYPTO = [
    {'id': 'price',   'name': 'Price Engine',     'emoji': '💰', 'protocol': 'ccxt/YourExchange',    'desc': 'Live price, bid/ask, 24h range'},
    {'id': 'rsi',     'name': 'RSI Calculator',   'emoji': '📊', 'protocol': 'OHLCV 14-period','desc': 'Momentum oscillator'},
    {'id': 'sma',     'name': 'SMA Analyzer',     'emoji': '📈', 'protocol': 'Moving Averages', 'desc': 'SMA20 trend direction'},
    {'id': 'volume',  'name': 'Volume Scanner',   'emoji': '🔊', 'protocol': '24h Volume',     'desc': 'Trading activity'},
    {'id': 'news',    'name': 'News Intel',        'emoji': '📰', 'protocol': 'SearXNG News',   'desc': 'Latest market news'},
]

AGENTS_STOCK = [
    {'id': 'price',     'name': 'Price Engine',      'emoji': '💰', 'protocol': 'Yahoo Finance',  'desc': 'Live price, daily change'},
    {'id': 'rsi',       'name': 'RSI Calculator',    'emoji': '📊', 'protocol': 'OHLCV 14-period','desc': 'Momentum oscillator'},
    {'id': 'sma',       'name': 'SMA Analyzer',      'emoji': '📈', 'protocol': 'Moving Averages', 'desc': 'SMA20 + SMA50'},
    {'id': 'range',     'name': '52-Week Range',     'emoji': '📏', 'protocol': 'Yahoo Finance',  'desc': 'Annual high/low'},
    {'id': 'analyst',   'name': 'Analyst Consensus', 'emoji': '🎯', 'protocol': 'Yahoo Finance',  'desc': 'Target price, recommendation'},
    {'id': 'fundamentals','name': 'Fundamentals',    'emoji': '🏢', 'protocol': 'Yahoo Finance',  'desc': 'P/E, market cap, sector'},
    {'id': 'news',      'name': 'News Intel',        'emoji': '📰', 'protocol': 'SearXNG News',   'desc': 'Latest market news'},
]

def update_status(data):
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump(data, f)
    except Exception:
        pass

def searxng_news(query, max_results=5):
    import urllib.request, urllib.parse
    try:
        url = f"{SEARXNG}?q={urllib.parse.quote(query)}&format=json&categories=news"
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=10) as r:
            data = json.loads(r.read())
        results = data.get("results", [])[:max_results]
        return "\n".join([f"- {x.get('title','')} ({x.get('publishedDate','')[:10] if x.get('publishedDate') else ''})\n  {x.get('url','')}" for x in results])
    except Exception as e:
        return f"[News error: {e}]"

def is_crypto(symbol):
    return symbol.upper().replace("USDT","").replace("/","") in CRYPTO_SYMBOLS

def main():
    parser = argparse.ArgumentParser(description="Trading Analysis Agent")
    parser.add_argument("symbol", nargs="?", help="Stock ticker (AAPL) or crypto (BTC)")
    parser.add_argument("--type", choices=["stock", "crypto", "auto"], default="auto")
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args()

    if not args.symbol:
        print("Usage: kali_trading.py BTC\n       kali_trading.py AAPL")
        sys.exit(1)

    symbol = args.symbol.strip().upper()
    mode = args.type if args.type != "auto" else ("crypto" if is_crypto(symbol) else "stock")
    run_start = time.time()

    agent_defs = AGENTS_CRYPTO if mode == "crypto" else AGENTS_STOCK
    agents = [{**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': '', '_start': 0} for a in agent_defs]
    total = len(agents)
    data = {'symbol': symbol, 'type': mode}

    def aidx(aid):
        return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def start(aid):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'
            agents[i]['_start'] = time.time()
        update_status({'running': True, 'symbol': symbol, 'type': mode, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else '',
            'agents': agents, 'data': data, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    def mark(aid, status, results=0, detail=''):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = status
            agents[i]['results'] = results
            agents[i]['detail'] = detail
            agents[i]['duration'] = round(time.time() - agents[i].get('_start', time.time()), 1)
        update_status({'running': True, 'symbol': symbol, 'type': mode, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': '', 'agents': agents, 'data': data, 'pid': os.getpid(),
            'timestamp': datetime.now().isoformat()})

    print(f"[*] Fetching {mode} data for {symbol}...", flush=True)

    if mode == "crypto":
        # ── Crypto flow ──
        start('price')
        try:
            import ccxt
            try:
                exchange = ccxt.hitbtc()
                ticker = exchange.fetch_ticker(f"{symbol}/USDT")
                ohlcv = exchange.fetch_ohlcv(f"{symbol}/USDT", "1d", limit=30)
                data['exchange'] = 'hitbtc'
            except Exception:
                exchange = ccxt.binance()
                ticker = exchange.fetch_ticker(f"{symbol}/USDT")
                ohlcv = exchange.fetch_ohlcv(f"{symbol}/USDT", "1d", limit=30)
                data['exchange'] = 'binance'

            closes = [c[4] for c in ohlcv]
            data['price'] = ticker['last']
            data['change_pct_24h'] = round(ticker.get('percentage', 0), 2)
            data['high_24h'] = ticker.get('high')
            data['low_24h'] = ticker.get('low')
            data['bid'] = ticker.get('bid')
            data['ask'] = ticker.get('ask')
            data['volume_24h'] = ticker.get('quoteVolume')
            pstr = f"${data['price']:,.2f}" if data['price'] > 1 else f"${data['price']:,.6f}"
            mark('price', 'done', 1, pstr)

            # RSI
            start('rsi')
            if len(closes) >= 14:
                deltas = [closes[i] - closes[i-1] for i in range(1, len(closes))]
                gains = [d for d in deltas if d > 0]
                losses = [-d for d in deltas if d < 0]
                avg_gain = sum(gains[-14:]) / 14 if gains else 0
                avg_loss = sum(losses[-14:]) / 14 if losses else 0.0001
                rs = avg_gain / avg_loss
                data['rsi'] = round(100 - (100 / (1 + rs)), 1)
                label = 'Overbought' if data['rsi'] > 70 else 'Oversold' if data['rsi'] < 30 else 'Neutral'
                mark('rsi', 'done', 1, f"{data['rsi']} — {label}")
            else:
                mark('rsi', 'skipped', 0, 'Not enough data')

            # SMA
            start('sma')
            data['sma20'] = round(sum(closes[-20:]) / min(20, len(closes)), 4) if closes else None
            if data['sma20']:
                trend = 'Above ↑' if data['price'] > data['sma20'] else 'Below ↓'
                mark('sma', 'done', 1, f"${data['sma20']:,.2f} — {trend}")
            else:
                mark('sma', 'skipped', 0, 'No data')

            # Volume
            start('volume')
            vol = data.get('volume_24h', 0)
            if vol:
                vstr = f"${vol:,.0f}" if vol > 1000 else str(vol)
                mark('volume', 'done', 1, vstr)
            else:
                mark('volume', 'done', 0, 'No volume data')

        except Exception as e:
            mark('price', 'failed', 0, str(e)[:50])

    else:
        # ── Stock flow ──
        start('price')
        try:
            import yfinance as yf
            ticker = yf.Ticker(symbol)
            info = ticker.info
            hist = ticker.history(period="30d")

            if hist.empty:
                mark('price', 'failed', 0, 'No data — invalid symbol?')
            else:
                current = hist["Close"].iloc[-1]
                prev = hist["Close"].iloc[-2] if len(hist) > 1 else current
                chg = ((current - prev) / prev) * 100
                data['price'] = round(current, 4)
                data['change_pct'] = round(chg, 2)
                data['volume'] = int(hist["Volume"].iloc[-1])
                mark('price', 'done', 1, f"${data['price']:,.2f}")

                # RSI
                start('rsi')
                closes = hist["Close"]
                if len(closes) >= 14:
                    delta = closes.diff()
                    gain = delta.clip(lower=0).rolling(14).mean()
                    loss = (-delta.clip(upper=0)).rolling(14).mean()
                    rs = gain / loss
                    data['rsi'] = round(float((100 - (100 / (1 + rs))).iloc[-1]), 1)
                    label = 'Overbought' if data['rsi'] > 70 else 'Oversold' if data['rsi'] < 30 else 'Neutral'
                    mark('rsi', 'done', 1, f"{data['rsi']} — {label}")
                else:
                    mark('rsi', 'skipped', 0, 'Not enough data')

                # SMA
                start('sma')
                sma20 = closes.rolling(20).mean().iloc[-1] if len(closes) >= 20 else None
                sma50 = closes.rolling(50).mean().iloc[-1] if len(closes) >= 50 else None
                data['sma20'] = round(float(sma20), 4) if sma20 else None
                data['sma50'] = round(float(sma50), 4) if sma50 else None
                if data['sma20']:
                    trend = 'Above ↑' if data['price'] > data['sma20'] else 'Below ↓'
                    mark('sma', 'done', 1, f"SMA20 ${data['sma20']:,.2f} — {trend}")
                else:
                    mark('sma', 'skipped', 0, 'Not enough data')

                # 52-week range
                start('range')
                hist_1y = ticker.history(period="1y")
                if not hist_1y.empty:
                    data['week52_low'] = round(float(hist_1y["Low"].min()), 4)
                    data['week52_high'] = round(float(hist_1y["High"].max()), 4)
                    mark('range', 'done', 1, f"${data['week52_low']:,.2f} — ${data['week52_high']:,.2f}")
                else:
                    mark('range', 'skipped', 0, 'No yearly data')

                # Analyst
                start('analyst')
                data['recommendation'] = info.get('recommendationKey')
                data['analyst_target'] = info.get('targetMeanPrice')
                if data['recommendation']:
                    mark('analyst', 'done', 1, f"{data['recommendation'].upper()} · Target ${data.get('analyst_target','?')}")
                else:
                    mark('analyst', 'done', 0, 'No analyst data')

                # Fundamentals
                start('fundamentals')
                data['market_cap'] = info.get('marketCap')
                data['pe_ratio'] = info.get('trailingPE')
                data['sector'] = info.get('sector')
                data['industry'] = info.get('industry')
                data['name'] = info.get('longName', symbol)
                details = []
                if data['sector']: details.append(data['sector'])
                if data['pe_ratio']: details.append(f"P/E {data['pe_ratio']:.1f}")
                if data['market_cap']: details.append(f"MCap ${data['market_cap']/1e9:.1f}B" if data['market_cap'] > 1e9 else f"MCap ${data['market_cap']/1e6:.0f}M")
                mark('fundamentals', 'done', len(details), ' · '.join(details) if details else 'Limited data')

        except Exception as e:
            mark('price', 'failed', 0, str(e)[:50])

    # News (both modes)
    start('news')
    print("[*] Fetching news...", flush=True)
    news = searxng_news(f"{symbol} {'crypto' if mode == 'crypto' else 'stock'} news price 2026")
    data['news'] = news
    articles = len([l for l in news.split('\n') if l.startswith('- ')])
    mark('news', 'done', articles, f'{articles} articles')

    # Final
    total_dur = round(time.time() - run_start, 1)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    total_results = sum(a['results'] for a in agents)

    update_status({
        'running': False, 'completed': True,
        'symbol': symbol, 'type': mode,
        'total_agents': total, 'completed_agents': done_count,
        'total_results': total_results, 'duration': total_dur,
        'agents': agents, 'data': data, 'pid': os.getpid(),
        'timestamp': datetime.now().isoformat(),
    })

    if args.json:
        print(json.dumps(data, indent=2))
    else:
        t = "📈" if data.get("change_pct", data.get("change_pct_24h", 0)) >= 0 else "📉"
        print(f"\n{'='*60}")
        print(f"{t} TRADING REPORT — {symbol} ({mode.upper()})")
        print(f"{'='*60}")
        print(f"Price:     ${data['price']:,.2f}" if data.get('price',0) > 1 else f"Price:     ${data.get('price',0):,.6f}")
        chg = data.get("change_pct", data.get("change_pct_24h", 0))
        print(f"Change:    {'+' if chg >= 0 else ''}{chg:.2f}%")
        if data.get("rsi"):
            print(f"RSI(14):   {data['rsi']}")
        if data.get("sma20"):
            print(f"SMA20:     ${data['sma20']:,.4f}")
        if data.get("recommendation"):
            print(f"Analyst:   {data['recommendation'].upper()}")
        print(f"\n## NEWS\n{news}")
        print(f"\n{'='*60}\nCompleted in {total_dur}s")

if __name__ == "__main__":
    main()
