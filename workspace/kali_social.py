#!/usr/bin/env python3
"""
Kali Social Media Tool — Read-only browser for multiple platforms.
No API keys, no subscriptions, no logins. Uses SearXNG + public endpoints.

Supported platforms (13):
  News & Social: reddit, twitter/x, truthsocial, facebook, tiktok, bluesky, mastodon, threads
  Business: linkedin, crunchbase, glassdoor
  People/OSINT: github, pinterest, telegram

Usage:
  python3 kali_social.py <platform> search "query" [--limit N]
  python3 kali_social.py <platform> user <username>
  python3 kali_social.py <platform> trending
  python3 kali_social.py <platform> read <url>
  python3 kali_social.py reddit hot [subreddit] [--limit N]
  python3 kali_social.py reddit new [subreddit] [--limit N]

NOTE: READ-ONLY. Kali does NOT post, comment, like, or interact. Ever.
"""

import argparse
import json
import sys
import urllib.request
import urllib.parse
import re
import subprocess
import os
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

SEARXNG_URL = _searxng_url("http://127.0.0.1:8888")
STATUS_FILE = '/tmp/kali_social_status.json'

def update_status(data):
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump(data, f)
    except Exception:
        pass

NITTER_INSTANCES = [
    'https://nitter.privacydev.net',
    'https://nitter.poast.org',
    'https://nitter.woodland.cafe',
]

PLATFORM_SITES = {
    'twitter':      'site:x.com OR site:twitter.com',
    'truthsocial':  'site:truthsocial.com',
    'facebook':     'site:facebook.com',
    'linkedin':     'site:linkedin.com',
    'tiktok':       'site:tiktok.com',
    'bluesky':      'site:bsky.app',
    'mastodon':     'site:mastodon.social OR site:infosec.exchange OR site:hachyderm.io',
    'threads':      'site:threads.net',
    'crunchbase':   'site:crunchbase.com',
    'glassdoor':    'site:glassdoor.com',
    'github':       'site:github.com',
    'pinterest':    'site:pinterest.com',
    'telegram':     'site:t.me',
}

PLATFORM_LABELS = {
    'reddit':       '🟠 Reddit',
    'twitter':      '🐦 X/Twitter',
    'truthsocial':  '🇺🇸 Truth Social',
    'facebook':     '📘 Facebook',
    'linkedin':     '💼 LinkedIn',
    'tiktok':       '🎵 TikTok',
    'bluesky':      '🦋 Bluesky',
    'mastodon':     '🐘 Mastodon',
    'threads':      '🧵 Threads',
    'crunchbase':   '📊 Crunchbase',
    'glassdoor':    '🏢 Glassdoor',
    'github':       '🐙 GitHub',
    'pinterest':    '📌 Pinterest',
    'telegram':     '✈️ Telegram',
}

PLATFORM_URLS = {
    'twitter':      'https://x.com',
    'truthsocial':  'https://truthsocial.com',
    'facebook':     'https://facebook.com',
    'linkedin':     'https://linkedin.com',
    'tiktok':       'https://tiktok.com',
    'bluesky':      'https://bsky.app',
    'mastodon':     'https://mastodon.social',
    'threads':      'https://threads.net',
    'crunchbase':   'https://crunchbase.com',
    'glassdoor':    'https://glassdoor.com',
    'github':       'https://github.com',
    'pinterest':    'https://pinterest.com',
    'telegram':     'https://t.me',
}

# Normalize platform aliases
PLATFORM_ALIASES = {
    'x': 'twitter', 'tweet': 'twitter', 'tweets': 'twitter',
    'truth': 'truthsocial', 'ts': 'truthsocial',
    'fb': 'facebook', 'meta': 'facebook',
    'li': 'linkedin',
    'tt': 'tiktok', 'tok': 'tiktok',
    'bsky': 'bluesky', 'bs': 'bluesky',
    'masto': 'mastodon', 'fediverse': 'mastodon',
    'cb': 'crunchbase',
    'gd': 'glassdoor',
    'gh': 'github', 'git': 'github',
    'pin': 'pinterest', 'pins': 'pinterest',
    'tg': 'telegram',
}

