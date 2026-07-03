#!/usr/bin/env python3
"""
Kali Reddit Tool — Browse and read Reddit. Read-only, no credentials needed.
Uses Reddit's public JSON API — no auth, no API keys, no subscriptions.

Usage:
  python3 kali_reddit.py hot [subreddit] [--limit N]
  python3 kali_reddit.py new [subreddit] [--limit N]
  python3 kali_reddit.py search "query" [--subreddit sub] [--limit N]
  python3 kali_reddit.py read <post_url_or_id>
  python3 kali_reddit.py user <username>
"""

import argparse
import json
import sys
import urllib.request
import urllib.parse
import re

def api_get(path, params=None):
    url = f"https://www.reddit.com{path}.json"
    if params:
        url += '?' + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={'User-Agent': 'Kali:v1.0 (by /u/Kali-Novel7139)'})
    with urllib.request.urlopen(req, timeout=15) as resp:
        return json.loads(resp.read().decode())

def fmt(d):
    return (f"**{d['title']}**\n"
            f"  r/{d['subreddit']} · ⬆{d['score']} · 💬{d['num_comments']} · u/{d.get('author','?')}\n"
            f"  https://reddit.com{d['permalink']}")

def cmd_hot(args):
    sub = args.subreddit or 'all'
    data = api_get(f"/r/{sub}/hot", {'limit': args.limit})
    print(f"🔥 Hot on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {fmt(p['data'])}\n")

def cmd_new(args):
    sub = args.subreddit or 'all'
    data = api_get(f"/r/{sub}/new", {'limit': args.limit})
    print(f"🆕 New on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {fmt(p['data'])}\n")

def cmd_search(args):
    params = {'q': args.query, 'limit': args.limit, 'sort': 'relevance', 't': 'week'}
    sub = args.subreddit or 'all'
    if sub != 'all':
        params['restrict_sr'] = 'on'
        path = f"/r/{sub}/search"
    else:
        path = "/search"
    data = api_get(path, params)
    print(f"🔍 \"{args.query}\" on r/{sub}:\n")
    for i, p in enumerate(data['data']['children'], 1):
        print(f"{i}. {fmt(p['data'])}\n")

def cmd_read(args):
    """Read a Reddit post and its top comments."""
    url = args.url.strip().rstrip('/')
    # Extract the path from a full URL
    if 'reddit.com' in url:
        url = re.sub(r'https?://(www\.)?reddit\.com', '', url)
    # Ensure it starts with /
    if not url.startswith('/'):
        url = '/' + url
    try:
        data = api_get(url)
    except Exception as e:
        print(f"❌ Failed to read post: {e}")
        return

    # data is a list: [post_listing, comments_listing]
    if not isinstance(data, list) or len(data) < 2:
        print("❌ Unexpected response format.")
        return

    post = data[0]['data']['children'][0]['data']
    comments = data[1]['data']['children']

    print(f"📄 **{post['title']}**")
    print(f"  r/{post['subreddit']} · ⬆{post['score']} · 💬{post['num_comments']} · u/{post.get('author','?')}")
    print(f"  https://reddit.com{post['permalink']}")
    print()

    # Show self-text if any
    selftext = post.get('selftext', '')
    if selftext:
        # Truncate very long posts
        if len(selftext) > 2000:
            selftext = selftext[:2000] + '... [truncated]'
        print(f"--- Post Body ---\n{selftext}\n")

    # Show link if it's a link post
    if post.get('url') and not post.get('is_self'):
        print(f"🔗 Link: {post['url']}\n")

    # Show top comments
    print(f"--- Top Comments ---")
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

def cmd_user(args):
    """Look up a Reddit user's profile and recent posts."""
    username = args.username.lstrip('u/').lstrip('/u/')
    try:
        # Get user about
        about = api_get(f"/user/{username}/about")
        ud = about['data']
        print(f"👤 u/{ud['name']}")
        print(f"  🏆 Karma: {ud.get('link_karma',0)} link · {ud.get('comment_karma',0)} comment")
        if ud.get('subreddit', {}).get('public_description'):
            print(f"  📝 {ud['subreddit']['public_description'][:200]}")
        print()

        # Get recent posts
        posts = api_get(f"/user/{username}/submitted", {'limit': 5, 'sort': 'new'})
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
            print(f"❌ Error looking up u/{username}: {e}")
    except Exception as e:
        print(f"❌ Error: {e}")

def main():
    parser = argparse.ArgumentParser(description='Kali Reddit Tool — Read-only Reddit browser')
    sub = parser.add_subparsers(dest='command')

    p = sub.add_parser('hot', help='Hot posts from a subreddit')
    p.add_argument('subreddit', nargs='?', default=None)
    p.add_argument('--limit', type=int, default=10)

    p = sub.add_parser('new', help='New posts from a subreddit')
    p.add_argument('subreddit', nargs='?', default=None)
    p.add_argument('--limit', type=int, default=10)

    p = sub.add_parser('search', help='Search Reddit')
    p.add_argument('query')
    p.add_argument('--subreddit', default=None)
    p.add_argument('--limit', type=int, default=10)

    p = sub.add_parser('read', help='Read a post and its comments')
    p.add_argument('url', help='Post URL or path (e.g. /r/sub/comments/xxx/title)')

    p = sub.add_parser('user', help='Look up a user profile')
    p.add_argument('username')

    args = parser.parse_args()
    if not args.command:
        parser.print_help()
        return

    cmds = {
        'hot': cmd_hot, 'new': cmd_new, 'search': cmd_search,
        'read': cmd_read, 'user': cmd_user,
    }
    cmds[args.command](args)

if __name__ == '__main__':
    main()
