# Continue here (handoff, 2026-11-30)

Read this first in a new terminal. State after the 2.7.1 release.

## State

| Item | Value |
|---|---|
| Free 2.7.1 | Tag `v2.7.1` = `main` 600506f4 (PR 89). Re-rolled the same day for the BuddyBoss fatal. Zip sha256 `bc16dd54f5f1f6cb1d23078e9a5096ba6efa14e7b54f0aa268dd17154a1dbedb`. Signed, store slug `mediaverse`, published |
| Pro 2.7.1 | Tag `v2.7.1` = dc18c897 (PR 37). Zip sha256 `ba843c4f...`. Store slug `mediaverse-pro` |
| QA | Verdict GO on the re-roll (BuddyBoss Media on/off, plain BuddyPress 14.5.7, Free alone, BuddyNext combo). Report: `~/Documents/sites/buddynext/reports/mv271/BBX-REPORT.md` |
| Zips and build output | `~/work-artifacts/keep/mediaverse-271-release-bb-fix/` (Free), earlier builds `mediaverse-271-release-b*` |
| Next version | 2.8.0 (Free + Pro, one release, branch `2.8.0` in both repos): [2.8.0-PLAN.md](2.8.0-PLAN.md) |
| Direction | [PRODUCT-DIRECTION.md](PRODUCT-DIRECTION.md) |

## Still open (not done)

1. QA's manual green tick on the Slack release posts (channel C01MN2298JW). The customer changelog publish waits for it (`wbcom-services` skill).
2. `SIGNED-PRODUCTS.md` rows once the store has the zips.
3. Docs hub rebuild (`wbcom-documentation`).
5. For BuddyNext, after its 1.3.1 ships (BuddyNext development is on hold until then, owner 2026-12-07). MediaVerse 2.8.0 changed what BuddyNext reads: chat types now follow the owner's Allowed File Types (`MessagingController::allowed_attachment_types()`, signature unchanged); `/messages/upload` now applies the captured video poster itself, so BuddyNext's `WPMediaVerseBridge::stage_chat_poster()` is redundant and can go; the avatar limit is `ProfileService::avatar_max_size()` (BuddyNext keeps its own 4 MB); `/app/config` has `uploads.{media,chat,avatar}`. Until then QA's BuddyNext regression on buddynext.local is the check. Also from 10553848828: BuddyNext's `MediaRenderer.php` (~line 333) renders feed photos as a plain `<img src=thumb_large>`, so one missing size breaks the feed photo while MediaVerse's own grids (`<picture>` with WebP, srcset) survive it; give it the same `<picture>`/srcset fallback. From 10581305759: BuddyNext's DM compose modal shows **New group** when the member's plan has no group messages (`templates/parts/dm-compose-modal.php:46`, `MessagesData::groups_enabled()` answers only "is MediaVerse Pro active"), and BuddyNext Pro refuses after the pick (`EntitlementGates::gate_group_dm`). MediaVerse 2.8.0 now owns the door: hook `mvs_can_create_group` with `EntitlementRegistry::can( $user_id, 'messaging.group_dm' )` and read `\WPMediaVerse\Messaging\MessagingController::can_create_group( get_current_user_id() )` for `groupsEnabled`; the comment in `gate_group_dm` saying MediaVerse has no such filter is then out of date. From 10571745960: on the Plugins screen MediaVerse's licence-activation failure now prints in its own plugin row (`PresetActivation::render_plugin_row_notice()`, `after_plugin_row_*`), not as a top notice; BuddyNext's `includes/Core/PresetActivation.php` still prints its near-identical notice at the top there, so give it the same row treatment and the two never stack. From 10023716252: `GET /mvs/v1/me/messages/unread-count` now answers `{ unread, requests }`; `requests` is the number of pending message requests (requests never count in `unread`). MediaVerse's own chat shows it on the Requests tab and labels each pending row "Request"; BuddyNext's `templates/messages/list.php`, `requests.php` and `parts/dm-rail.php` can read the same field instead of loading the requests tab to count it. The docs said the response was `{ count }`, which was never true. From 10555804096: BuddyNext's own avatar upload route does not call MediaVerse's `ImageGuard` (`\WPMediaVerse\Core\ImageGuard`, the upload content check that refuses PHP-tag payloads and absurd JPEG segment counts). It re-encodes to WebP, so no payload reaches disk today, but if that route ever stores the original, run the file through `ImageGuard::carries_php_tag()` and `ImageGuard::has_too_many_segments()` first.
4. Cleanup only when the owner says: the mv271 Docker test data (BuddyBoss 3.8.1 is installed but deactivated there), Bunny test objects, QA seed data.

