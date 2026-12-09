# What's New in 2.8.0

MediaVerse 2.8.0 accepts iPhone photos and voice memos, makes every upload follow the file settings you choose, opens the lightbox on the photo you clicked, and no longer makes members wait on cloud storage when they replace a file.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.0 - install and test both together. Pro 2.8.0 requires Free 2.8.0.

## Members

- iPhone photos (HEIC) and voice memos (M4A) upload as media. A HEIC photo is converted so every browser can show it, on upload and on Replace. On a site upgraded from 2.7, both types are turned on when the list of allowed file types was never changed from the default; a list you changed stays as it is. See [Media Upload](../features/media-upload.md).
- The upload window takes photos, videos and audio together as one gallery. Each picked file gets its own row, details can be applied to all of them, and a duplicate is named instead of skipped silently.
- A file that is too big, or of a type the site does not allow, is refused in the browser before it uploads, and the message names the file.
- An album page can add media you already shared, not only new uploads.
- Your own uploads that are waiting for a moderator show on your Media tab, marked **Under review**. Other members do not see them.
- The lightbox opens on the photo you clicked. On a phone the photo and the details panel share the screen, so Like, Comment and the other actions stay in view.
- You are told when someone adds you to a group chat. **New group** shows only if the site lets you start one. A two-person chat shows "typing...", and a group chat names who is typing.
- Searching members with an @handle finds that member.
- The chat **Requests** tab shows how many message requests are waiting, and each pending conversation is labelled **Request**.
- With BuddyNext active, the floating chat now shows on every page for signed-in members, with the same conversations as BuddyNext Messages, and links to the BuddyNext inbox. Turn it off or move it to the left corner under **MediaVerse > Settings > Messages**.
- The floating chat links to the full inbox.
- After you decline a message request, that member's later messages are refused and they are told you are not accepting messages from them. Nothing is delivered to you out of sight.
- With **Remove location from photos** on, PNG and WebP uploads lose their GPS position too, not only JPEG.
- In My Media the lightbox steps through a gallery in the same order as the tiles, and **Followers** can be the default privacy and the privacy of a BuddyPress post.
- Every message's actions (React, Reply, Unsend, Report) can be reached with the keyboard, and a photo in chat sits in a bubble that fits it.
- Opening the unsubscribe link in an email no longer unsubscribes you by itself: the page asks first.
- Removing your profile photo asks first. Buttons and form fields look the same on every MediaVerse page, and on a phone a field no longer zooms the page when you tap it.
- The Messages page shows a visitor who is not logged in a **Log in** screen that brings them back to their messages.

## Site owners

- Chat attachments, avatars, Replace and every file picker follow the file types and size limit in **MediaVerse > Settings > General**. The settings say when WordPress itself refuses a type, so you can tell why it is not offered.
- Replacing a file stores the new one on your server and copies it to cloud storage in the background, the same way a new upload works. Old copies leave your server at once and the cloud shortly after. On a Bunny site this took a Replace from about 20 seconds to well under one.
- Removing files from the CDN cache runs in a few background batches instead of one call per file, and a CDN that refuses to clear a file is logged in **MediaVerse > Logs**.
- **Moderation** opens on the tab that has work, shows each report's details and reason, and can remove the media and resolve the report in one step.
- In **MediaVerse > All Media**, a draft or trashed item reads **Not visible** instead of its privacy. The privacy badges are shorter, the AI column shows only when an AI provider is set, and the Draft view explains what drafts are.
- The **Overview** sends you to the Upload page and lists every MediaVerse page.
- On the Plugins screen, the licence activation warning sits in MediaVerse's own row instead of stacking with other plugins' notices.
- Documents have their own download switch, separate from Media. See [Display settings](../settings/display.md).
- One daily maintenance job replaces the polling background events.
- Making a large album private on cloud storage moves the first rows at once and the rest in the background.
- The unsubscribe page names your site and links back to it. See [General settings](../settings/general.md).
- The **Media Grid** block's Lightbox switch opens the lightbox, with next and previous across the grid; turned off, a tile links to its page. Its Reactions switch hides the heart count. Blocks that kept the default now open the lightbox, as the switch always said.
- **Explore Documents** tells visitors when documents are not available and links to Explore, instead of showing an empty page.
- Every secret settings field has a button to show or hide its value, and the Messages settings hide the options that only apply while messaging is on.
- **Max Upload Size** says when the saved value is above what your server accepts, and how to raise the server limit. See [General settings](../settings/general.md).
- The Tags list has pages, and empty lists on the Overview and All Media explain what to do next. Every admin list, Documents included, uses the same page links, sized for a thumb on phones.
- Explore and the feeds no longer count the whole library for every page, so big libraries load faster; past 1,000 items the toolbar reads "1,000+ items".
- Right-to-left sites get mirrored layouts without double flips.
- With Yoast SEO, Rank Math, All in One SEO, SEOPress or The SEO Framework active, a media page's share title, description and image go through the SEO plugin, so the page has one set of share tags, and MediaVerse never removes the tags another plugin prints. Without an SEO plugin MediaVerse prints its own. See [Integrations](integrations.md).
- The log-in-to-view page of a members-only item tells search engines not to index it and has no canonical link, with or without an SEO plugin.
- With The SEO Framework active, media and member pages are no longer marked noindex.
- On the Reign theme, MediaVerse pages are set to **Full Width** once. A layout you pick for a page afterwards is kept.
- A photo in the trash is no longer returned by the REST API, except to moderators.
- Every MediaVerse admin screen has the same page header and follows your admin colour scheme (**Users > Profile > Admin Color Scheme**). On a phone, list tables keep a one-row header and scroll sideways inside their own box. A missing media item shows **Media not found** instead of a blank screen.

