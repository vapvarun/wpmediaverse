# WPMediaVerse: first-hour walk

> The admin's, creator's and member's first hour on a FRESH install.
> QA walks this independently at every cycle start and before every release gate:
> Free only, then Free+Pro, at 1440 and 390, on the theme matrix for front-end steps
> (Twenty Twenty-Five first, then Reign 8.1.2 and BuddyX).
> Standard: `~/.claude/skills/wp-card-qa/references/first-hour-walk.md`.
> Each step passes only when the browser check AND the code-flow trace pass.
> Every escaped defect adds a step or a check line here, tagged `card:<id>`.
> Two community modes, both walked: **no community plugin** (MediaVerse paints its own
> pages) and **BuddyNext active** (BuddyNext owns the member UX; MediaVerse keeps its UI
> only on its own pages, `Plugin::frontend_ui_suppressed()`).

Last confirmed: not yet confirmed by a human (scaffolded 2026-11-29 from the code: `SetupWizard`, `Activator`, `SettingsPage`, `templates/partials/shared-ui-frame.php`)

## Site admin (minutes 0-60)

| # | Step | Where (route / screen) | Must be true | Emails |
|---|---|---|---|---|
| A1 | Activate WPMediaVerse (then Pro, in combo mode) | Plugins | No notice that reads as an error. Activation creates the pages Explore Media, My Media, Upload Media, Explore Documents (`Activator`) and redirects once to the wizard | none |
| A2 | Setup wizard: Welcome, Display, Done | `admin.php?page=mvs-setup` | Welcome names the community this site really runs: "Built into your BuddyNext community", "Works inside your BuddyPress community", or "Works with BuddyNext or BuddyPress when you add a community" when neither is active. Display saves Items Per Page and Default Layout (Grid, Justified rows, List) and the front end uses them | none |
| A3 | First Overview, empty | `admin.php?page=wpmediaverse` | Every card has an empty state, no alarming counts, totals match the data (0 media, 0 reports). Import Demo Data is offered, not forced | none |
| A4 | Settings, every tab | `admin.php?page=mvs-settings`: General, Display, Messages, Storage, AI, Moderation, Mobile App, Webhooks (+ Pro tabs in combo) | Each tab opens with populated defaults. Change the five an owner changes first: max upload size, allowed file types, default privacy, Messages on or off (a hold for new uploads has no setting: a host plugin uses the `mvs_hold_uploads_for_moderation` filter). Each effect shows on Upload Media and in the REST answer | none |
| A5 | Upload limits match the host | Settings > General, Upload Media | The size and type limits shown are WordPress and the server's, not a MediaVerse-only number, and the same on every upload door (card:10554560634, card:10554560613) | none |
| A6 | First upload as the owner, then visitor view | `/upload-media/`, then `/explore-media/` logged out | The item appears once, with the privacy chosen; a private item is absent for the visitor on Explore, the single page, REST `GET /mvs/v1/media` and any file link (card:10554561105) | none |
| A7 | First member arrives and uploads | Users, `/my-media/` | Their upload lists, counts move on Overview; when a host plugin holds new uploads through `mvs_hold_uploads_for_moderation` it waits in the Moderation queue and goes live on approval (card:10554561138); without a host filter it lists at once | per Moderation settings |
| A8 | Owner acts on the member's item: approve, reject, take down | Moderation queue | Rejected or taken-down items vanish from every list, feed and the CDN copy (card:10554561096, card:10554561080) | per Moderation settings |
| A9 | Deactivate and reactivate | Plugins | Pages, media, albums and settings are kept, nothing duplicated (no second set of pages), wizard is not shown again | none |

## Creator: a member who uploads (minutes 0-60)

| # | Step | Where | Must be true | Emails |
|---|---|---|---|---|
| C1 | Becomes a creator: any logged-in member with upload rights (default member role) | `/upload-media/` | The upload form names the size and type limit before a file is sent (card:10554560648) | none |
| C2 | Their My Media, empty and with one item | `/my-media/` | Empty state invites the first upload; after it, the rail count rises by one and the tile shows | none |
| C3 | First upload: image, then an MP4 or .mov phone video | Upload Media | Both accepted when MP4 is allowed; a file over the limit or an empty file gets one clear message on every route (card:10554560654) | none |
| C4 | First album: create it from the upload dialog ("+ Create new album...") and from My Media > Albums ("Create Album") | Upload dialog, My Media | The album holds the item, the cover is an image (never a video), privacy follows the album | none |
| C5 | Replace the file of an item | Edit item | Same type and size checks as a new upload; an empty file is refused with its own message (card:10554560663) | none |
| C6 | Sees only their own items in My Media and the edit dialog | My Media, REST replay `GET /mvs/v1/me/media` as another member | Another member's private items never appear | none |