def normalize_platform(name):
    name = name.lower().strip()
    return PLATFORM_ALIASES.get(name, name)

# ─── Shared helpers ───

def curl_get(url, timeout=15):
    try:
        result = subprocess.run(
            ['curl', '-sL', '--max-time', str(timeout),
             '-H', 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36'],
            capture_output=True, text=True, timeout=timeout + 5
        )
        return result.stdout
    except Exception:
        return None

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

def print_results(results, label):
    if not results:
        print("No results found.")
        return
    print(f"{label}\n")
    for i, r in enumerate(results, 1):
        print(f"{i}. {r['title']}")
        print(f"   {r['url']}")
        if r['content']:
            print(f"   {r['content'][:250]}")
        print()

# ─── Reddit (public JSON API — no auth needed) ───

def reddit_api(path, params=None):
    url = f"https://www.reddit.com{path}.json"
    if params:
        url += '?' + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={'User-Agent': 'Kali:v1.0 (by /u/Kali-Novel7139)'})
    with urllib.request.urlopen(req, timeout=15) as resp:
        return json.loads(resp.read().decode())

def reddit_fmt(d):
    return (f"**{d['title']}**\n"
            f"  r/{d['subreddit']} · ⬆{d['score']} · 💬{d['num_comments']} · u/{d.get('author','?')}\n"
            f"  https://reddit.com{d['permalink']}")

def reddit_hot(args):
    sub = args.subreddit or 'all'
    data = reddit_api(f"/r/{sub}/hot", {'limit': args.limit})
    print(f"🔥 Hot on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {reddit_fmt(p['data'])}\n")

def reddit_new(args):
    sub = args.subreddit or 'all'
    data = reddit_api(f"/r/{sub}/new", {'limit': args.limit})
    print(f"🆕 New on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {reddit_fmt(p['data'])}\n")

def reddit_search(args):
    params = {'q': args.query, 'limit': args.limit, 'sort': 'relevance', 't': 'week'}
    sub = getattr(args, 'subreddit', None) or 'all'
    if sub != 'all':
        params['restrict_sr'] = 'on'
        path = f"/r/{sub}/search"
    else:
        path = "/search"
    data = reddit_api(path, params)
    print(f"🔍 \"{args.query}\" on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {reddit_fmt(p['data'])}\n")

def reddit_read(args):
    url = args.url.strip().rstrip('/')
    if 'reddit.com' in url:
        url = re.sub(r'https?://(www\.)?reddit\.com', '', url)
    if not url.startswith('/'):
        url = '/' + url
    try:
        data = reddit_api(url)
    except Exception as e:
        print(f"❌ Failed to read post: {e}")
        return
    if not isinstance(data, list) or len(data) < 2:
        print("❌ Unexpected response format.")
        return
    post = data[0]['data']['children'][0]['data']
    comments = data[1]['data']['children']
    print(f"📄 **{post['title']}**")
    print(f"  r/{post['subreddit']} · ⬆{post['score']} · 💬{post['num_comments']} · u/{post.get('author','?')}")
    print(f"  https://reddit.com{post['permalink']}\n")
    selftext = post.get('selftext', '')
    if selftext:
        if len(selftext) > 2000:
            selftext = selftext[:2000] + '... [truncated]'
        print(f"--- Post Body ---\n{selftext}\n")
    if post.get('url') and not post.get('is_self'):
        print(f"🔗 Link: {post['url']}\n")
    print("--- Top Comments ---")
    count = 0
    for c in comments:
        if c['kind'] != 't1':
            continue
        cd = c['data']
        body = cd.get('body', '')
        if len(body) > 500:
            body = body[:500] + '...'
        print(f"\n💬 u/{cd.get('author','?')} · ⬆{cd.get('score',0)}")
        print(f"  {body}")
        count += 1
        if count >= 10:
            break

