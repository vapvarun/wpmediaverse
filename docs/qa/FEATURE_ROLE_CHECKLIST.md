# WPMediaVerse (MV) - Feature x Role checklist (release-gate pre-check)

> Run BEFORE the first-hour journey (`docs/qa/FIRST_HOUR.md`). Pair: WPMediaVerse 2.6.4 (Free) + WPMediaVerse Pro 2.6.4.
> Every route, URL, option, table and class below was grepped in source on the 2.6.4 branch. Anything not confirmed says UNVERIFIED.
> Oracles: `audit/ROLE_MATRIX.md` (allow/deny), `docs/qa/CORE_PATHS.md`, `docs/qa/OWNER_INVENTORY.md`, `OWNER_INVENTORY-pro.md`.
> The manifests (`audit/manifests/*.json`, summary says 2.5.0) are stale: the REST table was rebuilt from them and spot-checked against source; `GET /mvs/v1/media/{id}/spaces` (MediaController.php:296) is missing from the manifest.

Legend. Roles: VIS = visitor (logged out), MEM = member/viewer (a second subscriber who does NOT own the item), CRE = creator/uploader (item or conversation owner), MOD = moderator (editor role, caps `moderate_mvs_media`), ADM = site admin.
Mode: Standalone = BuddyNext deactivated; With-BuddyNext = BuddyNext (BN) active; Pro = needs WPMediaVerse Pro. Gate: G = run at the release gate, S = full pass only.
REST base: `/wp-json/mvs/v1/` (Free) and `/wp-json/mvs-pro/v1/` (Pro). Personas come from `docs/qa/qa-config.json` (`journey_owner`, `journey_other`, `journey_editor`, `journey_reporter`, `journey_blocker`, `journey_blocked`; admin = user ID 1).

---

## 0. Gate subset (target 45-60 minutes)

### 0.1 Pre-flight (10 minutes, once)

1. Standalone lane: deactivate BuddyNext, BuddyNext Pro and any BuddyPress. Activate `wpmediaverse` and `wpmediaverse-pro` only. Fresh DB preferred (`bash bin/qa-fixtures.sh` creates the personas; confirm the 10 logins in `qa-config.json` exist).
2. With-BN lane: second pass with `buddynext` active (and `buddynext-pro` for the group DM plan checks). Do the lane-tagged rows only.
3. Users per role: anonymous (private window), `journey_owner` (creator), `journey_other` (member/viewer), `journey_editor` (moderator), `journey_reporter`, admin (`?autologin=1`). Use `?autologin=<login>`; use a separate browser context per role.
4. `WP_DEBUG` and `WP_DEBUG_LOG` on; read `wp-content/debug.log` after each role. Any notice from MV code is a FAIL.
5. Mail capture with bodies (mu-plugin on `pre_wp_mail` writing each message to a file). Subjects-only logs are not enough.
6. REST calls: from the logged-in browser console use `fetch(url,{headers:{'X-WP-Nonce':nonce}})` with the nonce from `GET /wp-json/mvs/v1/auth/nonce`; or curl with an Application Password. Record status code and body code.
7. Fixtures (keep in `~/work-artifacts/scratch/mv-fixtures/`): `ok.png` (~100 KB), `big.png` (> 2 MB), `clip.mp4` (a few seconds, H.264), `tone.wav` (1 s, audio/wav), `note.mp3`, `fake.png` (a text file renamed .png), `doc.pdf`.
8. Note current `Settings > General > Max Upload Size` (`mvs_max_upload_size`, default 104857600) so it can be restored after rows that change it.
9. Pages exist: `/explore-media/`, `/my-media/`, `/upload-media/` (options `mvs_page_explore`, `mvs_page_dashboard`, `mvs_page_upload`).

### 0.2 Runnable list (G rows, in execution order)

| # | ID | Est. min |
|---|---|---|
| 1 | FEAT-SETUP-ADM-01 | 2 |
| 2 | FEAT-SETUP-ADM-03 | 2 |
| 3 | FEAT-SETUP-ADM-04 | 2 |
| 4 | FEAT-SETUP-MEM-01 | 1 |
| 4b | FEAT-SETUP-ADM-06 | 2 |
| 5 | FEAT-UPLOAD-CRE-01 | 2 |
| 6 | FEAT-UPLOAD-CRE-03 | 2 |
| 7 | FEAT-UPLOAD-CRE-04 | 1 |
| 8 | FEAT-UPLOAD-CRE-05 | 3 |
| 9 | FEAT-UPLOAD-VIS-01 | 1 |
| 10 | FEAT-UPLOAD-MEM-01 | 1 |
| 11 | FEAT-EXPLORE-VIS-01 | 2 |
| 12 | FEAT-EXPLORE-VIS-02 | 1 |
| 13 | FEAT-PRIV-CRE-01 | 2 |
| 14 | FEAT-PRIV-MEM-01 | 2 |
| 15 | FEAT-PRIV-VIS-01 | 1 |
| 16 | FEAT-PLAYER-MEM-01 | 2 |
| 17 | FEAT-ALBUM-CRE-01 | 2 |
| 18 | FEAT-ALBUM-MEM-01 | 1 |
| 19 | FEAT-SOCIAL-MEM-01 | 2 |
| 20 | FEAT-SOCIAL-VIS-01 | 1 |
| 21 | FEAT-CHAT-CRE-01 | 2 |
| 22 | FEAT-CHAT-MEM-01 | 2 |
| 23 | FEAT-CHAT-MEM-02 | 2 |
| 24 | FEAT-CHAT-CRE-03 | 3 |
| 25 | FEAT-CHAT-CRE-04 | 2 |
| 26 | FEAT-CHAT-MEM-03 | 2 |
| 27 | FEAT-CHAT-CRE-06 | 2 |
| 28 | FEAT-CHAT-CRE-08 | 3 |
| 29 | FEAT-PRO-CRE-01 | 3 |
| 30 | FEAT-PRO-MEM-01 | 2 |
| 31 | FEAT-MOD-MEM-01 | 2 |
| 32 | FEAT-MOD-MOD-01 | 3 |
| 33 | FEAT-MOD-MEM-02 | 1 |
| 34 | FEAT-NOTIF-CRE-01 | 2 |
| 35 | FEAT-NOTIF-ADM-01 | 3 |
| 36 | FEAT-SET-ADM-01 | 2 |
| 37 | FEAT-SET-MEM-01 | 1 |
| 38 | FEAT-PROFILE-MEM-01 | 2 |
| 39 | FEAT-BN-CRE-01 | 3 |
| 40 | FEAT-BN-MOD-01 | 3 |
| 41 | FEAT-REG-01 to FEAT-REG-10 (section 20) | 10 |

Estimated total: about 85 minutes if every row is run cold; batching by role (one browser context per role, all REST rows in one console session) brings it to 50-60 minutes. If the budget slips, run With-BuddyNext rows only on the BN lane and Standalone rows only on the standalone lane.

### 0.3 Result table (fill at the gate)

| Item | Standalone | With-BuddyNext | Evidence (screenshot / response / log line) |
|---|---|---|---|
| Pre-flight complete, debug.log clean | | | |
| Setup + activation (SETUP G rows) | | n/a | |
| Upload + rejection (UPLOAD G rows) | | | |
| Explore + privacy + single (EXPLORE/PRIV G rows) | | | |
| Albums, social (ALBUM/SOCIAL G rows) | | | |
| Chat + group DM + unread (CHAT/PRO G rows) | | | |
| Moderation + notifications (MOD/NOTIF G rows) | | | |
| Settings + profile (SET/PROFILE G rows) | | | |
| BuddyNext integration (BN G rows) | n/a | | |
| Regression rows FEAT-REG-01..10 | | | |
| Overall | PASS / FAIL | PASS / FAIL | |

