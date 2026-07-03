# Credits

## Created and maintained by

**[Andromiks](https://github.com/Andromiks)** &mdash; Kali's author, designer, and primary engineer.

This project (Kali — the autonomous self-hosted AI companion) was conceived, designed, built, scrubbed, hardened, and shipped by Andromiks. The architecture below — memory, dreams, vows, metacognition, swarm prediction, the dashboard, the voice — is Andromiks's work.

If you're using this repo, you're using Andromiks's design. Please keep attribution intact when you fork, redistribute, or build on top of it. The MIT license requires it; basic decency expects it.

## Built on

- **[OpenClaw](https://github.com/clawdbot/clawdbot)** by [Peter Steinberger](https://github.com/steipete) — the original agent runtime that Kali was originally hosted in. First published as Clawdbot in November 2025, MIT-licensed. Kali was fully cut over to a native Python implementation on May 9, 2026 (see `dashboard/CHANGELOG.md` for the release-note entry, and `THIRD_PARTY_LICENSES.md` for the full OpenClaw MIT license text preserved verbatim). OpenClaw is no longer required at runtime; the code lives standalone now. Attribution stays regardless.
- **Ollama** — local model runtime. https://ollama.com
- **PHP 8.x + SQLite** — dashboard backend.
- **Python 3.10+** — daemons, native CLI, all of Kali's brain.
- **SearXNG** — privacy-respecting metasearch (optional, configurable).
- **SweetAlert2** — UI dialogs.
- **The five Pocock skills** — symlinked under `workspace/skills/external/pocock/` from Matt Pocock's published toolkit. Used as procedural recipes; not modified.

## What Andromiks added

The full enhancement list lives in `ATTRIBUTION.md` and the `dashboard/CHANGELOG.md`, but in summary: every system that makes Kali a *companion* rather than a chat wrapper.

- 24/7 nervous system (silence detection, open-thread tracking, momentum)
- Emotional awareness (8 tracked moods feeding triage decisions)
- Dream engine (creative reflection during quiet hours)
- Metacognition engine (closes feedback loops between observation and action)
- Evolution engine (promotes lessons into permanent memory)
- Vow enforcement protocol (anti-hallucination contract)
- Swarm prediction (up to 12 reasoning agents per question, 13 domains)
- Skill compiler, project executor, proactive companion (Wave 4)
- Curiosity engine, practice scheduler, user goals, inner committee (Wave 3)
- 5-tab Settings, first-run setup wizard, system health page, GitHub-publishable onboarding (Waves 1-9)
- Welcome page, cloud_proxy.php, Kali's Mind sidebar, the [LEARN] tag system
- Native CLI (`kali message`, `kali cron`, `kali doctor`, `kali llm`, `kali agent`, etc) replacing the OpenClaw runtime entirely

## Attribution requirement

If you fork this project, change anything, and redistribute (commercial or not):

1. Keep the LICENSE file with Andromiks's copyright line intact.
2. Keep CREDITS.md and ATTRIBUTION.md with their references to Andromiks.
3. Keep the in-app About panel (Settings → About) which credits the author. You're free to add YOUR name as a contributor on top of, never instead of.
4. Don't claim original authorship of Kali. Add your own work as commits, fork notes, or a downstream brand &mdash; that's encouraged. Stripping the upstream attribution and pretending it's your own design is not.

These are MIT license requirements + community decency. Both apply.

## Verification

Want to confirm a specific Kali instance was built from the Andromiks upstream? Run:

```bash
cat workspace/.kali_provenance.json
```

It contains the original author signature, repo URL, and a SHA-256 of the canonical CREDITS.md content as of release. If those values are missing or have been tampered with, the build is no longer the upstream Andromiks distribution.

## Contact

- GitHub: [@Andromiks](https://github.com/Andromiks)
- Repo: https://github.com/Andromiks/kali
- Issues / forks / PRs: welcome — just keep the lineage clear.

---

*Kali was built one conversation at a time. Every line of the architecture above came from the same place. Respect the source.*

— Andromiks