## Release procedure (what 2.7.1 used)

1. Build with `bin/build-release.sh` (needs a smoke report newer than the last source commit; deactivate BuddyBoss on the test site first, its notices fail the uninstall smoke). Env: `MVS_WP`, `MVS_SITE_URL`, `MVS_LOGIN_PARAM=autologin=1`, `MVS_UNINSTALL_WP`.
2. Pristine Docker install of the built zips (Free + Pro).
3. Merge the release PR (needs the owner's yes), tag, create the release as a draft with the zip, sign it, then publish:
   `~/.claude/skills/wp-plugin-release/scripts/sign-release.sh <org/repo> vX.Y.Z <store-slug> <zip>` (store slugs `mediaverse`, `mediaverse-pro`; repo `wpmediaverse`).
4. Release body = readme bullets + known-for-next list + cross-link to the pair + `Full changelog:` URL from `node ~/code/wbcom-services/scripts/changelog-url.mjs <org/repo>`.
5. Slack: one new top-level message per product in `#ready-for-release` (C01MN2298JW), pair posted together. Never retag or release without the owner's word.
6. GitHub Actions are off on both repos; run the checks locally. Free `main` is protected but needs 0 approvals.

## Test environment (recreate, it lives in a scratchpad)

- Unit tests: MySQL container `mvs-test-db` (mysql:8.0, root/root, DB `wordpress_test`, 127.0.0.1:33307), then `bin/install-wp-tests.sh` and set `WP_TESTS_DIR`. `MVS_TEST_NO_PRO=1` runs Free alone. Baseline: 1105 tests, 0 failures.
- Docker site for browser and release builds: `mv271` at http://localhost:8941 (containers `mv271-wpcli-1`, `mv271-wordpress-1`, `mv271-db-1`, compose file was in the session scratchpad). Rebuild from `bin/` or `~/work-artifacts/docker-smoke/` if missing. Browser tests run on Reign 8.1.2.
- Never write to buddynext.local; use Docker.

## Rules that bite (owner)

- Verify the root cause in code; add a test that fails on the old code.
- Free and Pro paired. No attribution or co-author lines on commits (verify with `git log -1 --format=%B`).
- Strings translatable; no em-dashes anywhere.
- No new DB table, column or option without the owner's yes.
- BuddyNext uses MediaVerse as its media source: never rename or remove a hook, route or field it reads.
- Cards are evidence, not the plan. Bug and feature request are different things. Do not over-cook.
- Lessons from 2.7.1: independent QA found real bugs in four builds (cloud take-down job lost its arguments under Action Scheduler; the image PHP-tag guard refused real camera photos twice; a GIF memory blowup). Test jobs through the real scheduler and test content filters against thousands of real files before QA.

## Basecamp

Project 46336461 (BuddyNext board; MediaVerse cards live here). Use the CLI, not curl: `basecamp cards list|create|update|move --in 46336461`, `basecamp comments create <id> - --in 46336461 < file`. Move by column id, not title. Ready for Development holds the 2.8.0 cards; Ready for Testing is where a dev puts a fix, only QA moves cards to Done.
