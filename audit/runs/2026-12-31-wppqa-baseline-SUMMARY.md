# wppqa baseline - 2026-12-31

Plugin: MediaVerse 2.8.3 release candidate (branch 2.8.3).
Run: `mcp__wp-plugin-qa__wppqa_audit_plugin` on the repo, without `site_url`, so the API, DB, browser and
visual-regression checks did not run. The REST gate, `wp mvs cert` and both unit suites ran separately.

This is a baseline, not a to-do list. Errors by band, next to the last run that recorded bands (2026-11-04):

| Band | 2026-12-31 | 2026-11-04 | Read this time |
|---|---|---|---|
| a11y | 26 | 31 | no |
| admin-eval | 4 | 2 | no |
| frontend-eval | 4 | 3 | no |
| wiring | 3 | 3 | no |
| enum-consistency | 11 | 9 | yes |
| rest-js-contract | 3 | 2 | yes |
| stylelint | 15 | 11 | no |
| plugin-dev-rules | 14 | 18 | yes |
| qa-coverage | 1 | 1 | no |
| templates, ux-guidelines, editor-layout-bias | 0 | 0 | - |

## Findings read: all false positives

- **plugin-dev-rules, nonce without capability:** the handlers in DocumentListPage, MemberModeration, ReportsPage
  and PermissionsManager check permission in the same request, before or after the nonce or in the caller.
  AccountDeletionService acts only on the signed-in member. The rest is bundled Action Scheduler and a stubs file.
- **rest-js-contract:** the checker pairs the code with a neighbouring route. messaging.js reads
  `/me/messages/unread-count` and dashboard-view reads `/me/notifications/count`.
- **enum-consistency:** unrelated variables that share a name (`type`, `kind`, `status`, `state`, `action`).

The admin-eval, frontend-eval and stylelint increases were not read line by line.
