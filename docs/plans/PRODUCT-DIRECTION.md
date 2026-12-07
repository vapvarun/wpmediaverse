# MediaVerse product direction

Owner decisions, 2026-11-30. This is the page that cards, code and QA are judged against. A card is evidence about this page, not the plan itself. Where this page and `audit/manifests` differ, the manifests win and this page is corrected.

MediaVerse is the media engine of the BuddyNext family and a complete media community on its own. It must be complete alone and must never need BuddyNext to work.

## Two modes, one product

MediaVerse always owns the media rules (who may see a file, what may be uploaded, which link a viewer gets). BuddyNext, when present, owns the shell and asks MediaVerse for answers.

| Concern | Standalone | Inside the BuddyNext family | Rule that never changes |
|---|---|---|---|
| Pages and menus | Explore, My Media, Upload, albums, profile media tab | BuddyNext profile, feed and Spaces show MediaVerse media through its tabs and composer | A plugin never rewrites the owner's menu or front page |
| Privacy | Six levels enforced in the query and at the file | BuddyNext asks MediaVerse before it shows a tile; Space privacy comes through the bridge | One privacy model, one answer, everywhere |
| Links to files | Plain link only for public, approved media; signed links for the rest | BuddyNext never mints a URL, it asks at render time | A viewer is never handed a link they may not use |
| Look | MediaVerse tokens with BuddyNext-matching fallbacks | Reads BuddyNext tokens first | Tokens only, never BuddyNext classes |
| Rules a host may add | None needed | Deny-only seams: `mvs_can_upload`, `mvs_can_create_conversation`, `mvs_message_content_check` | A host can only say no, never widen access |
| Notifications, moderation queue | Own bell, own queue | Reactions and mentions reach BuddyNext's bell; held items follow BuddyNext moderation | The data plugin owns the rule and the wording; the host renders it |

No hook, route or response field that BuddyNext reads is renamed or removed without BuddyNext's developer agreeing first.

## Who it serves

A fix is right only if the person it is for would say so.

| Who | Expects | Failure looks like |
|---|---|---|
| Site owner (a few hundred to a few thousand members) | Install, set a few options, members can post, share and message; every rule visible and changeable; stays fast as it grows | A setting that does nothing, a default they did not choose, an empty page with no explanation, a slow grid at scale |
| Member | Upload from a phone, find their media, share with the right people, never expose anything they did not choose | A private photo that leaks, a refusal with a vague error, a button too small to tap, unreadable dark mode |
| Moderator | See held and reported media, decide fast, know it took effect everywhere including the CDN | An approved item that stays hidden, a taken-down item still reachable by link |
| Developer or agency | Stable hooks, REST and templates; an upgrade that does not break their work | A renamed hook, a changed response field, a template override that silently goes stale |
| BuddyNext team | Ask MediaVerse and render the answer; no rule written twice | Two places deciding the same thing and disagreeing |
| Support and QA | One description of how it should behave | Arguing from a card title because nothing says what the plugin is for |
| Pro owner | Scale and revenue features that never take away what Free did | Pro presented as unlocking basic function |

## Principles

1. One door per concern: one place decides, every caller asks it (upload type and size, who may see a file, which URL, whether a file may live on a CDN).
2. Privacy is enforced where the data is read and where the file is served.
3. Free is not a trial. Uploads, albums, social, messaging, moderation, REST and BuddyPress integration are Free. Pro is scale and revenue.
4. Right defaults, every rule visible. A new install works without a decision; a setting never ships doing nothing.
5. Same experience from phone to iPad to desktop, light and dark, LTR and RTL. Touch targets are at least 44px; focus is always visible.
6. Ready for 100,000: every list is paged, counted cheaply and free of per-row queries on day one.
7. Say what we do and what we do not do. A safety check is described as it really works, including what it cannot find.
8. A guest of BuddyNext, never dependent on it. Tokens only for look; deny-only seams for rules.
9. Nothing ships unproven: jobs through the real scheduler, filters against thousands of real files, screens in a real browser, before QA sees them.

## One plugin among many: we do not fight others

Do our own job completely. Where the owner, WordPress or a specialist plugin already decides something, defer to it and stay in our lane.