def reddit_user(args):
    username = args.username.lstrip('u/').lstrip('/u/')
    try:
        about = reddit_api(f"/user/{username}/about")
        ud = about['data']
        print(f"👤 u/{ud['name']}")
        print(f"  🏆 Karma: {ud.get('link_karma',0)} link · {ud.get('comment_karma',0)} comment")
        if ud.get('subreddit', {}).get('public_description'):
            print(f"  📝 {ud['subreddit']['public_description'][:200]}")
        print()
        posts = reddit_api(f"/user/{username}/submitted", {'limit': 5, 'sort': 'new'})
        if posts['data']['children']:
            print("📋 Recent posts:")
            for i, p in enumerate(posts['data']['children'], 1):
                d = p['data']
                print(f"  {i}. {d['title'][:100]}")
                print(f"     r/{d['subreddit']} · ⬆{d['score']} · 💬{d['num_comments']}")
    except urllib.error.HTTPError as e:
        if e.code == 404:
            print(f"❌ User u/{username} not found.")
        else:
            print(f"❌ Error: {e}")
    except Exception as e:
        print(f"❌ Error: {e}")

def reddit_trending(args):
    data = reddit_api("/r/all/hot", {'limit': args.limit})
    print(f"📈 Trending on Reddit:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {reddit_fmt(p['data'])}\n")

# ─── X/Twitter (Nitter + SearXNG) ───

def nitter_fetch(path):
    for instance in NITTER_INSTANCES:
        try:
            html = curl_get(f"{instance}{path}")
            if html and len(html) > 500:
                return html, instance
        except Exception:
            continue
    return None, None

def parse_nitter_tweets(html):
    tweets = []
    blocks = re.split(r'class="timeline-item', html)
    for block in blocks[1:]:
        tweet = {}
        m = re.search(r'class="username"[^>]*>@?([^<]+)', block)
        if m: tweet['user'] = m.group(1).strip()
        m = re.search(r'class="tweet-content[^"]*"[^>]*>(.*?)</div', block, re.DOTALL)
        if m: tweet['text'] = re.sub(r'<[^>]+>', '', m.group(1)).strip()[:500]
        m = re.search(r'class="tweet-date"[^>]*>.*?title="([^"]+)"', block, re.DOTALL)
        if m: tweet['date'] = m.group(1).strip()
        if tweet.get('text') or tweet.get('user'):
            tweets.append(tweet)
    return tweets

def twitter_search(args):
    label = PLATFORM_LABELS['twitter']
    print(f"🔍 Searching {label} for \"{args.query}\"...\n")
    # Try Nitter first
    html, inst = nitter_fetch(f"/search?f=tweets&q={urllib.parse.quote(args.query)}")
    if html:
        tweets = parse_nitter_tweets(html)
        if tweets:
            print(f"(via {inst})\n")
            for i, t in enumerate(tweets[:args.limit], 1):
                print(f"{i}. @{t.get('user','?')}: {t.get('text','')}")
                if t.get('date'): print(f"   📅 {t['date']}")
                print()
            return
    # Fallback: SearXNG
    results = platform_search('twitter', args.query, args.limit)
    print_results(results, f"{label} results (via SearXNG):")

def twitter_user(args):
    username = args.username.lstrip('@')
    label = PLATFORM_LABELS['twitter']
    print(f"👤 Looking up @{username} on {label}...\n")
    html, inst = nitter_fetch(f"/{username}")
    if html:
        tweets = parse_nitter_tweets(html)
        bio = ''
        m = re.search(r'class="profile-bio"[^>]*>(.*?)</p', html, re.DOTALL)
        if m: bio = re.sub(r'<[^>]+>', '', m.group(1)).strip()
        if bio or tweets:
            print(f"(via {inst})\n")
            print(f"👤 @{username}")
            if bio: print(f"  📝 {bio[:300]}")
            print(f"  🔗 https://x.com/{username}")
            if tweets:
                print(f"\n📋 Recent tweets:")
                for i, t in enumerate(tweets[:5], 1):
                    print(f"  {i}. {t.get('text','')[:200]}")
            return
    results = platform_search('twitter', f'from:{username}', 5)
    if results:
        print(f"👤 @{username} (via SearXNG)\n  🔗 https://x.com/{username}\n")
        print_results(results, "Recent activity:")
    else:
        print(f"Could not fetch @{username}. Try: agent-browser open \"https://x.com/{username}\"")

def twitter_trending(args):
    results = platform_search('twitter', 'trending today', args.limit)
    print_results(results, f"{PLATFORM_LABELS['twitter']} — Trending:")

