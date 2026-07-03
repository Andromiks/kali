#!/usr/bin/env python3
"""
Kali Rich Search — Web search with images/thumbnails for dashboard display.

Returns markdown-formatted results with inline images that render in Chat2.
Uses SearXNG JSON API on the Host PC.

Usage:
    python3 kali_rich_search.py "search query"
    python3 kali_rich_search.py --images "cute cats"
    python3 kali_rich_search.py --news "latest AI news"
    python3 kali_rich_search.py --youtube "python tutorial"
    python3 kali_rich_search.py --limit 5 "search query"
    python3 kali_rich_search.py --videos "funny clips"
"""

import sys
import json
import argparse
import urllib.request
import urllib.parse
import urllib.error
import re
# ── Wave 7 migration: read SearXNG host from settings.json ─────────────
import sys as _sys
from pathlib import Path as _Path
_sys.path.insert(0, str(_Path(__file__).resolve().parent / "_kali_independence" / "core"))
try:
    from kali_settings import searxng_url as _searxng_url
except ImportError:
    def _searxng_url(default="http://127.0.0.1:8888"):
        return default

SEARXNG_URL = _searxng_url("http://127.0.0.1:8888") + "/search"
DEFAULT_LIMIT = 8


FALLBACK_ENGINES = "bing,yahoo,mojeek"

def _searxng_request(query, categories="general", time_range=None, limit=DEFAULT_LIMIT, engines=None):
    """Low-level SearXNG request."""
    params = {
        "q": query,
        "format": "json",
        "categories": categories,
    }
    if time_range:
        params["time_range"] = time_range
    if engines:
        params["engines"] = engines

    url = SEARXNG_URL + "?" + urllib.parse.urlencode(params)
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "Kali-RichSearch/1.0"})
        with urllib.request.urlopen(req, timeout=15) as resp:
            data = json.loads(resp.read().decode())
            return data.get("results", [])[:limit]
    except Exception as e:
        print(f"Search error: {e}", file=sys.stderr)
        return []

def search_searxng(query, categories="general", time_range=None, limit=DEFAULT_LIMIT):
    """Query SearXNG with automatic fallback to resilient engines."""
    results = _searxng_request(query, categories, time_range, limit)
    if not results:
        results = _searxng_request(query, categories, time_range, limit, engines=FALLBACK_ENGINES)
    return results


def extract_youtube_id(url):
    """Extract YouTube video ID from various URL formats."""
    patterns = [
        r'(?:youtube\.com/watch\?v=|youtu\.be/|youtube\.com/embed/)([a-zA-Z0-9_-]{11})',
        r'youtube\.com/shorts/([a-zA-Z0-9_-]{11})',
    ]
    for p in patterns:
        m = re.search(p, url or "")
        if m:
            return m.group(1)
    return None


def fetch_og_image(url):
    """Try to fetch Open Graph image from a page (fast, 3s timeout)."""
    try:
        req = urllib.request.Request(url, headers={
            "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36",
            "Accept": "text/html",
        })
        with urllib.request.urlopen(req, timeout=3) as resp:
            # Only read first 20KB to find og:image quickly
            chunk = resp.read(20480).decode("utf-8", errors="ignore")
            m = re.search(r'<meta[^>]*property=["\']og:image["\'][^>]*content=["\']([^"\']+)["\']', chunk, re.I)
            if not m:
                m = re.search(r'<meta[^>]*content=["\']([^"\']+)["\'][^>]*property=["\']og:image["\']', chunk, re.I)
            if m:
                img = m.group(1)
                if img.startswith("//"):
                    img = "https:" + img
                return img
    except Exception:
        pass
    return None


# Cache for OG images to avoid re-fetching
_og_cache = {}


def get_thumbnail(result, category):
    """Get the best thumbnail URL from a search result."""
    # Direct thumbnail or img_src from SearXNG
    thumb = result.get("thumbnail") or result.get("img_src") or result.get("thumbnail_src")
    if thumb:
        if thumb.startswith("//"):
            thumb = "https:" + thumb
        return thumb

    url = result.get("url", "")

    # YouTube — generate thumbnail from video ID
    yt_id = extract_youtube_id(url)
    if yt_id:
        return f"https://img.youtube.com/vi/{yt_id}/hqdefault.jpg"

    # For image search, img_src is the main image
    if category == "images":
        return result.get("img_src")

    # Fallback: try Open Graph image from the page (news/general only)
    if category in ("news", "general") and url:
        if url not in _og_cache:
            _og_cache[url] = fetch_og_image(url)
        return _og_cache[url]

    return None


