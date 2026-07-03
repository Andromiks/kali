#!/usr/bin/env python3
"""
kali_shopping.py — Shopping Research Agent
Agents: Price Hunter, Amazon Scout, eBay Scanner, Reddit Reviewer, Expert Critic, Deal Finder, Alternative Finder
v2: Better price extraction, Canadian retailers, URL dedup, deal hunting, more results

⚔️ VOW ENFORCEMENT (May 8, 2026):
This script ONLY returns results from actual SearXNG queries and price scraping.
It does NOT fabricate, invent, or fill in gaps.
If a query returns 0 results, the section shows "No results found".
Kali MUST present these results AS-IS with source URLs.
Kali MUST NOT add fake prices, invented reviews, or fabricated product details.
See: VOW_ENFORCEMENT.md
"""
import argparse
import json
import os
import re
import sys
import time
import urllib.request
import urllib.parse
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
STATUS_FILE = "/tmp/kali_shopping_status.json"

SHOP_AGENTS = [
    {'id': 'prices',    'name': 'Price Hunter',      'emoji': '💲', 'protocol': 'SearXNG General', 'desc': 'Best prices across web'},
    {'id': 'amazon',    'name': 'Amazon Scout',      'emoji': '📦', 'protocol': 'Amazon/SearXNG',  'desc': 'Amazon listings'},
    {'id': 'ebay',      'name': 'eBay Scanner',      'emoji': '🏷️', 'protocol': 'eBay/SearXNG',    'desc': 'New and used options'},
    {'id': 'retailers', 'name': 'Retailer Check',    'emoji': '🏪', 'protocol': 'SearXNG General', 'desc': 'Best Buy, Walmart, Costco'},
    {'id': 'reddit',    'name': 'Reddit Reviewer',   'emoji': '💬', 'protocol': 'Reddit/SearXNG',  'desc': 'Real user opinions'},
    {'id': 'expert',    'name': 'Expert Critic',     'emoji': '⭐', 'protocol': 'Review Sites',    'desc': 'Professional reviews'},
    {'id': 'deals',     'name': 'Deal Finder',       'emoji': '🔥', 'protocol': 'SearXNG General', 'desc': 'Sales, coupons, clearance'},
    {'id': 'alts',      'name': 'Alternative Finder','emoji': '🔄', 'protocol': 'SearXNG General', 'desc': 'Similar products'},
]

# Global URL dedup
_seen_urls = set()

def update_status(data):
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump(data, f)
    except Exception:
        pass

def searxng(query, category="general", max_results=10):
    try:
        url = f"{SEARXNG}?q={urllib.parse.quote(query)}&format=json&categories={category}"
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=15) as r:
            data = json.loads(r.read())
        results = data.get("results", [])
        # Dedup by URL
        unique = []
        for item in results:
            u = item.get("url", "")
            norm = u.split("?")[0].rstrip("/").lower()
            if norm and norm not in _seen_urls:
                _seen_urls.add(norm)
                unique.append(item)
            if len(unique) >= max_results:
                break
        return unique
    except Exception:
        return []

def extract_price(text):
    """Extract price from text — handles $, CAD, USD, C$, US$ formats."""
    patterns = [
        r'(?:C?\$|CAD|USD|US\$)\s*[\d,]+\.?\d*',  # $99.99, C$99, CAD 99.99
        r'[\d,]+\.?\d*\s*(?:CAD|USD|dollars)',       # 99.99 CAD
    ]
    for p in patterns:
        m = re.search(p, text, re.IGNORECASE)
        if m:
            return m.group().strip()
    return None

def fmt(results):
    if not results: return "No results found"
    lines = []
    for r in results:
        title = r.get("title", "")
        url = r.get("url", "")
        content = r.get("content", "")[:250]
        price = extract_price(title + " " + content)
        price_hint = f" — **{price}**" if price else ""
        lines.append(f"- [{title}]({url}){price_hint}\n  {content}")
    return "\n".join(lines)

def main():
    parser = argparse.ArgumentParser(description="Shopping Research Agent")
    parser.add_argument("product", nargs="?")
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args()

    if not args.product:
        print("Usage: kali_shopping.py 'Sony WH-1000XM5 headphones'")
        sys.exit(1)

    product = args.product.strip()
    run_start = time.time()
    out = {"product": product, "timestamp": datetime.now().isoformat(), "sections": {}}

    agents = [{**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': '', '_start': 0} for a in SHOP_AGENTS]
    total = len(agents)

    def aidx(aid): return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def start(aid):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'; agents[i]['_start'] = time.time()
        update_status({'running': True, 'product': product, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else '',
            'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    def mark(aid, status, results=0, detail=''):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = status; agents[i]['results'] = results
            agents[i]['detail'] = detail; agents[i]['duration'] = round(time.time() - agents[i].get('_start', time.time()), 1)
        update_status({'running': True, 'product': product, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': '', 'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    print(f"[*] Shopping research: {product}", flush=True)

    start('prices')
    results = searxng(f"{product} buy price best deal", "general", 10)
    out["sections"]["prices"] = fmt(results)
    prices_found = sum(1 for r in results if extract_price(r.get('title','') + ' ' + r.get('content','')))
    mark('prices', 'done', len(results), f'{len(results)} results · {prices_found} prices')

    start('amazon')
    results = searxng(f"site:amazon.ca OR site:amazon.com {product}", "general", 8)
    out["sections"]["amazon"] = fmt(results)
    mark('amazon', 'done', len(results), f'{len(results)} listings')

    start('ebay')
    results = searxng(f"site:ebay.ca OR site:ebay.com {product}", "general", 8)
    out["sections"]["ebay"] = fmt(results)
    mark('ebay', 'done', len(results), f'{len(results)} listings')

    start('retailers')
    results = searxng(f"site:bestbuy.ca OR site:walmart.ca OR site:costco.ca OR site:canadacomputers.com {product}", "general", 8)
    out["sections"]["retailers"] = fmt(results)
    mark('retailers', 'done', len(results), f'{len(results)} listings')

    start('reddit')
    results = searxng(f"site:reddit.com {product} review worth buying recommendation", "general", 8)
    out["sections"]["reddit"] = fmt(results)
    mark('reddit', 'done', len(results), f'{len(results)} threads')

    start('expert')
    results = searxng(f"{product} review best 2025 2026 rating", "general", 8)
    out["sections"]["expert"] = fmt(results)
    mark('expert', 'done', len(results), f'{len(results)} reviews')

    start('deals')
    results = searxng(f"{product} sale coupon discount clearance deal", "general", 6)
    out["sections"]["deals"] = fmt(results)
    mark('deals', 'done', len(results), f'{len(results)} deals')

    start('alts')
    results = searxng(f"alternatives to {product} vs comparison similar", "general", 6)
    out["sections"]["alternatives"] = fmt(results)
    mark('alts', 'done', len(results), f'{len(results)} found')

    total_dur = round(time.time() - run_start, 1)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    total_results = sum(a['results'] for a in agents)

    update_status({'running': False, 'completed': True, 'product': product,
        'total_agents': total, 'completed_agents': done_count,
        'total_results': total_results, 'duration': total_dur,
        'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    if args.json:
        print(json.dumps(out, indent=2))
    else:
        print(f"\n{'='*60}\n🛒 SHOPPING REPORT — {product}\n{'='*60}")
        for section, content in out["sections"].items():
            print(f"\n## {section.upper().replace('_',' ')}\n{content[:2000]}")
        print(f"\n{'='*60}\nCompleted in {total_dur}s")

if __name__ == "__main__":
    main()