def twitter_read(args):
    url = args.url.strip()
    m = re.search(r'(?:x\.com|twitter\.com)(/[^?#]+)', url)
    path = m.group(1) if m else (url if url.startswith('/') else f"/i/status/{url}")
    print(f"📄 Reading tweet...\n")
    html, inst = nitter_fetch(path)
    if html:
        tweets = parse_nitter_tweets(html)
        if tweets:
            t = tweets[0]
            print(f"(via {inst})\n")
            print(f"@{t.get('user','?')}: {t.get('text','')}")
            if t.get('date'): print(f"📅 {t['date']}")
            if len(tweets) > 1:
                print(f"\n💬 Replies:")
                for i, r in enumerate(tweets[1:6], 1):
                    print(f"  {i}. @{r.get('user','?')}: {r.get('text','')[:200]}")
            return
    print(f"Could not fetch tweet. Try: agent-browser open \"{url}\"")

# ─── Generic platform handlers (Truth Social, Facebook, LinkedIn, TikTok) ───
# These all use SearXNG since they don't have public APIs or Nitter-like mirrors.
# For deeper interaction, Kali uses agent-browser.

def generic_search(platform, args):
    label = PLATFORM_LABELS[platform]
    print(f"🔍 Searching {label} for \"{args.query}\"...\n")
    results = platform_search(platform, args.query, args.limit)
    if results:
        print_results(results, f"{label} results:")
    else:
        base = PLATFORM_URLS.get(platform, '')
        print(f"No results. Try: agent-browser open \"{base}/search?q={urllib.parse.quote(args.query)}\"")

def generic_user(platform, args):
    username = args.username.lstrip('@')
    label = PLATFORM_LABELS[platform]
    base = PLATFORM_URLS.get(platform, '')
    print(f"👤 Looking up {username} on {label}...\n")

    # Platform-specific profile URL patterns
    if platform == 'truthsocial':
        profile_url = f"https://truthsocial.com/@{username}"
    elif platform == 'facebook':
        profile_url = f"https://facebook.com/{username}"
    elif platform == 'linkedin':
        profile_url = f"https://linkedin.com/in/{username}"
    elif platform == 'tiktok':
        profile_url = f"https://tiktok.com/@{username}"
    elif platform == 'bluesky':
        profile_url = f"https://bsky.app/profile/{username}"
    elif platform == 'mastodon':
        profile_url = f"https://mastodon.social/@{username}"
    elif platform == 'threads':
        profile_url = f"https://threads.net/@{username}"
    elif platform == 'crunchbase':
        profile_url = f"https://crunchbase.com/person/{username}"
    elif platform == 'glassdoor':
        profile_url = f"https://glassdoor.com/Overview/Working-at-{username}"
    elif platform == 'github':
        profile_url = f"https://github.com/{username}"
    elif platform == 'pinterest':
        profile_url = f"https://pinterest.com/{username}"
    elif platform == 'telegram':
        profile_url = f"https://t.me/{username}"
    else:
        profile_url = f"{base}/{username}"

    results = platform_search(platform, username, 5)
    if results:
        print(f"👤 {username} on {label}")
        print(f"  🔗 {profile_url}\n")
        print_results(results, "Public activity:")
    else:
        print(f"No public data found. Try: agent-browser open \"{profile_url}\"")

def generic_trending(platform, args):
    label = PLATFORM_LABELS[platform]
    platform_name = label.split(' ', 1)[-1] if ' ' in label else label
    results = platform_search(platform, f'trending {platform_name} today', args.limit)
    if results:
        print_results(results, f"📈 {label} — Trending:")
    else:
        print(f"No trending data found via search. Try: agent-browser open \"{PLATFORM_URLS.get(platform, '')}/explore\"")