## Member (minutes 0-60)

| # | Step | Where | Must be true | Emails |
|---|---|---|---|---|
| M1 | Arrives logged out, browses, searches, filters by tag | `/explore-media/` | Only public, published, approved items; search and tag chips work at 390 | none |
| M2 | Registers via the real form | `wp-login.php?action=register` (or BuddyNext's own sign-up when active) | Lands logged in with My Media reachable | WordPress new-user mail |
| M3 | Reacts, comments, favorites, follows | Lightbox, profile | Each action is stored once (double tap is a quiet no-op); a failed save is shown, never looks saved | per notification settings |
| M4 | Core action through to done: their first upload is public and seen by another member | Upload Media, Explore | Visible to the other member in Explore and the feed | none |
| M5 | Every account surface, empty and after activity: My Media tabs (Media, Albums, Collections, Documents in combo), notifications | `/my-media/` | Empty states, counts true, Mark all read works and reports a failure offline (card:10554555654) | none |
| M6 | Cannot see another member's private data | UI and REST replay (`/mvs/v1/media/<id>`, `/mvs/v1/albums/<id>`) as another member and as a guest | 401/403/404, never the item | none |

## BuddyNext present (repeat A1, A6, C2, M4, M5 with BuddyNext active)

| # | Step | Must be true |
|---|---|---|
| B1 | Wizard Welcome | Reads "Built into your BuddyNext community" |
| B2 | Member media pages | BuddyNext's profile Media tab renders through the `mvs/v1` REST API; MediaVerse's own front-end CSS/JS is not loaded on BuddyNext or non-MediaVerse pages (`mvs_buddynext_active`), and still loads on the MediaVerse pages |
| B3 | Messages | With Messages on, BuddyNext reads the `messaging` service; with it off, no chat routes register and BuddyNext shows no messaging |

## Break it (every step above that sends a request)

Run each request under: connection dropped, a 502 HTML page, a slow answer, a
double submit, and a real server refusal. The bar: a calm message, never browser
or parser words, nothing half-done.

| Step | Request (route) | Dropped | 502 page | Slow | Double | Refusal |
|---|---|---|---|---|---|---|
| A2 | wizard POST `mvs_wizard_step` | | | | | |
| A4 | settings save (`options.php`) | | | | | |
| C3 | `POST /mvs/v1/media` | | | | | |
| C4 | `POST /mvs/v1/albums`, `POST /mvs/v1/albums/<id>/items` | | | | | |
| C5 | replace file (`POST /mvs/v1/media/<id>`) | | | | | |
| M3 | `POST /mvs/v1/media/<id>/reactions`, `POST /mvs/v1/media/<id>/comments` | | | | | |
| M5 | mark all notifications read | | | | | |

## Decided (not bugs)

| Behaviour | Decision | Who / when |
|---|---|---|
| Public reads (`GET /mvs/v1/media`, `/albums`, `/tags`, `/tags/cloud`) answer a guest | Public, published, approved content is meant to be browsable logged out | product rule (`OpenToAllRule`) |
| With BuddyNext active, MediaVerse paints no UI outside its own pages | BuddyNext owns the community UX | `Plugin::frontend_ui_suppressed()` |

## Escapes (every miss adds a line)

| Card | Step | Check that would have caught it |
|---|---|---|
| 10554560613 | A5, C3 | Upload with `privacy=dm` obeys the owner's type and size limits |
| 10554560663 | C5 | Replace runs the same admission check as a new upload |
| 10554560654 | C3 | Over-limit and empty file give one clear message on every route |
| 10554561105 | A6 | A non-public item never gets a plain file link |
| 10554561096, 10554561080 | A8 | Rejected, held, flagged or now-private items leave the CDN |
| 10554555654 | M5 | Mark all read offline shows an error |