Any single FAIL in a G row blocks the release; file a grouped Bugs card with repro, expected vs actual, root cause `file:line`.

---

## 1. Setup wizard and activation

Source: `includes/Admin/SetupWizard.php` (slug `mvs-setup`, 3 steps: Welcome, Display, Done; no presets), `Core\Plugin::maybe_redirect_after_activation`, `Core\Activator`.

### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SETUP-ADM-01 | Activate MV on a fresh site from Plugins | Redirect to `/wp-admin/admin.php?page=mvs-setup`; no PHP notice; no error-styled admin notice. Not redirected on bulk activate, WP-CLI or AJAX. | Browser: Plugins > Activate; read debug.log | Standalone | G |
| FEAT-SETUP-ADM-02 | Welcome step content | Four bullets; last bullet reads "Built into your BuddyNext community" with BN active, "Works inside your BuddyPress community" with BP only, else "Works with BuddyNext or BuddyPress when you add a community". "Skip setup" goes to `?page=wpmediaverse` | Browser at `?page=mvs-setup` | Standalone, With-BuddyNext | S |
| FEAT-SETUP-ADM-03 | Display step: choose 24 per page and "Justified rows", Continue | Lands on `?page=mvs-setup&step=done`; options saved. Fresh install preselects 12 | `wp option get mvs_items_per_page` = 24; `wp option get mvs_thumbnail_style` = original | Standalone | G |
| FEAT-SETUP-ADM-04 | Done step | "Visit Explore Page" opens `/explore-media/`, "My Dashboard" opens `/my-media/`; "Go to Overview" sets `mvs_setup_complete` and lands on `?page=wpmediaverse`; "Add demo content" shows only when no published media | Browser + `wp option get mvs_setup_complete` | Standalone | G |
| FEAT-SETUP-ADM-05 | Pages created by activation | Pages `explore-media`, `my-media`, `upload-media` exist and are published; options `mvs_page_explore`, `mvs_page_dashboard`, `mvs_page_upload` point at them. `explore-document` is created only when Activator decides documents are needed (`documents_page_needed`) | `wp post list --post_type=page --fields=ID,post_name,post_status`; `wp option get mvs_page_explore` | Standalone | S |
| FEAT-SETUP-ADM-06 | Deactivate then reactivate MV | Nothing lost: pages, options, tables (`mvs_media_index` row count unchanged), no duplicate pages | `wp db query "SELECT COUNT(*) FROM wp_mvs_media_index"` before and after; page list | Standalone | G |
| FEAT-SETUP-ADM-07 | Demo import from Overview (`mvs_import_demo_data` AJAX) then cleanup (`mvs_cleanup_demo_data`) | Demo media appear in Explore; cleanup removes all of it; `mvs_demo_seeded` option set after import | Overview card; `wp option get mvs_demo_seeded` | Standalone | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SETUP-MEM-01 | NEGATIVE: subscriber opens `/wp-admin/admin.php?page=mvs-setup` | WordPress "not allowed" screen, no wizard | Browser as `journey_other` | Standalone | G |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SETUP-VIS-01 | NEGATIVE: logged out, open `/wp-admin/admin.php?page=mvs-setup` | Redirect to wp-login.php | Browser, private window | Standalone | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SETUP-MOD-01 | NEGATIVE: editor opens the setup page | Denied (page registered with `manage_options`, ROLE_MATRIX wp-admin table) | Browser as `journey_editor` | Standalone | S |

---

## 2. Upload (types, size limits, processing, rejection messages)

Source: `REST/Controller/MediaController.php` (POST `/mvs/v1/media`, multipart field `file`, 201), `Services/UploadService.php`, `Admin/Settings/GeneralSettingsRegistrar.php`. Front end: `/upload-media/`, shortcode `[mvs_upload]`, block `media-upload`.

### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-UPLOAD-CRE-01 | Zero-config: as `journey_owner` open `/upload-media/`, pick `ok.png`, submit | Succeeds; item appears at `/explore-media/` (default privacy), no settings touched | Browser; `SELECT media_id,status,privacy,moderation_status FROM wp_mvs_media_index ORDER BY media_id DESC LIMIT 1` | Standalone | G |
| FEAT-UPLOAD-CRE-02 | REST upload: `POST /mvs/v1/media` multipart `file=ok.png` | 201 with the new item | Console fetch with nonce | Standalone | S |
| FEAT-UPLOAD-CRE-03 | Allowed-types matrix with default settings: upload `ok.png`, `clip.mp4`, `note.mp3`, `tone.wav` | PNG, MP4, MP3 accepted. WAV: default allowed list is `image/jpeg,png,gif,webp,video/mp4,webm,audio/mpeg,ogg` so WAV is refused with 400 "This file type is not allowed." Record the actual result (WAV is not in the picker either: `Sanitizers::KNOWN_FILE_TYPES`) | Browser + REST body | Standalone | G |
| FEAT-UPLOAD-CRE-04 | NEGATIVE: upload `fake.png` (text renamed) and `doc.pdf` | 400, message shown in the UI (not a blank failure). Messages seen in source: "This file type is not allowed." / "This file extension is not allowed." Check the UI shows the text | Browser + REST body | Standalone | G |
| FEAT-UPLOAD-CRE-05 | Size limit: Settings > General > Max Upload Size = 1 MB, upload `big.png` (> 2 MB) | 400 "File exceeds the maximum upload size of 1 MB." shown in the UI. THEN restore `mvs_max_upload_size` to its noted value (default 104857600) and confirm | `wp option get mvs_max_upload_size` before/after | Standalone | G |
| FEAT-UPLOAD-CRE-06 | Empty file | 400 "That file is empty. Try selecting it again." | Upload a 0-byte file | Standalone | S |
| FEAT-UPLOAD-CRE-07 | Duplicate detection (`mvs_duplicate_action` = skip) then upload `ok.png` twice | Second upload 409 "This file has already been uploaded."; with `warn` it is allowed with a warning; with `allow` no check. Restore the setting | REST body; option value | Standalone | S |
| FEAT-UPLOAD-CRE-08 | Privacy picker: `mvs_allow_user_privacy` on shows a privacy choice; off forces `mvs_default_privacy` | New item `privacy` column matches | `SELECT privacy FROM wp_mvs_media_index ...` | Standalone | S |
| FEAT-UPLOAD-CRE-09 | GPS strip (`mvs_strip_exif` on): upload a JPEG with GPS EXIF | GPS tags absent from the stored file, camera tags kept | `exiftool` on the file under uploads | Standalone | S |
| FEAT-UPLOAD-CRE-10 | Fair-use limit (`mvs_storage_limit_mb`, per-user meta of the same name overrides): set 1 MB, upload `big.png` | Refused with the limit message (StorageLimitService). Exact REST status for media upload UNVERIFIED (chat attachment path returns 413). Restore to 0 | Option/REST body | Standalone | S |
| FEAT-UPLOAD-CRE-11 | Video processing: upload `clip.mp4` | Item becomes playable on its single page; poster generated (PosterService); status not stuck in processing | Single page `/media/<slug>/`; `mvs_media_index.status` | Standalone | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-UPLOAD-MEM-01 | NEGATIVE: `journey_other` calls `PUT /mvs/v1/media/{journey_owner item id}` and `DELETE` | 403 (owner_or_refuse) or 404; item unchanged | Console fetch; DB row unchanged | Standalone | G |
| FEAT-UPLOAD-MEM-02 | NEGATIVE: `POST /mvs/v1/media/{id}/replace` on another member's item | Refused (403/404) | Console fetch | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-UPLOAD-VIS-01 | NEGATIVE: logged out `POST /mvs/v1/media` with a file | 403 `mvs_forbidden` ("You do not have permission to upload media.") - note ROLE_MATRIX says 401 for REST writes; this route returns 403 (MediaController.php:1993) | curl without cookie | Standalone | G |
| FEAT-UPLOAD-VIS-02 | NEGATIVE: logged out open `/upload-media/` | Redirect to login (or login prompt), no upload form | Browser | Standalone | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-UPLOAD-MOD-01 | Editor edits another member's item (`edit_others_mvs_media`) | 200 and change persisted | PUT `/mvs/v1/media/{id}` as `journey_editor` | Standalone | S |
### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-UPLOAD-ADM-01 | Allowed File Types picker: untick `video/mp4`, save | `mvs_allowed_file_types` CSV loses it; MP4 upload then refused 400; re-tick restores. Picker offers 8 types | Settings > General; `wp option get mvs_allowed_file_types` | Standalone | S |
| FEAT-UPLOAD-ADM-02 | "Who can upload media" (`mvs_upload_roles`): untick subscriber, save | `journey_other` `POST /mvs/v1/media` returns 403 `mvs_forbidden`. Restore after | Console fetch | Standalone | S |