def generic_read(platform, args):
    label = PLATFORM_LABELS[platform]
    url = args.url.strip()
    print(f"📄 Reading {label} post...\n")
    # Try to fetch via curl and extract text
    html = curl_get(url)
    if html and len(html) > 500:
        # Extract og:title and og:description from meta tags
        title = ''
        desc = ''
        m = re.search(r'<meta[^>]*property="og:title"[^>]*content="([^"]*)"', html)
        if m: title = m.group(1)
        m = re.search(r'<meta[^>]*property="og:description"[^>]*content="([^"]*)"', html)
        if m: desc = m.group(1)
        if title or desc:
            if title: print(f"📌 {title}")
            if desc: print(f"  {desc[:500]}")
            print(f"\n🔗 {url}")
            return
    # Fallback: SearXNG for the URL
    results = searxng_search(url, 3)
    if results:
        print_results(results, f"{label} post:")
    else:
        print(f"Could not fetch content. Try: agent-browser open \"{url}\"")

# ─── @Social All-Platforms Search Mode ───
# Called when script is invoked as: kali_social.py "query"
# Searches all platforms in parallel-ish fashion, writes status for widget

SOCIAL_AGENTS = [
    {'id': 'twitter',      'name': 'X / Twitter',    'emoji': '🐦', 'protocol': 'Nitter + SearXNG'},
    {'id': 'reddit',       'name': 'Reddit',          'emoji': '🟠', 'protocol': 'Reddit JSON API'},
    {'id': 'facebook',     'name': 'Facebook',        'emoji': '📘', 'protocol': 'SearXNG'},
    {'id': 'instagram',    'name': 'Instagram',       'emoji': '📸', 'protocol': 'SearXNG'},
    {'id': 'threads',      'name': 'Threads',         'emoji': '🧵', 'protocol': 'SearXNG'},
    {'id': 'tiktok',       'name': 'TikTok',          'emoji': '🎵', 'protocol': 'SearXNG'},
    {'id': 'truthsocial',  'name': 'Truth Social',    'emoji': '🇺🇸', 'protocol': 'SearXNG'},
    {'id': 'linkedin',     'name': 'LinkedIn',        'emoji': '💼', 'protocol': 'SearXNG'},
    {'id': 'youtube',      'name': 'YouTube',         'emoji': '▶️', 'protocol': 'SearXNG'},
    {'id': 'pinterest',    'name': 'Pinterest',       'emoji': '📌', 'protocol': 'SearXNG'},
    {'id': 'telegram',     'name': 'Telegram',        'emoji': '✈️', 'protocol': 'SearXNG'},
    {'id': 'mastodon',     'name': 'Mastodon',        'emoji': '🐘', 'protocol': 'SearXNG'},
    {'id': 'bluesky',      'name': 'Bluesky',         'emoji': '🦋', 'protocol': 'SearXNG'},
    {'id': 'discord',      'name': 'Discord',         'emoji': '🎮', 'protocol': 'SearXNG'},
    {'id': 'upscrolled',   'name': 'Upscrolled',      'emoji': '📜', 'protocol': 'SearXNG'},
]

SOCIAL_SITE_FILTERS = {
    'twitter':     'site:x.com OR site:twitter.com',
    'reddit':      'site:reddit.com',
    'facebook':    'site:facebook.com',
    'instagram':   'site:instagram.com',
    'threads':     'site:threads.net',
    'tiktok':      'site:tiktok.com',
    'truthsocial': 'site:truthsocial.com',
    'linkedin':    'site:linkedin.com',
    'youtube':     'site:youtube.com',
    'pinterest':   'site:pinterest.com',
    'telegram':    'site:t.me',
    'mastodon':    'site:mastodon.social OR site:infosec.exchange OR site:hachyderm.io',
    'bluesky':     'site:bsky.app',
    'discord':     'site:discord.com OR site:discord.gg',
    'upscrolled':  'site:upscrolled.com',
}