## Developers

- Tested with WordPress 7.2. Actions that hand their event to a helper are now marked to get it synchronously too, so a My Media tile click and the Tab key inside the lightbox keep working once WordPress hands store actions their events later.
- New events `mvs:unread-changed` (`{ unread, requests }`) and `mvs:unread-refresh` keep a host page's unread count in step with the floating chat, and the `--mvs-chat-offset-bottom` CSS variable lifts the chat above a host page's bottom bar. `mvs_should_render_chat_panel` now also decides whether the chat's files load. See [Hooks and filters](../developer-guide/hooks-filters.md).
- New filter `mvs_can_create_group( $allowed, $user_id )` and `MessagingController::can_create_group()` decide who may start a group chat. See [Hooks and filters](../developer-guide/hooks-filters.md).
- `mvs_display_timezone` accepts a timezone string or a DateTimeZone everywhere.
- `Jobs::at_once()` queues a timed job once, even when two requests run in the same second.
- `wp mvs cloud-thumbs-backfill --verify` restores a size the CDN does not have. See [WP-CLI](../developer-guide/wp-cli.md).
- `GET /mvs/v1/media` refuses an unknown `media_type`, `orderby` or `order` with a 400, and `media_type` takes a comma list. On the global listing `X-WP-TotalPages` reads one page ahead while more items exist; author listings keep an exact count. See [REST API](../developer-guide/rest-api.md).
- A rate-limited request answers with `Retry-After`, `X-RateLimit-Limit` and `X-RateLimit-Remaining`, and so does an app login locked out after too many wrong passwords.
- Every MediaVerse REST route refuses a `per_page`, `page` or listed value outside its allowed range with a 400 instead of ignoring it, and `GET /mvs/v1/tags` takes `page` and returns `X-WP-Total`.
- New hooks: `mvs_media_updated`, `mvs_album_items_removed`, `mvs_album_items_reordered`, `mvs_should_send_email`, `mvs_email_headers`, `mvs_comment_response`, and the All Media list's `mvs_media_list_columns`, `mvs_media_list_custom_column`, `mvs_media_row_actions`, `mvs_media_bulk_actions` and `mvs_media_bulk_action`. See [Hooks and filters](../developer-guide/hooks-filters.md).
- The four `wpmediaverse_` hooks are now `mvs_companions`, `mvs_wp_cron_disabled`, `mvs_client_nav_enabled` and `mvs_client_nav_deny_paths`. The old names keep working with a deprecation notice.
- Browser events go through `window.mvsEmit()` and use `mvs:` names, with new `mvs:upload-complete`, `mvs:lightbox-open` and `mvs:lightbox-close`. The old `mvs-` names keep firing until 2.9.0. See the JavaScript events section of [Hooks and filters](../developer-guide/hooks-filters.md).
- `Dates::datetime_input_to_utc()` reads a datetime-local field back to stored UTC.
- `GET /mvs/v1/me/messages/unread-count` answers `{ unread, requests }`.
- New action `mvs_privacy_prime_grants` lets an add-on answer a page of privacy grants in one query.

## Pro

- Taking a photo down clears it from the CloudFront (Amazon S3), Cloudflare R2 and DigitalOcean Spaces edge cache as well as BunnyCDN. See [Cloud storage](../pro-features/cloud-storage.md).
- My Drive has a Size column, sorting in one menu, a bulk bar when files are selected and a page count on PDFs.
- A deleted Space no longer sends members' documents to the trash: each goes back to its uploader's own drive as private. A visitor can no longer read an open Space's folder names or Space-only documents through the API.
- Challenge and tournament dates save in the timezone their edit field shows.
- User Reports shows reason labels and full report details, and can remove the media and resolve the report in one step.
- Autopilot shows a read-only status, picks its next theme predictably and runs at the hour you set.
- Logo watermarks have a **Logo size** setting, and a transparent PNG logo stays transparent at any opacity.
- Every challenge email links to the challenge, and saving a challenge without touching its dates keeps their time.
- Document links that open without logging in are deprecated. A site that has them on sees a notice; existing links keep working.
- The Instagram, Pinterest and Dribbble layouts give every control a 44px touch target on touch screens.
- The Flickr import counts only the photos that arrived, names the ones that did not, and says it succeeded only when every photo arrived.
- CloudFront clears a batch of deleted files with one invalidation, and Cloudflare R2 and Spaces clear up to 30 files per request.
- A boost stops ranking the moment it expires.
- Signed-out visitors on Compete, Challenges, Tournaments and Battles get one **Log in** button that brings them back to the same page.
- The Competitions screens, Stories, Import and Media Analytics use the shared admin header, and **Create Challenge** appears once.
