# osint-person-search
**Auto-created: 2026-04-25**
**Source: Task #2**

## When To Use
When you need to find a person's digital footprint across social media, forums, and online platforms using a known username. Useful for OSINT reconnaissance, identity verification, or correlating accounts across sites.

## Workflow
1. Run maigret with the target username across all supported sites:
   ```
   maigret <username> --all-sites
   ```
2. Review the output for confirmed accounts (marked with `[+]`) and potential matches.
3. For narrower scope or faster results, omit `--all-sites` or filter by site category:
   ```
   maigret <username> --site-filter "social"
   ```
4. Export results to a report if needed:
   ```
   maigret <username> --all-sites --html maigret_report.html --pdf maigret_report.pdf
   ```

## Notes
- Full `--all-sites` scan takes ~2 minutes; can be much longer for slow or rate-limited sites.
- If timeouts occur, retry without `--all-sites` or use `--timeout 20` to reduce per-site wait.
- Some sites return false positives due to generic error pages; verify `[+]` hits manually when possible.
- Maigret supports multiple usernames in a single run: `maigret user1 user2 --all-sites`.
- Requires `maigret` installed (`pip install maigret`); keep the site database updated with `maigret --update`.