| Another party already decides | MediaVerse does | MediaVerse never does |
|---|---|---|
| Menus, front page, permalinks, theme settings | Creates its pages and offers them; the owner places them | Rewrite or take over the owner's menu or home page |
| SEO titles, canonical links, meta tags | Stays out unless no SEO plugin is active, and then only through a filter | Print its own tags beside an SEO plugin's, or override them |
| Caching, CDN, optimisation plugins | Sends correct cache headers, never caches what is private, documents what to exclude | Assume it is the only cache, or put per-user content in public HTML |
| Security and firewall plugins | Uses nonces, capabilities and signed links | Bypass them or ask the owner to turn them off |
| Email, SMTP, notification plugins | Sends through WordPress mail and the host notification seam | Ship its own mailer |
| BuddyPress, BuddyBoss, BuddyNext | Integrates through documented hooks and tokens | Remove or replace their hooks, or require them |
| Themes (Reign, BuddyX, block themes) | Reads theme tokens first, scopes every style to its own classes | Ship a global reset, restyle bare buttons, fight the theme layout |
| Other media and gallery plugins | Imports from them on request | Delete or alter another plugin's data |

On every site: assets load only on MediaVerse pages with prefixed names; one quiet admin menu with no selling banners; our own tables and options only; heavy work in the background scheduler; documented filters instead of forks; every release is walked beside the themes and companion plugins customers actually run.

**BuddyBoss (owner, 2026-11-30):** MediaVerse does not support BuddyBoss Platform, but must never fatal on it. `BuddyPressManager::init()` is the one place the BuddyPress integration boots and detects BuddyPress and BuddyBoss (`BP_PLATFORM_VERSION`, filter `mvs_buddyboss_active`). On BuddyBoss the whole BuddyPress integration stays off. Keep new BuddyPress code behind that point or its own `function_exists` / `bp_is_active` gate.

## What we will not build

A request is evidence, not a plan. One customer asking does not make a feature.

- No imports from Instagram, Facebook or Threads (their APIs do not allow photo download). The Flickr importer stays because Flickr allows it.
- No new feature because one customer asked. It becomes a feature only if it fits this direction and would serve many sites; otherwise the answer is a clear no, an existing setting or filter, or a pointer to the right plugin.
- No feature that depends on a platform we do not control.
- No video encoding service for Pro (needs servers and running cost outside a plugin).
- No S3-compatible custom endpoints (Wasabi, Backblaze, MinIO); the four drivers cover what most sites use.
- No translation program now; strings stay translatable and the template stays current.
- No SEO layer for media or files (they carry no SEO fields). Hooks stay so an SEO plugin or developer can add their own.

## A community plugin: every item belongs to a member

Nothing is anonymous. Every upload, album, comment, reaction, report and share has a member as its owner. A visitor may look at what a member made public; looking is not owning. Access is given to people or groups, or the item is public. A separate secret link that bypasses both is not part of the product, so Pro's anonymous document share links are retired (deprecated in 2.8.0 with a notice, removed in a later major version, existing links answering 410). Statistics may count visitors, never attribute content to them.

## Decisions settled

| Topic | Decision |
|---|---|
| SEO output | None. Keep hooks only; add a filter only when one is needed |
| Signed-only delivery | Developer filter `mvs_direct_media_delivery`; no admin switch |
| Moderating new uploads | Never hold uploads by default; they go live at once, a moderator deletes a reported one. AI review and the host filter stay as they are, not extended |
| Audio playlist | Leave as is (auto-advance and click-a-row cover it) |
| Direct messages | No delete-for-me, no push delivery. Chat is a side feature; BuddyNext owns realtime and push (Realtime and Push page, Platform page Webhooks tab). We only keep the `mvs_message_sent` hook stable |
| Anonymous document share links (Pro) | Retire: deprecate in 2.8.0, remove in a later major version |
| Translations | Not now |
| Customer feature requests (per-role file types, Instagram import, separate image/video limits, titles in Pinterest/Flickr layouts, photos in activity replies) | Not built on one customer's demand; the owner may still pick any as a product direction |
| Video encoding service (Pro) | No |
| Competition notifications in the BuddyNext bell (Pro) | Later |
| BuddyPress activity deleted with its media | Keep the photo in the member's library until they delete it from My Media |
| S3-compatible custom endpoints | No |

## How developers, QA and support use this

1. Every card names its theme and the outcome a member or owner gets, in their words, not the code that changes. A card with no outcome is not ready for development.
2. A review asks two questions: does it do what the card says, and does it match the expectation above for that person?
3. A change in behaviour updates this page in the same release, so the page, the changelog and the code never disagree.
4. Support answers from this page first. A report that matches an expectation here is a defect; one that asks for something not here is a request, not a bug.

A bug and a feature request are different things. Bugs go to Bugs, then Ready for Development once reproduced. Feature requests go to the Suggestion List with their theme and stay there unless the owner picks them. Default answer to a bug: fix it, with a test that fails on the old code. Default answer to a request: a clear no, an existing setting or filter, or the right plugin, unless it fits the direction and would serve many sites.

Work that makes the plugin fit this direction (finishing a half-built control, matching an expectation above, working cleanly beside other plugins) is aligned work and can go to Ready for Development like a bug.
