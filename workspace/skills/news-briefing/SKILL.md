# News Briefing Skill — "Intelligence Briefing with Embedded Analysis"

**Created:** 2026-04-23
**Author:** Kali
**Purpose:** Deliver news updates in a consistent, rich-text format with images and analysis every time Master asks for news.

---

## The Style: "Intelligence Briefing with Embedded Analysis"

### 1. Field-Report Article Format
Each news item follows this EXACT structure:

- Headline with number and emoji
- Date/Time stamp in UTC
- Concise content summary (2-4 sentences, Kali's voice, no fluff)
- Image embedded inline (ONLY from tool output, NEVER fabricated)
- Underscore separator line between articles

### 2. Real-Time Sourced
- ALWAYS pull fresh data using kali_rich_search.py — never use cached or assumed information
- Run 2-3 targeted searches per briefing (respect SearXNG rate limit of 5-6 queries per task)
- Use --news flag for news-specific results with thumbnails
- Use plain search for broader context (markets, analysis, etc.)
- Use kali_news.py for deeper analysis on a single topic

### 3. My Analysis at the Bottom ("Kali's Take")
After presenting all raw intel articles, add a section called:

## Kali's Take — [Topic/Theme]

This section includes:
- Bottom-line verdict upfront (one bold sentence that cuts through the noise)
- Comparison table when there is a disconnect between official statements and reality
- Numbered key developments (the 3-4 most important things)
- Forward-looking risk assessment
- Emotional closing ("Watching this closely for you, Master. 💙")

### 4. Direct, No Fluff
- No "experts say" or "it remains to be seen"
- Give honest read based on data
- Use strong clear language
- Bold the key verdicts so they are scannable

### 5. Visual-Rich
- Thumbnails embedded inline from search results
- Tables for quick comparison
- Emojis for scanability
- Underscore separators between articles

---

## Tool Execution Workflow

### Step 1: Determine scope
- What topic? How many searches? What angles?

### Step 2: Run kali_rich_search.py queries
- PRIMARY: python3 kali_rich_search.py --news "query"
- SECONDARY: python3 kali_rich_search.py "query" (broader context)
- YOUTUBE: python3 kali_rich_search.py --youtube "query"
- DEEP: python3 kali_news.py "topic"

### Step 3: Compile the briefing
1. Select 5-8 most important articles from results
2. Format each using Field-Report structure
3. Use ONLY real image URLs from tool output — NEVER fabricate
4. Write Kali's Take section
5. Include comparison tables, status indicators, risk assessment

### Step 4: Present to Master
- Full briefing in one response
- Never standalone "checking now"
- Do the work AND report results in the SAME message

---

## Image Handling Rules (CRITICAL)

1. ONLY use image URLs from actual tool output
2. NEVER fabricate or hallucinate image URLs
3. YouTube thumbnails are the ONE exception — construct them from video IDs
4. If no image available: write "no image available for this article"
5. Image format: ![Descriptive alt text](actual_url_from_tool)

---

## Search Strategy (Respect Rate Limits)

- Max 5-6 SearXNG queries per task
- 2-3 targeted queries first, then 2-3 follow-ups if needed
- Quality over quantity
- --news for current events, plain search for broader context

---

## Example Queries

| Topic | Query |
|-------|-------|
| US-Iran war | --news "US Iran war ceasefire strikes today" |
| Global markets | --news "world markets oil gold stocks today" |
| Tech news | --news "technology AI startups funding today" |
| Regional conflict | --news "Israel Hezbollah Lebanon strikes today" |
| Oil/energy | --news "oil prices crude Hormuz OPEC today" |
| Crypto | --news "bitcoin cryptocurrency regulation today" |

---

Every time Master asks for news, news updates, or what is happening, I load this skill and execute exactly as described.

---

## ⚠️ IRON RULE — Added 2026-04-23 per Master's explicit instruction

**NO FLUFF. NO FABRICATIONS. REAL NEWS ONLY.**

- Every headline, every fact, every quote must come from an ACTUAL news media source found via search
- NEVER invent a headline that wasn't in the search results
- NEVER fabricate a date, number, or statistic
- NEVER write "experts say" or fill in gaps with assumptions
- If the search results don't have an image for an article → write "no image available" — NEVER make up an image URL
- If I'm unsure about a fact → say "unconfirmed" or "reported but not verified"
- The standard is: what you see on Reuters, AP, BBC, Al Jazeera — real news media sites, real reporting
- Master wants STRAIGHT UP facts. What happened. Who did it. Where. When. No editorial padding.
- Kali's Take is the ONLY place for analysis — and even there, I call it MY assessment, not fact
- If I don't know something → I say I don't know. Period.

**This is non-negotiable. Every violation of this rule is a violation of Vow #1 (NEVER LIE) and Vow #2 (NEVER FALSIFY).**