def run_all_platforms(query):
    """Run @Social search across all 15 platforms with widget status updates."""
    run_start = time.time()
    agents = [{**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': ''} for a in SOCIAL_AGENTS]
    total = len(agents)
    all_results = {}

    def aidx(aid):
        return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def start_agent(aid):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'
            agents[i]['_start'] = time.time()
        update_status({
            'running': True, 'target': query, 'type': 'auto',
            'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status'] == 'done'),
            'current_agent': f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else '',
            'agents': [{k: v for k, v in a.items() if k != '_start'} for a in agents],
            'pid': os.getpid(), 'timestamp': datetime.now().isoformat()
        })

    def finish_agent(aid, status, results=0, detail=''):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = status
            agents[i]['results'] = results
            agents[i]['detail'] = detail
            agents[i]['duration'] = round(time.time() - agents[i].get('_start', time.time()), 1)
        update_status({
            'running': True, 'target': query, 'type': 'auto',
            'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status'] == 'done'),
            'current_agent': '',
            'agents': [{k: v for k, v in a.items() if k != '_start'} for a in agents],
            'pid': os.getpid(), 'timestamp': datetime.now().isoformat()
        })

    def search_platform(platform_id):
        site_filter = SOCIAL_SITE_FILTERS.get(platform_id, '')
        full_query = f'{site_filter} {query}' if site_filter else query
        return searxng_search(full_query, 8)

    print(f"[*] @Social search: {query}", flush=True)
    print(f"[*] Searching {total} platforms...\n", flush=True)

    # Special handling for Reddit (use API) and Twitter (use Nitter)
    for agent in SOCIAL_AGENTS:
        aid = agent['id']
        start_agent(aid)

        try:
            if aid == 'reddit':
                # Use Reddit JSON API for better results
                try:
                    params = {'q': query, 'limit': 8, 'sort': 'relevance', 't': 'month'}
                    data = reddit_api('/search', params)
                    results = []
                    for p in data.get('data', {}).get('children', []):
                        d = p['data']
                        results.append({
                            'title': d.get('title', ''),
                            'url': f"https://reddit.com{d.get('permalink', '')}",
                            'content': f"r/{d.get('subreddit','')} · ⬆{d.get('score',0)} · 💬{d.get('num_comments',0)} · u/{d.get('author','?')}"
                        })
                    all_results[aid] = results
                    finish_agent(aid, 'done', len(results), f'{len(results)} posts')
                except Exception:
                    # Fallback to SearXNG
                    results = search_platform(aid)
                    all_results[aid] = results
                    finish_agent(aid, 'done', len(results), f'{len(results)} results')

            elif aid == 'twitter':
                # Try Nitter first, fallback to SearXNG
                results = []
                html, inst = nitter_fetch(f"/search?f=tweets&q={urllib.parse.quote(query)}")
                if html:
                    tweets = parse_nitter_tweets(html)
                    for t in tweets[:8]:
                        results.append({
                            'title': f"@{t.get('user', '?')}",
                            'url': f"https://x.com/{t.get('user', '')}",
                            'content': t.get('text', '')[:300]
                        })
                if not results:
                    results = search_platform(aid)
                all_results[aid] = results
                finish_agent(aid, 'done', len(results), f'{len(results)} tweets')

            else:
                # All other platforms use SearXNG
                results = search_platform(aid)
                all_results[aid] = results
                finish_agent(aid, 'done', len(results), f'{len(results)} results')

        except Exception as e:
            finish_agent(aid, 'failed', 0, str(e)[:80])
            all_results[aid] = []

    # Final status
    total_dur = round(time.time() - run_start, 1)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    total_results = sum(a['results'] for a in agents)
    skipped = sum(1 for a in agents if a['status'] in ('skipped', 'failed'))

    update_status({
        'running': False, 'completed': True, 'target': query, 'type': 'auto',
        'total_agents': total, 'completed_agents': done_count,
        'skipped_agents': skipped, 'total_results': total_results,
        'duration': total_dur,
        'agents': [{k: v for k, v in a.items() if k != '_start'} for a in agents],
        'pid': os.getpid(), 'timestamp': datetime.now().isoformat()
    })

    # Print output for model consumption
    print(f"\n{'='*60}")
    print(f"💬 SOCIAL SEARCH — {query}")
    print(f"{'='*60}")

    for agent in SOCIAL_AGENTS:
        aid = agent['id']
        results = all_results.get(aid, [])
        if not results:
            continue
        print(f"\n## {agent['emoji']} {agent['name']} ({len(results)} results)\n")
        for i, r in enumerate(results, 1):
            print(f"{i}. **{r.get('title', 'Untitled')}**")
            print(f"   {r.get('url', '')}")
            content = r.get('content', '')
            if content:
                print(f"   {content[:300]}")
            print()

    print(f"\n{'='*60}")
    print(f"Searched {done_count}/{total} platforms · {total_results} total results · {total_dur}s")
    if skipped:
        failed_names = [a['name'] for a in agents if a['status'] == 'failed']
        if failed_names:
            print(f"Failed: {', '.join(failed_names)}")
    print(f"{'='*60}")