def format_general(results, query):
    """Format general web results with thumbnails."""
    lines = [f"### 🔍 Search results for: {query}\n"]
    for i, r in enumerate(results, 1):
        title = r.get("title", "No title")
        url = r.get("url", "")
        snippet = r.get("content", "")[:200]
        thumb = get_thumbnail(r, "general")

        lines.append(f"**{i}. [{title}]({url})**")
        if thumb:
            lines.append(f"![{title}]({thumb})")
        if snippet:
            lines.append(f"{snippet}")
        lines.append("")
    return "\n".join(lines)


def format_images(results, query):
    """Format image search results as a visual grid."""
    lines = [f"### 🖼️ Image results for: {query}\n"]
    for i, r in enumerate(results, 1):
        title = r.get("title", "Image")
        img_url = r.get("img_src") or r.get("url", "")
        source_url = r.get("url", "")
        thumb = r.get("thumbnail") or img_url

        if thumb:
            if thumb.startswith("//"):
                thumb = "https:" + thumb
            lines.append(f"![{title}]({thumb})")
            lines.append(f"*{title}* — [source]({source_url})")
            lines.append("")
    return "\n".join(lines)


def format_news(results, query):
    """Format news results with article thumbnails."""
    lines = [f"### 📰 News results for: {query}\n"]
    for i, r in enumerate(results, 1):
        title = r.get("title", "No title")
        url = r.get("url", "")
        snippet = r.get("content", "")[:200]
        thumb = get_thumbnail(r, "news")
        source = r.get("engine", "")
        date = r.get("publishedDate", "")

        lines.append(f"**{i}. [{title}]({url})**")
        if thumb:
            lines.append(f"![{title}]({thumb})")
        meta = []
        if source:
            meta.append(source)
        if date:
            meta.append(date[:10])
        if meta:
            lines.append(f"*{' · '.join(meta)}*")
        if snippet:
            lines.append(f"{snippet}")
        lines.append("")
    return "\n".join(lines)


def format_youtube(results, query):
    """Format YouTube results with video thumbnails."""
    lines = [f"### ▶️ YouTube results for: {query}\n"]
    for i, r in enumerate(results, 1):
        title = r.get("title", "No title")
        url = r.get("url", "")
        snippet = r.get("content", "")[:150]
        yt_id = extract_youtube_id(url)

        lines.append(f"**{i}. [{title}]({url})**")
        if yt_id:
            lines.append(f"![{title}](https://img.youtube.com/vi/{yt_id}/hqdefault.jpg)")
        elif get_thumbnail(r, "videos"):
            lines.append(f"![{title}]({get_thumbnail(r, 'videos')})")
        if snippet:
            lines.append(f"{snippet}")
        lines.append("")
    return "\n".join(lines)


def format_videos(results, query):
    """Format video results with thumbnails."""
    lines = [f"### 🎬 Video results for: {query}\n"]
    for i, r in enumerate(results, 1):
        title = r.get("title", "No title")
        url = r.get("url", "")
        snippet = r.get("content", "")[:150]
        thumb = get_thumbnail(r, "videos")

        lines.append(f"**{i}. [{title}]({url})**")
        if thumb:
            lines.append(f"![{title}]({thumb})")
        if snippet:
            lines.append(f"{snippet}")
        lines.append("")
    return "\n".join(lines)


def main():
    parser = argparse.ArgumentParser(description="Kali Rich Search — web search with images")
    parser.add_argument("query", nargs="*", help="Search query")
    parser.add_argument("--images", action="store_true", help="Image search")
    parser.add_argument("--news", action="store_true", help="News search")
    parser.add_argument("--youtube", action="store_true", help="YouTube search")
    parser.add_argument("--videos", action="store_true", help="Video search")
    parser.add_argument("--limit", type=int, default=DEFAULT_LIMIT, help="Max results")
    parser.add_argument("--time", choices=["day", "week", "month", "year"], help="Time range")
    args = parser.parse_args()

    query = " ".join(args.query) if args.query else ""
    if not query:
        print("Usage: kali_rich_search.py [--images|--news|--youtube|--videos] \"query\"")
        sys.exit(1)

    if args.youtube:
        # YouTube: search general but site-restrict to youtube.com
        results = search_searxng(f"site:youtube.com {query}", "general", args.time, args.limit)
        if not results:
            results = search_searxng(query, "videos", args.time, args.limit)
        print(format_youtube(results, query))
    elif args.images:
        results = search_searxng(query, "images", args.time, args.limit)
        print(format_images(results, query))
    elif args.news:
        results = search_searxng(query, "news", args.time, args.limit)
        print(format_news(results, query))
    elif args.videos:
        results = search_searxng(query, "videos", args.time, args.limit)
        print(format_videos(results, query))
    else:
        results = search_searxng(query, "general", args.time, args.limit)
        print(format_general(results, query))


if __name__ == "__main__":
    main()