---

## 3. Explore, media library, single page, shortcodes and blocks

Source: `templates/explore.php`, `templates/media-single.php`, `Core\TemplateLoader` rewrites (`/media/`, `/media/<slug>/`, `/media/@<user>/`), shortcodes `mvs_gallery`, `mvs_explore_feed`, `mvs_member_photos`, blocks `media-grid`, `explore-feed`, `member-photos`. Admin: `?page=mvs-media` (All Media).

### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-EXPLORE-VIS-01 | Logged out open `/explore-media/` | Only `public` items listed; no private or members-only item; no PHP notice | Browser; compare with `SELECT media_id,privacy FROM wp_mvs_media_index` | Standalone | G |
| FEAT-EXPLORE-VIS-02 | NEGATIVE: logged out `GET /mvs/v1/media/{id}` for a `private` item | 404 `mvs_not_found` (existence not leaked) | curl | Standalone | G |
| FEAT-EXPLORE-VIS-03 | Members-only mode: turn on `mvs_members_only` (Settings > General "Only logged-in members can see WP MediaVerse"), then logged out open `/explore-media/` and `GET /mvs/v1/media` | Redirect to login; API refuses. Restore after | Browser + curl | Standalone | S |
| FEAT-EXPLORE-VIS-04 | Single page of a public item `/media/<slug>/` | Renders, share/report controls present only per capability | Browser | Standalone | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-EXPLORE-MEM-01 | Explore pagination, filter and sort at 1440 and 390 | Grid pages via pagination (items per page = `mvs_items_per_page`), no horizontal scroll at 390, filters usable | Browser; `document.documentElement.scrollWidth <= innerWidth` | Standalone | S |
| FEAT-EXPLORE-MEM-02 | Tag cloud: `GET /mvs/v1/tags/cloud` and the Explore tag cloud | 200; tag click filters the feed | curl + browser | Standalone | S |
| FEAT-EXPLORE-MEM-03 | Feed API `GET /mvs/v1/feed` and `GET /mvs/v1/users/{id}/activity` | 200 public data; private items of others absent | curl as member | Standalone | S |
### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-EXPLORE-CRE-01 | `/my-media/` dashboard empty then with one item; sections `/my-media/albums/`, `/my-media/collections/`, `/my-media/favorites/`, `/media/edit-profile/` | Empty states sensible, counts match DB, only own items. `GET /mvs/v1/me/media` returns only own | Browser; `SELECT COUNT(*) ... WHERE post_author=<id>` | Standalone | S |
| FEAT-EXPLORE-CRE-02 | Edit title/description and delete an own item from the dashboard | Persisted; delete removes row and files (cleanup runs via Action Scheduler `mvs_cleanup_media_files`) | DB row; uploads folder | Standalone | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-EXPLORE-MOD-01 | Editor sees a `private` item of another member | Visible (elevated bypass in ROLE_MATRIX) | Browser as `journey_editor` | Standalone | S |
### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-EXPLORE-ADM-01 | `?page=mvs-media` (All Media) list: filter, bulk action (`POST /mvs/v1/media/bulk`) | Pagination works at 1000+ rows (seed with WP-CLI before release); bulk delete/privacy applies to selection only | Browser; DB | Standalone | S |
| FEAT-EXPLORE-ADM-02 | Shortcodes render: `[mvs_gallery]`, `[mvs_explore_feed]`, `[mvs_member_photos]`, `[mvs_player]`, `[mvs_stats]`, `[mvs_dashboard]`, `[mvs_upload]`, `[mvs_album]`, `[mvs_collection]` on a test page; blocks `media-grid`, `explore-feed`, `member-photos` in the editor | Each renders without notices on the default theme and one community theme | Browser | Standalone | S |

---

## 4. Albums and collections

Source: CPT `mvs_album` (slug `album`) and `mvs_collection` (slug `collection`), `REST/Controller/AlbumController.php`, `CollectionController.php`, templates `album.php`, `collection.php`. Pro adds `GET|POST /mvs-pro/v1/media/{media_id}/collections` and smart-collection rules (`PUT /mvs/v1/collections/{id}/rules`).

### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-ALBUM-CRE-01 | Create an album, add two items, set cover, reorder | `POST /mvs/v1/albums` 201; `POST .../items` adds; `PUT .../cover`; `PUT .../reorder` persists order | Console fetch; `mvs_album_items` rows | Standalone | G |
| FEAT-ALBUM-CRE-02 | Remove an item and delete the album | `DELETE .../items/{media_id}` removes only the link; media itself stays | `mvs_album_items`; `mvs_media_index` | Standalone | S |
| FEAT-ALBUM-CRE-03 | Create a collection `POST /mvs/v1/collections` and add rules | Collection lists matching items (`GET /mvs/v1/collections/{id}/items`) | Console fetch | Standalone | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-ALBUM-MEM-01 | NEGATIVE: `journey_other` calls `POST /mvs/v1/albums/{owner album}/items`, `DELETE /mvs/v1/albums/{id}` | 403 (update/delete permission check); album unchanged | Console fetch | Standalone | G |
| FEAT-ALBUM-MEM-02 | NEGATIVE: open another member's private album `/album/<slug>/` | Not visible (follows item privacy) | Browser | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-ALBUM-VIS-01 | NEGATIVE: logged out `POST /mvs/v1/albums`; `GET /mvs/v1/collections` | Create refused (401/403); collections list refused (logged-in check, 401) | curl | Standalone | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-ALBUM-MOD-01 | Editor edits another member's album | Allowed (elevated) | Console fetch as editor | Standalone | S |
### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-ALBUM-ADM-01 | wp-admin Albums and Collections lists (CPT menus under WPMediaverse) open and paginate | No `wp/v2` REST route for these CPTs (2.6.1 change): `GET /wp-json/wp/v2/mvs_album` is 404 | Browser; curl | Standalone | S |

---

## 5. Video / audio player and documents

Source: `[mvs_player]`, block `media-player`, `media-single.php`; documents: `templates/documents.php`, `/explore-document/`, `?page=mvs-documents`, Pro `DocumentController` (`/mvs-pro/v1/documents*`, `/folders*`, `/drives`). Pro video: `/mvs-pro/v1/media/{id}/chapters`, `/resume`, `/captions*`.

### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PLAYER-MEM-01 | Play an uploaded MP4 and MP3 on the single page | Plugin player loads, plays, seek and volume work; no console errors; mobile 390 usable | Browser + console | Standalone | G |
| FEAT-PLAYER-MEM-02 | Signed URL: `GET /mvs/v1/media/{id}/signed-url` then open the returned URL | 200 and media bytes; same URL after expiry or with altered `mvs_sig` returns 403 "Invalid or expired signed URL." | curl | Standalone | S |
| FEAT-PLAYER-MEM-03 | Resume position (Pro): play 10 s, reload | `GET /mvs-pro/v1/media/{id}/resume` returns the position; player resumes | Console + browser | Pro | S |
| FEAT-PLAYER-MEM-04 | Documents: open `/explore-document/`, preview a PDF | Page lists public documents; preview opens. UNVERIFIED whether Free alone can upload documents (REST is `mvs-pro/v1`); test with Pro off and record | Browser | Standalone, Pro | S |
### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PLAYER-CRE-01 | Chapters and captions (Pro): `POST /mvs-pro/v1/media/{id}/chapters`, `POST .../captions/generate` | Chapters render in the player; captions status via `GET .../captions/status` (needs an AI key: not run without one) | Console | Pro | S |
| FEAT-PLAYER-CRE-02 | Share a document with a specific member (`POST /mvs-pro/v1/documents/{id}/permissions`) | Grantee opens it; revoke (`DELETE /mvs-pro/v1/permissions/{grant_id}`) removes access | Two browsers | Pro | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PLAYER-VIS-01 | NEGATIVE: logged out opens `GET /mvs-pro/v1/documents/{private id}/download` | Refused (can_read false) | curl | Pro | S |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PLAYER-ADM-01 | `?page=mvs-documents` admin list opens, paginates | No notice | Browser | Standalone, Pro | S |
| FEAT-PLAYER-MOD-01 | NEGATIVE: `journey_other` `GET /mvs-pro/v1/documents/{owner's private id}` | 403/404 | Console | Pro | S |

---

## 6. Comments, reactions, favorites, follows, mentions

Source: `CommentController` (`/media/{media_id}/comments`), `ReactionController` (types like, love, haha, wow, sad, angry: `ReactionService::TYPES`), `FavoriteController`, `FollowController`. Comment edit window filter `mvs_comment_edit_window` (default 15 min).

### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SOCIAL-MEM-01 | On another member's public item: react, comment, favorite | Counts move; bell notification created for the owner; reaction removable (`DELETE .../reactions`) | UI; `mvs_reactions`, `mvs_notifications` rows | Standalone | G |
| FEAT-SOCIAL-MEM-02 | NEGATIVE: edit or delete another member's comment (`PUT|DELETE /media/{id}/comments/{comment_id}`) | 403 `mvs_forbidden` "You can only edit your own comments." | Console | Standalone | S |
| FEAT-SOCIAL-MEM-03 | Empty comment | 400 `mvs_empty_comment` | Console | Standalone | S |
| FEAT-SOCIAL-MEM-04 | Follow and unfollow a member (`POST|DELETE /users/{id}/follow`); lists via `/me/following`, `/me/followers` | Counts and lists match `mvs_follows` | Console + DB | Standalone | S |
### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SOCIAL-CRE-01 | Comment edit after the window | Edit control hidden / refused once past the window (`can_edit`) | UI | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SOCIAL-VIS-01 | NEGATIVE: logged out `POST /mvs/v1/media/{id}/reactions` and `POST .../comments` | Refused (401/403); `GET .../comments` of a public item is allowed | curl | Standalone | G |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SOCIAL-MOD-01 | Editor deletes another member's comment | Allowed | Console as editor | Standalone | S |
| FEAT-SOCIAL-ADM-01 | `?page=mvs-stats` and `GET /mvs/v1/media/{id}/stats`, `/me/stats` open | Numbers match DB views/reactions; CSV export needs nonce `mvs_export_stats_csv` | Browser | Standalone | S |

---

## 7. Privacy and visibility

Source: `Services/PrivacyService.php`, oracle `audit/ROLE_MATRIX.md` (levels public, members, loggedin, friends, group, private, space, dm, custom). Without BuddyPress, `friends` and `group` fall back to `private`. Pro: `POST /mvs-pro/v1/media/{id}/privacy`, `/privacy/presets`, `/media/bulk-privacy`.

### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRIV-CRE-01 | Set an own item to `private`; open it as creator, as `journey_other`, as visitor | Creator sees it; others get 404 on single page and `GET /mvs/v1/media/{id}`; it is absent from Explore for others | Three contexts; `mvs_media_index.privacy` | Standalone | G |
| FEAT-PRIV-CRE-02 | `members` level | Logged-in members see it, visitor does not | Two contexts | Standalone | S |
| FEAT-PRIV-CRE-03 | Pro bulk privacy `POST /mvs-pro/v1/media/bulk-privacy` over own items | Only own items change | Console + DB | Pro | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRIV-MEM-01 | NEGATIVE: `journey_other` requests the private item by id: `GET /mvs/v1/media/{id}`, `/media/{id}/signed-url`, `/media/{id}/download`, a stored `mvs_sig` URL with `mvs_uid` swapped | 404 / refused; no bytes served | Console + curl | Standalone | G |
| FEAT-PRIV-MEM-02 | NEGATIVE: `POST /mvs-pro/v1/media/{id}/privacy` on another member's item | 403 (item_owner_or_admin) | Console | Pro | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRIV-VIS-01 | NEGATIVE: logged out opens the single URL of a private item and a members-level item | Not shown (404 or login prompt), no thumbnail leak | Browser, private window | Standalone | G |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRIV-ADM-01 | `mvs_default_privacy` = members, "Let members choose" off | New uploads get `members`; picker hidden. Restore after | Settings > General; DB | Standalone | S |
| FEAT-PRIV-MOD-01 | Editor opens a private item of a member | Allowed (elevated) | Browser | Standalone | S |
| FEAT-PRIV-MEM-03 | BuddyPress active only: `friends` item seen by a BP friend and hidden from a non-friend | Per ROLE_MATRIX; With BN, `followers` level needs a BN follow (`mvs_privacy_can_view` filter in BuddyNext bridge) | Two contexts | With-BuddyNext | S |

---

## 8. Profiles and profile media

Source: `ProfileController` (`/me/profile`, `/me/avatar`, `/me/onboarding/complete`), `UserController` (`/users/{id}`, `/users/{id}/media`, `/users/search`, `/users/suggested`), routes `/media/@<user>/` and `/media/edit-profile/`, shortcode `[mvs_profile_edit]`. Standalone-only front end: when BN is active BN draws the profile.

### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PROFILE-MEM-01 | Edit own profile at `/media/edit-profile/` (name, bio, avatar) and view `/media/@<login>/` | Saves; avatar via `POST /mvs/v1/me/avatar`; page shows only public items to others | Browser + `GET /mvs/v1/me/profile` | Standalone | G |
| FEAT-PROFILE-MEM-02 | NEGATIVE: open `/media/edit-profile/` for another user (no such route for others) and `PUT /mvs/v1/me/profile` always edits only self | No way to edit another profile; another member's `/media/@x/` shows only public items | Browser | Standalone | S |
| FEAT-PROFILE-MEM-03 | Member sets "who can message me" (`_mvs_dm_access`) | Can only choose the site ceiling or stricter (`ProfileService` DM_RANK) | Profile screen; `wp user meta get <id> _mvs_dm_access` | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PROFILE-VIS-01 | Logged out `/media/@<login>/` and `/media/edit-profile/` | Profile shows public media only; edit page requires login | Browser | Standalone | S |
| FEAT-PROFILE-VIS-02 | NEGATIVE: logged out `PUT /mvs/v1/me/profile` | 401 | curl | Standalone | S |
### Creator / Moderator / Admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PROFILE-CRE-01 | Account deletion request `DELETE /mvs/v1/me/deletion` then `GET` status, cancel | Pending state shown; processed by cron `mvs_process_account_deletions`; confirmation email is always sent even with BN | Console + captured mail | Standalone | S |
| FEAT-PROFILE-ADM-01 | Admin storage view `GET /mvs/v1/users/{id}/storage` (manage_users) | 200 for admin; 403 for subscriber | curl | Standalone | S |
| FEAT-PROFILE-MOD-01 | Editor `GET /mvs/v1/users/{id}/storage` | 403 (manage_users check) | curl | Standalone | S |

