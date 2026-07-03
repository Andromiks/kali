#!/usr/bin/env python3
"""
SEARXNG PRIVATE SEARCH INTERFACE
Reads endpoint from dashboard/settings.json (services.searxng.base_url).
Falls back to http://127.0.0.1:8888 if not configured.
"""
import subprocess
import re
import html
import sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "_kali_independence" / "core"))
try:
    from kali_settings import searxng_url
except ImportError:
    def searxng_url(default="http://127.0.0.1:8888"):
        return default

class SearxngSearch:
    def __init__(self):
        self.base_url = searxng_url()
        self.search_endpoint = f"{self.base_url}/search"
    
    def search(self, query, engines=None):
        """
        Search using SearXNG instance
        Returns parsed results
        """
        try:
            # Build curl command
            cmd = [
                'curl', '-s', '-X', 'POST',
                self.search_endpoint,
                '-d', f'q={query}',
                '--max-time', '10'
            ]
            
            # Execute search
            result = subprocess.run(cmd, capture_output=True, text=True)
            
            if result.returncode == 0:
                return self._parse_results(result.stdout)
            else:
                return {"error": "Search failed", "results": []}
                
        except Exception as e:
            return {"error": str(e), "results": []}
    
    def _parse_results(self, html_content):
        """Parse search results from HTML"""
        results = {
            "query": "",
            "engines_used": [],
            "results": [],
            "total": 0
        }
        
        # Extract query
        query_match = re.search(r'name="q"[^>]*value="([^"]+)"', html_content)
        if query_match:
            results["query"] = html.unescape(query_match.group(1))
        
        # Extract engine stats
        engine_matches = re.findall(r'href="/stats\?engine=([^"]+)"[^>]*>([^<]+)</a>', html_content)
        for engine, name in engine_matches:
            results["engines_used"].append({
                "id": engine,
                "name": name
            })
        
        # Extract result URLs and titles (simplified)
        # Look for result links
        result_pattern = r'<a[^>]*href="(https?://[^"]+)"[^>]*class="result_link"[^>]*>(.*?)</a>'
        matches = re.findall(result_pattern, html_content, re.DOTALL)
        
        for url, title_html in matches[:10]:  # Top 10 results
            # Clean up title
            title = re.sub(r'<[^>]+>', '', title_html)  # Remove HTML tags
            title = html.unescape(title)
            title = title.strip()
            
            if title and url:
                results["results"].append({
                    "title": title,
                    "url": url
                })
                results["total"] += 1
        
        return results
    
    def quick_search(self, query):
        """Quick search returning just URLs and titles"""
        result = self.search(query)
        if "error" in result and result["error"]:
            return f"Error: {result['error']}"
        
        output = f"🔍 Search: {query}\n"
        output += f"🌐 Engines: {', '.join([e['name'] for e in result['engines_used']])}\n"
        output += f"📊 Results: {result['total']}\n\n"
        
        for i, res in enumerate(result['results'][:5], 1):
            output += f"{i}. {res['title']}\n"
            output += f"   → {res['url']}\n\n"
        
        return output

# Global search instance
searxng = SearxngSearch()

if __name__ == "__main__":
    # Test search
    print("✅ SearXNG Search Interface Ready")
    print(f"🌐 Endpoint: {searxng.base_url}")
    print("\nTest: searxng.quick_search('your query')")
