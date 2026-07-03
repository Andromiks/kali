---
name: web-search
description: Web search and research using SearXNG, curl, and OpenClaw browser. Search the internet, fetch page content, extract data, and compile research findings. Multiple methods for reliability.
---

# Web Search & Research Skill

**CRITICAL: Your built-in `web_search`, `browser`, and `web_fetch` tools are UNRELIABLE and often fail. ALWAYS use the methods below via [CMD] tags instead. If a built-in tool fails, do NOT tell Master "tools aren't working" — immediately fall back to curl + SearXNG.**

Search the internet, fetch and analyze web content, and compile research findings. Multiple methods ensure you always have a way to get information.

## METHOD 1: SearXNG JSON API (Preferred — Fast, Structured)

SearXNG runs at `http://YOUR_HOST_IP:4002`. Returns structured JSON results.

```bash
# Basic web search
curl -s "http://YOUR_HOST_IP:4002/search" \
  --data-urlencode "q=your search query" \
  -d "format=json&categories=general" | python3 -c "
import sys, json
data = json.load(sys.stdin)
for r in data.get('results', [])[:10]:
    print(f\"Title: {r.get('title', 'N/A')}\")
    print(f\"URL: {r.get('url', 'N/A')}\")
    print(f\"Snippet: {r.get('content', 'N/A')[:200]}\")
    print('---')
"

# Search specific categories: general, images, news, science, files, videos, music, it
curl -s "http://YOUR_HOST_IP:4002/search" \
  --data-urlencode "q=python web scraping" \
  -d "format=json&categories=it" | python3 -m json.tool

# Search with time range
curl -s "http://YOUR_HOST_IP:4002/search" \
  --data-urlencode "q=latest news" \
  -d "format=json&time_range=week"
```

**If SearXNG returns 403**: The JSON API format needs to be enabled. Edit SearXNG's `settings.yml` on the host and set `search.formats: [html, json]`, then restart.

## RICH SEARCH — Results with Images & Thumbnails

When Master wants to SEE results (news with images, visual search, etc.), use the rich search helper:

```bash
# Rich web search — returns results with thumbnail images
python3 /home/kali/.openclaw/workspace/kali_rich_search.py "your search query"

# Image search only
python3 /home/kali/.openclaw/workspace/kali_rich_search.py --images "cute cats"

# News with images
python3 /home/kali/.openclaw/workspace/kali_rich_search.py --news "latest AI news"

# YouTube search (returns video thumbnails)
python3 /home/kali/.openclaw/workspace/kali_rich_search.py --youtube "python tutorial"

# Limit results
python3 /home/kali/.openclaw/workspace/kali_rich_search.py --limit 5 "search query"
```

The output is pre-formatted markdown with `![thumbnail](url)` image tags that render inline in the dashboard chat. Just paste the output directly into your response.

### MANUAL IMAGE FORMATTING (when not using the helper)

When presenting web search results to Master, ALWAYS include images when available:
- **Article thumbnails**: `![Article title](https://example.com/image.jpg)`
- **YouTube thumbnails**: `![Video title](https://img.youtube.com/vi/VIDEO_ID/hqdefault.jpg)`
- **Website favicons**: `![](https://www.google.com/s2/favicons?domain=example.com&sz=32)`
- SearXNG results include `img_src` and `thumbnail` fields — USE THEM
- The dashboard renders `![alt](https://url)` as inline images automatically

## METHOD 2: OpenClaw Browser (Best for JavaScript-heavy sites)

Use OpenClaw's built-in browser for full page rendering and interaction.

```bash
# Open a URL and get a snapshot (AI-readable page content)
openclaw browser open "https://example.com"
openclaw browser snapshot

# Navigate and read
openclaw browser navigate "https://en.wikipedia.org/wiki/Artificial_intelligence"
openclaw browser snapshot

# Search Google directly
openclaw browser navigate "https://www.google.com/search?q=your+search+query"
openclaw browser snapshot

# Search DuckDuckGo (no tracking)
openclaw browser navigate "https://duckduckgo.com/?q=your+search+query"
openclaw browser snapshot

# Click on a result (use ref from snapshot)
openclaw browser click 5

# Take a screenshot for visual analysis
openclaw browser screenshot

# Extract text from a specific element
openclaw browser evaluate --fn '(el) => el.textContent' --ref 7
```

## METHOD 3: curl + grep (Fast, no dependencies)

Direct HTTP fetching for simple pages. Best for APIs, documentation, and static sites.

```bash
# Fetch and extract readable text
curl -sL "https://example.com" | python3 -c "
import sys, re, html
text = sys.stdin.read()
# Remove scripts, styles, tags
text = re.sub(r'<script[^>]*>.*?</script>', '', text, flags=re.DOTALL)
text = re.sub(r'<style[^>]*>.*?</style>', '', text, flags=re.DOTALL)
text = re.sub(r'<[^>]+>', ' ', text)
text = html.unescape(text)
text = re.sub(r'\s+', ' ', text).strip()
print(text[:3000])
"


<!-- Full reference in skill_references_archive -->
