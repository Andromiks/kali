#!/usr/bin/env python3
"""
kali_osint.py — OSINT Recon Agent
Runs structured intelligence gathering on a person or business target.
8 tools: Maigret, Sherlock, Holehe, GHunt, PhoneInfoga, theHarvester, SpiderFoot, kali_social
+ SearXNG web search, WHOIS, Shodan

⚔️ VOW ENFORCEMENT (May 8, 2026):
This script ONLY returns results from actual tool execution (Maigret, Sherlock, etc.).
It does NOT fabricate, invent, or fill in gaps.
If a tool returns 0 results, the section shows "No results found".
Kali MUST present these results AS-IS with source attribution.
Kali MUST NOT add details not present in the tool output.
See: VOW_ENFORCEMENT.md
"""
import argparse
import json
import os
import subprocess
import sys
import re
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
STATUS_FILE = "/tmp/kali_osint_status.json"

# ── Agent definitions ──────────────────────────────────────────
PERSON_AGENTS = [
    {'id': 'web_search',   'name': 'Web Search',    'emoji': '🌐', 'protocol': 'SearXNG',       'desc': 'LinkedIn, Twitter, Facebook'},
    {'id': 'maigret',      'name': 'Maigret',       'emoji': '🕵️', 'protocol': 'Username OSINT', 'desc': '2,500+ sites'},
    {'id': 'sherlock',     'name': 'Sherlock',       'emoji': '🔎', 'protocol': 'Social Networks','desc': '400+ platforms'},
    {'id': 'holehe',       'name': 'Holehe',         'emoji': '📧', 'protocol': 'Email Recon',    'desc': '120+ services'},
    {'id': 'ghunt',        'name': 'GHunt',          'emoji': '🔬', 'protocol': 'Google Account', 'desc': 'Deep Google investigation'},
    {'id': 'phoneinfoga',  'name': 'PhoneInfoga',    'emoji': '📱', 'protocol': 'Phone Intel',    'desc': 'Carrier, location, VOIP'},
    {'id': 'harvester',    'name': 'theHarvester',   'emoji': '🌾', 'protocol': 'Domain Recon',   'desc': 'Emails, subdomains, hosts'},
    {'id': 'social',       'name': 'Social Search',  'emoji': '💬', 'protocol': 'kali_social.py', 'desc': '13 platforms read-only'},
    {'id': 'news',         'name': 'News & Mentions','emoji': '📰', 'protocol': 'SearXNG News',   'desc': 'Recent articles'},
]

BUSINESS_AGENTS = [
    {'id': 'whois',        'name': 'WHOIS',          'emoji': '📋', 'protocol': 'WHOIS',          'desc': 'Domain registration'},
    {'id': 'harvester',    'name': 'theHarvester',   'emoji': '🌾', 'protocol': 'Domain Recon',   'desc': 'Emails, subdomains, hosts'},
    {'id': 'spiderfoot',   'name': 'SpiderFoot',     'emoji': '🕷️', 'protocol': 'Full Automation','desc': 'Automated OSINT scan'},
    {'id': 'web_search',   'name': 'Web Presence',   'emoji': '🌐', 'protocol': 'SearXNG',       'desc': 'Company overview'},
    {'id': 'linkedin',     'name': 'LinkedIn',       'emoji': '💼', 'protocol': 'SearXNG',       'desc': 'Company page'},
    {'id': 'shodan',       'name': 'Shodan',         'emoji': '🛰️', 'protocol': 'Shodan API',    'desc': 'Exposed services'},
    {'id': 'news',         'name': 'News & Mentions','emoji': '📰', 'protocol': 'SearXNG News',   'desc': 'Recent articles'},
]

def update_status(data):
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump(data, f)
    except Exception:
        pass

def run(cmd, timeout=30):
    try:
        r = subprocess.run(cmd, shell=True, capture_output=True, text=True, timeout=timeout)
        return (r.stdout + r.stderr).strip()
    except subprocess.TimeoutExpired:
        return f"[TIMEOUT after {timeout}s]"
    except Exception as e:
        return f"[ERROR: {e}]"

def searxng(query, max_results=5):
    import urllib.request, urllib.parse
    try:
        url = f"{SEARXNG}?q={urllib.parse.quote(query)}&format=json&categories=general"
        req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0"})
        with urllib.request.urlopen(req, timeout=10) as r:
            data = json.loads(r.read())
        results = data.get("results", [])[:max_results]
        return "\n".join([f"- [{x.get('title','')}]({x.get('url','')}) — {x.get('content','')[:120]}" for x in results])
    except Exception as e:
        return f"[SearXNG error: {e}]"

