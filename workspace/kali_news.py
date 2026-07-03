#!/usr/bin/env python3
"""
kali_news.py — News Intelligence Agent
Agents: Breaking News, Deep Analysis, Background Context, Social Pulse, Regional Coverage
v2: URL dedup, date sorting, better queries, more results

⚔️ VOW ENFORCEMENT (May 8, 2026):
This script ONLY returns results from actual SearXNG queries.
It does NOT fabricate, invent, or fill in gaps.
If a query returns 0 results, the section shows "No results found".
Kali MUST present these results AS-IS with source URLs.
Kali MUST NOT add details not present in the tool output.
See: VOW_ENFORCEMENT.md
"""
import argparse
import json
import os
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
STATUS_FILE = "/tmp/kali_news_status.json"

NEWS_AGENTS = [
    {'id': 'breaking',   'name': 'Breaking News',     'emoji': '🔴', 'protocol': 'SearXNG News',    'desc': 'Latest headlines'},
    {'id': 'analysis',   'name': 'Deep Analysis',     'emoji': '🧠', 'protocol': 'SearXNG News',    'desc': 'Expert opinion pieces'},
    {'id': 'background', 'name': 'Background Context', 'emoji': '📚', 'protocol': 'SearXNG General', 'desc': 'History and explainers'},
    {'id': 'social',     'name': 'Social Pulse',      'emoji': '💬', 'protocol': 'Reddit/SearXNG',  'desc': 'Public reaction'},
    {'id': 'regional',   'name': 'Regional Coverage',  'emoji': '🌍', 'protocol': 'SearXNG News',    'desc': 'International perspective'},
]

# Global URL dedup set — prevents same article appearing in multiple sections
_seen_urls = set()

def update_status(data):
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump(data, f)
    except Exception:
        pass

def searxng(query, category="news", max_results=12):
    try:
        url = f"{SEARXNG}?q={urllib.parse.quote(query)}&format=json&categories={category}"
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=15) as r:
            data = json.loads(r.read())
        results = data.get("results", [])
        # Dedup: skip URLs we've already seen in other agents
        unique = []
        for item in results:
            u = item.get("url", "")
            # Normalize URL for dedup (strip trailing slash, query params)
            norm = u.split("?")[0].rstrip("/").lower()
            if norm and norm not in _seen_urls:
                _seen_urls.add(norm)
                unique.append(item)
            if len(unique) >= max_results:
                break
        # Sort by date (newest first) if publishedDate available
        def sort_key(r):
            pd = r.get("publishedDate", "")
            try:
                return datetime.fromisoformat(pd.replace("Z", "+00:00"))
            except:
                return datetime.min
        unique.sort(key=sort_key, reverse=True)
        return unique
    except Exception:
        return []

def fmt(results):
    if not results: return "No results found"
    lines = []
    for r in results:
        title = r.get("title", "")
        url = r.get("url", "")
        content = r.get("content", "")[:300]
        pub = r.get("publishedDate", "")
        date_str = pub[:10] if pub else ""
        lines.append(f"**{title}** ({date_str})\n{content}\n[Read more]({url})")
    return "\n\n".join(lines)

def main():
    parser = argparse.ArgumentParser(description="News Intelligence Agent")
    parser.add_argument("topic", nargs="?")
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args()

    if not args.topic:
        print("Usage: kali_news.py 'AI regulation Europe'")
        sys.exit(1)

    topic = args.topic.strip()
    run_start = time.time()
    out = {"topic": topic, "timestamp": datetime.now().isoformat(), "sections": {}}

    agents = [{**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': '', '_start': 0} for a in NEWS_AGENTS]
    total = len(agents)

    def aidx(aid): return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def start(aid):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'; agents[i]['_start'] = time.time()
        update_status({'running': True, 'topic': topic, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else '',
            'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    def mark(aid, status, results=0, detail=''):
        i = aidx(aid)
        if i is not None:
            agents[i]['status'] = status; agents[i]['results'] = results
            agents[i]['detail'] = detail; agents[i]['duration'] = round(time.time() - agents[i].get('_start', time.time()), 1)
        update_status({'running': True, 'topic': topic, 'total_agents': total,
            'completed_agents': sum(1 for a in agents if a['status']=='done'),
            'current_agent': '', 'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    print(f"[*] News briefing: {topic}", flush=True)

    start('breaking')
    results = searxng(f"{topic}", "news", 10)
    out["sections"]["latest"] = fmt(results)
    mark('breaking', 'done', len(results), f'{len(results)} articles')

    start('analysis')
    results = searxng(f"{topic} analysis opinion editorial commentary", "news", 8)
    out["sections"]["analysis"] = fmt(results)
    mark('analysis', 'done', len(results), f'{len(results)} pieces')

    start('background')
    results = searxng(f"{topic} explained history timeline context", "general", 6)
    out["sections"]["background"] = fmt(results)
    mark('background', 'done', len(results), f'{len(results)} sources')

    start('social')
    # Search Reddit + forums for public reaction
    reddit = searxng(f"site:reddit.com {topic}", "general", 5)
    forums = searxng(f"{topic} discussion forum reaction", "general", 3)
    social_results = reddit + forums
    out["sections"]["social"] = fmt(social_results)
    mark('social', 'done', len(social_results), f'{len(social_results)} threads')

    start('regional')
    results = searxng(f"{topic} international world response", "news", 8)
    out["sections"]["regional"] = fmt(results)
    mark('regional', 'done', len(results), f'{len(results)} articles')

    total_dur = round(time.time() - run_start, 1)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    total_results = sum(a['results'] for a in agents)

    update_status({'running': False, 'completed': True, 'topic': topic,
        'total_agents': total, 'completed_agents': done_count,
        'total_results': total_results, 'duration': total_dur,
        'agents': agents, 'pid': os.getpid(), 'timestamp': datetime.now().isoformat()})

    if args.json:
        print(json.dumps(out, indent=2))
    else:
        print(f"\n{'='*60}\n📰 NEWS BRIEFING — {topic}\n{'='*60}")
        for section, content in out["sections"].items():
            print(f"\n## {section.upper()}\n{content[:2500]}")
        print(f"\n{'='*60}\nCompleted in {total_dur}s")

if __name__ == "__main__":
    main()