---

## 9. Chat / DMs (1:1, requests, attachments, voice, reply, pins, mute)

Source: `includes/Messaging/*` (Free), page `/messages/` (slug filter `mvs_messages_slug`, Standalone only: with BN active MV does not serve it, `TemplateLoader.php:522`), templates `partials/chat-*.php`. Routes `/mvs/v1/conversations*`, `/messages/*`, `/me/conversations`, `/me/messages/unread-count`. Tables `mvs_conversations`, `mvs_conversation_participants` (`last_read_at`, `is_muted`, `is_pinned`, `is_archived`, `status`), `mvs_messages`, `mvs_message_reactions`. Site settings: `mvs_messaging_enabled`, `mvs_dm_access` (everyone, followers, mutual, nobody), `mvs_dm_min_age`, `mvs_chat_panel_visibility`, `mvs_show_online_status`.

### Creator (conversation participant)
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-CHAT-CRE-01 | `journey_owner` starts a 1:1 with `journey_other` (`POST /mvs/v1/conversations`) and sends text (`POST .../messages`) | Conversation created, message stored; recipient sees it in `/messages/` and the unread badge | Browser; `mvs_messages` row | Standalone | G |
| FEAT-CHAT-CRE-02 | Reply: click Reply on a message, send | Reply preview shows on the bubble; `parent_id` set; Cancel reply (aria-label "Cancel reply") clears it | Browser; `mvs_messages.parent_id` | Standalone | S |
| FEAT-CHAT-CRE-03 | Attachment: `POST /mvs/v1/messages/upload` with `ok.png`, then send with the returned `media_id`/`attachment_id` | Upload 201 with `source_url` signed (`mvs_id`, `mvs_uid`, `mvs_exp`, `mvs_sig` in query); message send 201; image renders for both participants | Console; Network tab | Standalone | G |
| FEAT-CHAT-CRE-04 | Unsigned/tampered access to the attachment: strip `mvs_sig` or change `mvs_uid` | 403 "Invalid or expired signed URL." No bytes | curl | Standalone | G |
| FEAT-CHAT-CRE-05 | Attachment limits: upload a WAV, a PDF, a file over `mvs_dm_max_upload_size` (default 10 MB) | WAV and PDF: 400 "File type not allowed." (allowed: jpeg, png, gif, webp, audio webm/mp4/mpeg/ogg, video mp4/webm; no WAV). Oversize: 400 "That file is too big to send in a message. The limit is 10 MB." | Console | Standalone | S |
| FEAT-CHAT-CRE-06 | Voice message: record, send, play | Message type voice; play button has aria-label "Play or pause voice message"; playback works. (Mic permission needs a real browser; fake device acceptable) | Browser | Standalone | G |
| FEAT-CHAT-CRE-07 | Pin, mute, archive a conversation (`PATCH /mvs/v1/conversations/{id}` with `is_pinned`, `is_muted`, `is_archived`) | Persisted per participant; pinned sorts first; muted stops the bell for new messages | Console; `mvs_conversation_participants` | Standalone | S |
| FEAT-CHAT-CRE-08 | Unread badge: recipient opens the conversation | `POST .../read` returns 200 and the badge from `GET /mvs/v1/me/messages/unread-count` drops | Console + UI | Standalone | G |
| FEAT-CHAT-CRE-09 | Unsend (`DELETE /mvs/v1/messages/{id}/unsend`) and delete (`DELETE /mvs/v1/messages/{id}`); react (`POST /mvs/v1/messages/{id}/reactions`) | Sender-only unsend; reaction toggles | Console | Standalone | S |
| FEAT-CHAT-CRE-10 | Message requests: set `mvs_dm_access` = followers; non-follower messages `journey_other` | Lands in Requests; recipient accepts (`POST .../accept`) or declines (`POST .../decline`) | Console; participants `status` | Standalone | S |
| FEAT-CHAT-CRE-11 | Rate limits: more than the per-minute cap, duplicate message | 429 `rate_limited`; duplicate rejected | Console | Standalone | S |
### Member / viewer (not a participant)
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-CHAT-MEM-01 | NEGATIVE: `journey_bystander` (not in the conversation) `GET /mvs/v1/conversations/{id}/messages` | 404 `not_found` | Console | Standalone | G |
| FEAT-CHAT-MEM-02 | NEGATIVE: bystander `POST /mvs/v1/conversations/{id}/messages` and `POST .../read` | POST messages 403 (`not_participant`); `/read` 404 | Console | Standalone | G |
| FEAT-CHAT-MEM-03 | NEGATIVE: bystander `GET /mvs/v1/conversations/{id}`, `GET .../media`, `PATCH`, `DELETE` | 404 each; no data leak | Console | Standalone | G |
| FEAT-CHAT-MEM-04 | NEGATIVE: blocked pair: `journey_blocker` blocks `journey_blocked`, blocked user sends | 403 `blocked` with message; With BN the BN block table also applies (`mvs_can_send_message` filter) | Console | Standalone, With-BuddyNext | S |
| FEAT-CHAT-MEM-05 | NEGATIVE: `mvs_dm_access` = nobody | Starting a new conversation 403 `dms_disabled`; existing ones stay readable | Console; restore setting | Standalone | S |
| FEAT-CHAT-MEM-06 | Min account age (`mvs_dm_min_age` = 30, new account) | 403 `account_too_new`. Restore to 0 | Console | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-CHAT-VIS-01 | NEGATIVE: logged out `GET /mvs/v1/me/conversations`, `POST /mvs/v1/conversations`, `/messages/` page | 401 `mvs_unauthorized` ("You must be logged in."); page redirects to login | curl; browser | Standalone | S |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-CHAT-MOD-01 | NEGATIVE: editor reads a conversation they are not in | 404 (no admin read bypass in the controller) | Console as editor | Standalone | S |
| FEAT-CHAT-ADM-01 | Messages tab: `mvs_messaging_enabled` off hides messaging everywhere, conversations kept; on restores | Chat icon and `/messages/` gone; data intact | Settings > Messages | Standalone | S |
| FEAT-CHAT-ADM-02 | Chat panel visibility (`mvs_chat_panel_visibility`, default everywhere) | Floating chat icon appears per the choice | Browser | Standalone | S |
| FEAT-CHAT-ADM-03 | With BN active the MV `/messages/` route is not served; BN inbox is used | `/messages/` is not an MV screen; chat works in BN | Browser | With-BuddyNext | S |

---

## 10. Notifications and emails

Source: `Social/NotificationService.php` (bell types new_follower, media_reaction, media_comment, media_mention, media_favorite, new_message, report_resolved), routes `/me/notifications`, `/me/notifications/count`, `/me/notifications/read`; `Services/EmailService.php`. MV member emails (options): `mvs_email_new_follower`, `mvs_email_media_comment`, `mvs_email_report_outcome`, `mvs_email_document_shared`, `mvs_email_battle_invite`; ALL default OFF. Member opt-out meta `mvs_email_activity`. Reactions are bell-only by owner rule. Account-deletion confirmation is always sent. `EmailService::host_sends()` is true when BN is active (filter `mvs_buddynext_active`); then `host_owns($type)` skips MV sending for the 5 types.

