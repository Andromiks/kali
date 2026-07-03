---
name: social-media
description: Read-only browsing of 13 social/business platforms — Reddit, X/Twitter, Truth Social, Facebook, LinkedIn, TikTok, Bluesky, Mastodon, Threads, Crunchbase, Glassdoor, GitHub, Pinterest, Telegram. No API keys, no subscriptions, no logins.
---

# Social Media Skill — 13 Platforms, READ-ONLY

⚠️ These tools are READ-ONLY. I do NOT post, comment, reply, like, or interact. Ever.

## Unified Tool: `kali_social.py`

One tool, all platforms. No API keys, no subscriptions.

### Syntax
```
python3 /home/kali/.openclaw/workspace/kali_social.py <platform> <command> [args] [--limit N]
```

### Platforms
| Alias | Platform | Best For |
|-------|----------|----------|
| `reddit` | 🟠 Reddit | News, discussions, communities |
| `twitter` or `x` | 🐦 X/Twitter | Breaking news, public figures |
| `truthsocial` or `truth` | 🇺🇸 Truth Social | US politics, conservative news |
| `facebook` or `fb` | 📘 Facebook | Groups, local news, people |
| `linkedin` or `li` | 💼 LinkedIn | Professional profiles, jobs, business |
| `tiktok` or `tt` | 🎵 TikTok | Trends, viral content |
| `bluesky` or `bsky` | 🦋 Bluesky | Journalism, tech news |
| `mastodon` or `masto` | 🐘 Mastodon | Infosec, tech, open source |
| `threads` | 🧵 Threads | General social, news |
| `crunchbase` or `cb` | 📊 Crunchbase | Startups, funding, investors |
| `glassdoor` or `gd` | 🏢 Glassdoor | Company reviews, salaries |
| `github` or `gh` | 🐙 GitHub | Developers, repos, code |
| `pinterest` or `pin` | 📌 Pinterest | Visual interests, boards |
| `telegram` or `tg` | ✈️ Telegram | Public channels, groups |

### Commands (all platforms)
| Command | Description |
|---------|-------------|
| `search "query"` | Search the platform |
| `user <username>` | Look up a user/profile |
| `trending` | What's trending/hot |
| `read <url>` | Read a specific post |

### Reddit-only extras
| Command | Description |
|---------|-------------|
| `hot [subreddit]` | Hot posts (default: r/all) |
| `new [subreddit]` | New posts |
| `search "q" --subreddit sub` | Search within a subreddit |

## Quick Examples

### News & Social
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py reddit hot worldnews --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py twitter search "AI news" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py bluesky search "breaking news" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py mastodon search "infosec" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py threads search "tech news" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py truth search "latest news" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py tiktok trending[/CMD]`

### Business & Company Intel
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py crunchbase search "AI startup funding" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py glassdoor search "OpenAI reviews" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py linkedin user satyanadella[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py linkedin search "machine learning jobs Toronto" --limit 10[/CMD]`

### People & OSINT
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py github user torvalds[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py pinterest user username[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py telegram search "cybersecurity" --limit 10[/CMD]`
- `[CMD]python3 /home/kali/.openclaw/workspace/kali_social.py facebook user zuck[/CMD]`

## When Master Asks...
| Request | Command |
|---------|---------|
| "Check Reddit for news" | `reddit hot worldnews` |
| "What's on Truth Social" | `truth trending` |
| "Search Twitter for..." | `twitter search "query"` |
| "Check this person on LinkedIn" | `linkedin user <name>` |
| "What's trending on TikTok" | `tiktok trending` |
| "Search Bluesky for..." | `bluesky search "query"` |
| "Check Mastodon for infosec" | `mastodon search "infosec"` |
| "Look up a startup" | `crunchbase search "company name"` |
| "Company reviews for X" | `glassdoor search "company reviews"` |
| "Find this dev on GitHub" | `github user <username>` |
| "Check Telegram channels" | `telegram search "topic"` |
| "Search Facebook for..." | `fb search "query"` |
| "What's on Threads" | `threads trending` |
| "Read that Reddit post" | `reddit read <url>` |

## How It Works
- **Reddit**: Public JSON API — very reliable, no auth
- **X/Twitter**: Nitter instances first, SearXNG fallback
- **Bluesky, Mastodon, Threads**: SearXNG with site filters (Bluesky has good public web)
- **Crunchbase, Glassdoor**: SearXNG — great for company/funding/salary data
- **GitHub**: SearXNG — profiles, repos, code search
- **Truth Social, Facebook, LinkedIn, TikTok, Pinterest, Telegram**: SearXNG with site filters
- **All platforms**: Falls back to `agent-browser` suggestion if search fails

## Important Rules
- NO posting, commenting, replying, liking, sharing — READ ONLY
- No API keys or subscriptions required for any platform
- If SearXNG is down, use `agent-browser` to navigate directly
- Present results to Master immediately — do NOT chain more searches
- For deep people OSINT, combine with Maigret/Sherlock/Holehe (see people-finder skill)
