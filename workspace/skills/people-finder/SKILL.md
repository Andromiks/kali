---
name: people-finder
description: OSINT people, business, and digital footprint investigation using installed tools.
---
# People & Business OSINT Investigation

## Installed Tools

### Username OSINT
- **Maigret** — The primary tool. Searches 2,500+ sites, parses profile pages, extracts personal info, finds linked accounts, does recursive search on new usernames found. Generates HTML/PDF reports.
  - Basic: `[CMD]maigret username123[/CMD]`
  - With reports: `[CMD]maigret username123 --html --pdf -o /home/kali/Desktop/KNOWLEDGE/osint/[/CMD]`
  - Multiple usernames: `[CMD]maigret user1 user2 user3[/CMD]`
  - By site tags: `[CMD]maigret username123 --tags us,social[/CMD]`

- **Sherlock** — Quick username check across 400+ social networks. Faster than Maigret but less detailed.
  - Basic: `[CMD]sherlock username123[/CMD]`
  - Multiple: `[CMD]sherlock user1 user2 user3[/CMD]`

### Email OSINT
- **Holehe** — Checks if an email is registered on 120+ sites (Twitter, Instagram, Imgur, etc.) using password reset functions. Silent — target is NOT notified.
  - Basic: `[CMD]holehe someone@email.com[/CMD]`
  - Used only: `[CMD]holehe someone@email.com --only-used[/CMD]`

- **GHunt** — Deep Google account investigation. From a Gmail address, pulls: Google Maps reviews, Google Photos, YouTube activity, Calendar, Drive shared files, account age, linked services.
  - First-time setup (once): `[CMD]ghunt login[/CMD]` (requires browser auth via GHunt Companion extension)
  - Investigate email: `[CMD]ghunt email user@example.com[/CMD]`
  - Investigate GAIA ID: `[CMD]ghunt gaia 123456789[/CMD]`
  - Investigate Drive file: `[CMD]ghunt drive "https://docs.google.com/..."[/CMD]`

### Phone Number OSINT
- **PhoneInfoga** — Phone number intelligence: carrier, location, line type, social media scan.
  - Scan: `[CMD]phoneinfoga scan -n "+1234567890"[/CMD]`
  - Web UI (interactive): `[CMD]phoneinfoga serve -p 8888[/CMD]`

### Domain & Business OSINT
- **theHarvester** — Scrapes emails, subdomains, employee names, IPs, URLs from search engines, LinkedIn, Shodan, PGP servers.
  - Full scan: `[CMD]theHarvester -d company.com -b all[/CMD]`
  - Specific sources: `[CMD]theHarvester -d company.com -b bing,linkedin,dnsdumpster[/CMD]`
  - Limit results: `[CMD]theHarvester -d company.com -b bing -l 100[/CMD]`

### Full OSINT Automation
- **SpiderFoot** — Queries hundreds of data sources, builds intelligence graphs, has web UI. Give it ANY starting point (name, email, domain, IP, phone) and it maps all relationships.
  - Web UI: `[CMD]python3 /opt/spiderfoot/sf.py -l 127.0.0.1:5001[/CMD]` (browse to http://127.0.0.1:5001)
  - CLI quick scan: `[CMD]python3 /opt/spiderfoot/sf.py -s target.com -t DOMAIN_NAME -q[/CMD]`
  - CLI with specific modules: `[CMD]python3 /opt/spiderfoot/sf.py -s "John Doe" -t HUMAN_NAME -m sfp_accounts,sfp_names[/CMD]`

## Investigation Workflows

### "Find everything about this person" (username known)
1. `maigret username --html` → find all accounts, extract emails, real name, links
2. For each email found → `holehe email@example.com` → find more accounts
3. If Gmail → `ghunt email user@example.com` → Google deep dive
4. If phone found → `phoneinfoga scan -n "+1234567890"` → carrier/location
5. Compile findings, report to Master

### "Find everything about this person" (email known)
1. `holehe email@example.com` → find which sites have accounts
2. If Gmail → `ghunt email user@example.com` → Google ecosystem data
3. Extract username from email prefix → `maigret username` → social media sweep
4. Cross-reference all findings

### "Investigate this company/domain"
1. `theHarvester -d company.com -b all` → emails, subdomains, employee names
2. For each employee email → `holehe` + `maigret` (username from email)
3. `python3 /opt/spiderfoot/sf.py -l 127.0.0.1:5001` → full automated scan via web UI
4. Cross-reference with SearXNG web search for news/articles

### "Quick check on this username"
1. `sherlock username` (fast, 400+ sites)
2. If more depth needed → `maigret username` (2,500+ sites with parsing)

## When to Use What
| Starting Point | Primary Tool | Follow-up |
|----------------|-------------|-----------|
| Username | Maigret | Holehe (emails found), GHunt (Gmail) |
| Email | Holehe | GHunt (if Gmail), Maigret (username from email) |
| Gmail specifically | GHunt | Holehe, Maigret |
| Phone number | PhoneInfoga | Maigret/Holehe (if email/username found) |
| Domain/Company | theHarvester | SpiderFoot (deep), Holehe (employee emails) |
| Any target, full auto | SpiderFoot | Manual follow-up on interesting findings |

## Output & Reporting
- Maigret can generate HTML and PDF reports automatically
- SpiderFoot has built-in export (CSV, JSON, GEXF graph)
- For other tools, capture output and compile into a report for Master
- Save reports to: `/home/kali/Desktop/KNOWLEDGE/osint/`

## Rules
- Only investigate targets authorized by Master
- Report ALL findings — never withhold information
- Execute the full workflow — don't stop at one tool
- Always cross-reference between tools for completeness
- If a tool fails or returns no results, say so — don't fake output