### Creator / uploader
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-NOTIF-CRE-01 | Another member comments on the creator's item | Bell count via `GET /mvs/v1/me/notifications/count` increments; list shows it; `POST .../read` clears it | Console + `mvs_notifications.read_at` | Standalone | G |
| FEAT-NOTIF-CRE-02 | Standalone, owner enables "Comment on their media" email (`mvs_email_media_comment`), comment arrives | Exactly one email to the creator with an unsubscribe link, From header = site | Captured mail body | Standalone | S |
| FEAT-NOTIF-CRE-03 | Creator unsubscribes via the link (`mvs_email_activity` = off) then another comment | No email; bell still created | Mail capture; user meta | Standalone | S |
| FEAT-NOTIF-CRE-04 | Reaction | Bell only, no email in any lane | Mail capture empty | Standalone, With-BuddyNext | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-NOTIF-MEM-01 | NEGATIVE: member reads another member's notifications (no such route; `/me/*` is self-only) and cannot mark others read | Only own rows returned | Console | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-NOTIF-VIS-01 | NEGATIVE: logged out `GET /mvs/v1/me/notifications` | 401 | curl | Standalone | S |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-NOTIF-ADM-01 | Emails parity: With BN active, Settings > General Emails section lists only types the host does not own; trigger comment/follow | NO MV email sent (BN sends its own, one per event). Standalone: MV email sent only for types the owner switched on | Captured mail in both lanes | Standalone, With-BuddyNext | G |
| FEAT-NOTIF-ADM-02 | Default state: fresh Standalone install, trigger follow and comment | No MV email at all (all 5 types default off) - confirm this matches the owner's expectation; record it | Captured mail | Standalone | S |
| FEAT-NOTIF-MOD-01 | New DM when recipient offline | Bell `new_message` (coalesced per conversation, `NotificationListener`); MV has no new-message email type. UNVERIFIED if an email is expected | Mail capture | Standalone | S |

---

## 11. Moderation, reports, block

Source: `ModerationQueue` (`?page=mvs-moderation`, tabs AI Flagged, Pending Review, Resolved/Rejected, plus `tab=user-reports`), `ReportsPage` (`admin_post_mvs_report_status`), `ReportController` (`POST /media/{id}/report`, `/users/{id}/report`, `/users/{id}/block`, `GET /me/blocked`), `ModerationController` (`/moderation`, `/moderation/{id}/approve|reject|analyze`, `/moderation/counts`). Options `mvs_enable_reports` (default on), `mvs_report_auto_hide_threshold` (default 3), `mvs_ai_auto_moderate`, `mvs_moderation_auto_action`. Table `mvs_reports` (`status` pending, resolved, dismissed).

### Member / viewer (reporter)
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-MOD-MEM-01 | `journey_reporter` reports another member's item with a reason | 200/201; row in `mvs_reports` status pending; reporter sees confirmation | Console + DB | Standalone | G |
| FEAT-MOD-MEM-02 | NEGATIVE: non-moderator calls `GET /mvs/v1/moderation` and `POST /mvs/v1/moderation/{id}/approve`; opens `?page=mvs-moderation` | 403 on REST; wp-admin denied | Console; browser | Standalone | G |
| FEAT-MOD-MEM-03 | NEGATIVE: report own comment/message | 400 `mvs_report_own`; duplicate report 400 `mvs_report_failed` | Console | Standalone | S |
| FEAT-MOD-MEM-04 | Block a member (`POST /users/{id}/block`), list `GET /me/blocked`, unblock (`DELETE`) | Blocked user cannot DM or be messaged; lists consistent; `mvs_blocks` row toggles | Console + DB | Standalone | S |
| FEAT-MOD-MEM-05 | Reports off (`mvs_enable_reports` off) | Report controls hidden; `POST .../report` 403 | Settings > Moderation; Console. Restore | Standalone | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-MOD-MOD-01 | Report -> queue -> resolve: after FEAT-MOD-MEM-01, open `?page=mvs-moderation&tab=user-reports`, Resolve | Report moves to Resolved; action updates `mvs_reports.status`; reporter gets a `report_resolved` bell (does not say what was decided) | Browser; `mvs_notifications` type report_resolved | Standalone | G |
| FEAT-MOD-MOD-02 | Reject a flagged/pending media item (`POST /mvs/v1/moderation/{id}/reject`) | `moderation_status` rejected; item gone from Explore, still visible to its author; approve restores it | Console + DB | Standalone | S |
| FEAT-MOD-MOD-03 | Three reports on one item (threshold 3) | Item auto-flagged (hidden from others) | `moderation_status` flagged | Standalone | S |
| FEAT-MOD-MOD-04 | Editor reach: ROLE_MATRIX records a gap, the wp-admin queue is gated on `manage_options` while the editor holds `moderate_mvs_media` | Record the actual behaviour as editor (denied or allowed) and compare; REST `/moderation` should allow `moderate_mvs_media` | Browser + Console as `journey_editor` | Standalone | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-MOD-VIS-01 | NEGATIVE: logged out `POST /mvs/v1/media/{id}/report` and `POST /users/{id}/block` | 401 | curl | Standalone | S |
### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-MOD-ADM-01 | Moderation tab counts match `GET /mvs/v1/moderation/counts`; pagination of the reports tab at 1000+ rows | Counts equal DB (`mvs_moderation_counts` transient cleared on change) | Browser + Console | Standalone | S |
| FEAT-MOD-ADM-02 | AI moderation off by default; with a key, "When AI flags content" = hide/reject/delete | UNVERIFIED without an AI key; not run in the gate | Settings > Moderation | Standalone | S |

---

## 12. Settings tabs (Settings > `?page=mvs-settings`)

Tabs from `SettingsPage::get_registered_sections()`: General (uploads, privacy defaults, emails, pages), Display, Messages (slug `social`), Storage, AI, Moderation, Mobile App, Webhooks. Pro adds sections into Storage (S3, Bunny, R2, Spaces, watermark), Display (Stories), AI (Google Vision, Rekognition, Anthropic, Captions), Mobile App (branding) and a License item.

### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SET-ADM-01 | Open every tab at 1440 and 390; change Default Privacy, Items Per Page (`mvs_items_per_page`), Duplicate Detection, Messages > Who can send messages; Save | Each saves (no silent drop of the first change from default) and the effect shows on the front end | Settings pages; `wp option get <key>` | Standalone | G |
| FEAT-SET-ADM-02 | Pro-only sections absent with Pro off, present with Pro on, no duplicate nav items | Sections merge into the existing tabs | Browser both states | Pro | S |
| FEAT-SET-ADM-03 | Webhooks tab: add an endpoint; trigger an upload | Delivery attempted via Action Scheduler `mvs_deliver_webhook` (retry +5/+10 min, max 3); failures list | Browser; Action Scheduler | Standalone | S |
| FEAT-SET-ADM-04 | Mobile App tab (`mvs_app` section): app login settings and links; `GET /mvs/v1/app/config` | Public config returns only non-secret values | curl | Standalone | S |
| FEAT-SET-ADM-05 | Remove Data on Delete default off; uninstall keeps files and pages when on | Per the on-screen text | Settings > General | Standalone | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SET-MEM-01 | NEGATIVE: subscriber opens `?page=mvs-settings`; `POST options.php` for an `mvs_*` option | Denied (`manage_options`/`manage_mvs_settings`) | Browser | Standalone | G |
### Visitor / Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-SET-VIS-01 | NEGATIVE: logged out `?page=mvs-settings` | Redirect to login | Browser | Standalone | S |
| FEAT-SET-MOD-01 | NEGATIVE: editor `?page=mvs-settings` | Denied | Browser as editor | Standalone | S |
| FEAT-SET-CRE-01 | Creator cannot see Admin > Stats or Logs (`tools.php?page=mvs-logs`) | Denied | Browser | Standalone | S |

---

## 13. Categories and tags

Source: taxonomies `mvs_category` (hierarchical, slug `media-category`) and `mvs_tag` (slug `media-tag`) on `mvs_album`; `TagController` (`/tags`, `/tags/cloud`, `/tags/merge`, `/tags/{id}`), admin `?page=mvs-tags`.

