#!/usr/bin/env python3
"""
Kali Shopping Tool — Read-only product search across major platforms.
No API keys, no accounts, no subscriptions. Uses SearXNG.

Supported: amazon, ebay, aliexpress, temu, walmart, bestbuy

Usage:
  python3 kali_shop.py <platform> search "query" [--limit N]
  python3 kali_shop.py <platform> deals [--limit N]
  python3 kali_shop.py all search "query" [--limit N]
  python3 kali_shop.py compare "product name" [--limit N]

NOTE: READ-ONLY. Kali does NOT buy, bid, or add to cart. Ever.
"""

import argparse
import json
import sys
import urllib.request
import urllib.parse
import re
import subprocess
# ── Wave 7 migration: read SearXNG host from settings.json ─────────────
import sys as _sys
from pathlib import Path as _Path
_sys.path.insert(0, str(_Path(__file__).resolve().parent / "_kali_independence" / "core"))
try:
    from kali_settings import searxng_url as _searxng_url
except ImportError:
    def _searxng_url(default="http://127.0.0.1:8888"):
        return default

SEARXNG_URL = _searxng_url("http://127.0.0.1:8888")

PLATFORM_SITES = {
    'amazon':       'site:amazon.com OR site:amazon.ca',
    'ebay':         'site:ebay.com OR site:ebay.ca',
    'aliexpress':   'site:aliexpress.com',
    'temu':         'site:temu.com',
    'walmart':      'site:walmart.com OR site:walmart.ca',
    'bestbuy':      'site:bestbuy.com OR site:bestbuy.ca',
}

PLATFORM_LABELS = {
    'amazon':       '📦 Amazon',
    'ebay':         '🏷️ eBay',
    'aliexpress':   '🇨🇳 AliExpress',
    'temu':         '🟠 Temu',
    'walmart':      '🏪 Walmart',
    'bestbuy':      '💻 Best Buy',
}

PLATFORM_URLS = {
    'amazon':       'https://amazon.com',
    'ebay':         'https://ebay.com',
    'aliexpress':   'https://aliexpress.com',
    'temu':         'https://temu.com',
    'walmart':      'https://walmart.com',
    'bestbuy':      'https://bestbuy.com',
}

PLATFORM_ALIASES = {
    'az': 'amazon', 'amz': 'amazon',
    'ali': 'aliexpress', 'ax': 'aliexpress',
    'wm': 'walmart', 'wal': 'walmart',
    'bb': 'bestbuy',
}

def normalize_platform(name):
    name = name.lower().strip()
    return PLATFORM_ALIASES.get(name, name)

FALLBACK_ENGINES = 'bing,yahoo,mojeek'

def _searxng_request(query, limit=10, engines=None):
    params = {'q': query, 'format': 'json', 'categories': 'general'}
    if engines:
        params['engines'] = engines
    url = f"{SEARXNG_URL}/search?{urllib.parse.urlencode(params)}"
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'Kali:v1.0'})
        with urllib.request.urlopen(req, timeout=15) as resp:
            data = json.loads(resp.read().decode())
            return [{'title': r.get('title',''), 'url': r.get('url',''),
                      'content': r.get('content','')} for r in data.get('results', [])[:limit]]
    except Exception:
        return []

def searxng_search(query, limit=10):
    results = _searxng_request(query, limit)
    if not results:
        results = _searxng_request(query, limit, engines=FALLBACK_ENGINES)
    return results

def platform_search(platform, query, limit=10):
    site_filter = PLATFORM_SITES.get(platform, '')
    full_query = f'{site_filter} {query}' if site_filter else query
    return searxng_search(full_query, limit)

def extract_price(text):
    """Try to pull a price from result text."""
    m = re.search(r'\$[\d,]+\.?\d*', text)
    return m.group(0) if m else None

def print_product_results(results, label):
    if not results:
        print("No results found.")
        return
    print(f"{label}\n")
    for i, r in enumerate(results, 1):
        title = r['title']
        url = r['url']
        content = r['content'] or ''
        price = extract_price(title + ' ' + content)
        print(f"{i}. {title}")
        if price:
            print(f"   💰 {price}")
        if content:
            # Clean up and show snippet
            snippet = content[:250].strip()
            if snippet:
                print(f"   {snippet}")
        print(f"   🔗 {url}")
        print()

def cmd_search(args):
    platform = normalize_platform(args.platform)
    if platform not in PLATFORM_LABELS and platform != 'all':
        print(f"❌ Unknown platform: {args.platform}")
        print(f"Supported: {', '.join(PLATFORM_LABELS.keys())}, all")
        sys.exit(1)

    if platform == 'all':
        # Search all platforms
        print(f"🛒 Searching ALL platforms for \"{args.query}\"...\n")
        for plat in PLATFORM_LABELS:
            label = PLATFORM_LABELS[plat]
            results = platform_search(plat, args.query, 3)
            if results:
                print(f"── {label} ──")
                for i, r in enumerate(results, 1):
                    price = extract_price(r['title'] + ' ' + (r['content'] or ''))
                    print(f"  {i}. {r['title']}")
                    if price:
                        print(f"     💰 {price}")
                    print(f"     🔗 {r['url']}")
                print()
    else:
        label = PLATFORM_LABELS[platform]
        print(f"🔍 Searching {label} for \"{args.query}\"...\n")
        results = platform_search(platform, args.query, args.limit)
        print_product_results(results, f"{label} results:")

def cmd_deals(args):
    platform = normalize_platform(args.platform)
    if platform not in PLATFORM_LABELS:
        print(f"❌ Unknown platform: {args.platform}")
        sys.exit(1)
    label = PLATFORM_LABELS[platform]
    print(f"🏷️ Deals on {label}...\n")
    results = platform_search(platform, 'deals sale discount today', args.limit)
    print_product_results(results, f"{label} deals:")

def cmd_compare(args):
    """Search a product across all platforms for price comparison."""
    print(f"⚖️ Comparing \"{args.query}\" across platforms...\n")
    for plat in PLATFORM_LABELS:
        label = PLATFORM_LABELS[plat]
        results = platform_search(plat, args.query, 2)
        if results:
            print(f"── {label} ──")
            for r in results:
                price = extract_price(r['title'] + ' ' + (r['content'] or ''))
                line = f"  {r['title'][:100]}"
                if price:
                    line += f"  💰 {price}"
                print(line)
                print(f"  🔗 {r['url']}")
            print()

def main():
    parser = argparse.ArgumentParser(
        description='Kali Shopping Tool — Read-only product search',
        usage='%(prog)s <platform> <command> [options]'
    )
    parser.add_argument('platform', help='Platform: amazon/amz, ebay, aliexpress/ali, temu, walmart/wm, bestbuy/bb, all')
    parser.add_argument('command', help='Command: search, deals, compare')
    parser.add_argument('positional', nargs='?', default=None, help='Search query or product name')
    parser.add_argument('--limit', type=int, default=10)

    args = parser.parse_args()
    cmd = args.command.lower()

    if cmd in ('search', 'compare'):
        args.query = args.positional or ''
        if not args.query:
            print("❌ Search/compare requires a query.")
            sys.exit(1)

    if cmd == 'search':
        cmd_search(args)
    elif cmd == 'deals':
        cmd_deals(args)
    elif cmd == 'compare':
        cmd_compare(args)
    else:
        print(f"❌ Unknown command: {cmd}")
        print("Available: search, deals, compare")

if __name__ == '__main__':
    main()
