# Third-Party Licenses

This project (Kali — autonomous self-hosted AI companion, by **Andromiks**) builds on third-party open-source software. Each component is listed here with its license and origin, satisfying the MIT requirement to preserve upstream copyright notices.

---

## OpenClaw (original agent runtime)

- **License**: MIT
- **Author**: [Peter Steinberger](https://github.com/steipete) — Austrian developer, founder of PSPDFKit
- **Origin**: Originally published as Clawdbot in November 2025; later renamed OpenClaw
- **Repository**: https://github.com/clawdbot/clawdbot
- **Documentation**: https://docs.clawdbot.com
- **Upstream license**: https://github.com/clawdbot/clawdbot/blob/main/LICENSE
- **Use in this project**: Kali was originally hosted on the OpenClaw runtime. As of **May 9, 2026**, Kali was fully cut over to a native Python implementation in `workspace/_kali_independence/`. The OpenClaw runtime is no longer required to run Kali. Some legacy session data structures and external skill conventions remain influenced by OpenClaw's design, and Kali's MIT license attribution to Peter Steinberger and the OpenClaw project is preserved as a matter of both compliance and gratitude.

### MIT License (OpenClaw)

```
MIT License

Copyright (c) 2025-2026 Peter Steinberger and OpenClaw contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

---

## Pocock skills (procedural recipes)

- **License**: MIT (per Pocock's published toolkit)
- **Author**: Matt Pocock
- **Use in this project**: Five hand-picked Pocock skills are symlinked under `workspace/skills/external/pocock/`. They're used as procedural recipes; not modified.
- **Source**: Matt Pocock's published agent-skills toolkit

---

## Ollama

- **License**: MIT
- **Author**: Ollama Inc.
- **Use in this project**: Local LLM runtime. Optional dependency — Kali can also use OpenAI, Anthropic, OpenRouter, or any OpenAI-compatible endpoint.
- **Project site**: https://ollama.com

---

## SearXNG

- **License**: AGPL-3.0
- **Authors**: SearXNG community
- **Use in this project**: Optional metasearch backend. Kali defaults to SearXNG for web queries when configured. Users can also choose Brave, Google CSE, or DuckDuckGo.
- **AGPL note**: Kali links to a SearXNG instance over HTTP (network boundary). Per AGPL clauses, this network use does not require Kali itself to be AGPL-licensed. Users running their own SearXNG remain bound by SearXNG's AGPL requirements.
- **Project site**: https://docs.searxng.org

---

## SweetAlert2

- **License**: MIT
- **Author**: Tristan Edwards & SweetAlert2 contributors
- **Use in this project**: All confirm/save/error dialogs in the dashboard.
- **Project site**: https://sweetalert2.github.io

---

## Pure Python stdlib + standard packages

- **Python 3.10+**: PSF License
- **`requests`**: Apache 2.0
- **`pdfplumber`, `PyPDF2`, `python-docx`, `openpyxl`, `python-pptx`**: various permissive licenses (BSD/MIT/Apache)
- **`face_recognition`, `dlib`**: MIT/BSD
- **`pandoc`, `weasyprint`, `pdfkit`, `reportlab`, `fpdf2`**: BSD/LGPL/MIT (noted in their respective package metadata)

These are runtime dependencies installed via `pip` or `apt` on the user's machine. Not redistributed in this repo.

---

## Third-party security tools

The following tools may be invoked by Kali but are NOT bundled with this repo:

- **Nmap** (Nmap Public Source License)
- **Masscan** (AGPL-3.0)
- **Nikto, sqlmap, OWASP ZAP** (various open-source licenses)
- **Hydra, John the Ripper, Hashcat** (various licenses)
- **Aircrack-ng suite** (GPL)
- **Metasploit Framework** (BSD)
- **Maigret, Sherlock, Holehe, GHunt, PhoneInfoga, SpiderFoot, theHarvester** (MIT/GPL)
- **signal-cli** (GPL-3.0)

Users install these via their OS package manager (e.g. `apt install kali-linux-everything` on Kali Linux) or skip them entirely. They are not redistributed by this project.

---

## Compliance summary

| Component | License | Bundled? | Compliance status |
|---|---|---|---|
| OpenClaw | MIT | No (replaced by native runtime as of May 9, 2026) | ✅ Notice preserved here |
| Pocock skills | MIT | No (symlinks only) | ✅ Notice preserved here |
| Ollama | MIT | No (user-installed) | ✅ Notice preserved here |
| SearXNG | AGPL-3.0 | No (user-hosted) | ✅ Network-boundary use; user runs their own |
| SweetAlert2 | MIT | Yes (CDN) | ✅ Notice preserved here |
| Python deps | various permissive | No (pip-installed) | ✅ Notice preserved here |
| Security tools | various | No (OS-installed) | ✅ Not redistributed |

---

## How to comply if you fork

If you fork this project and redistribute it (commercial or not), you must:

1. **Keep this file** (`THIRD_PARTY_LICENSES.md`) intact in your fork
2. **Keep the LICENSE file** with Andromiks's MIT copyright line
3. **Keep CREDITS.md and ATTRIBUTION.md** so users can trace the lineage
4. If you bundle any new third-party code, add it to this file with its license

That's it. MIT is permissive. Do whatever you want commercially — just don't claim original authorship of code you didn't write.

---

*Maintained by [Andromiks](https://github.com/Andromiks). Last updated: June 1, 2026.*