def build_status(target, mode, agents, completed_count, total, current_agent='', running=True):
    done = sum(1 for a in agents if a.get('status') == 'done')
    return {
        'running': running,
        'completed': not running and done > 0,
        'target': target,
        'type': mode,
        'total_agents': total,
        'completed_agents': done,
        'current_agent': current_agent,
        'agents': agents,
        'pid': os.getpid(),
        'timestamp': datetime.now().isoformat(),
    }

def osint_person(target):
    print(f"[*] OSINT on person: {target}", flush=True)
    out = {"target": target, "type": "person", "timestamp": datetime.now().isoformat(), "sections": {}}
    run_start = time.time()

    email_match = re.search(r'[\w.+-]+@[\w-]+\.\w+', target)
    phone_match = re.search(r'[\+\d][\d\s\-\(\)]{7,}', target)
    name_parts = re.sub(r'[^a-zA-Z\s]', '', target).strip().split()
    username_guesses = []
    if len(name_parts) >= 2:
        f, l = name_parts[0].lower(), name_parts[-1].lower()
        username_guesses = [f"{f}{l}", f"{f}.{l}", f"{f}_{l}", f"{l}{f}", f"{f[0]}{l}"]

    # Build agent status list
    agents = []
    for a in PERSON_AGENTS:
        agents.append({**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': ''})
    total = len(agents)

    def agent_idx(aid):
        return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def mark(aid, status, results=0, detail=''):
        i = agent_idx(aid)
        if i is not None:
            t0 = agents[i].get('_start', time.time())
            agents[i]['status'] = status
            agents[i]['results'] = results
            agents[i]['detail'] = detail
            agents[i]['duration'] = round(time.time() - t0, 1)
        update_status(build_status(target, 'person', agents, 0, total,
            current_agent=f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else ''))

    def start(aid):
        i = agent_idx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'
            agents[i]['_start'] = time.time()
        update_status(build_status(target, 'person', agents, 0, total,
            current_agent=f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else ''))

    # 1. Web Search
    start('web_search')
    print("[*] Web search...", flush=True)
    out["sections"]["web_search"] = searxng(f'"{target}" site:linkedin.com OR site:twitter.com OR site:facebook.com')
    hits = out["sections"]["web_search"].count("- [")
    mark('web_search', 'done', hits, f'{hits} results')

    # 2. Maigret (2,500+ sites)
    start('maigret')
    if username_guesses:
        uname = username_guesses[0]
        print(f"[*] Maigret: {uname}...", flush=True)
        result = run(f"maigret {uname} --timeout 8 --no-color --print-found 2>/dev/null", timeout=90)
        out["sections"]["maigret"] = result[:4000] if result else "No results"
        found = result.count("[+]") if result else 0
        mark('maigret', 'done', found, f'{found} accounts')
    else:
        out["sections"]["maigret"] = "No username derived — skipped"
        mark('maigret', 'skipped', 0, 'No username')

    # 3. Sherlock (400+ social networks)
    start('sherlock')
    if username_guesses:
        uname = username_guesses[0]
        print(f"[*] Sherlock: {uname}...", flush=True)
        result = run(f"sherlock {uname} --timeout 10 --print-found 2>/dev/null", timeout=60)
        out["sections"]["sherlock"] = result[:3000] if result else "No profiles found"
        found = result.count("http") if result else 0
        mark('sherlock', 'done', found, f'{found} profiles')
    else:
        out["sections"]["sherlock"] = "No username — skipped"
        mark('sherlock', 'skipped', 0, 'No username')

    # 4. Holehe (email → 120+ services)
    start('holehe')
    if email_match:
        email = email_match.group()
        print(f"[*] Holehe: {email}...", flush=True)
        result = run(f"holehe {email} --only-used 2>/dev/null", timeout=60)
        out["sections"]["holehe"] = result[:2000] if result else "No accounts found"
        found = result.count("[+]") if result else 0
        mark('holehe', 'done', found, f'{found} services')
    else:
        out["sections"]["holehe"] = "No email — skipped"
        mark('holehe', 'skipped', 0, 'No email')

    # 5. GHunt (Google account)
    start('ghunt')
    if email_match and email_match.group().endswith("gmail.com"):
        email = email_match.group()
        print(f"[*] GHunt: {email}...", flush=True)
        result = run(f"ghunt email {email} 2>/dev/null", timeout=60)
        out["sections"]["ghunt"] = result[:3000] if result else "No Google data"
        has_data = "Name" in result or "Last" in result if result else False
        mark('ghunt', 'done', 1 if has_data else 0, 'Profile found' if has_data else 'No data')
    else:
        out["sections"]["ghunt"] = "No Gmail address — skipped"
        mark('ghunt', 'skipped', 0, 'No Gmail')

    # 6. PhoneInfoga
    start('phoneinfoga')
    if phone_match:
        phone = re.sub(r'[\s\-\(\)]', '', phone_match.group())
        print(f"[*] PhoneInfoga: {phone}...", flush=True)
        result = run(f"phoneinfoga scan -n {phone} 2>/dev/null", timeout=30)
        out["sections"]["phone"] = result[:2000] if result else "No phone data"
        has_data = "carrier" in result.lower() or "country" in result.lower() if result else False
        mark('phoneinfoga', 'done', 1 if has_data else 0, phone)
    else:
        out["sections"]["phone"] = "No phone — skipped"
        mark('phoneinfoga', 'skipped', 0, 'No phone')

    # 7. theHarvester
    start('harvester')
    if email_match:
        domain = email_match.group().split("@")[1]
        print(f"[*] theHarvester: {domain}...", flush=True)
        result = run(f"theHarvester -d {domain} -b bing,duckduckgo -l 50 2>/dev/null", timeout=45)
        out["sections"]["harvester"] = result[:3000] if result else "No results"
        emails_found = result.count("@") if result else 0
        mark('harvester', 'done', emails_found, f'{emails_found} emails')
    else:
        out["sections"]["harvester"] = "No domain — skipped"
        mark('harvester', 'skipped', 0, 'No domain')

    # 8. kali_social.py
    start('social')
    if username_guesses:
        uname = username_guesses[0]
        print(f"[*] Social search: {uname}...", flush=True)
        result = run(f"python3 /home/kali/.openclaw/workspace/kali_social.py reddit search '{uname}' 2>/dev/null", timeout=30)
        out["sections"]["social"] = result[:2000] if result else "No social data"
        mark('social', 'done', result.count("http") if result else 0, 'Searched')
    else:
        out["sections"]["social"] = "No username — skipped"
        mark('social', 'skipped', 0, 'No username')

    # 9. News
    start('news')
    print("[*] News search...", flush=True)
    out["sections"]["news"] = searxng(f'"{target}" news')
    hits = out["sections"]["news"].count("- [")
    mark('news', 'done', hits, f'{hits} articles')

    # Final summary
    total_dur = round(time.time() - run_start, 1)
    total_results = sum(a['results'] for a in agents)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    skipped_count = sum(1 for a in agents if a['status'] == 'skipped')

    update_status({
        'running': False, 'completed': True,
        'target': target, 'type': 'person',
        'total_agents': total, 'completed_agents': done_count,
        'skipped_agents': skipped_count,
        'total_results': total_results,
        'duration': total_dur,
        'agents': agents,
        'pid': os.getpid(),
        'timestamp': datetime.now().isoformat(),
    })
    return out

def osint_business(target):
    print(f"[*] OSINT on business: {target}", flush=True)
    out = {"target": target, "type": "business", "timestamp": datetime.now().isoformat(), "sections": {}}
    run_start = time.time()

    domain_match = re.search(r'[\w-]+\.\w{2,}', target)
    if not domain_match:
        slug = re.sub(r'[^a-zA-Z0-9]', '', target.split()[0]).lower()
        guessed_domain = f"{slug}.com"
    else:
        guessed_domain = domain_match.group()

    agents = []
    for a in BUSINESS_AGENTS:
        agents.append({**a, 'status': 'waiting', 'results': 0, 'duration': None, 'detail': ''})
    total = len(agents)

    def agent_idx(aid):
        return next((i for i, a in enumerate(agents) if a['id'] == aid), None)

    def mark(aid, status, results=0, detail=''):
        i = agent_idx(aid)
        if i is not None:
            t0 = agents[i].get('_start', time.time())
            agents[i]['status'] = status
            agents[i]['results'] = results
            agents[i]['detail'] = detail
            agents[i]['duration'] = round(time.time() - t0, 1)
        update_status(build_status(target, 'business', agents, 0, total,
            current_agent=f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else ''))

    def start(aid):
        i = agent_idx(aid)
        if i is not None:
            agents[i]['status'] = 'thinking'
            agents[i]['_start'] = time.time()
        update_status(build_status(target, 'business', agents, 0, total,
            current_agent=f"{agents[i]['emoji']} {agents[i]['name']}" if i is not None else ''))

    # 1. WHOIS
    start('whois')
    print(f"[*] WHOIS: {guessed_domain}...", flush=True)
    out["sections"]["whois"] = run(f"whois {guessed_domain} 2>/dev/null", timeout=15)[:2000]
    mark('whois', 'done', 1, guessed_domain)

    # 2. theHarvester
    start('harvester')
    print(f"[*] theHarvester: {guessed_domain}...", flush=True)
    result = run(f"theHarvester -d {guessed_domain} -b bing,duckduckgo,crtsh -l 100 2>/dev/null", timeout=60)
    out["sections"]["harvester"] = result[:3000] if result else "No results"
    emails = result.count("@") if result else 0
    mark('harvester', 'done', emails, f'{emails} emails')

    # 3. SpiderFoot (quick scan)
    start('spiderfoot')
    print(f"[*] SpiderFoot: {guessed_domain}...", flush=True)
    result = run(f"spiderfoot -s {guessed_domain} -t INTERNET_NAME,IP_ADDRESS,EMAILADDR -q 2>/dev/null", timeout=90)
    out["sections"]["spiderfoot"] = result[:3000] if result else "No results"
    findings = result.count("\n") if result else 0
    mark('spiderfoot', 'done', findings, f'{findings} findings')

    # 4. Web Presence
    start('web_search')
    print("[*] Web search...", flush=True)
    out["sections"]["web_search"] = searxng(f'"{target}" company overview employees revenue')
    hits = out["sections"]["web_search"].count("- [")
    mark('web_search', 'done', hits, f'{hits} results')

    # 5. LinkedIn
    start('linkedin')
    print("[*] LinkedIn search...", flush=True)
    out["sections"]["linkedin"] = searxng(f'site:linkedin.com/company "{target}"')
    hits = out["sections"]["linkedin"].count("- [")
    mark('linkedin', 'done', hits, f'{hits} results')

    # 6. Shodan
    start('shodan')
    try:
        import shodan
        api_key = os.environ.get("SHODAN_API_KEY", "")
        if api_key:
            print("[*] Shodan lookup...", flush=True)
            api = shodan.Shodan(api_key)
            import socket
            try:
                ip = socket.gethostbyname(guessed_domain)
                host = api.host(ip)
                ports = [p['port'] for p in host.get('data', [])]
                out["sections"]["shodan"] = f"IP: {ip}\nOrg: {host.get('org','?')}\nOS: {host.get('os','?')}\nPorts: {ports}"
                mark('shodan', 'done', len(ports), f'{len(ports)} ports · {ip}')
            except Exception as e:
                out["sections"]["shodan"] = f"Lookup failed: {e}"
                mark('shodan', 'failed', 0, str(e)[:40])
        else:
            out["sections"]["shodan"] = "No SHODAN_API_KEY — skipped"
            mark('shodan', 'skipped', 0, 'No API key')
    except ImportError:
        out["sections"]["shodan"] = "Shodan not installed"
        mark('shodan', 'skipped', 0, 'Not installed')

    # 7. News
    start('news')
    print("[*] News...", flush=True)
    out["sections"]["news"] = searxng(f'"{target}" company news 2025 2026')
    hits = out["sections"]["news"].count("- [")
    mark('news', 'done', hits, f'{hits} articles')

    total_dur = round(time.time() - run_start, 1)
    total_results = sum(a['results'] for a in agents)
    done_count = sum(1 for a in agents if a['status'] == 'done')
    skipped_count = sum(1 for a in agents if a['status'] == 'skipped')

    update_status({
        'running': False, 'completed': True,
        'target': target, 'type': 'business',
        'total_agents': total, 'completed_agents': done_count,
        'skipped_agents': skipped_count,
        'total_results': total_results,
        'duration': total_dur,
        'agents': agents,
        'pid': os.getpid(),
        'timestamp': datetime.now().isoformat(),
    })
    return out

def main():
    parser = argparse.ArgumentParser(description="OSINT Recon Agent")
    parser.add_argument("target", nargs="?", help="Target: person name, email, company name, or domain")
    parser.add_argument("--type", choices=["person", "business", "auto"], default="auto")
    parser.add_argument("--json", action="store_true", help="Output JSON")
    args = parser.parse_args()

    if not args.target:
        print("Usage: kali_osint.py 'John Smith' --type person")
        print("       kali_osint.py 'Acme Corp' --type business")
        sys.exit(1)

    target = args.target.strip()

    if args.type == "auto":
        business_keywords = ["inc", "corp", "ltd", "llc", "co.", "company", "group", "holdings", "technologies", "solutions", "services"]
        is_business = any(kw in target.lower() for kw in business_keywords) or "." in target
        mode = "business" if is_business else "person"
    else:
        mode = args.type

    if mode == "person":
        result = osint_person(target)
    else:
        result = osint_business(target)

    if args.json:
        print(json.dumps(result, indent=2))
    else:
        print(f"\n{'='*60}")
        print(f"🔍 OSINT REPORT — {result['type'].upper()}: {result['target']}")
        print(f"{'='*60}")
        for section, content in result["sections"].items():
            print(f"\n## {section.upper().replace('_',' ')}")
            print(content[:1500] if content else "No data")
        print(f"\n{'='*60}")
        print(f"Completed: {result['timestamp']}")

if __name__ == "__main__":
    main()