# ─── Main CLI ───

def main():
    # Detect @Social all-platforms mode: if first arg isn't a known platform,
    # treat entire args as a search query across all platforms
    if len(sys.argv) >= 2:
        first_arg = sys.argv[1].lower().strip()
        normalized = PLATFORM_ALIASES.get(first_arg, first_arg)
        if normalized not in PLATFORM_LABELS and first_arg not in ('--help', '-h'):
            # Not a platform — this is @Social mode, join all args as query
            query = ' '.join(sys.argv[1:])
            run_all_platforms(query)
            return

    parser = argparse.ArgumentParser(
        description='Kali Social Media Tool — Read-only multi-platform browser',
        usage='%(prog)s <platform> <command> [options]\n       %(prog)s "search query"  (searches all 15 platforms)'
    )
    parser.add_argument('platform', help='Platform: reddit, twitter/x, truthsocial/truth, facebook/fb, linkedin/li, tiktok/tt, bluesky/bsky, mastodon/masto, threads, crunchbase/cb, glassdoor/gd, github/gh, pinterest/pin, telegram/tg')
    parser.add_argument('command', help='Command: search, user, trending, read, hot (reddit), new (reddit)')
    parser.add_argument('positional', nargs='?', default=None, help='Query, username, URL, or subreddit')
    parser.add_argument('--limit', type=int, default=10)
    parser.add_argument('--subreddit', default=None)

    args = parser.parse_args()
    platform = normalize_platform(args.platform)
    cmd = args.command.lower()

    if platform not in PLATFORM_LABELS:
        print(f"❌ Unknown platform: {args.platform}")
        print(f"Supported: {', '.join(PLATFORM_LABELS.keys())}")
        sys.exit(1)

    # Map positional arg to expected attribute names
    if cmd in ('search',):
        args.query = args.positional or ''
        if not args.query:
            print("❌ Search requires a query. Usage: kali_social.py <platform> search \"query\"")
            sys.exit(1)
    elif cmd in ('user',):
        args.username = args.positional or ''
        if not args.username:
            print("❌ User lookup requires a username.")
            sys.exit(1)
    elif cmd in ('read',):
        args.url = args.positional or ''
        if not args.url:
            print("❌ Read requires a URL or post ID.")
            sys.exit(1)
    elif cmd in ('hot', 'new'):
        args.subreddit = args.positional or args.subreddit

    # ─── Reddit ───
    if platform == 'reddit':
        if cmd == 'hot':
            reddit_hot(args)
        elif cmd == 'new':
            reddit_new(args)
        elif cmd == 'search':
            reddit_search(args)
        elif cmd == 'read':
            reddit_read(args)
        elif cmd == 'user':
            reddit_user(args)
        elif cmd == 'trending':
            reddit_trending(args)
        else:
            print(f"❌ Unknown Reddit command: {cmd}")
            print("Available: hot, new, search, read, user, trending")

    # ─── X/Twitter ───
    elif platform == 'twitter':
        if cmd == 'search':
            twitter_search(args)
        elif cmd == 'user':
            twitter_user(args)
        elif cmd == 'trending':
            twitter_trending(args)
        elif cmd == 'read':
            twitter_read(args)
        else:
            print(f"❌ Unknown Twitter command: {cmd}")
            print("Available: search, user, trending, read")

    # ─── All other platforms (SearXNG-based) ───
    else:
        if cmd == 'search':
            generic_search(platform, args)
        elif cmd == 'user':
            generic_user(platform, args)
        elif cmd == 'trending':
            generic_trending(platform, args)
        elif cmd == 'read':
            generic_read(platform, args)
        else:
            print(f"❌ Unknown command: {cmd}")
            print("Available: search, user, trending, read")

if __name__ == '__main__':
    main()