| ID | Role | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|---|
| FEAT-TAXO-CRE-01 | Creator | Add tags on an upload; `POST /mvs/v1/tags` | Tag created/linked; appears in the tag cloud | Console | Standalone | S |
| FEAT-TAXO-MEM-01 | Member | NEGATIVE: `DELETE /mvs/v1/tags/{id}`, `POST /mvs/v1/tags/merge` | 403 (admin_check) | Console | Standalone | S |
| FEAT-TAXO-VIS-01 | Visitor | `GET /mvs/v1/tags`, `/tags/cloud` | 200; NEGATIVE `POST /mvs/v1/tags` 401/403 | curl | Standalone | S |
| FEAT-TAXO-ADM-01 | Admin | `?page=mvs-tags`: rename, merge two tags, delete | Counts consistent after merge | Browser | Standalone | S |

---

## 14. Stories (Pro, off by default)

Source: Pro `REST/StoryController.php` (`GET /mvs-pro/v1/stories`, `POST|DELETE /media/{id}/story`, `/stories/{id}/view`, `/stories/{id}/viewers`), `Admin/StoriesPage.php` (`?page=mvs-stories`), option `mvs_stories_enabled` (default '0'), duration `mvs_stories_duration_hours`. Owner decision: dedicated stories front end and BN integration is a later version; this area checks only that the shipped plumbing is inert when off and safe when on.

| ID | Role | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|---|
| FEAT-STORY-ADM-01 | Admin | With `mvs_stories_enabled` = 0 the story routes and Stories page are not mounted | `GET /mvs-pro/v1/stories` 404; no Stories menu item. Turn on, then Stories page lists active stories | curl; admin menu | Pro | S |
| FEAT-STORY-CRE-01 | Creator | Post an item as a story; view count shows; expires after duration | `POST /mvs-pro/v1/media/{id}/story`; viewers via `GET /stories/{id}/viewers` | Console | Pro | S |
| FEAT-STORY-MEM-01 | Member | NEGATIVE: `GET /mvs-pro/v1/stories/{id}/viewers` for another member's story; `POST|DELETE /media/{id}/story` on their item | 403 (owner_permissions_check) | Console | Pro | S |
| FEAT-STORY-VIS-01 | Visitor | NEGATIVE: `POST /mvs-pro/v1/stories/{id}/view` logged out | Refused (viewer_permissions_check) | curl | Pro | S |

---

## 15. Pro features (verified in the Pro repo)

Present in Pro 2.6.4 (REST `mvs-pro/v1`): analytics, battles, challenges, tournaments, leaderboard, boosts, streaks, captions, video chapters/resume, connectors (Flickr, Instagram, Pinterest, Dribbble feeds and import/export), documents/folders/drives/permissions, privacy presets, groups (group DM), stories, push device registration, collections-of-media, cloud storage (S3, Bunny, R2, Spaces), watermark, importers (MediaPress, rtMedia, BuddyBoss), license. Admin pages: `mvs-tournaments`, `mvs-challenges`, `mvs-battles`, `mvs-competitions`, `mvs-theme-library`, `mvs-stats` (analytics), `mvs-stories`, `mvs-migration`, `mvs-reports`.

IMPORTANT: there is NO plans/entitlements system in WPMediaVerse Pro. The `plan_group_dm_locked` denial comes from BuddyNext Pro (`buddynext-pro/includes/Membership/EntitlementGates.php`, key `messaging.group_dm`) via `rest_request_before_callbacks`. MV Pro group creation on its own only needs a logged-in user. Group-plan rows therefore need BuddyNext + BuddyNext Pro (Membership) active.

### Creator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRO-CRE-01 | Entitled creator creates a group DM: `POST /mvs-pro/v1/groups` with `participant_ids` (2+ other members) then posts in it via `POST /mvs/v1/conversations/{id}/messages` | 201 with group shape; message 201; all participants see it | Console | Pro, With-BuddyNext (entitled plan) | G |
| FEAT-PRO-CRE-02 | Group too small: `participant_ids` empty | 400 `mvs_group_too_small` | Console | Pro | S |
| FEAT-PRO-CRE-03 | Group admin ops: add (`POST .../participants`), remove (`DELETE .../participants/{user_id}`), set role (`PUT .../participants/{user_id}/role`), rename (`PUT /groups/{id}`), leave (`POST .../leave`) | Work for the group admin only | Console | Pro | S |
| FEAT-PRO-CRE-04 | Photo battle / challenge / tournament entry happy path (invite, accept, submit, vote) | State changes persisted; battle invite email only if `mvs_email_battle_invite` on (default off, host-owned not set so it still sends under BN: `battle_invite` has no `host_owned` flag, so `host_owns` returns true under BN: UNVERIFIED which lane sends) | Console; mail capture | Pro | S |
| FEAT-PRO-CRE-05 | Analytics per item `GET /mvs-pro/v1/media/{id}/analytics` | Owner and admin only | Console | Pro | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRO-MEM-01 | NEGATIVE: user WITHOUT the plan `POST /mvs-pro/v1/groups` | 403 `plan_group_dm_locked` "Group messages are not included in your plan."; `data.upgrade_url` present only when the site can sell (omitted on a free-only site); the UI shows a visible message, no dead button | Console body; UI | Pro, With-BuddyNext | G |
| FEAT-PRO-MEM-02 | NEGATIVE: plan group size limit (`limits.dm_group_size`) exceeded | 422 `plan_group_dm_too_large` with the plan limit in the text | Console | Pro, With-BuddyNext | S |
| FEAT-PRO-MEM-03 | NEGATIVE: non-participant `POST /mvs-pro/v1/groups/{id}/leave`; non-admin `POST .../participants` | 403 `mvs_not_participant` / `mvs_not_group_admin` | Console | Pro | S |
| FEAT-PRO-MEM-04 | NEGATIVE: member `POST /mvs-pro/v1/challenges` and `POST /mvs-pro/v1/tournaments` | 403 (admin_permissions_check) | Console | Pro | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRO-VIS-01 | NEGATIVE: logged out `POST /mvs-pro/v1/groups`; `GET /mvs-pro/v1/boosts` | 401 `mvs_pro_unauthorized` / refused | curl | Pro | S |
| FEAT-PRO-VIS-02 | Public Pro reads `GET /mvs-pro/v1/leaderboard`, `/challenges`, `/battles`, `/tournaments` | 200 with no private data | curl | Pro | S |
### Moderator / Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-PRO-ADM-01 | License screen (Settings > License) activates/deactivates; Pro with an invalid key keeps Free working | No fatal; Free features unaffected | Browser | Pro | S |
| FEAT-PRO-ADM-02 | Cloud storage switch (S3 / Bunny / R2 / Spaces): existing media keeps serving (core path 14) | Needs real credentials: NOT RUN in the gate (see FIRST_HOUR "Not covered") | n/a | Pro | S |
| FEAT-PRO-ADM-03 | Import from MediaPress / rtMedia / BuddyBoss (`?page=mvs-migration`) | Needs source data: S only | Browser | Pro | S |
| FEAT-PRO-MOD-01 | NEGATIVE: editor opens `?page=mvs-tournaments` / `?page=mvs-challenges` | Denied unless granted `manage_mvs_settings` (editor lacks it) | Browser | Pro | S |

---

## 16. BuddyNext integration (With-BuddyNext lane)

Source: `buddynext/includes/Bridges/WPMediaVerseBridge.php` (declares `mvs_buddynext_active` true, mirrors follows, routes DM notifications into BN, `mvs_reports_enabled` true, removal via `buddynext_content_removal_handled`, space drives via `mvs_media_drive` / `mvs_document_drive_*`). BN draws profile, inbox, reports and activity cards; MV serves data, privacy and the media engine.

