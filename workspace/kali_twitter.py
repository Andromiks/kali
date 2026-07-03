#!/usr/bin/env python3
"""
Kali X/Twitter Tool — Read-only. No API keys, no subscriptions.
Uses public web scraping via Nitter instances and direct fetching.

Usage:
  python3 kali_twitter.py search "query" [--limit N]
  python3 kali_twitter.py user <username>
  python3 kali_twitter.py trending
  python3 kali_twitter.py read <tweet_url_or_id>

NOTE: This is READ-ONLY. Kali does NOT post, reply, like, or retweet.
For richer X/Twitter interaction, use agent-browser to navigate x.com directly.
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

# Nitter instances to try (public, no auth needed)
NITTER_INSTANCES = [
    'https://nitter.privacydev.net',
    'https://nitter.poast.org',
    'https://nitter.woodland.cafe',
]

SEARXNG_URL = _searxng_url("http://127.0.0.1:8888")

def _curl_get(url, timeout=15):
    """Fetch URL content via curl (more reliable than urllib for some sites)."""
    try:
        result = subprocess.run(
            ['curl', '-sL', '--max-time', str(timeout),
             '-H', 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36',
             url],
            capture_output=True, text=True, timeout=timeout + 5
        )
        return result.stdout
    except Exception:
        return None

def _searxng_search(query, limit=10):
    """Search via SearXNG targeting Twitter/X results."""
    params = urllib.parse.urlencode({
        'q': f'site:x.com OR site:twitter.com {query}',
        'format': 'json',
        'categories': 'general',
    })
    url = f"{SEARXNG_URL}/search?{params}"
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'Kali:v1.0'})
        with urllib.request.urlopen(req, timeout=15) as resp:
            data = json.loads(resp.read().decode())
            results = []
            for r in data.get('results', [])[:limit]:
                results.append({
                    'title': r.get('title', ''),
                    'url': r.get('url', ''),
                    'content': r.get('content', ''),
                })
            return results
    except Exception:
        return []

def _nitter_fetch(path):
    """Try fetching from Nitter instances. Returns HTML or None."""
    for instance in NITTER_INSTANCES:
        html = _curl_get(f"{instance}{path}")
        if html and len(html) > 500 and 'timeline-item' in html.lower() or 'tweet-body' in html.lower():
            return html, instance
    return None, None

def _parse_nitter_tweets(html):
    """Extract tweets from Nitter HTML (basic regex parsing)."""
    tweets = []
    # Nitter uses .timeline-item containers with .tweet-body for content
    # Simple extraction — not perfect but works for most instances
    blocks = re.split(r'class="timeline-item', html)
    for block in blocks[1:]:  # skip first (before any tweet)
        tweet = {}
        # Username
        m = re.search(r'class="username"[^>]*>@?([^<]+)', block)
        if m:
            tweet['user'] = m.group(1).strip()
        # Full name
        m = re.search(r'class="fullname"[^>]*>([^<]+)', block)
        if m:
            tweet['name'] = m.group(1).strip()
        # Tweet text
        m = re.search(r'class="tweet-content[^"]*"[^>]*>(.*?)</div', block, re.DOTALL)
        if m:
            text = re.sub(r'<[^>]+>', '', m.group(1)).strip()
            tweet['text'] = text[:500]
        # Date
        m = re.search(r'class="tweet-date"[^>]*>.*?title="([^"]+)"', block, re.DOTALL)
        if m:
            tweet['date'] = m.group(1).strip()
        # Stats
        for stat, icon in [('replies', 'comment'), ('retweets', 'retweet'), ('likes', 'heart')]:
            m = re.search(rf'class="icon-{icon}"[^>]*>.*?class="tweet-stat"[^>]*>([^<]*)', block, re.DOTALL)
            if m:
                tweet[stat] = m.group(1).strip()
        # Link
        m = re.search(r'class="tweet-link"[^>]*href="([^"]+)"', block)
        if m:
            tweet['link'] = m.group(1).strip()

        if tweet.get('text') or tweet.get('user'):
            tweets.append(tweet)
    return tweets

def cmd_search(args):
    """Search X/Twitter via SearXNG + Nitter."""
    print(f"🔍 Searching X/Twitter for \"{args.query}\"...\n")

    # Method 1: Try Nitter search
    html, instance = _nitter_fetch(f"/search?f=tweets&q={urllib.parse.quote(args.query)}")
    if html:
        tweets = _parse_nitter_tweets(html)
        if tweets:
            print(f"(via {instance})\n")
            for i, t in enumerate(tweets[:args.limit], 1):
                user = t.get('user', '?')
                text = t.get('text', '')
                date = t.get('date', '')
                likes = t.get('likes', '')
                rts = t.get('retweets', '')
                print(f"{i}. @{user}: {text}")
                if date:
                    print(f"   📅 {date}", end='')
                if likes:
                    print(f" · ❤️{likes}", end='')
                if rts:
                    print(f" · 🔁{rts}", end='')
                print(f"\n")
            return

    # Method 2: Fall back to SearXNG
    results = _searxng_search(args.query, args.limit)
    if results:
        print("(via SearXNG)\n")
        for i, r in enumerate(results, 1):
            print(f"{i}. {r['title']}")
            print(f"   {r['url']}")
            if r['content']:
                print(f"   {r['content'][:200]}")
            print()
        return

    print("No results found. Try using agent-browser to search x.com directly:")
    print('  agent-browser open "https://x.com/search?q=' + urllib.parse.quote(args.query) + '"')

def cmd_user(args):
    """Look up an X/Twitter user profile."""
    username = args.username.lstrip('@')
    print(f"👤 Looking up @{username}...\n")

    # Try Nitter
    html, instance = _nitter_fetch(f"/{username}")
    if html:
        # Parse profile info
        profile = {}
        m = re.search(r'class="profile-card-fullname"[^>]*>([^<]+)', html)
        if m:
            profile['name'] = m.group(1).strip()
        m = re.search(r'class="profile-bio"[^>]*>(.*?)</p', html, re.DOTALL)
        if m:
            profile['bio'] = re.sub(r'<[^>]+>', '', m.group(1)).strip()

        # Stats
        for stat in ['tweets', 'following', 'followers', 'likes']:
            m = re.search(rf'class="profile-stat-num"[^>]*>([^<]+)</[^>]+>\s*<[^>]+>{stat}', html, re.IGNORECASE | re.DOTALL)
            if m:
                profile[stat] = m.group(1).strip()
            else:
                m = re.search(rf'{stat}[^<]*class="profile-stat-num"[^>]*>([^<]+)', html, re.IGNORECASE | re.DOTALL)
                if m:
                    profile[stat] = m.group(1).strip()

        if profile:
            print(f"(via {instance})\n")
            print(f"👤 @{username}" + (f" ({profile.get('name', '')})" if profile.get('name') else ''))
            if profile.get('bio'):
                print(f"  📝 {profile['bio'][:300]}")
            stats = []
            if profile.get('followers'):
                stats.append(f"👥 {profile['followers']} followers")
            if profile.get('following'):
                stats.append(f"📡 {profile['following']} following")
            if profile.get('tweets'):
                stats.append(f"📊 {profile['tweets']} tweets")
            if stats:
                print(f"  {' · '.join(stats)}")
            print(f"  🔗 https://x.com/{username}")

            # Show recent tweets
            tweets = _parse_nitter_tweets(html)
            if tweets:
                print(f"\n📋 Recent tweets:")
                for i, t in enumerate(tweets[:5], 1):
                    print(f"  {i}. {t.get('text', '')[:200]}")
                    if t.get('date'):
                        print(f"     📅 {t['date']}")
            return

    # Fallback: SearXNG
    results = _searxng_search(f"from:{username}", 5)
    if results:
        print(f"(via SearXNG)\n")
        print(f"👤 @{username}")
        print(f"  🔗 https://x.com/{username}\n")
        print("📋 Recent activity:")
        for i, r in enumerate(results, 1):
            print(f"  {i}. {r['title']}")
            if r['content']:
                print(f"     {r['content'][:200]}")
        return

    print(f"Could not fetch @{username} profile. Try agent-browser:")
    print(f'  agent-browser open "https://x.com/{username}"')

def cmd_trending(args):
    """Show trending topics."""
    print("📈 Trending on X/Twitter...\n")

    # Try Nitter
    html = _curl_get(f"{NITTER_INSTANCES[0]}/search?f=tweets&q=*")

    # Fallback: SearXNG for trending topics
    results = _searxng_search("trending twitter today", 10)
    if results:
        print("(via SearXNG)\n")
        for i, r in enumerate(results, 1):
            print(f"{i}. {r['title']}")
            print(f"   {r['url']}")
            if r['content']:
                print(f"   {r['content'][:200]}")
            print()
        return

    print("Could not fetch trends. Try agent-browser:")
    print('  agent-browser open "https://x.com/explore/tabs/trending"')

def cmd_read(args):
    """Read a specific tweet/post."""
    url = args.url.strip()
    # Extract path from full URL
    m = re.search(r'(?:x\.com|twitter\.com)(/[^?#]+)', url)
    if m:
        path = m.group(1)
    elif url.startswith('/'):
        path = url
    else:
        # Might be just a tweet ID
        path = f"/i/status/{url}"

    print(f"📄 Reading tweet...\n")

    # Try Nitter
    html, instance = _nitter_fetch(path)
    if html:
        tweets = _parse_nitter_tweets(html)
        if tweets:
            t = tweets[0]
            print(f"(via {instance})\n")
            print(f"@{t.get('user', '?')}: {t.get('text', '')}")
            if t.get('date'):
                print(f"📅 {t['date']}")
            stats = []
            if t.get('likes'):
                stats.append(f"❤️{t['likes']}")
            if t.get('retweets'):
                stats.append(f"🔁{t['retweets']}")
            if t.get('replies'):
                stats.append(f"💬{t['replies']}")
            if stats:
                print(' · '.join(stats))

            # Show replies
            if len(tweets) > 1:
                print(f"\n💬 Replies:")
                for i, r in enumerate(tweets[1:6], 1):
                    print(f"  {i}. @{r.get('user','?')}: {r.get('text','')[:200]}")
            return

    print(f"Could not fetch tweet. Try agent-browser:")
    print(f'  agent-browser open "https://x.com{path}"')

def main():
    parser = argparse.ArgumentParser(description='Kali X/Twitter Tool — Read-only, no API keys needed')
    sub = parser.add_subparsers(dest='command')

    p = sub.add_parser('search', help='Search tweets')
    p.add_argument('query')
    p.add_argument('--limit', type=int, default=10)

    p = sub.add_parser('user', help='Look up a user profile')
    p.add_argument('username')

    sub.add_parser('trending', help='Show trending topics')

    p = sub.add_parser('read', help='Read a specific tweet')
    p.add_argument('url', help='Tweet URL or ID')

    args = parser.parse_args()
    if not args.command:
        parser.print_help()
        return

    cmds = {
        'search': cmd_search, 'user': cmd_user,
        'trending': cmd_trending, 'read': cmd_read,
    }
    cmds[args.command](args)

if __name__ == '__main__':
    main()
