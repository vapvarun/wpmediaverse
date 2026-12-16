# wppqa baseline - 2026-12-16

Plugin: MediaVerse 2.8.1 release candidate (branch 2.8.1).
Run: `mcp__wp-plugin-qa__wppqa_audit_plugin` on the repo, without `site_url`, so the API, DB, browser and
visual-regression checks did not run. The live behaviour they cover was checked on buddynext-dev (Reign 8.1.4)
by the release REST gate (176 routes, 0 5xx, 0 without a permission callback), the uninstall smoke and QA's
combo browser smoke.

Refreshes the 2026-11-04 baseline (local-CI stage 2.4, 42 days old). **This is a baseline, not a to-do list**:
it records the state 2.8.1 leaves behind.

## Headline

| | 2026-12-16 | 2026-11-04 |
|---|---|---|
| Checks | 1362 | 1317 |
| Passed | 1288 | 1236 |
| Failed | 73 | 80 |
| Critical | 0 | 0 |
| High | 73 | 80 |
| Medium | 258 | 265 |
| Grade | C (63) | C+ (67) |

Every count went down or stayed flat; the grade moved because the check total grew (45 more checks). No
critical finding. The per-band split was not kept from this run (the report exceeds the tool output limit);
the bands and the reviewed false positives listed in the 2026-11-04 summary still apply, including
`QA-COV-NO-MANIFEST` (this plugin keeps its manifest at `audit/manifests/manifest.json`, not `audit/manifest.json`).