### Creator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-BN-CRE-01 | Attach `ok.png` to a BN post/composer | Post shows an MV media card; item exists in `mvs_media_index`; privacy follows the post audience (file audience = post audience) | BN feed; DB | With-BuddyNext | G |
| FEAT-BN-CRE-02 | Space Files drive: upload and link a document into a space | Appears under the space's Files; space members can open it, non-members cannot | BN space page; `mvs_media_spaces` | With-BuddyNext, Pro | S |
| FEAT-BN-CRE-03 | Reaction/comment on the media card | Bell via BN only (duplicate MV notification suppressed by `mvs_should_send_notification`); no reaction email | BN bell; mail capture | With-BuddyNext | S |
### Member / viewer
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-BN-MEM-01 | NEGATIVE: non-member of a private space opens a space media item by URL or `GET /mvs/v1/media/{id}` | 404/refused; `GET /mvs/v1/media/{id}/spaces` hides the space's existence | Console | With-BuddyNext | S |
| FEAT-BN-MEM-02 | BN-blocked user cannot DM (`mvs_can_send_message` via `check_block`) | 403 `blocked` | Console | With-BuddyNext | S |
| FEAT-BN-MEM-03 | Inbox: open BN messages; send, read, unread badge | Same MV REST under the hood; badge drops after read | BN UI; Network tab | With-BuddyNext | S |
### Visitor
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-BN-VIS-01 | NEGATIVE: logged out opens a space-only media URL | Login redirect or 404, no thumbnail | Browser | With-BuddyNext | S |
### Moderator
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-BN-MOD-01 | Report an MV media item in a BN post; BN moderator removes it | Item removed through `buddynext_content_removal_handled` (MV media row gone/rejected); reporter and AUTHOR notified by BN (`buddynext_removed_content_author`) | BN moderation queue; DB; mail/bell | With-BuddyNext | G |
### Site admin
| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-BN-ADM-01 | With BN active MV Settings > General Emails lists only non-host types; setup wizard Welcome line reads "Built into your BuddyNext community" | As stated | Browser | With-BuddyNext | S |

---

## 17. Account, app auth and signed delivery (cross-cutting)

Source: `AuthController` (`/auth/app-password` POST first-credential exchange, `/auth/nonce` GET), `DeviceController` (`/me/devices`), `SignedUrlController` (`/serve`, `/media/{id}/signed-url`), `TransactionController` (`/me/transactions`).

| ID | Role | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|---|
| FEAT-ACCT-VIS-01 | Visitor | NEGATIVE: `POST /mvs/v1/me/devices`, `GET /mvs/v1/me/transactions` logged out | 401/403 | curl | Standalone | S |
| FEAT-ACCT-MEM-01 | Member | `GET /mvs/v1/me/transactions` returns only own rows | Own rows only | Console | Standalone | S |
| FEAT-ACCT-VIS-02 | Visitor | `GET /mvs/v1/serve` with no signature | 403 "Invalid or expired signed URL." | curl | Standalone | S |

---

## 18. Count of areas

Areas: 1 Setup, 2 Upload, 3 Explore/library, 4 Albums/collections, 5 Player/documents, 6 Social, 7 Privacy, 8 Profiles, 9 Chat, 10 Notifications/emails, 11 Moderation/reports/block, 12 Settings, 13 Categories/tags, 14 Stories, 15 Pro, 16 BuddyNext integration, 17 Account/app/signed delivery.

Dropped from the brief because they do not exist as separate features: standalone "plans/entitlements" in MV Pro (it is BuddyNext Pro), scheduled publishing UI (CORE_PATHS lists it as edge; not found in a REST route or admin page, UNVERIFIED).

## 19. Role coverage note

Moderator = `editor` role in this plugin (ROLE_MATRIX). BuddyNext moderators and space mods are a separate concept: BN grants media moderation through `user_has_cap` (`grant_media_moderation` in the bridge). Test BN moderator rows under FEAT-BN-MOD-01.

---

## 20. Regression checks from past defects

| ID | Check | Expected | Verify by | Mode | Gate |
|---|---|---|---|---|---|
| FEAT-REG-01 | DM access control. A user who is NOT in conversation C: `GET /mvs/v1/conversations/C/messages`, `POST /mvs/v1/conversations/C/messages`, `POST /mvs/v1/conversations/C/read` | GET 404; POST 403 (`not_participant`); read 404 | Console as `journey_bystander`; Coding Rule 20 comment at `MessagingController::mark_read` | Standalone | G |
| FEAT-REG-02 | DM attachment. `POST /mvs/v1/messages/upload` with `ok.png`; send message with the returned media; open the image | Upload 201 (`source_url` contains `mvs_sig` and `mvs_exp`); message send 201; image loads from the signed `/mvs/v1/serve` URL; same URL without `mvs_sig` or with another `mvs_uid` is 403 | Network tab; curl | Standalone | G |
| FEAT-REG-03 | Group DM plan gate. User without plan: `POST /mvs-pro/v1/groups` -> 403 `plan_group_dm_locked` with a visible message (and `upgrade_url` when the site can sell). Entitled user: `POST /mvs-pro/v1/groups` 201, then post a message | As stated. Gate lives in BuddyNext Pro, so run on the BN + BN Pro lane | Console; UI | Pro, With-BuddyNext | G |
| FEAT-REG-04 | Unread badge decreases. Recipient has N unread; open the conversation | `POST .../read` 200 and `GET /mvs/v1/me/messages/unread-count` drops by that conversation's count; badge in UI updates without reload | Console + UI | Standalone | G |
| FEAT-REG-05 | Upload rejection. Type outside Allowed File Types (untick MP4, upload `clip.mp4`; upload `tone.wav`) and size over limit (Max Upload Size = 1 MB, upload `big.png`) | Clear message in the UI; size message names the limit in MB; type message shown. WAV vs allowed types: record result (default refuses WAV). Restore `mvs_max_upload_size` and `mvs_allowed_file_types` afterwards and verify with `wp option get` | Browser + REST body | Standalone | G |
| FEAT-REG-06 | A11y labels. Voice play button and reply-cancel button have `aria-label` | `chat-message.php:157` "Play or pause voice message"; `chat-composer.php:19` "Cancel reply" present in rendered HTML and announced | DOM snapshot of a rendered chat with a voice message and an active reply | Standalone | G |
| FEAT-REG-07 | Messages tab strip and chat layout at 390px | No horizontal scroll (`scrollWidth <= innerWidth`) on `/messages/`, the conversation view and the composer; tab strip scrolls or wraps inside its container | Playwright at 390 wide | Standalone, With-BuddyNext | G |
| FEAT-REG-08 | Report -> queue -> remove -> notify. Standalone: report, Resolve in `?page=mvs-moderation&tab=user-reports`, then reject/remove the item. With BN: report, BN moderator removes | Standalone: reporter gets `report_resolved` bell; NOTE no author notification exists in MV code on rejection (UNVERIFIED expectation). With BN: reporter and author notified by BN | Bell + mail capture + DB | Standalone, With-BuddyNext | G |
| FEAT-REG-09 | Activity email ownership. Standalone: enable "New follower" (`mvs_email_new_follower`), follow a member. With BN active: same action | Standalone: MV sends exactly one email. With BN: MV sends none (`EmailService::host_sends()` true, `host_owns` true); BN sends its own, one per event | Mail capture both lanes | Standalone, With-BuddyNext | G |
| FEAT-REG-10 | Release header consistency. Plugin header `Version` vs readme `Stable tag` | Equal to the release (2.6.4) in BOTH plugins. CURRENT STATE: `wpmediaverse.php` Version 2.6.4 and `MVS_VERSION` 2.6.4 but `readme.txt` Stable tag 2.6.3; same for Pro (`wpmediaverse-pro.php` 2.6.4, `readme.txt` 2.6.3). FAIL until bumped | `grep -nE "Version:|Stable tag" wpmediaverse.php readme.txt wpmediaverse-pro/wpmediaverse-pro.php wpmediaverse-pro/readme.txt` | Standalone | G |
