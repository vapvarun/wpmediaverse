=== MediaVerse ===
Contributors: vapvarun, wbcomdesigns
Tags: media, gallery, buddypress, social media, albums
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 2.8.3
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The media layer your community site is missing. Custom database tables, AI moderation, and a full social layer - without requiring BuddyPress.

== Description ==

**[Try Live Demo](https://app.instawp.io/launch?s=wpmediaverse&d=v2)** | **[Get Pro](https://wbcomdesigns.com/downloads/mediaverse-pro/)** | **[Documentation](https://wpmediaverse.com/docs/)**

MediaVerse is a complete media platform for WordPress - built on custom database tables, not wp_posts. Your community gets photo uploads, albums, reactions, comments, follows, direct messaging, AI moderation, and a full lightbox experience. Your site stays fast no matter how many uploads come in.

**Why MediaVerse?**

Every other WordPress media plugin (rtMedia, MediaPress, BuddyBoss Media) stores uploads in wp_posts. On active communities, that table grows into tens of thousands of mixed rows. MediaVerse uses 23 dedicated, indexed tables of its own - media queries never touch your posts, pages, or products.

**What You Get (Free)**

* **Custom Table Architecture** - 23 indexed tables keep media, albums, social activity and messages out of WordPress core data
* **Media Uploads** - Drag & drop with MIME validation, EXIF stripping, duplicate detection, thumbnail generation
* **Albums & Collections** - Albums group a member's own uploads (ordered, with a cover); collections gather media from anyone on the site, by smart rules or (with Pro) a Save button
* **Social Layer** - Reactions (6 types), threaded comments, favorites, @mentions, follow/unfollow, sharing
* **Direct Messaging** - Text, media and voice messaging between members, with read state and typing indicators, and no third-party service needed
* **AI Moderation** - OpenAI scans uploads automatically. Flag, hide, reject, or delete before they go public
* **Privacy Controls** - Public, logged-in, members-only, friends, group, space, private and custom-access levels, validated on every write
* **Explore Feed** - Public media grid with filtering by tag, album, user, and media type
* **Lightbox** - Full-screen with reactions, comments, favorites, share, gallery navigation - no page reload
* **BuddyPress Integration** - Activity uploads (1-6 per post), profile/group media tabs, lightbox in feed
* **8 Gutenberg Blocks** - Media grid, upload, player, album viewer, stats, explore feed and member photos in the inserter, plus the PDF Viewer, which existing pages keep but the inserter no longer offers
* **122 REST API Endpoints** - 26 controllers covering every operation for headless/decoupled builds
* **20 WP-CLI Commands** - Bulk operations, migrations, cache management, moderation
* **14 Shortcodes** - Drop media features into any page or widget
* **Webhooks** - Outbound event webhooks with HMAC-SHA256 signing via Action Scheduler
* **GDPR** - Full data export and erasure via WordPress privacy tools

**Pro Adds**

* 4 more layouts: Instagram, Pinterest, Flickr and Dribbble
* Photo Challenges, 1v1 Battles, Tournament Brackets
* Points, Streaks, Boosts gamification engine
* Member document drives with folders, sharing, search, trash and in-page previews
* Amazon S3, BunnyCDN, Cloudflare R2 and DigitalOcean Spaces cloud storage drivers
* Whisper AI captions on the web player, the MediaVerse mobile app and the REST API
* Video chapters for the MediaVerse mobile app and the REST API (the web player does not show chapters yet)
* Stories, leaderboards, and a Flickr import connector
* Google Vision, AWS Rekognition, and Claude (Anthropic) moderation
* Migration importers (rtMedia, MediaPress, BuddyBoss)

**For Developers**

* PSR-4 architecture with service container and lazy-loaded dependencies
* 230+ action and filter hooks for extensibility
* Template override system - copy to your theme and customize
* AI provider abstraction - bring your own provider
* Storage driver pattern - local, or a cloud driver from Pro, or your own
* WordPress Interactivity API - zero legacy JavaScript

MediaVerse embeds and plays the file that was uploaded. It does not transcode, re-encode, or shell out to a video processor, and it ships no exec-family calls in either plugin, so a security scanner has nothing to flag.

== Installation ==

1. Upload `wpmediaverse` to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **MediaVerse > Settings** to configure upload limits, AI, and privacy defaults
4. Use the Gutenberg blocks or shortcodes to add media features to your pages

== Frequently Asked Questions ==

= Does this require BuddyPress? =

No. MediaVerse works as a standalone plugin. BuddyPress integration (activity feed, profile tabs, friend-based privacy) activates automatically when BuddyPress is detected.

= What AI providers are supported? =

The free plugin includes OpenAI, on the gpt-4o-mini model by default. MediaVerse Pro adds Google Vision, AWS Rekognition, and Claude (Anthropic). Additional providers can be registered via the `mvs_ai_providers` action hook.

= Does MediaVerse convert or transcode my videos? =

No. It stores and plays the file that was uploaded, and it does not run FFmpeg or any other external binary. A video that will not play in a browser needs converting before you upload it.

= Can I override the templates? =

Yes. Copy any template from `wpmediaverse/templates/` to `your-theme/wpmediaverse/` and customize it.

= How do I import from rtMedia? =

The importers ship in MediaVerse Pro. With Pro active, run `wp mvs import-rtmedia` (or `import-mediapress` / `import-buddyboss`), with `--dry-run` first to preview, or use MediaVerse > Import in the admin.

= What are the shortcodes? =

* `[mvs_gallery]` - Media grid
* `[mvs_upload]` - Upload form
* `[mvs_album id="123"]` - Album viewer
* `[mvs_player id="456"]` - Media player
* `[mvs_stats]` - Stats dashboard
* `[mvs_dashboard]` - User dashboard
* `[mvs_collection]` - Collection display
* `[mvs_profile_edit]` - Profile editor
* `[mvs_documents]` - Document listing
* `[mvs_explore_feed]` - Explore feed
* `[mvs_member_photos]` - One member's photos
* `[mvs_pdf_viewer id="789"]` - PDF viewer
* `[mvs_usage_history]` - Member usage history

== Screenshots ==

1. **Explore Page** - Instagram-style media grid with search and tag cloud filtering.
2. **Dashboard** - User media management with albums, favorites, and collections tabs.
3. **Single Media** - Full media view with reactions, comments, favorites, and sharing.
4. **Album View** - Album page with cover image, item grid, and sequential playback.
5. **Admin Overview** - At-a-glance stats, quick links, recent uploads, and system status.
6. **Settings** - Tabbed settings with upload limits, display options, permissions, and AI config.
7. **BuddyPress Profile** - Media tab on user profiles with album support.
8. **Moderation Queue** - AI-flagged media review with approve/reject workflow.

== Credits ==

Reaction emoji are Microsoft Fluent Emoji (https://github.com/microsoft/fluentui-emoji), licensed CC BY 4.0.

== Changelog ==

= 2.8.3 - January 2027 =

* New      - Reorder the photos on your album page by dragging, or with buttons on a phone and by keyboard.
* New      - Delete account on the Edit Profile page: confirm with your password, or by an emailed link if you have none, then the account is paused for 7 days with a Cancel link before everything you posted is deleted.
* New      - Users > Deletion pending lists the accounts waiting to be deleted, soonest first, each with Cancel.
* Improve  - Deleting a member clears their MediaVerse data in small background steps, so a very active member never times out.
* Improve  - The mobile app shows your site logo when no app logo is set.
* Improve  - Online Status Visibility also covers when a member read a direct message, and BuddyNext follows it.
* Improve  - With BuddyNext active, its account deletion setting also decides whether the MediaVerse app can delete an account.
* Improve  - The Stats screen shows downloads, and its figures are at most 5 minutes old.
* Improve  - A private document someone shared with you is marked Shared with you.
* Improve  - The photo edit window links to the album that sets who can see the photo.
* Improve  - Every upload box says which file types it takes and how large a file can be.
* Improve  - The chat attach button names the file types and size it takes.
* Improve  - After a decision, the moderation screen stays on the tab you were working through, and its menu count is right at once.
* Improve  - The floating upload button shows an upload arrow, so it is not mistaken for a new post button.
* Improve  - The abuse contact in the mobile app is only the address you set, and leaving it blank hides the row.
* Improve  - While the app is on and no Abuse contact email is set, the Mobile App tab says so beside the field.
* Fix      - Deleting a member always deletes their photos, albums and collections, also when the admin picks Attribute all content to; their WordPress posts still go to that person.
* Fix      - Messages a deleted member sent stay in the other person's conversation, from a deleted account, also when the account is deleted in wp-admin or by another plugin.
* Fix      - Starting a chat with a member another plugin reports as not found answers the same as for a member who does not exist.
* Fix      - Changing your profile photo deletes your old picture only when it is your own file on this site.
* Fix      - A member whose account waits to be deleted is left out of the WordPress users API for everyone but site staff, as in the users sitemap.
* Fix      - A message sent from the app or the API keeps the words after a "<" sign.
* Fix      - Searching a conversation finds text with &, < or >, such as "R&D".
* Fix      - The unread message total drops at once when a message is deleted or unsent.
* Fix      - A media or document title over 255 characters is refused with a clear message instead of a server error, in the app, the website and the wp-admin document screen; a < sign counts as 4 characters.
* Fix      - Edit is offered on a message only while its sender can still write in that conversation.
* Fix      - A chat thread and its live updates load with the same few queries however many messages carry reactions or are still open to edit.
* Fix      - The Explore Feed, Member Photos and PDF Viewer shortcodes no longer log a PHP warning on WordPress before 7.1.
* Fix      - Member Photos links to the BuddyPress profile without a deprecation notice on BuddyPress 12 and later.
* Fix      - A file sent from BuddyNext or the app shows in the chat panel instead of an empty bubble.
* Fix      - Deleting a post deletes every photo or file in it and its activity, not only the photo on screen.
* Fix      - On a multisite network, a member's profile photo is no longer lost when their profile is viewed on another site.
* Fix      - Mobile App: an incomplete Abuse contact email keeps the address already saved and says why, instead of erasing it.
* Fix      - The email link that cancels an account deletion no longer says it worked when the deletion had already started.
* Fix      - With no administrator on the site, a member's account deletion erases nothing until there is one.
* Fix      - A photo on a BuddyPress Media tab opens one viewer, not two.
* Dev      - `mvs_report_submitted` passes what the member wrote, and `mvs_conversation_read` passes the conversation type.
* Dev      - New action `mvs_prime_channel_access`, so the plugin that owns a channel's place can load what its answer needs for a whole list at once.
* Dev      - `mvs_hold_uploads_for_moderation` also passes the media type and whether the file is sent in a chat. New action `mvs_held_upload_published`.
* Dev      - New filters `mvs_message_edit_window` and `mvs_message_remove_for_me`, action `mvs_message_edited`, and `PATCH /messages/{id}`.
* Dev      - `UserDeletionService::purge_member_rows()`, `process_cascade_batch()` and `cascade_pending()` are deprecated and forward to the one account erase job.
* Fix      - With BuddyNext active, the chat button, messages and media buttons use the community's color; without it, the chat button uses the theme's on every page.
* Fix      - Saved links follow who can see an item now, not who could when the link was made.
* Fix      - Members hidden by the community plugin are left out of every list, for visitors too.
* Fix      - An unsent or deleted message shows one note, with no reactions and no quoted reply, and takes no new reaction.
* Fix      - A site moderator reviews public media and what is reported or held, everywhere the plugin lists or decides on media. Administrators keep full access.
* Fix      - Albums, collections, documents and comments leave out members in a block with the viewer.
* Fix      - A block between two members of a group chat no longer stops them writing to the group.
* Fix      - A chat list shows the message before one that was deleted, on every open screen.
* Fix      - Deleting a chat with thousands of messages finishes the job when it was cut short.
* Fix      - A photo waiting for approval follows its Space when the Space changes who can see it or is deleted.
* Dev      - New actions `mvs_message_changed` and `mvs_message_typing`, for live updates.
* Dev      - New filter `mvs_member_text_check` and action `mvs_member_text_saved`: a host plugin checks captions, comments, and album, collection, document and folder names, new and edited, in one place.
* Fix      - A message request can be reported, and a deleted message no longer counts as unread.
* Fix      - Photos on your own album page fill the row like they do for visitors.
* Fix      - Reordering an album keeps a move made just before Load More, and a tap on a photo while reordering no longer opens it.
* Fix      - Comment previews and feeds of one member's albums follow the same member rules as every other list.
* Dev      - New filters `mvs_dm_store_file` and `mvs_message_media_share`: an add-on can store its own file type in a chat and say how the message shows it.
* Dev      - `GET /feed` takes a `type`: `media_upload`, `media_reaction`, `media_comment` or `user_follow`.
* Fix      - A member who may only look at an item gets no buttons to save, share, react or comment.
* Fix      - The Documents count is the number of files in your own library; it included files you added to a group or Space.
* Fix      - On a phone, the button that removes a photo from the upload window is round, and "Popular tags" shows only when there are any.
* Fix      - An item's moderation history keeps every decision; only the last one was kept and none were shown.
* Fix      - App login with a password sends administrators, editors and members with two-factor login (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA) to the website, closes with the app when Pro is not licensed, and refuses logins WordPress would rewrite so they cannot dodge the lockout.
* Fix      - App login with a password answers an empty login or password like a wrong password, and counts only wrong tries against a shared network (30 in 15 minutes) and against a login (5), so members signing in on shared Wi-Fi are no longer locked out.
* Fix      - The app is told whether password login will be answered (it no longer shows a form that always fails), a two-factor plugin we cannot ask counts as yes, and sites behind a proxy can opt in to the real visitor address for the login limits.
* Fix      - App login with a password no longer lets a login cookie stand in for the password, and sends members of more two-factor plugins (Solid Security, All-In-One Security, Shield, miniOrange, Loginizer, Wordfence and WP 2FA role requirements) to the website.
* Fix      - Pictures in blocks and shortcodes keep their size and shape when a theme or page builder styles every image on the page.
* Fix      - Ctrl, Cmd or Shift + click on a photo link opens the photo's page in a new tab or window instead of the viewer.
* Security - A mobile app key can no longer be exchanged for a website login cookie.
* Dev      - New filter `mvs_can_take_part` and `can_take_part` in `GET /media/{id}`: one answer for reacting, commenting, saving and sharing. `ModerationService::hold()` and `release()` let a host plugin hold an item for review and end its own hold.
* Dev      - Channels: a plugin that owns a place can give it one conversation (`Messaging\Channels`) and decide who reads, writes, reacts and moderates through the new filter `mvs_channel_access`.
* Dev      - `mvs_message_sent` passes a sixth argument with the message's `content` and `parent_id`.
* Dev      - New filter `mvs_can_react`: a host plugin can close an item to new reactions. `GET /media/{id}` says so in `can_comment` and `can_react`.
* Dev      - A photo's `album` in the REST reply has `link` and `inherits_privacy`.
* Dev      - `user_can( $user, 'moderate_mvs_media', $media_id )` is asked per item, so `user_has_cap` can answer for one item (0 for every item).
* Dev      - `GET /media` without `author` no longer sends `X-WP-Total`: it was an estimate that changed with every page. `X-WP-TotalPages` still says whether more follow.
* Dev      - `GET /conversations` returns the member's conversations, the same as `GET /me/conversations`.

= 2.8.2 - December 2026 =

Specific People privacy works, comment counts stay right, messages handle reactions and deletions properly, and the app contract is complete for sign-in, push and offline sync. Lockstep with WPMediaVerse Pro 2.8.2 - install and test both together.

* New      - Every block has a Typography panel, and the Media Grid's style settings apply on the Pro feed layouts too.
* New      - The BuddyPress composer's "Who can see this post" shows from the start and also applies to a text-only update.
* New      - Administrators' tools (the abilities REST API, an MCP bridge, an AI chat) can set up MediaVerse, change its settings, add or remove demo content, and manage media, albums, collections, moderation and reports.
* New      - More abilities for administrators' tools: tags, categories, deleting albums and collections, smart collection rules, member storage limits and suspension, trash and restore, removing reported media and running the AI review again; lists answer 10 rows with a link to the admin screen, and every ability says what it answers.
* Improve  - The small texts in a chat message are easier to read.
* Improve  - Explore and message lists ask the database less often.
* Improve  - Every empty Explore feed shows one panel that says why it is empty: unknown tag or category, no search results, nothing of that type, or no media yet.
* Improve  - Member search leaves out people blocked either way, suspended members and spam accounts.
* Improve  - An expired signed link to members-only, followers or private media still opens for a signed-in member who may see it.
* Improve  - Push and notification text arrive in the recipient's language.
* Improve  - Picking your own message reaction again takes it off, and reaction chips have a name for screen readers.
* Improve  - Document lists show the whole date, however long it is.
* Improve  - On a phone, the chat panel's conversation list scrolls inside the panel.
* Improve  - Adding demo content through an ability can preview first with dry_run.
* Improve  - Demo content from an administrators' tool loads its photos in short steps, so slow hosting does not time out.
* Improve  - The chat poll says when each other member last read the conversation, so apps refresh "Seen" without reloading the chat.
* Improve  - Save is the one word for keeping an item: My Media, collections, notifications and the privacy export say Saved instead of Favorites.
* Improve  - Admin filters, search fields and bulk checkboxes have names for screen readers.
* Improve  - The photo viewer shows the date.
* Improve  - The Add-ons page lists the plugins on your site, what you can add, our themes and the Wbcom Collection, and installs a free plugin, the Wbcom Assistant included, in one click.
* Improve  - A new Free vs Pro page shows what each edition does for you, and offers Activate when Pro is installed but not active.
* Improve  - Every settings screen has the same clear layout, with larger fields and buttons and a menu that fits a phone.
* Fix      - A "<" typed in the title or description of a photo, album, collection or document is kept.
* Fix      - Comments and the details of a report keep everything a member types, backslashes included.
* Fix      - A renamed or deleted category or tag shows correctly on its media at once. The update corrects stored category names in the background.
* Fix      - Deleting media also deletes its statistics. The update removes statistics whose media is already gone.
* Fix      - The number of unread messages is correct after every message.
* Fix      - Load More on Explore works while the member suggestion box is shown.
* Fix      - In the upload block on a phone, the privacy list stays inside its box.
* Fix      - A media link whose name is only digits (camera files such as 1000136963.jpg) opens that item, not a missing page or another item; new uploads get a name such as media-1000136963.
* Fix      - Hide on Desktop, Tablet and Mobile now works on every block; a block already set to hide starts hiding after the update.
* Fix      - Specific People privacy now opens an item to the people listed; before, nobody on the list could see it.
* Fix      - Media comment counts stay right on every delete, unapprove, spam and trash, and a background recount repairs counts the old code left wrong.
* Fix      - A short address (/?p=ID) of an album or collection no longer shows its name to a visitor who may not open it.
* Fix      - A deleted message leaves no words in a reply that quoted it.
* Fix      - A member who left or was removed from a group chat can no longer read it or get its notifications.
* Fix      - A group chat always keeps an admin: when the last admin leaves or their account is deleted, the longest-standing member takes over.
* Fix      - A message with "<" or "&" in it, such as "if a<b", now arrives whole instead of stopping at the "<".
* Fix      - Pinning more conversations than allowed says so instead of failing with an error.
* Fix      - A suspended member may delete their own comment but not edit it.
* Fix      - Uninstalling with --deactivate no longer logs a fatal error from the bundled Action Scheduler.
* Fix      - A message or photo caption keeps the line breaks you typed.
* Fix      - Descriptions and album and collection titles show "&" as typed.
* Fix      - Comments show "&" and "<" as typed, in the lightbox and on the media page, and saving one unchanged keeps it as it was.
* Fix      - Media titles show "&" and "<" as typed in the lightbox, the Edit media window, My Media and on cards loaded by Load more.
* Fix      - Notifications, album names and image descriptions for screen readers in My Media show "&" and "<" as typed.
* Fix      - Editing a Followers album shows its real privacy and offers every level the site allows.
* Fix      - A tag of two words in the lightbox, such as "lake district", opens its Explore page instead of "not found".
* Fix      - A photo caption typed on several lines keeps its lines in the lightbox, as on the media page.
* Fix      - Short Explore tag chips such as "All" have their label centred.
* Fix      - My Media no longer scrolls sideways on a phone when the notification bell shows an unread count.
* Fix      - Edit, tags, replace, share, report and download work on a site installed in a subfolder.
* Fix      - All Media and Documents say so when a bulk action is applied with nothing selected, instead of reloading with no message.
* Fix      - The update-media ability takes category ids, the way categories are saved, so sending a category name no longer clears an item's categories, and an id that does not exist is refused with nothing changed.
* Fix      - The settings abilities read the upload role picker as the screen shows it, so sending it back no longer takes the right away from every role; an empty key removes it, and a switch refuses anything but true or false.
* Fix      - A member who blocked you, or whom you blocked, no longer shows when they last read a shared chat.
* Fix      - A bio with "<" or "&" comes back exactly as typed, in the app, on the profile and in the edit box, and text between "<" and ">" is no longer lost on save.
* Fix      - A profile's post count counts a multi-photo post once, the same as its grid.
* Fix      - Download in the app saves the photo or file on screen instead of opening it in a new tab.
* Fix      - An album or collection description with nested block comments can no longer leave a working block comment behind.
* Fix      - A block's Typography settings now reach the Explore Feed filter buttons, search box, suggestions and Load More, scaled from the block size; blocks without Typography look as before.
* Fix      - Turning Messages off from another plugin, such as BuddyNext, works on a site where the switch was never saved.
* Fix      - Remove Demo Data also removes the demo competitions and puts the competition switches back as they were.
* Fix      - A real member whose login matches a demo member's is no longer given demo photos, an avatar or a streak.
* Fix      - Remove Demo Data does nothing on a site where demo content was never added.
* Fix      - Saving the maximum upload size for the first time stores the size entered instead of a far larger one.
* Fix      - With BuddyNext active, MediaVerse blocks and shortcodes on an ordinary page keep their styles, so the Explore Feed type buttons no longer show as plain browser buttons and its photos keep their grid on block themes.
* Fix      - The Explore Feed type buttons now filter the feed and show the "Nothing of this type yet" panel when a type has no media, Load More keeps the search, the Load More button is styled on block themes, and with two feeds on one page each button and Load More act on its own feed only.
* Fix      - The Documents screen lists live documents, with Trash as its own view, so its count matches the Overview.
* Fix      - The media count on the Overview leaves out files sent in private messages.
* Fix      - Overview totals update as soon as an item is trashed, restored or approved, or an album is added or removed.
* Fix      - Buttons in dark mode have white text on a deeper colour.
* Fix      - On phones the Upload button sits above the chat button instead of under it.
* Fix      - With Members Only or a private community on, the album and collection lists, tag and category pages and their feeds ask visitors to sign in, and WordPress's own media list leaves out members' profile pictures.
* Fix      - A member whose account is waiting to be deleted can sign in to the app again to cancel it.
* Fix      - Apps can set Specific People privacy: the people are sent with the upload, edit or bulk change, and a change without anyone named is refused.
* Fix      - Demo content from an administrators' tool adds all its photos, sends no email or notification, and says when something could not be added.
* Fix      - A file over a size limit below 1 MB is refused with the real limit, not "0 MB".
* Fix      - The page links under a Media Grid block open the next items, on pages and posts, and two grids on one page turn separately.
* Fix      - An item saved with an older date, such as an imported photo, shows in the activity stream on its own date instead of as new today.
* Fix      - The sample gallery spreads its photos, albums and contests over the last three months, and removing it also clears its usage records.
* Fix      - The message for a video that cannot play is readable on the dark player in light mode.
* Fix      - The message for a video that cannot play shows every time. Often there was only an empty dark box.
* Fix      - A collection in My Media shows how many items it holds. Collections you filled by hand always said 0 items.
* Fix      - The details of a video, sound or document in All Media say file, not image.
* Fix      - A signed-in member your community rules keep out gets a clear refusal (403, was 401), so the mobile app no longer signs them out.
* Security - The app sign-in password field accepts the account password only.
* Security - A private or members-only album or collection has no embed card for anyone, and a card saved before it went hidden stops showing.
* Security - Message moderation reads the text as the reader sees it, link addresses and titles included, so a coded word or a hidden link cannot pass the word filter.
* Dev      - The REST docs say that titles, names and comments are sent as stored: decode HTML entities once.
* Dev      - GET /mvs/v1/app/config carries the app contract: app, contract_version, app_enabled, links and messaging.max_pinned. The app connects only when a plugin answers mvs_app_enabled with true; Pro does while its licence is active.
* Dev      - App sign-in answers in the standard shape, refuses where the app is turned off, and a reconnect replaces only our own app's older credentials.
* Dev      - Push keeps one device row per app install, names the app with app_id, and answers the host's mediaverse_app_reaches_user filter.
* Dev      - List routes take since and after cursors, send ETag and 304 on the app's reads, and there is one counts route; messages page by message id.
* Dev      - An Idempotency-Key makes a retried upload, comment or message return the first result.
* Dev      - POST /mvs/v1/media takes allow_comments and allow_download, so an app sets both switches at upload; on the site they stay in the Edit media window.
* Dev      - Member search pages with X-WP-Total and X-WP-TotalPages, feed items carry preview_comment, comments carry their edit time and the blocked list pages.
* Dev      - A standalone site's REST CORS lets browser clients send Idempotency-Key, If-None-Match, If-Modified-Since and Range, and read ETag and the message cursors.
* Dev      - New TemplateHelpers::render_explore_empty_state() draws the empty Explore panel for every feed layout.
* Dev      - New wp mvs recount-comments repairs stored comment counts on demand.
* Dev      - /feed, /me/notifications and /media send the next page's cursor in X-MVS-Next-Cursor, and media queries take authors_not_in and search_tags.
* Dev      - /mvs/v1/app/config carries report_reasons and the shared branding block, and follower and following lists carry follow_requested.
* Dev      - New TemplateHelpers::as_typed() gives a saved title, description or comment back as typed, for scripts and edit fields.
* Dev      - Templates updated (2.8.2): album.php, explore.php, media-single.php, partials/chat-media-card.php, partials/chat-message.php, partials/chat-panel.php, partials/dashboard-content.php.
* Dev      - The placeholder abilities are replaced by working ones. New filters mvs_ability_public, mvs_abilities_rest_table, mvs_ability_setting_rules and mvs_file_types_field_present, and action mvs_abilities_register_settings.
* Compat   - Requires WPMediaVerse Pro 2.8.2 when Pro is active. Install both updates together.

= 2.8.1 - December 2026 =

MediaVerse now speaks all ten of its languages, owners can turn comments off for one item, and private photos stay private everywhere. Lockstep with WPMediaVerse Pro 2.8.1 - install and test both together.

* New      - MediaVerse ships complete translations for German, Spanish, French, Italian, Japanese, Korean, Dutch, Brazilian Portuguese, Russian and Simplified Chinese, so a site in one of these languages shows MediaVerse in it on member pages and in wp-admin.
* New      - Owners can turn comments off for a single media item from its edit window; the item then shows "Comments are turned off for this item." and comments already posted stay visible.
* New      - Members are told when someone replies to their comment, on the MediaVerse bell and, with BuddyNext, on the BuddyNext bell.
* Improve  - A gallery shortcode or Media Grid block with no layout set now uses the site's feed layout, the same as Explore.
* Improve  - The album page asks before a privacy change that would hide its photos or show them to more people, the same as My Media.
* Improve  - On a BuddyNext space album, whose photos keep their own privacy, the album screens no longer warn that a privacy change will change its photos.
* Fix      - French translations now load on the front end and in wp-admin, in the formal "vous".
* Fix      - A member's own Only me media no longer shows in Explore and the shared feeds; it stays on their own profile and My Media.
* Fix      - A cloud-stored photo made private now comes back to the site under a new file name, so its old public link stops working.
* Fix      - Deleting a reply or a mention now removes its notification from the BuddyNext bell too.
* Fix      - The lightbox no longer invites "be the first to comment" on an item with comments turned off.
* Fix      - With BuddyNext active, the battle invite and document share emails now follow their switches under Settings > Emails.
* Fix      - On a server without ImageMagick, an iPhone HEIC photo is refused with the steps to send it as JPEG, not as a broken file.
* Fix      - In BuddyNext, an alert several people share names the person who is left in it when another one deletes their account.
* Dev      - GET /mvs/v1/app/config carries privacy_choices and default_privacy, so an app's upload picker offers the site's own privacy levels.
* Dev      - Member REST responses carry follow_requested, so an app can show a follow that waits for approval.
* Dev      - Album REST responses carry inherits_privacy, false when the album's photos keep their own privacy.
* Dev      - Community notification payloads for a reply or a mention carry the comment as item_type and item_id, and the visibility filter answers per comment.
* Dev      - MediaVerse 2.8.1 asks for MediaVerse Pro 2.8.1 and shows the update notice for an older Pro.
* Dev      - Templates updated (2.8.1): album.php, collection.php, cpt-archive.php, media-single.php, partials/dashboard-content.php, partials/media-edit-form.php, partials/shared-ui-frame.php.
* Compat   - Aligned with WPMediaVerse Pro 2.8.1. Install both updates together.

= 2.8.0 - December 2026 =

iPhone photos and voice memos upload, every upload follows the owner's file settings, the lightbox opens on the photo you clicked, and replacing a file no longer waits on cloud storage. Lockstep with WPMediaVerse Pro 2.8.0 - install and test both together.

* New      - iPhone photos (HEIC) and voice memos (M4A) upload as media, and Replace converts a HEIC photo too; an upgraded site still on the default list of upload types gets both turned on, and a list you changed stays as it is.
* New      - The upload window takes photos, videos and audio together as one gallery, with a row per file, details that can apply to all, and duplicates named.
* New      - An album page can add media you already shared, not only new uploads.
* New      - Members see their own uploads held for review on their Media tab, marked Under review.
* New      - A group chat shows who added whom, as a line in the thread ("Aisha added Ben and Carol").
* New      - Searching members with an @handle finds that member.
* New      - Moderation opens on the tab that has work, shows each report's details and reason, and can remove the media and resolve the report in one step.
* New      - The chat Requests tab shows how many message requests are waiting, and each pending conversation is labelled Request.
* New      - With BuddyNext active, the floating chat now shows on every page for signed-in members, with the same conversations as BuddyNext Messages; turn it off or move it to the left corner under MediaVerse > Settings > Messages.
* New      - The floating chat links to the full inbox.
* Improve  - Chat, avatar, Replace and every file picker follow the owner's allowed file types and size limit, and a file that is too big or not offered is refused in the browser, by name, before it uploads.
* Improve  - The file type settings say when WordPress itself refuses a type.
* Improve  - Replace stores the new file on the server and copies it to cloud storage in the background, like a new upload, so a member no longer waits on the cloud; old copies leave the server at once and the cloud shortly after.
* Improve  - The lightbox opens on the photo that was clicked, and on phones the photo and the details panel share the screen so the panel's actions stay in view.
* Improve  - BuddyPress activity photos open the shared lightbox, several photos posted from the activity composer show as one gallery on the member's Media tab, group albums open inside their group, and the Media and Documents sub-tabs have their own icons.
* Improve  - In the justified grid a lone last tile keeps its natural width instead of stretching, and fills its row once it is half the row or wider, as on a phone; phone tiles wrap instead of shrinking.
* Improve  - A gallery badge shows on every layout's tiles.
* Improve  - Chat colours follow the theme, a two-person chat shows "typing...", and a group chat names who is typing.
* Improve  - New group shows only to members the site allows to start a group.
* Improve  - The My Media upload panel lists each picked file, and its profile prompt names what is missing and tells a real Gravatar from the placeholder.
* Improve  - Admin media lists show a draft or trashed item as "Not visible" instead of its privacy, use short privacy badges, show the AI column only when an AI provider is set, and explain the Draft view.
* Improve  - The Overview sends new owners to the Upload page and lists every MediaVerse page.
* Improve  - The AI auto-analyze and AI auto-moderate settings say what they do and what they cost.
* Improve  - In the edit forms Save is the primary button, and "Update URL slug" sits under the title it belongs to.
* Improve  - New sites start with the member emails a member needs.
* Improve  - Documents follow their own download switch instead of the Media one.
* Improve  - One daily maintenance job replaces the polling background events.
* Improve  - On the Plugins screen the licence activation warning sits in MediaVerse's own row instead of stacking with other notices.
* Improve  - Unsubscribe pages name the site and link back to it.
* Improve  - Counts read as words, such as "1 photo" and "3 photos".
* Improve  - Making a large cloud album private moves the first rows at once and the rest in the background.
* Improve  - Clearing a removed file from the CDN cache runs in a background job.
* Improve  - Every secret settings field has a button to show or hide its value.
* Improve  - The Messages settings hide the options that only apply to messaging while messaging is off.
* Improve  - The Tags list has sortable headers top and bottom, expandable rows that tell screen readers their state, and pages instead of one long list.
* Improve  - The Overview and All Media screens explain an empty list and offer the next step, including Clear filters after a search with no match.
* Improve  - Max Upload Size says when the saved value is above what the server accepts, and how to raise the server limit.
* Improve  - Explore and the media feeds no longer count the whole library for every page, so big libraries load faster; the toolbar reads "1,000+ items" past 1,000.
* Improve  - Albums check private photos shared in chat or entered in competitions with one lookup per page instead of one per photo.
* Improve  - A rate-limited request answers with Retry-After and X-RateLimit headers.
* Improve  - Deleting or moving many cloud files clears the CDN in a few background batches instead of one call per file, and a CDN that refuses to clear a file is logged in MediaVerse > Logs.
* Improve  - Every admin list, Documents included, pages with the same page links sized for touch, and an empty Documents list shows the same empty panel as the other lists.
* Improve  - Every empty Explore view shows the same empty-state panel, which screen readers announce.
* Improve  - Every MediaVerse admin screen has the same page header, follows the admin colour scheme, and keeps its tables readable on phones.
* Improve  - Front-end buttons and form fields share one style, and fields use 16px text on phones so the page does not zoom.
* Improve  - Removing a profile photo asks first, and every message on the profile edit screen can be translated.
* Improve  - The Messages page shows logged-out visitors a Log in screen that brings them back to their messages.
* Improve  - With Yoast SEO, Rank Math, All in One SEO, SEOPress or The SEO Framework active, a media page's share title, description and image go through the SEO plugin, so the page prints one set of share tags.
* Improve  - On the Reign theme, MediaVerse pages are set to Full Width once, and a layout the owner picks afterwards is kept.
* Fix      - With location removal on, PNG and WebP uploads no longer keep their GPS position, including damaged files, which are repaired or refused.
* Fix      - The profile Message button opens the Messages page when the floating chat is turned off or hidden on that page.
* Fix      - The Messages page keeps working after permalinks are saved while messaging is turned off.
* Fix      - An image whose picture data is damaged is refused with a clear message instead of being stored as a broken tile.
* Fix      - A member who declined a message request no longer receives hidden follow-ups: the sender is told the member is not accepting messages from them.
* Fix      - In My Media, the lightbox steps through a gallery's photos in the same order as the tiles, and Esc returns focus to the photo last shown.
* Fix      - Default Privacy Level and the BuddyPress post privacy offer Followers, like every upload picker.
* Fix      - The chat's All, Unread, Requests and Archived filters tell screen readers which one is on.
* Fix      - MediaVerse no longer removes the share tags another plugin prints.
* Fix      - The log-in-to-view page of a members-only item tells search engines not to index it and has no canonical link, with or without an SEO plugin.
* Fix      - With The SEO Framework active, media and member pages are no longer marked noindex.
* Fix      - Opening an unsubscribe link no longer unsubscribes on its own: the page asks first, and its button or a mail client's one-click unsubscribe does it.
* Fix      - Editing an item while site downloads are off no longer turns that item's downloads off for good.
* Fix      - Replace File keeps the item's kind.
* Fix      - The Favorites collection keeps its fixed name and visibility, and an existing manual collection stays manual on the free plugin.
* Fix      - Mark all read says when it fails, and the album and collection back link returns the owner to their list.
* Fix      - Single media, member media pages, Messages and the Compete pages show the site's Divi Theme Builder header and footer, and Yoast and Rank Math give them their own title, canonical and share link.
* Fix      - Full-screen MediaVerse views sit above theme headers on phones.
* Fix      - On the single media page a long author name keeps the avatar round and the streak badge visible.
* Fix      - Selects on Explore and the BuddyPress upload field keep the theme's arrow, and Explore leaves no empty strip below the footer.
* Fix      - MediaVerse's own warnings show again on its admin screens.
* Fix      - Settings > Pages offers the Explore Documents page only where documents can show.
* Fix      - Screen readers hear every Follow button's pressed state, the followers list's Follow labels are translated, one Public option shows in the privacy menus, and the album picker has no nested button.
* Fix      - Keyboard focus rings show in the lightbox, full screen, dashboard thumbnails, edit dialog checkboxes, chat list and search, profile and edit fields, and the Explore feed search.
* Fix      - Status colours used as text stay readable in light and dark mode.
* Fix      - Moving chat files works when run by cron, and cloud sync and repatriation skip local-only files and media deleted before their job ran.
* Fix      - `wp mvs cloud-thumbs-backfill` counts honestly, calls a dry run a preview, and `--verify` restores a size the CDN does not have.
* Fix      - The Media Grid block's Lightbox switch opens the lightbox, with next and previous across the grid, and its Reactions switch hides the heart count when off.
* Fix      - Explore Documents tells visitors when documents are not available and links to Explore, instead of showing an empty page.
* Fix      - Right-to-left sites get mirrored layouts without double flips, the lightbox arrows and arrow keys follow the reading direction, and a build check keeps one-sided CSS out.
* Fix      - Chat message actions (React, Reply, Unsend, Report) are reachable by keyboard on every message, and system notes have none.
* Fix      - A photo or video in chat sits in a bubble that fits it, with even padding.
* Fix      - The divider above Edit profile in the My Media menu shows in dark mode.
* Fix      - The All Media AI Review link shows only when an AI provider is set.
* Fix      - My Media no longer waits on Gravatar at every visit when the site cannot reach it: a failed check is kept for an hour.
* Fix      - A member locked out of the app login after too many wrong passwords gets a Retry-After header saying when to try again.
* Fix      - Photos opened from My Media and Favourites step through the rest of their post with next and previous, and a photo that fails to load shows an error instead of an empty lightbox.
* Fix      - Touch screens and any window up to tablet width give every MediaVerse control the same 44px tap target, instead of some controls switching at 640, 767 or 1024px.
* Fix      - The tag, upload error and Retry focus rings use the same readable ring colour as every other control.
* Fix      - The All Media detail and AI Review screens show "Media not found" instead of a blank page when the item is missing.
* Security - A signed link to a CDN-only file opens the CDN copy, and the Open Graph image is never signed past the privacy check.
* Security - A photo in the trash is no longer returned by the REST API, except to moderators.
* Security - An image PHP cannot read is only handed to ImageMagick when it is a HEIC photo, so a broken PNG, JPEG or GIF never reaches ImageMagick's parsers.
* Security - A member can no longer send a message that poses as a system line; only the server writes those.
* Dev      - New events `mvs:unread-changed` and `mvs:unread-refresh` keep a host page's unread count in step with the chat, and the `--mvs-chat-offset-bottom` CSS variable lifts the chat above a host page's bottom bar.
* Dev      - `mvs_message_sent` gets the message type as a fifth argument. System lines fire it too, are never unread and get no MediaVerse notification, so a host plugin decides what to do with them.
* Dev      - `mvs_participant_added` also fires when a member who left a group chat is added again, so a host plugin can tell them.
* Dev      - New `mvs_can_create_group` filter and `MessagingController::can_create_group()` decide who may start a group chat.
* Dev      - `mvs_display_timezone` accepts a string or a DateTimeZone everywhere, and `TemplateHelpers::date_label()` uses `Dates::date_label()`.
* Dev      - New `Jobs::at_once()` queues a timed job once even when two requests run in the same second.
* Dev      - The zip no longer ships minified copies of scripts and styles that nothing loads, and the release build fails if one slips in.
* Dev      - `GET /mvs/v1/media` refuses an unknown media_type, orderby or order with a 400, and media_type takes a comma list.
* Dev      - Every MediaVerse REST route refuses a per_page, page or listed value outside its allowed range with a 400 instead of quietly ignoring it, and `GET /mvs/v1/tags` takes page and returns X-WP-Total.
* Dev      - On the global media listing `X-WP-TotalPages` reads one page ahead while more items exist; author listings keep an exact count.
* Dev      - `GET /mvs/v1/me/messages/unread-count` answers `{ unread, requests }`.
* Dev      - New `mvs_privacy_prime_grants` action lets an add-on answer a page of privacy grants in one query.
* Dev      - MediaVerse 2.8.0 asks for MediaVerse Pro 2.8.0 and shows the update notice for an older Pro.
* Dev      - Templates updated (2.8.0): 404.php, album.php, collection.php, cpt-archive.php, explore.php, media-single.php, messages.php, partials/chat-conversation.php, partials/chat-list.php, partials/chat-message.php, partials/dashboard-content.php, partials/follows-modal.php, partials/media-edit-form.php, partials/profile-actions.php, partials/profile-edit-panel.php, partials/router-region-open.php, partials/shared-ui-frame.php, profile-edit.php.
* Dev      - Dates::datetime_input_to_utc() turns a datetime-local field value, read in the display timezone, into stored UTC; it is the inverse of datetime_local_input().
* Dev      - Storage drivers that can clear a CDN implement EdgePurgeInterface (can_purge() and a batched purge( array $paths )).
* Dev      - mvs_rest_require_auth, mvs_rest_can_access and mvs_activity_max_media now get the same arguments at every call site: the request (or null outside a REST request) and the media group key ('' on the composer path).
* Dev      - The four wpmediaverse_ hooks are now mvs_companions, mvs_wp_cron_disabled, mvs_client_nav_enabled and mvs_client_nav_deny_paths; the old names still work and raise a deprecation notice.
* Dev      - Every hook has one full docblock with the release it first shipped in, and coding Rule 14 fails when a hook is fired with different arguments or lacks its docblock.
* Dev      - The hooks Quick Reference in the developer guide is generated from the code and lists every Free and Pro hook with the release it shipped in.
* Dev      - New mvs_media_updated action fires once after an edit changed a media item (REST, bulk, admin and AI review edits), with the changed fields and the editor.
* Dev      - New mvs_album_items_removed and mvs_album_items_reordered actions, with the same arguments as mvs_album_items_added.
* Dev      - New mvs_should_send_email filter skips one member email, and mvs_email_headers filters its headers.
* Dev      - New mvs_comment_response filter for every comment the REST API returns, like mvs_media_response.
* Dev      - The All Media admin list takes extra columns (mvs_media_list_columns, mvs_media_list_custom_column), row actions (mvs_media_row_actions) and bulk actions (mvs_media_bulk_actions, handled on mvs_media_bulk_action).
* Dev      - New browser events mvs:upload-complete, mvs:lightbox-open and mvs:lightbox-close, listed with every other MediaVerse event in the developer guide (JavaScript Events).
* Dev      - Browser events fire through one window.mvsEmit() helper; mvs-favorite-click, mvs-collections-click, mvs-collections-changed and mvs-open-conversation are now mvs:favorite-click and so on, and the old names still fire until 2.9.0.
* Compat   - Tested with WordPress 7.2: a My Media tile click and the Tab key inside the lightbox and dialogs keep working once WordPress hands store actions their events later.
* Compat   - Aligned with WPMediaVerse Pro 2.8.0. Install both updates together.

= 2.7.1 - November 2026 =

A host plugin can stop a suspended member on every message path, phone-recorded videos upload, and a takedown now removes the CDN copy. Lockstep with WPMediaVerse Pro 2.7.1 - install and test both together.

* New      - A member's profile tag chips filter that member's media, stay on the profile and offer only the tags that member used.
* Improve  - Videos recorded on phones or screen recorders (a QuickTime-branded .mp4, or a .mov) upload wherever MP4 is allowed, from the feed, the dashboard and the Upload Media page.
* Improve  - The file dialog on every upload surface lists .mov wherever MP4 is allowed.
* Improve  - One list of allowed file types and one size limit now drive the upload check, every file picker and the settings screen; an unsaved size limit follows the server instead of a fixed 100 MB, and a saved one can never exceed the server.
* Improve  - Block styles print through WordPress's own style handle instead of a hand-written style tag, and the album playlist data rides in a data attribute instead of an inline script.
* Improve  - Move to cloud and Free up server space walk the whole library instead of re-reading the first rows.
* Improve  - The album list, the albums archive and the BuddyPress Albums tab load every card's count and cover for the whole page in a few database queries instead of several per album. Items a viewer may not open still cost one privacy lookup each.
* Fix      - Rejecting, flagging or trashing a public photo on cloud storage removes its CDN copy, so the old link stops working.
* Fix      - A cloud sync no longer records a CDN link for a photo size the CDN does not hold.
* Fix      - Creating a collection or saving an album that the server refuses no longer shows a success message; the dialog stays open and says why.
* Fix      - The My Media bulk Add to album list is ready as soon as items are selected.
* Fix      - The My Media item count and tab badge drop at once after a delete.
* Fix      - Tags typed or pasted with commas in the edit dialog become separate tags.
* Fix      - Editing a collection can no longer blank its title, and a video or audio file can no longer be picked as an album cover.
* Fix      - Following from a profile header or from a post in the Instagram layout updates every Follow button for that member.
* Fix      - Making a public photo private, or rejecting, flagging or trashing it, deletes the CDN objects that were actually handed out, not only the local files, and retries if the cloud is briefly down.
* Fix      - A held, rejected, flagged or draft photo is never pushed to the CDN, and is brought home if it was; restoring, approving or making a photo public again puts it where the rule says.
* Fix      - Only public, published and approved media gets a plain file link; everything else is served through signed links.
* Fix      - A member's Media tab lists and counts the same items for each viewer: visitors and other members see published and approved items their privacy allows, the owner and moderators also see held ones.
* Fix      - A held upload becomes visible when it is approved, and album covers, the stories list and the media stats ignore held, rejected and non-public items.
* Fix      - The AI auto-action you chose (reject or delete) applies in every request, including background runs.
* Fix      - Chat attachment limits can no longer be picked by sending privacy=dm to the media upload, and the optional cover image sent with an upload is checked by its content.
* Fix      - Replacing a file applies the same type check as a new upload, and a profile avatar is judged by its content, not its file name.
* Fix      - On tablets and phones the search fields, the comment Post button, the profile prompt Dismiss button and dashboard card titles reach the 44px touch size, and the My Media tab row stays level.
* Fix      - A reaction or comment that fails to save (offline, a server error) no longer looks saved in the lightbox: the old state stays and an error shows.
* Fix      - If adding uploads to an album fails after an upload, the upload message now says so.
* Fix      - The Max Upload Size field shows a value the server can take, so the first Save on the General tab works, and a new install defaults to the lower of 100 MB and the host limit.
* Fix      - Update packages are verified under the store product names, so the signature check can match them.
* Fix      - Keyboard focus rings show on the lightbox Close and Fullscreen buttons, dashboard thumbnails, the edit dialog checkboxes and chat rows.
* Fix      - On the BuddyPress profile the Upload Media and Create Album buttons have about 24px of space above them on every theme and profile layout, so they no longer touch the sub-tabs.
* Fix      - Making a photo private, or rejecting, flagging or trashing it, now really removes its CDN copy: the clean-up job kept losing the list of files to delete when the site ran it through Action Scheduler.
* Fix      - A CDN delete that fails while moving or taking down a photo is tried three times, then again later (after 5 minutes, 10 minutes, 1 hour, 6 hours and a day) and logged if it still fails, instead of being reported as done.
* Fix      - A held upload that is rejected gets a new file name like any other taken-down photo.
* Fix      - Tapping React or Save twice quickly no longer logs a database error.
* Fix      - A photo larger than 64 megapixels (or 20000 pixels on a side) is refused up front with a clear message instead of exhausting the server, and so is a JPEG built from thousands of tiny segments (it could keep the server busy for minutes). An image or PDF is refused only if it contains a PHP opening tag, which a photo does not by accident: the tag is looked for as PHP reads it, a short tag only in small metadata and never in pixel data, a second photo, a preview or a motion video attached after the image. This applies to the upload, chat, replace, avatar and document routes.
* Fix      - A real JPEG named avatar.php is accepted and stored under a safe .jpg name instead of failing with a server error; a file that is not an image is still refused.
* Fix      - A held upload says it is waiting for a moderator and offers no View link that would lead to a 404.
* Fix      - An album cover is never a private or friends-only item; the next public item stands in.
* Fix      - If a host plugin refuses a chat message and gives its own reason, the member sees that reason instead of "This message could not be delivered."; the upload route now also returns an error code.
* Fix      - Global grids no longer run the gallery-hiding query on a site that has no galleries.
* Fix      - On a site running BuddyBoss Platform, the profile Media, Albums and Documents pages no longer end in a fatal error. MediaVerse does not support BuddyBoss, so its BuddyPress integration now stays off there, decided in one place.
* Dev      - One display timezone and one date formatter for every time shown: Dates::display_timezone(), Dates::date_label() and Dates::datetime_local_input(), with the mvs_display_timezone filter.
* Dev      - New `PrivacyService::is_open_to_all()`, `StorageService::is_cloud_eligible()`, `StorageService::is_local_url()` and `UploadService::reconcile_cloud()`; a storage driver can offer an optional `purge( $path )` that is called after every cloud delete.
* Dev      - New filter `mvs_can_create_conversation` lets a host plugin refuse group creation, for example for a suspended member. It does nothing until a host plugin such as BuddyNext registers a callback.
* Dev      - `mvs_message_content_check` now also runs for attachment-only messages, with an empty text.
* Dev      - New `MessagingService::may_create_group()`, `UploadService::allows_quicktime()` and `UploadService::client_mimes()`.
* Dev      - Templates updated (2.7.1): cpt-archive.php, partials/dashboard-content.php, partials/explore-tag-cloud.php, partials/shared-ui-frame.php.
* Dev      - New `AlbumService::prime_list()`, `MediaRepository::album_items_for_albums()` and `CommentService::get_previews_for_media()` load a page of album cards or comment previews in one batch.
* Dev      - New filter `mvs_can_upload( $allowed, $user_id, $file, $args )` lets a host plugin refuse an upload, a replacement, an avatar or a chat attachment; return false or a WP_Error. It does nothing until a host uses it.
* Dev      - New filters `mvs_max_image_pixels` (default 64000000) and `mvs_max_image_side` (default 20000).
* Dev      - New filter `mvs_buddyboss_active` overrides whether BuddyBoss Platform is treated as active (default: its BP_PLATFORM_VERSION constant is defined).
* Compat   - Aligned with WPMediaVerse Pro 2.7.1. Install both updates together.

= 2.7.0 - November 2026 =

Clearer controls, focus rings and dialogs for every member, safer background jobs, and a plugin that never takes the site down when a PHP extension is missing. Lockstep with WPMediaVerse Pro 2.7.0 - install and test both together. Sites on 2.6.1 to 2.6.4: update to 2.7.0 before you delete the plugin.

* New      - Members can cancel a follow request, and the button shows Requested while it waits.
* New      - Chat Button Position lets the site owner move the floating chat to the bottom left.
* New      - The Media Grid block has a Show pagination switch and adapts to narrow columns and sidebars.
* New      - Deleting a reported item closes its reports, and reports closed because the media is gone say so.
* Improve  - Every field, select, outlined button, chip and pill has an edge that stands out at 3:1 on light and dark themes.
* Improve  - Every control shows a visible ring on keyboard focus, including the Upload media button, Explore filters, Load more and the collection type toggle.
* Improve  - Buttons, badges and Follow labels switch to black text where white does not stand out on the site's brand colour.
* Improve  - On phones the search field draws its own edge, so the content below it sits 7px lower.
* Improve  - The guest login prompt is no longer dimmed, and tag remove buttons are no longer faded.
* Improve  - Share, Report and document share dialogs are named for screen readers.
* Improve  - Sent chat messages and filled chat buttons keep their text readable on any brand colour.
* Improve  - Grid tile hover stats sit on a bottom gradient so the picture keeps its look, stay readable over any photo and also show on keyboard focus.
* Improve  - One media edit form on every surface, with Replace File and a required title on the media page too.
* Improve  - Deleting or merging a tag says when it is still running, and large tag jobs continue in the background.
* Improve  - Dates show in the site's display timezone on every surface, and member emails go out in the recipient's language.
* Improve  - Radii follow the theme and BuddyNext instead of fixed pixels.
* Improve  - Licence notices appear only on Plugins, Updates and MediaVerse screens.
* Improve  - The remove-data option says what is deleted, what stays and where the uploaded files live.
* Improve  - Keyboard focus rings use a text-safe colour that stands out on a pale brand colour, and every MediaVerse button, link and field shows one on themes that reset outlines.
* Improve  - The reply quote in a sent chat bubble stays readable on any brand colour.
* Fix      - The chat send button is disabled until there is something to send, including before the page script has loaded.
* Fix      - MediaVerse no longer stops the site when the mbstring, ctype or fileinfo PHP extension is missing.
* Fix      - Deleting the plugin no longer fails, and uninstall removes its comments, albums and scheduled jobs in batches.
* Fix      - Missing tables are rebuilt on activation, and at most once a day on an admin request.
* Fix      - Deleting many media items queues a few cleanup jobs, and a failing cloud delete retries twice, not four times.
* Fix      - Cloud uploads sync after every image size exists, and never record a size that is not on the CDN.
* Fix      - The activity composer keeps the files that uploaded when one is a duplicate, keeps an Only me photo post for its author, and offers no Only me in groups.
* Fix      - A private album is no longer shown, and a public one no longer hidden, in the Album block.
* Fix      - Pro shortcodes with Pro off show nothing to visitors and a short note to site admins.
* Fix      - An unknown tag or category shows the Explore not found state with status 404.
* Fix      - Back arrows mirror on right-to-left sites, and save errors are readable in dark mode.
* Fix      - The lightbox comments can be reached on a phone, and a closed chat panel is hidden from the keyboard.
* Fix      - Moving hundreds of photos into an album no longer runs extra database queries for every photo.
* Fix      - The Explore Feed block and shortcode style the Load more button on any page.
* Fix      - Load more in the Explore Feed shortcode works for visitors who are not logged in.
* Fix      - The upload button no longer covers the chat Send button while the chat panel is open.
* Security - A plain WordPress Editor is no longer a media moderator; the upgrade removes those capabilities from the stored Editor role.
* Dev      - Action Scheduler 4.0.0 is bundled, the same copy BuddyNext ships, and every background job runs through one queue and one group.
* Dev      - Finished background jobs are cleaned after 7 days; filters `mvs_finished_action_retention_days`, `mvs_failed_action_retention_days` and `mvs_storage_cleanup_max_attempts` tune it.
* Dev      - Deactivation cancels Free's own pending jobs and leaves jobs that finish a committed action; reactivation queues again the jobs a runner failed while MediaVerse was off.
* Dev      - New filters `mvs_can_follow`, `mvs_blocked_either_way_ids` and `mvs_display_timezone`, and new action `mvs_follow_request_withdrawn`; `mvs_report_resolved` now carries the target.
* Dev      - New repository methods `space_drive_media_ids()` and `close_pending_for_target()` for a community plugin deleting a space.
* Dev      - MediaVerse adds its colours, font sizes and spacing to WordPress's theme.json defaults instead of replacing them, and no longer sets the content width.
* Dev      - The .pot now carries JavaScript strings too.
* Dev      - Templates updated (2.7.0): album.php, documents.php, media-single.php, partials/chat-panel.php, partials/dashboard-content.php, partials/explore-tag-cloud.php, partials/media-edit-form.php, partials/shared-ui-frame.php, partials/usage-history.php.
* Compat   - Aligned with WPMediaVerse Pro 2.7.0. Install both updates together.

= 2.6.4 - November 2026 =

Setup that offers demo content, tighter album and collection permissions, and accessibility and upload polish. Lockstep with WPMediaVerse Pro 2.6.4 - install and test both together.

* New      - The setup wizard offers demo content, and demo members get photos.
* Improve  - When the server rejects an upload for size, the message says how large an upload may be.
* Improve  - The upload window stays open on an outside click while it holds files.
* Improve  - Lightbox tags have a visible remove control, and chat search, profile edit, media edit fields and tag remove have accessible names.
* Improve  - Collection pages have a back link, and tooltips open below so they no longer clip the album card.
* Improve  - New group explains why Create is disabled.
* Improve  - Demo content seeding and cleanup are safe to run on a live site.
* Fix      - Settings errors are no longer hidden, and a pending tag is saved with the media.
* Fix      - The unread badge on a chat row, the toast for a mixed photo and video pick, the edited flag on comments and the demo reaction counts show correctly.
* Fix      - The remove button in the activity composer stays round and has a full touch target.
* Fix      - Upload errors stay on screen, and the upgrade to 2.6 no longer fills the log.
* Fix      - Tag focus rings hold against theme input styles, the bulk-select box shows when you hover an item, and overlay controls and the upload button keep contrast in dark mode.
* Fix      - The collection rule builder names the rule it really applies.
* Fix      - Administrators can create and publish albums and collections in wp-admin.
* Fix      - Moderators can take down albums and collections without being able to edit them.
* Security - Only the owner and site managers can edit an album or collection, and only the owner and moderators can delete one, over the REST API and on the front end (in wp-admin only site managers can delete them); editors could change other members' items before.
* Dev      - New method `reaction_types_for_users()` on the media repository returns which reactions a list of members gave an item.
* Dev      - New filter `mvs_story_duration_hours` sets how long a story lasts.
* Dev      - Templates updated (2.6.4): album.php, collection.php, media-single.php, partials/chat-composer.php, partials/chat-conversation.php, partials/chat-list.php, partials/chat-message.php, partials/chat-new.php, partials/dashboard-content.php, partials/profile-edit-panel.php, partials/shared-ui-frame.php.

= 2.6.3 - November 2026 =

Download settings that hold on every player and link, BuddyPress activity media that opens, and blocks that find items by name. Lockstep with WPMediaVerse Pro 2.6.3 - install and test both together.

* New      - Album Viewer, Media Player and Media Grid blocks pick albums, media, categories and tags by name instead of typed ids and slugs.
* New      - Albums and uploads accept an optional original date, so an importer keeps the dates from the source site.
* Improve  - With downloads off, players show no download option and no right-click menu, and signed download links and message attachments follow the setting.
* Improve  - BuddyPress activity media tiles open their item, and members-only photos show to members.
* Improve  - Who can message you explains the chosen option under the picker, including who can still send a message request.
* Improve  - The upload window names any files left out of a mixed photo and video pick and keeps the note until you close it.
* Improve  - The BuddyPress post box shows Attach media as a plain tool beside Poll, with its label and a tooltip.
* Improve  - Site Health says what the direct-delivery check returned and which Apache rule fixes it.
* Improve  - The PDF Viewer block is no longer offered in the block inserter, since PDF uploads are turned off; pages that already use it keep working.
* Improve  - Licence and update checks go to updates.wbcomdesigns.com and fall back to wbcomdesigns.com on their own when it cannot be reached.
* Fix      - Attaching a file to a message works in Safari.
* Fix      - Files sent in messages before 2.6.2 show again.
* Fix      - Mentions of handles with dots or hyphens reach the right member.
* Fix      - Media Player block search filters by what you type and lists only video and audio.
* Fix      - Contributors and Authors no longer see Albums and Collections admin screens they cannot open.
* Security - A signed link to an item moved to the trash stops working, including the owner's older links.
* Security - Updates of MediaVerse and MediaVerse Pro are checked for Wbcom's release signature before they install; the result is logged and the update installs either way.
* Dev      - New action `mvs_users_primed` fires after each batch of members is loaded, so avatar and profile plugins can batch their own queries.
* Dev      - New filter `mvs_resolve_user` to match an @handle to a member.
* Dev      - Bundled licensing SDK updated to 1.0.4-wbcom.3; every licence request goes through `mvs_licence_request()` on `MVS_LICENCE_HOST`.
* Dev      - `GET /mvs/v1/media` accepts a comma-separated `media_type` list.
* Dev      - Templates updated (2.6.3): album.php, media-single.php, partials/dashboard-content.php, partials/profile-edit-panel.php, partials/shared-ui-frame.php, profile-edit.php.

= 2.6.2 - October 2026 =

Chat files stay in the chat, galleries list the same way everywhere, BuddyPress posts follow their media, and member deletion cleans up fully.

* New      - Deleting a comment also deletes its replies, as on social networks.
* New      - Read notifications older than 90 days are removed daily.
* New      - Photo and video chat messages have a Message options button, so Reply, React and Unsend work on touch screens.
* Improve  - Chat attachments live only in their conversation: they are no longer listed in My Media, the media list or the WordPress Media Library, and existing ones move to protected storage.
* Improve  - Chat files uploaded but never sent are deleted after a day.
* Improve  - A gallery shows as one tile with a badge on Explore, the Media Grid block, the feeds and the BuddyPress profile and group tabs, and stays listed when its first item is private or deleted.
* Improve  - The gallery badge and lightbox count every item the viewer may see, so owners and followers reach all of theirs.
* Improve  - Under a filter or search, a gallery is fronted by its first matching item and the lightbox steps through the matching items only.
* Improve  - Each item in a gallery lightbox shows its own reactions and comments.
* Improve  - The List layout shows each item's title, date, counts and uploader beside the thumbnail on Explore, profiles, the BuddyPress Media tabs and the Media Grid block.
* Improve  - Clicking an image in a chat opens it full size, videos show a frame and audio files get a player.
* Improve  - Delete for everyone and Unsend for everyone ask first, and Escape closes an open message menu.
* Improve  - Reading a conversation clears its message notifications.
* Improve  - The notifications bell closes on an outside click or Escape and shows times such as 2 hours ago.
* Improve  - A chat thread opens at the newest message and stays there while photos and videos load.
* Improve  - The comment delete prompt says how many replies go with it, and album prompts say items instead of photos.
* Improve  - Following, favouriting or reacting again notifies the owner only once.
* Improve  - A notification about an item its reader can no longer see shows no title or link.
* Improve  - Member search matches display names and public profile names, never login names.
* Improve  - Explore search returns the same results on the first page and on Load More.
* Improve  - Categories has its own item in the MediaVerse menu, and the Albums screen no longer shows media categories and tags.
* Improve  - On a BuddyNext site, BuddyNext sends only the member emails it owns; MediaVerse still sends the rest.
* Improve  - Database updates run one at a time and continue where they stopped.
* Improve  - Screen readers hear the right name for the People search field and the chat message buttons, and comment buttons are 44px on touch screens.
* Improve  - A document page names its privacy with the same words as the drive.
* Improve  - Storage screens call local storage "This server", as the setting does.
* Improve  - The Integrations screen no longer claims features for Learnomy, WP Career Board and Listora that MediaVerse does not provide.
* Improve  - An incomplete licensing package shows an admin notice that automatic updates are off, instead of failing silently.
* Fix      - BuddyPress activity posts show their photo again when direct delivery is on.
* Fix      - An MP4 file branded as M4V, as iPhones save them, uploads like any MP4.
* Fix      - Changing an item's privacy through the API updates its BuddyPress activity post.
* Fix      - A BuddyPress post made from several uploads follows its most private item, and deleting one photo keeps the post.
* Fix      - Comments deleted or edited in MediaVerse are removed from the BuddyPress activity post with their replies and notifications, including comments made before 2.6.2, and replies sit under their comment.
* Fix      - The BuddyPress lightbox steps through every photo of a post made from the Upload page.
* Fix      - The BuddyPress lightbox shows Edit only to the owner and no Report on your own media.
* Fix      - Load More on a BuddyPress group's Media tab shows only that group's media.
* Fix      - Deleting or erasing a member removes their media files, and account deletion never stops part way.
* Fix      - Cancelling an account deletion request lifts only the suspension it set, and asking twice changes nothing.
* Fix      - The album edit window pre-selects the album's photos again, and album cards show exact counts to their owner.
* Fix      - Uploads with the same title at the same time no longer fail.
* Fix      - A blocked member can no longer reopen a conversation, sees why a message was refused and does not see the other member online.
* Fix      - A new conversation shows the member's name and picture in the list without a reload.
* Fix      - Pinned shows only on pinned conversations, the typing indicator clears when the message arrives, and an empty conversation stays out of the other member's inbox.
* Fix      - The Messages page and the media profile no longer show a blog post's title as their heading, and Messages answers normally on a site with no blog posts.
* Fix      - The lightbox arrows keep their look on themes that style buttons, and the moderation badge in the admin lines up.
* Fix      - A deleted chat message no longer offers reactions or Reply.
* Fix      - Explore says "in" rather than "tagged" when a category has no results.
* Fix      - The wp mvs diagnose_cpt_ids warning no longer points at a fix that shipped in 2.4.0.
* Fix      - The licence and update screen loads its styles and scripts on hosts where the plugin path does not match the web root, and every bundled copy of the update SDK is the same.
* Security - Chat attachments open only for the people in the conversation.
* Security - A shared item opens only for what its owner chose to share.
* Security - Album and collection feeds, archives, sitemaps and site search list only public ones.
* Security - Bulk delete checks the same capabilities as a single delete.
* Security - Signed link lifetimes are capped at the site's setting.
* Security - A slug lookup and the activity feed apply the same visibility checks as the item page.
* Security - A message reply can only reference a message in its own conversation.
* Security - A member's data export lists only the blocks and reports they made.
* Dev      - GET /mvs/v1/media accepts group (a BuddyPress group's media, following the group's visibility).
* Dev      - GET /mvs/v1/albums omits item ids unless with_items=1 is passed (filter mvs_album_list_include_items).
* Dev      - New filters mvs_comment_delete_replies, mvs_unsent_chat_file_hours and mvs_privacy_level_value.
* Dev      - New MediaRepository::gallery_hidden_clause(), gallery_tile_counts(), group_scope_clause(), search_clause() and document_scope_ids(); gallery_exclude_subquery() is deprecated.
* Dev      - Database update: BuddyPress activity privacy is refreshed, and indexes are added to mvs_media_meta and mvs_messages. This may take a moment on large sites.
* Dev      - Templates updated (2.6.2): explore.php, media-single.php, messages.php, partials/chat-message.php, partials/dashboard-content.php, partials/shared-ui-frame.php.
* Compat   - Requires PHP 8.1 or newer (was 7.4).
* Compat   - Aligned with MediaVerse Pro 2.6.2. Install both updates together.

= 2.6.1 - October 2026 =

Faster media delivery, videos that start sooner, upload progress, a Followers privacy level, and private albums and tags that stay private everywhere.

* New      - Explore offers a Trending sort and a filter for photos, videos or audio, ranked the same way as the app.
* New      - Lists load the next pages as you scroll; after three pages a Load More button keeps the site footer in reach.
* New      - The upload modal suggests matching tags as you type.
* New      - Member emails for a new follower and for a comment on their media, each switched on in Settings > General > Emails.
* New      - Media files are served straight by the web server under unguessable names when the server allows it, so pages no longer load WordPress for every image.
* New      - Uploads show how much of each file has been sent, and several videos or audio files can be uploaded together.
* New      - MP4 videos start playing sooner: the index is moved to the front on upload, and wp mvs faststart does the same for existing files.
* New      - Video captions show on every web player.
* New      - Followers is a privacy level members can choose: only people who follow them see the item.
* New      - Optional hand-off of protected downloads to the web server (nginx X-Accel-Redirect or Apache X-Sendfile), off until a check proves the server supports it.
* New      - An empty My Media library offers an Upload media button.
* Improve  - On a BuddyNext site, BuddyNext sends the member emails for MediaVerse activity, so a member gets one email per event.
* Improve  - A photo has the same alt text in the grid, the lightbox and newly loaded cards, using its AI description when there is one.
* Improve  - Album type is a choice of Standard album or Playlist instead of a free-text field.
* Improve  - WordPress's password and private options no longer show for albums and collections; who can see an album is set in Album Settings.
* Improve  - MediaVerse warns when MediaVerse Pro is older than 2.6.0.
* Improve  - Product links point to the new store pages.
* Improve  - When members cannot choose privacy, the upload modal, My Media and the upload page say who will see their uploads, and the setting's help text matches.
* Improve  - The lightbox Save button shows Saved while the item is in the member's Favorites.
* Improve  - The upload page shows the picked file and its thumbnail instead of the drop prompt.
* Improve  - My Media shows a member's media sooner on phones: a one-line profile row and no duplicate drag-and-drop box beside the upload button.
* Improve  - On a BuddyNext site, BuddyNext's profile editor is the one place to edit a profile.
* Improve  - Album privacy prompts name the photos they affect, and changing an album to a stricter privacy asks first.
* Improve  - The free licence is activated in the background, stops trying after a day when the store cannot be reached, and tells the owner why with a Retry button.
* Improve  - Members-only media can be reused from the member's own browser cache instead of being fetched again on every page.
* Improve  - Keyboard use, visible focus and screen-reader labels are improved across the upload block, My Media, the lightbox and Explore search.
* Improve  - The front-end accent colour follows the site's theme colour.
* Improve  - Explore and grid rows line up at every width, and Settings no longer scrolls sideways on tablets.
* Improve  - The admin Overview and the Moderation menu badge show one Needs review number that includes member reports.
* Improve  - Delete Demo Data has its own box that says what it removes, and setup wording names the community plugin the site runs.
* Improve  - A video that cannot play says so and offers the file instead of stalling silently.
* Improve  - Report in the lightbox opens the report form in place.
* Improve  - In My Media the active tab is always marked, and the browser Back and Forward buttons switch sections.
* Fix      - Editing a media item whose ID matches an album or collection now saves.
* Fix      - The plugin package no longer ships unused block files and the styles of the removed Lock Overlay.
* Fix      - The Settings saved confirmation shows at the top of the tab, and on phones it scrolls into view.
* Fix      - The plugin no longer contacts the licence server on every admin request.
* Fix      - Replacing a file removes the old version completely and keeps private items off public cloud storage.
* Fix      - Followers-only stories reach followers.
* Fix      - The Messages page is no longer treated as the blog home.
* Fix      - A refused upload keeps its message in the upload window, and visitors who try to react are offered a way to log in.
* Fix      - A custom storage driver stays selected when the Storage tab is saved.
* Fix      - The Integrations screen no longer promises Jetonomy attachments.
* Fix      - The bulk Set privacy bars offer the same levels as every other picker, and an unknown level is refused.
* Fix      - Confirmation dialogs in wp-admin show the action's own button label instead of a red Confirm for actions that delete nothing.
* Security - Private albums and collections no longer appear to visitors or other members on the Albums and Collections pages or through WordPress's built-in REST routes.
* Security - The tag cloud and the public tag list show only tags used on public items.
* Security - Duplicate-upload checks compare only with the member's own uploads, and the notice no longer shows another item's ID.
* Security - Changing who can see an item gives its files new names whenever anyone loses access, so links shared earlier stop working.
* Security - The Media Grid block lists approved items only and never shows a file address for an item the viewer may not open.
* Security - A crafted MP4 upload can no longer make the server do unbounded work.
* Dev      - New PrivacyService::query_listable_spaces() for album and collection lists, TemplateHelpers::alt_text(), and an alt field on media REST responses.
* Dev      - The wp/v2 routes for mvs-albums, mvs-collections and mvs_tag are removed; use the mvs/v1 routes.
* Dev      - Templates updated to 2.6.1: explore.php, cpt-archive.php, partials/shared-ui-frame.php and partials/dashboard-content.php.
* Dev      - New filters mvs_storage_driver_choices and mvs_serve_offload, and action mvs_media_files_rotated.
* Dev      - GET /mvs/v1/media lists self and followers as scope values; wp mvs migrate-storage documents --include-non-public.
* Dev      - New standard docs/standards/preset-licence-activation.md describes the shared licence activation model.
* Compat   - Aligned with MediaVerse Pro 2.6.1. Install both updates together.

= 2.6.0 - September 2026 =

A simpler MediaVerse: one way to keep an item, a clearer lightbox, a lighter My Media, fewer settings, and member emails you choose.

* New      - Save keeps an item; everything a member saves, and everything they favorited before, is in their private Favorites collection.
* New      - The lightbox shows previous and next whenever there is a neighbour, supports swipe on touch, shows the item title, and shows cover art behind audio.
* New      - Member emails for photo battle invites, shared documents and reviewed reports, each switched on in Settings > General > Emails.
* New      - Members turn activity emails off with one profile switch or the unsubscribe link, and the account deletion confirmation is always sent.
* New      - An optional storage limit per member, unlimited by default, with a per-member override on the user's profile.
* New      - A "Who can upload media" role picker on Settings > General, and upload controls hide for members who cannot upload.
* New      - A Mobile App settings tab for app sign-in, branding, terms and the abuse contact.
* New      - The member who reported something is notified when a moderator reviews it.
* New      - A Messages switch in Settings > Messages turns private messaging off everywhere, including integrations built on MediaVerse, and keeps existing conversations.
* New      - Albums have a settings box in wp-admin for who can see the album, its type and its cover, and collections have a matching privacy choice.
* Improve  - Settings show only while their switch is on, and developer settings leave the screen, about 130 controls down to about 55.
* Improve  - One Layout choice replaces the separate layout settings, and Grid Columns shows only for the grid layout.
* Improve  - Every list has one sort control, empty lists hide search and sort, and Explore tags sit on one scrolling row.
* Improve  - Upload details appear after a file is picked, the + button uploads in one tap, and untitled uploads get a readable title from the file name.
* Improve  - Logs moved under Tools, Integrations is a card on Overview, Reports is a Moderation tab, and the AI Flagged tab hides when it is not in use.
* Improve  - Old profile editor and document links open the member's My Media pages, and BuddyPress sites edit names on the community profile.
* Improve  - Albums and Collections each say what they hold, and settings use plain words throughout.
* Improve  - Large sites load faster with new indexes, batched reads and paginated lists.
* Improve  - "Who can send messages: Nobody" now says what it does: no new messages, while existing conversations stay readable.
* Improve  - On a private community, new uploads start as Members Only, and a site that becomes private later gets a one-time notice offering the switch.
* Improve  - Album and collection editors open in the classic editor, so their settings show without opening a hidden panel, and the unused Featured Image box is gone.
* Improve  - Admin empty states share one layout, and their icons show at the intended size.
* Improve  - The account deletion message and email say Log in, matching the rest of the plugin, and permission messages for settings and collections say edit.
* Improve  - Admin, app and member messages say log in for the site's own login.
* Fix      - Private items now look exactly like missing ones on pages, in the API and in album counts.
* Fix      - Saving a settings tab no longer resets values that were not on the screen.
* Fix      - Message times carry an explicit UTC value so every client shows the same clock.
* Fix      - The + button no longer covers the last controls on a page.
* Fix      - Search finds exact titles, and merging tags removes the old tag.
* Fix      - Usage history, space links and device tokens are stored in UTC on hosts whose database or site clock is not UTC, and trending and view retention compare in UTC.
* Fix      - Starting a conversation with yourself is refused instead of opening one of your other conversations.
* Fix      - Reporting a message that was unsent no longer logs a warning, and your own messages still cannot be reported.
* Fix      - Profile settings offer only the messaging choices the site allows, hide messaging and online status while Messages is off, and hide the activity-email switch when no email type is on.
* Fix      - The chat panel's "MediaVerse pages only" choice now includes the Explore Documents page.
* Fix      - Followers Only items are visible to the owner's followers, on the item page and in the owner's profile listing.
* Fix      - The media player block hides its Download link when downloads are off or the owner turned them off for that item, and counts the download.
* Fix      - MediaVerse blocks placed on an ordinary page now record views and downloads.
* Fix      - A leftover thumbnail address on a host the file is no longer served from is ignored, so migrated sites stop pointing grids at the old host.
* Fix      - Merging tags asks for confirmation in the styled dialog, and confirmed admin forms now submit.
* Fix      - Followers Only items appear for the owner's followers in lists, Explore and activity, not only on the item page.
* Fix      - A block hides media both ways in every list, and people who blocked you are no longer suggested.
* Fix      - A blocked member can still remove their own reaction, comment and favorite, and cannot edit a comment on the other member's item.
* Fix      - Removing a favorite no longer adds one when the item was not favorited.
* Fix      - A pinned album cover is kept when the album is saved from wp-admin.
* Fix      - The Moderation AI Flagged table scrolls inside its panel on phones instead of moving the page.
* Fix      - A block also hides the other member's items in albums, collections and notifications, and the notification badge counts the same rows the list shows.
* Fix      - Tags, Log Viewer and Reports empty states are centred on phones and say what to do next, and each tag row opens its Edit and Delete actions on a phone.
* Security - Block style fields no longer accept CSS that could inject into the page.
* Security - Draft media is no longer returned to signed-out visitors through the API.
* Security - A stored media address that browsers and WordPress read as two different hosts is never trusted as storage.
* Dev      - Per-media access rules and the Lock Overlay block were removed; MediaVerse is not a membership plugin.
* Dev      - Removed settings keep their saved values and filters, so no site changes behaviour on update.
* Dev      - New filters mvs_show_favorite_button, mvs_default_media_title, mvs_email_subject, mvs_email_body, mvs_community_profile, mvs_profile_edit_redirect, mvs_show_demo_import and mvs_messaging_enabled, and new action mvs_report_resolved.
* Dev      - Uninstall keeps member data unless the owner opts in, and a full removal also deletes media tags, categories and licence options.
* Dev      - MediaRepository::downloads_allowed() is the one check for whether an item can be downloaded.
* Dev      - Admin buttons use --mvs-admin-touch-min (34px), and --mvs-touch-min is no longer redefined in wp-admin.
* Compat   - Aligned with MediaVerse Pro 2.6.0. Install both updates together.

= 2.5.1 - September 2026 =

A settings pass from the owner's seat, then a full QA walk: the privacy switch holds everywhere, dialogs work from the keyboard, and deleted documents leave the disk.

* New      - The share as a story option appears on every upload screen, not only the Upload page.
* New      - Searching your own drive now matches document tags, so a file tagged in the admin can be found by that tag.
* Improve  - Strip EXIF Data removes only the location. Camera, lens, exposure and the copyright and credit fields stay on the photo.
* Improve  - Thumbnail Quality changes the image size grids actually serve. Medium is roughly a third of the bytes of Large, which remains the default.
* Improve  - Default Layout now applies to albums and collections, which its description has always named.
* Improve  - Page width and grid gap read design tokens, so one line in a child theme adjusts every MediaVerse surface together.
* Improve  - The confirmation dialog follows the site palette instead of a fixed one, in light and dark mode.
* Improve  - The AVIF setting states whether this server can encode AVIF instead of warning that it might not.
* Improve  - Setup wizard offers the documented 12 items per page rather than silently saving 24.
* Improve  - Camera metadata is no longer copied into the database on every upload, where nothing ever read it.
* Improve  - Album, collection, edit and upload dialogs are named for screen readers, keep keyboard focus inside while open and return it on close.
* Improve  - The upload drop zones open the file picker with Enter or Space.
* Improve  - Toasts are announced to screen readers, including a repeated message, and the dismiss button is a full-size touch target at the edge of the toast.
* Improve  - The chat header shows when someone was last active in the site's language.
* Improve  - The floating upload button steps aside while a dialog is open.
* Improve  - Set Cover stays a small label on touch screens with a full-size tap area, and dialog Save buttons use the primary style.
* Improve  - The bulk album action is labelled Add to album and applies the album's privacy and playlist rules, the same as adding one item.
* Improve  - Profile stats, dropdowns and the bulk privacy menu fit their space at phone width, and admin tab rows fit phone screens.
* Improve  - A grid of 12 items costs 12 database queries instead of 35. The per-item author, gallery-count and post-type reads are gone.
* Fix      - Playback events are recorded on single media pages. The player analytics tab was empty for anyone not using the block.
* Fix      - The monthly AI budget cap works. Saving the AI settings once was enough to disable it silently, and spending then showed as zero.
* Fix      - Turning on only AI moderation no longer also buys a description and a tag for every upload.
* Fix      - Replacing a photo's file strips its location, as a first upload always did.
* Fix      - Allow Downloads hides the download button on a document card too, and the description says which surfaces it covers.
* Fix      - Buttons, selects and inputs inherit the theme font instead of falling back to the browser default.
* Fix      - An uploader's avatar and name sit on one line in the grid, and a long name truncates instead of wrapping under it.
* Fix      - Privacy menus show their full label. The longest option was cut off mid-sentence.
* Fix      - The media count lines up with the followers and following buttons on a profile.
* Fix      - The share as a story checkbox renders as a checkbox rather than stretching across the row.
* Fix      - A toast appears above the chat panel instead of behind it.
* Fix      - Turning off Allow Users to Set Privacy also stops members changing privacy after upload, through editing, bulk actions, albums and the REST API.
* Fix      - Deleted documents are removed from disk, not only from the library.
* Fix      - Moving media to cloud storage no longer rewrites document links to files that were never uploaded.
* Fix      - Bulk delete in the media library leaves documents to the Documents screen instead of sending their files to the cloud provider.
* Fix      - Deleting an album no longer leaves its media pointing at it.
* Fix      - Messaging errors show as error toasts instead of success.
* Fix      - Delete confirmations on BuddyPress media tabs show their message.
* Fix      - A cloud upload that finishes after the member deleted the media no longer recreates the item as a broken, empty entry.
* Fix      - Bulk action controls and the dashboard tabs stay clickable where they stick under a theme's fixed header.
* Fix      - The album picker on a profile or Explore lists only albums you can add to. It offered everyone's albums, and choosing another member's failed.
* Fix      - Bulk Delete on Explore deletes the selected items. It reported a failure and deleted nothing.
* Fix      - Tag suggestions appear while typing, in the dashboard edit box and on a media page.
* Fix      - Download counts record every download. A download was dropped when the same visitor had only viewed the item in the last half hour.
* Fix      - Share counts count one share per visitor per half hour, as views and downloads already did.
* Fix      - A partial media request that asks for more than the file holds is answered with the file's real length.
* Security - Making a public file private now deletes it from cloud storage. Its old CDN address kept working before.
* Security - A member can no longer change the privacy of another member's media by adding it to their own album.
* Security - Gallery data for a private or members-only item is no longer returned to people who cannot open the item. Anyone could read its title, description, owner, filename, tags and stats.
* Security - Block spacing and type settings are checked against the units CSS allows, so a contributor cannot put a script into a page through them.
* Security - An album you can open no longer shows you the items inside it that you cannot. A public album holding a private photo listed that photo's details to anyone.
* Security - A private community stays private however the address is typed. The gate that requires a login on a private community matched the address case-sensitively, so a request with different capitalisation was served without one.
* Security - Album and collection blocks and shortcodes show only the items the visitor may open. A public album or collection holding a private photo listed that photo to anyone, and a members-only collection rendered its contents to signed-out visitors.
* Dev      - Removed the usage counter setting. It never recorded anything, and the report it described could not be produced.
* Dev      - The page width token --mvs-content-width is documented in the developer guide.
* Dev      - New installs no longer create the unused comment_count column on the media index. Existing installs keep it; nothing reads it.
* Dev      - Every REST route, capability and render surface is now declared in audit/ and checked by a test, so a route that loses its permission check fails the build.

= 2.5.0 - September 2026 =

Privacy fixes around blocking and collections, a real justified-row grid, and permissions you can read at a glance.

* New      - Documents preview inside the lightbox instead of only offering a download.
* New      - A collection can be public or members only, and the visibility gate now denies people it should.
* New      - The Documents profile tab carries a count badge.
* Improve  - The original grid draws true justified rows, so a row fills the width instead of stretching two tiles.
* Improve  - Layout names say what they draw. The free grid is Justified rows, not Masonry.
* Improve  - List layout renders as a list, and one setting decides both it and the grid.
* Improve  - Permissions are presented as role cards, so nothing scrolls off the right edge and nothing is hidden.
* Improve  - Every library panel opens the same way, toolbar first and then the create action.
* Improve  - User facing strings say MediaVerse rather than WPMediaVerse.
* Improve  - Rows that outlived their media are cleaned up on update, with no button to press.
* Security - Blocking someone now stops them viewing your media, your profile listing and its counts.
* Security - Strangers can no longer react inside private conversations, or on messages that do not exist.
* Security - Moderation is enforced in the shared visibility gate.
* Security - Explore no longer showed media from members you had blocked on its first page.
* Security - A favourited private item no longer leaks its title.
* Security - Only public media, or your own, can be added to a collection.
* Security - A private photo keeps its own privacy when an album happens to share its ID.
* Security - An upload with an unknown privacy level is no longer published.
* Fix      - Documents leave the All Media type filter and the media grid, and have their own menu.
* Fix      - Smart collections counted media the viewer cannot see, and profile counts advertised media they could not open.
* Fix      - The count above a listing now counts the rows the listing shows.
* Fix      - Paginated listings stop repeating and dropping rows.
* Fix      - Replacing a file no longer skips the upload quota.
* Fix      - A view is counted once with proper deduplication, instead of on every page load.
* Fix      - One sort applies to every layout and survives Load More, and the Views sort actually sorts.
* Fix      - Profile Load More no longer pulls other members media into the profile.
* Fix      - Settings links such as ?section=display open the section they name.
* Fix      - A refused upload now tells the member why, on every uploader.
* Fix      - Direction labels say what the sort actually does.
* Fix      - The Explore Feed block's grid layout engages instead of silently doing nothing.
* Dev      - The 2.5.0 functional cert records 69 passes, 0 failures and 0 holes.
* Compat   - Aligned with MediaVerse Pro 2.5.0. Install both updates together.

= 2.4.1 - September 2026 =

A privacy fix for sites on nginx, plus interface fixes that only showed on themes other than ours.

* Security - Stored media could be downloaded by anyone with the address on servers that ignore .htaccess, which nginx does. Site Health now checks this by asking the server instead of trusting the deny file, and prints the exact rule to add when it finds a problem. Media set to Only me, Members or Friends was affected, and so was anything made private after being shared, because the older address kept working.
* Fix      - A bulk actions bar with a Delete button, and a Loading indicator, no longer stay on screen on themes that do not reset the HTML hidden attribute. Both appeared permanently on the media library and every dashboard section.
* Fix      - An Apply button meant only for browsers without JavaScript no longer shows alongside the filters that already apply themselves.
* Fix      - Buttons in the chat panel header, the chat filter tabs, the grid selection control and Load More now meet the minimum tap target on a phone.
* Fix      - The sort and filter controls on Explore and My Media no longer stretch to the full width of the page on themes that style select fields that way.
* Fix      - The profile picture link in the My Media sidebar now meets the minimum tap target on a phone. The picture stays the same size; only the area you can tap grew.
* Fix      - Clicking Compete in the My Media sidebar now opens the Compete page instead of leaving the content area blank. Any section that lives on its own page navigates properly, so a section added later cannot bring the problem back.
* Fix      - A favorited document now shows a file icon in My Media instead of an empty tile, using the icon for its file type.
* Fix      - The fullscreen button in the lightbox now works on the Activity page. It rendered and looked live but did nothing, while working everywhere else.
* Fix      - Clicking a photo in the activity feed whose media has since been removed now opens its page and says so, instead of doing nothing at all.
* Dev      - Journey coverage now asserts what these fixes changed: stored files are fetched directly and must not be readable, a privacy change is checked to actually revoke an address already in circulation, tap targets are measured against the plugin's own token rather than a restated number, and a new journey runs the frontend on a theme the project does not ship.

= 2.4.0 - August 2026 =

My Media becomes a set of real, linkable sections, and documents get a proper admin screen.

* New      - Every section of My Media has its own address, so Albums, Documents and the rest can be linked, bookmarked and returned to.
* New      - Editing your profile is a section of My Media rather than a card above it, which gives the library back the space the card used.
* New      - Site owners can open a document from the Documents screen and correct its title, slug, description, tags and privacy.
* New      - A Use Documents permission decides which roles get a document library, so a site can offer photos to everyone and documents to staff. Every role has it to begin with, including roles added by other plugins, so nothing changes until you take it away.
* Improve  - The My Media sections are a grouped vertical rail with counts, which stays readable as the number of sections grows.
* Improve  - Document rows in the admin now offer Edit and View on site alongside Trash and Delete permanently, so the screen is no longer only destructive.
* Improve  - Settings fields now show the value they will actually use before you save. Unsaved fields rendered blank, and a setting that is on by default rendered as off, so the first Save could switch it off without anyone choosing to.
* Improve  - Document drives stay fast as they grow. A drive listing now reads its index directly instead of scanning and filtering: on a 30,000-document library one page examined 234 rows where it previously examined 8,032.
* Improve  - Panels, cards and controls no longer all draw the same outline. A text field used to be as visually loud as the panel containing it, and nesting produced three identical edges in a row, so screens read as boxes inside boxes. Containers now recede and only the things you can interact with keep a distinct edge.
* Improve  - Buttons, form fields, rows, the My Media tab strip and the sign-in link shown to logged-out visitors all meet a minimum tap target, so they are reachable on a phone.
* Improve  - Text, status badges and the active tag now meet a contrast floor the plugin sets itself instead of inheriting whatever the theme happened to supply.
* Improve  - The brand colour is now darkened before it is used as text, so dashboard rail links and the active tab label stay readable on a light background. Fills and borders keep the colour you configured, through the separate --mvs-primary-text token.
* Improve  - The privacy chip on a document now says when it is shared, so a file marked Private no longer reads as private-only while other people can open it.
* Improve  - Explore Documents colours its type chips the way My Drive does, so a PDF looks like a PDF wherever it is listed.
* Improve  - Sharing a document with an entire role has been removed. It did the same thing as setting the document's privacy to members only, in a word that did not say so, and it left the privacy badge unchanged. Share with a person, or set the privacy. Roles already shared with keep their access until the owner removes them.
* Security - You can no longer give somebody more access to a document than you hold yourself. Sharing was authorised on drive access alone, so on a shared space a member with comment access could hand out edit access.
* Fix      - Hovering a tag on Explore no longer makes the tag row jump. The hovered tag collapsed and the row reflowed, so the tags appeared to overlap and shake.
* Fix      - Tags that only documents carry are no longer offered on Explore Media, where they could never return anything. Filtering by a tag with no matching media now says so instead of claiming the site is empty.
* Fix      - The Instagram feed layout shows one card per upload again. A gallery of four photos was rendering as four separate posts and counted four times.
* Fix      - Add Media on an album and Save on a collection now follow the plugin's colours, so they stay readable in dark mode instead of falling back to the browser's own button styling.
* Fix      - View, reaction and comment counts on a thumbnail use real icons instead of emoji, so they take the theme's colour and no longer read out as picture characters to screen readers.
* Fix      - Empty states across Explore, the dashboard and the Pro feed layouts use real icons instead of emoji.
* Fix      - Log in to comment in the lightbox is aligned with everything else in the panel instead of sitting flush against the edge at the wrong size.
* Fix      - Type chips on a document drive stay readable in dark mode. The PDF chip in particular sat well under the contrast floor.
* Fix      - Deleting one photo from an update that carried several no longer removes the whole update from the feed or leaves a broken tile behind. The remaining photos and the member's own text stay exactly as they were.
* Fix      - Members whose profile picture comes from BuddyPress are no longer asked to upload one they already have.
* Fix      - Columns in the document list line up between rows. Each row previously sized its own columns, so the date and owner started at a different point on every line.
* Fix      - The upload dropzone uses a real icon instead of an emoji, so it takes the theme's colour and the size the plugin asks for rather than whatever the browser draws.
* Fix      - The comment box in the lightbox now has a name screen readers announce, instead of being read out as an unlabelled text field.
* Fix      - The Documents count beside your name counted every document on the site, including trashed ones, instead of the ones you own.
* Fix      - The Documents panel was gated on a variable that was never set, which opened the gate anyway and logged a PHP warning on every dashboard load.
* Fix      - Sections declared by an add-on linked to a page that did not exist, because section addresses were built from a fixed list rather than from the sections themselves.
* Fix      - My Media navigation items rendered as underlined links on some themes because the plugin's own styling overrode the rail it had just been given.
* Fix      - Muting a conversation for a set time kept the conversation out of your unread count after the mute had expired. The count now returns as soon as the timer runs out rather than waiting for the next message to arrive.
* Fix      - The My Media tab strip could not be reached on screens between 769 and 860 pixels wide, which covers most tablets in portrait.
* Fix      - At exactly 768 pixels the dashboard applied its phone layout and its tablet layout at the same time, so parts of the screen disagreed about which one they were on.
* Fix      - A section that lives on its own page, such as Compete, answered its My Media address with a blank column instead of taking you to the page itself. Old links and bookmarks now arrive where they should.
* Fix      - Viewing a member's media profile wrote two PHP warnings to the site error log on every visit. The pages looked correct, so the only sign was a growing log.
* Fix      - Every settings control, upload field and collection search box now has a real label, so screen readers announce them and clicking the label focuses the field.
* Dev      - The video-poster path no longer shells out to FFmpeg, and neither plugin ships an exec-family call any more. A cover comes from the file's own embedded artwork or from a frame the browser captures at upload, so a security scanner has nothing to flag.
* Dev      - New filters mvs_document_row_actions and mvs_document_admin_panels let an add-on contribute row actions and panels to the document admin screens.
* Dev      - New filter mvs_user_can_use_documents decides per user whether the document library is available, so a membership plugin can put documents behind a paid tier without changing anyone's role.
* Dev      - drive_documents() accepts a status, count_documents() accepts an author and status, and DashboardSections::slugs() reports the declared section vocabulary.
* Dev      - Media moving to and from the trash now fires mvs_media_trashed and mvs_media_restored, so an integration can react without polling.
* Dev      - New filter mvs_has_custom_avatar reports whether a member has set their own avatar, independent of where the file is stored.
* Dev      - Documents and media can now be given different drive-access answers through mvs_document_drive_access and mvs_media_drive_access.
* Dev      - DashboardSections::flush() clears the resolved-section cache, so a section declared late in a request is no longer ignored.
* Dev      - The plugin's border tokens now have one job each: --mvs-border-light for structure, --mvs-border for controls, --mvs-border-strong for emphasis. A theme overriding these gets predictable results instead of changing every outline at once.
* Compat   - Aligned with MediaVerse Pro 2.4.0. Install both updates together.

= 2.3.2 - August 2026 =

Media works again for logged-in members on private communities, and the community stays sealed for guests.

* Fix      - Media loads again for logged-in members when the host community requires login. The privacy gate was blocking the signed media route that every image and video loads through, and browsers cannot attach a login session to those requests, so all media returned 401 for members and guests alike.
* Fix      - Logged-out visitors are now redirected to the login page from every media page while the community is private. The pages previously rendered normally with working media links in the HTML.
* Fix      - Message reaction updates no longer resend every conversation message for hours on hosts whose database server is not set to UTC. New messages are now stamped with the same clock the polling reads.
* Dev      - New filters mvs_rest_gate_exempt_route_prefixes, mvs_community_gated_page and mvs_community_login_url let a host community or integration tune which routes and pages the privacy gate covers and where blocked visitors are sent.
* Compat   - Aligned with MediaVerse Pro 2.3.2. Install both updates together.

= 2.3.1 - August 2026 =

Images served from a CDN render again, video covers show up, and uploading gains the fields it was missing.

* New      - The profile and group Media tabs now have title, caption, tags and privacy fields on upload, matching every other upload screen.
* New      - The lightbox now has an Edit button on your own media, so a title or caption can be added after uploading.
* New      - Album contents can now be read over the REST API. Asking for an album's items previously returned "not found", so apps and custom clients could not list an album.
* Improve  - Migrating media to or from cloud storage now repoints every stored variant URL, so nothing is left pointing at the previous location.
* Improve  - Grids of videos no longer download part of every video file just to draw a thumbnail.
* Improve  - Opening a photo full size now loads the 1024px version instead of the untouched original, so the first view is much faster. Sites that want the original back can switch Lightbox Image Size in Display settings.
* Improve  - Media grid rendering tightened.
* Improve  - Reaction buttons on a single media page now report their pressed state to screen readers, matching the lightbox.
* Fix      - Migrating media with WP-CLI now moves thumbnails and WebP/AVIF files too, not just the original. Previously every derived image was left behind and broke once the media pointed at the CDN. Sites migrated from the admin screen were never affected.
* Fix      - Backfilling cloud thumbnails now also uploads the full-size WebP and AVIF files, which repairs single media pages left broken by an earlier migration.
* Fix      - Uploading several files at once from the Upload page or the member dashboard now posts one activity item with all the images, instead of a separate feed entry per file. The upload modal already worked this way.
* Fix      - A multi-file upload from the member dashboard now keeps its description, so the grouped activity item is no longer posted without its caption.
* Fix      - The "Upload 0 file(s)" bar no longer appears on the member dashboard when no files are selected.
* Fix      - Video covers no longer render blank. Grids were forcing the browser to paint the frame at 0.1 seconds, which covered up the generated poster, so any video opening on a fade-in, title card or white intro showed an empty tile. Posters and the bundled fallback cover are now what you see.
* Fix      - Videos uploaded from the Upload page or the member dashboard now get a cover captured in the browser, so a site without ffmpeg installed no longer ends up with cover-less videos.
* Fix      - WebP and AVIF images no longer return 403 on sites that serve media from a CDN. Variant URLs now resolve through the same storage driver as the JPEG instead of a stale local path.
* Fix      - Admin media details links to a variant file now point at the file's real location, so they open instead of failing on CDN-backed sites.
* Fix      - A media item can no longer be saved without a title. The Save button stays disabled while the field is empty, and the API refuses a blank title instead of storing one.
* Fix      - The album and media-player blocks now explain themselves when they point at something missing, instead of rendering an empty space. Editors see the reason; visitors see nothing.
* Fix      - The storage panel no longer counts private media as being in the cloud. The three tiles now add up to the library total.

= 2.3.0 - August 2026 =

Photos taken on a phone keep their orientation, media added to a private album stays private, and chat gets an Archived tab.

* New      - Archived conversations tab in chat. Archiving hides a conversation without deleting it, and it returns on its own when the other member writes to you again.
* New      - Members can sign in to a native app with their existing WordPress password; the site issues an Application Password behind the scenes.
* New      - App Sign-In setting on the General tab, so a site owner can turn that password exchange off without writing code. On by default.
* Improve  - Images uploaded from a phone are rotated to match their EXIF Orientation, on upload and on Replace file, so portrait shots stop appearing sideways.
* Improve  - Message-request counts are read from actual pending requests, so the badge no longer shows 0 while requests are waiting.
* Improve  - Chat messages are grouped by day with Today and Yesterday headings.
* Improve  - Plugin pages on block themes now render the site header, navigation and footer. Previously they appeared with no site chrome at all, which made a single media page feel disconnected from the site.
* Fix      - Media added to a private album now inherits the album's privacy instead of staying publicly visible.
* Fix      - Paginated Explore and member pages returned HTTP 404 while displaying the correct content, which kept them out of search results and stopped caches storing them.
* Fix      - Plugin pages no longer write a PHP deprecation notice to the debug log on every load under a block theme.
* Fix      - Tall portraits are no longer clipped in the lightbox.
* Fix      - The activity feed no longer distorts single images by cropping them to a fixed height.
* Fix      - Double-clicking Post no longer publishes the same comment twice.
* Fix      - Album counts ignore media that is in the trash.
* Fix      - Opening a conversation no longer sends the other member a "sent you a message" notification when no message was sent.
* Fix      - Demo data can be removed and re-imported. The importer previously refused to run once demo data had been deleted, and reported that refusal as a success.
* Fix      - The "Also share as a story" toggle no longer appears when MediaVerse Pro is inactive to handle it.
* Fix      - The album dropzone is visible on sites without BuddyPress, and album assets load correctly under client-side navigation.
* Security - POST /auth/app-password is classified in the REST write gate.
* Dev      - New filters: mvs_apply_exif_orientation, mvs_album_inherit_privacy, mvs_comment_duplicate_window, mvs_dm_unarchive_on_activity. New action: mvs_media_privacy_clamped_by_album.
* Dev      - Removed 7 generated -rtl.css stylesheets and the rtlcss build step. Nothing loaded them, and serving them would double-flip right-to-left layouts, which already render correctly without them.
* Dev      - The moderation queue route is GET /moderation. The REST reference previously documented /moderation/queue, which returns 404.
* Dev      - Documentation now covers every REST route, hook, setting, shortcode, block and WP-CLI command. Four watermark hooks that never existed in the code were removed from the reference.
* Compat   - Paired with MediaVerse Pro 2.3.0. Install both updates together.

= 2.2.1 - July 2026 =

* Fix      - Fatal error on activity feeds containing media imported from BuddyBoss. The feed crashed instead of rendering when an activity stored its attachment ids as a list.
* Fix      - Chat messages sometimes did not arrive until the member reloaded or switched threads. A message sent in the same second as the live-update cursor was skipped, and the chat never asked for it again.
* Fix      - Chat reactions on an already-delivered message sometimes never appeared for the other member until they reloaded the page. A reaction added in the same second as the live-update cursor was skipped, which lost roughly one reaction in five.
* Fix      - Deleting a conversation and messaging the same member again no longer leaves the other member with two chat threads. Delete now clears your copy of the history and the pair keeps a single conversation.
* Fix      - The conversation list shows a Photo, Video, or Audio placeholder when the newest message is a media attachment with no text, instead of a blank line.
* Fix      - Media action buttons on BuddyPress profile tabs and the My Media dashboard (Upload Media, Create Album, Edit Media, collections) are readable in dark mode with visible hover states.
* Fix      - Opening an album and clicking Share no longer shows a link icon next to the share icon.
* Fix      - The chat composer's attachment chip stayed light grey in dark mode.
* Compat   - Aligned with MediaVerse Pro 2.2.1. Install both updates together.

= 2.2.0 - July 2026 =

* New      - Private-community gate: when the host community is private, the whole REST surface - Free and Pro namespaces - requires login, so nothing leaks to logged-out visitors. Developers: mvs_rest_require_auth, mvs_rest_can_access, mvs_rest_gated_route_prefixes.
* Improve  - Reactions added to an already-delivered message now appear for the other member in real time, without a page reload.
* Improve  - DM attachments accept media files only - image, video, and audio. Site owners can extend the list with the mvs_dm_allowed_file_types filter.
* Improve  - Chat shows an upload chip with a progress spinner for video and audio attachments, and Send waits until the upload finishes so a message can never go out without its file.
* Fix      - Follower and following counts on member profiles update immediately after Follow or Unfollow, on every layout.
* Fix      - The lightbox Favorite heart fills and turns red when favorited - the state toggled but the color was stuck.
* Fix      - The Settings saved notice can be dismissed, fades out on its own, and no longer follows you across settings sections.
* Fix      - Fatal error on BuddyBoss and older BuddyPress where bp_get_group_url() does not exist.
* Dev      - Messaging service accepts an optional backdated created_at on conversations and messages, so a migration can replay a source DM history with its original dates. Live behavior is unchanged when the argument is absent.
* Compat   - Aligned with MediaVerse Pro 2.2.0. Install both updates together.

= 2.1.0 - July 2026 =

Member safety and privacy release: block, suspend, and report tools, member-initiated account deletion, and a complete GDPR export and erase map. Paired with MediaVerse Pro 2.1.0 - install and test both together.

* New      - Members can delete their own account, with a confirmation step and a grace window they can cancel.
* New      - Report tools are on by default, and Free now has a moderation reports queue for site owners.
* New      - Site owners can suspend a member, and every member has a reachable blocked-members list.
* New      - GDPR personal-data export and erasure cover every member-bearing table through one privacy map.
* New      - A configurable Large image size, plus a WP-CLI command to regenerate thumbnails after changing it.
* Improve  - Every REST write between members passes through one block-and-suspension gate, so a blocked or suspended member cannot act on another.
* Improve  - Erasing a member keeps shared records - the reports filed about them, and conversations others are still in - and anonymises them instead of destroying the evidence or the thread.
* Improve  - The app config endpoint exposes the site's terms, privacy, and safety surface for the mobile app.
* Improve  - REST timestamps are normalised to UTC ISO-8601 across the API, and reactions now report their timestamp.
* Improve  - Direct messaging reaches app parity, with accessibility and SEO fixes on the messaging surface.
* Improve  - Automatic image compression is now off by default, so uploaded photos keep their original quality unless you turn it on; removing hidden GPS and camera data still happens automatically, with no quality loss.
* Fix      - A page whose template another plugin resolved to null no longer triggers a fatal error on the front end.
* Fix      - The direct-message typing indicator now works on sites without a persistent object cache.
* Fix      - Dark mode no longer renders body text near-black on dark surfaces, and media surfaces pair foreground with background.
* Dev      - Added mvs_conversation_participants.typing_until and a rank_scan index on mvs_media_index (Migrator v22).
* Compat   - Lockstep with MediaVerse Pro 2.1.0. Install and test both together.

= 2.0.0 - July 2026 =

Major release: upload watermarking, full frontend translation readiness, privacy hardening across albums, collections, and protected media, plus a batch of activity, moderation, and image-pipeline fixes. Paired with MediaVerse Pro 2.0.0 - install and test both together.

* New      - Admin-global watermark stamped into every uploaded image at upload time, with a single stamp owner and no replace-file bypass.
* New      - Create a new album directly from the upload modal.
* New      - Explore feed scope filters for "followers" and "self" across all layouts.
* New      - Viewer-aware URLs for the full original file via the new get_url_for_viewer() method.
* New      - Filterable avatar and profile-link seams for BuddyNext integration.
* Improve  - The whole frontend is now translation-ready: every Interactivity store, the shared-ui store, classic scripts, and the messaging module ship translatable strings, with a standard i18n delivery pipeline.
* Improve  - Album and collection privacy is enforced at the database level, so visitor pagination counts stay correct and private items never leak.
* Improve  - Protected media shows a login gate in the media slot instead of a 404, and keeps the correct 403 status.
* Improve  - Private collection single views and their REST responses are now gated; they previously leaked title and structure.
* Improve  - Moderation auto-action defaults to Flag instead of Delete.
* Improve  - Direct-message reactions can be removed and are correctly attributed.
* Improve  - App pages use the theme's no-sidebar page template for a cleaner full-width layout.
* Improve  - The admin sidebar label "Moderation" is now "Media Moderation" to avoid ambiguity.
* Fix      - Album and collection privacy-stub rows no longer appear as broken tiles on Explore, the media grid, or the media feed, and their index row is purged on delete.
* Fix      - Favorite, Save, Share, and Download buttons work in the media lightbox inside the BuddyPress activity stream.
* Fix      - Batch uploads to an album show a "View all photos" link in the activity entry.
* Fix      - BuddyPress notifications are cleaned up when media is deleted, and commenting on activity media no longer sends a duplicate notification.
* Fix      - GPS location data is stripped from photos without a lossy re-encode, preserving image quality and the colour profile.
* Fix      - Moderation actions no longer corrupt unrelated posts.
* Fix      - Watermark stamping fails closed instead of passing an unstamped image through on error.
* Dev      - New filter mvs_suppress_bp_comment_notification controls the BuddyPress comment-notification bridge.
* Dev      - MediaRepositoryInterface now declares get_url_for_viewer().
* Dev      - Removed the dead watermark preview and serve system and retired the admin access-rules UI; access-rule enforcement stays in the backend.
* Compat   - Lockstep with MediaVerse Pro 2.0.0. Install and test both together.

= 1.9.0 - July 2026 =

* New      - Interests and personalized onboarding: members choose interests, get suggested people to follow, and see an interest-aware feed.
* New      - Per-conversation message search in direct messages.
* New      - Direct messages run through the same content moderation as posts and comments, so blocked words can't be planted in a DM.
* New      - Followers and following open in a modal from the profile counts, and member profiles gain an overflow menu with Report.
* New      - Manage blocked members from Edit Profile.
* New      - "Also share as a story" option in the upload flow.
* New      - Access-rules admin screen for gating media, with watermark display wired to the configured logo.
* New      - Native-app readiness across the mvs/v1 API: /app/config, interest endpoints, and viewer-aware fields.
* New      - Child themes can override MediaVerse templates; member partials, messages, and layout pages resolve theme-first.
* New      - AI moderation adds the Anthropic (Claude) provider, owner-configurable flag criteria, and custom flag terms beyond the built-in categories.
* New      - Masonry (original aspect ratio) is now the default Explore grid style, with an escape hatch back to the fixed grid.
* Improve  - Media links open the activity they were posted in by default. /media/{slug}/ redirects to that feed post, so media is not a separate public page; switch to dedicated media pages under Settings if you want a standalone page per item. Applies when BuddyNext is active.
* Improve  - Simplified upload modal: the type tabs are gone and the media type is auto-detected.
* Improve  - Non-public media now uses a viewer-aware thumbnail URL so previews respect visibility.
* Improve  - Gated images show the watermarked variant unblurred (the watermark is the protection); older imports self-heal through an automatic storage-path repair.
* Fix      - Media comments no longer leak onto unrelated posts or pages. They were stored against the post that shared the media's numeric ID, so a comment on an image could appear under a post with the same ID and inflate its comment count; existing comments are repaired automatically on update.
* Fix      - Competition pages (Compete, Battles, Challenges, Tournaments) now keep their MediaVerse styling when BuddyNext is active, instead of rendering unstyled.
* Fix      - Smart collections report their real item count in the list.
* Fix      - The media feed no longer returns empty when group covers are combined with trending or popular sorting.
* Fix      - AI moderation now runs when only auto-moderate is enabled (it was skipped before).
* Fix      - Theme-defense fixes for BuddyX and Reign (tab text, lightbox open) and Instagram action buttons hardened against theme button styles.
* Fix      - Cloud storage display and migration are more robust across admin operations.
* Dev      - Functional certification engine (wp mvs cert): boot smoke across every REST route plus dead-toggle oracles, gated at 100% coverage in CI.
* Dev      - Resolved all WP.org Plugin Check errors (30 to 0).

= 1.8.0 - June 2026 =

Configurable AI moderation with a new Claude provider, working image and text watermarks, cloud-storage display and migration fixes with an automatic one-time repair, a Wbcom Integrations page, member blocking, a masonry media grid (now the default), and faster client-side navigation. No database schema change.

* New      - Integrations page lists the Wbcom plugin family with product logos, store links, and a one-click companion installer.
* New      - REST POST /conversations accepts an as_request flag to open a conversation as a pending message request the recipient accepts or declines, so native apps can start message requests through mvs/v1 alone.
* New      - Members can block or unblock another member from their profile (Block toggle next to Follow and Message); blocking already hid that member's media from the feed and refused follows and direct messages, but there was previously no way to do it from the frontend.
* New      - AI moderation criteria: AI Flag Criteria checkboxes (nudity, violence, hate, self-harm, drugs, spam) let owners choose what the AI flags, plus a Custom Flag Terms field to add their own (e.g. weapons, gambling, political content). All categories enabled by default.
* New      - Claude (Anthropic) AI provider for image analysis, tagging, and moderation, alongside OpenAI, Google Vision, and AWS Rekognition.
* New      - "Delete permanently" auto-action for AI-flagged content removes the media and its files from local and cloud storage.
* New      - Masonry media grid: the Explore and media-grid feed shows every image at its native aspect ratio, packed with no cropping or gaps. Set Thumbnail Style to Square in Settings to keep uniform cropped tiles.
* Improve  - The Explore lightbox now opens in place instead of stacking over the previous screen.
* Improve  - Explore and the dashboard share one REST client with document-level event delegation, so Load More and other actions keep working after client-side navigation.
* Improve  - Dark mode now follows the active BuddyX/Reign theme toggle (data-bx-mode) and uses shared elevation tokens.
* Improve  - The AI settings tab shows only the selected provider's credentials (pick a provider, see its key and model); the per-call cost is plugin-managed instead of a manual field.
* Improve  - The masonry (original aspect ratio) grid is now the default Thumbnail Style; sites that prefer the uniform square crop can restore it in Settings > Display or with the mvs_default_thumbnail_style filter.
* Improve  - Grid tiles now serve the larger thumbnail so they stay sharp on HiDPI/retina screens; the smaller size visibly upscaled inside the bigger masonry tiles. Byte-conscious sites can drop back with the mvs_grid_thumb_size_key filter.
* Fix      - Selecting Watermark Type "Image" now applies the configured logo; the chosen attachment is passed to the watermark renderer instead of being dropped.
* Fix      - Restricted (gated) images now display the watermarked preview to visitors without access, instead of the plain blurred thumbnail that was shown before. Watermarking applies to images only, never video or audio.
* Fix      - Like, comment, bookmark, share, and other action buttons on the Instagram feed layout now run their action instead of opening the media lightbox.
* Fix      - The dashboard, create-modal, and chat tabs plus the lightbox reaction bar and action buttons keep their flat, readable styling (with visible labels) under themes that restyle plain buttons (BuddyX, Reign), instead of turning into filled colored buttons or invisible white-on-white text.
* Fix      - Direct-message attachments are scoped to their conversation so only participants can view them.
* Fix      - A new message is delivered again after both members had deleted the conversation.
* Fix      - The BuddyPress component-link cleanup no longer removes live navigation owned by another community plugin; it is off by default and never deletes a link that resolves to a real page.
* Fix      - Lightbox Share now works on non-HTTPS sites by falling back to a temporary-textarea copy.
* Fix      - The new-chat search no longer autofocuses on load, which was causing a page scroll-jump.
* Fix      - Media replace reprocesses variants, custom post type archives render, and settings defaults apply correctly.
* Fix      - Paginated Explore and member profile pages (page 2 and beyond) now return HTTP 200 instead of a soft 404, so search engines keep them indexed and page caches serve them.
* Fix      - Secondary buttons such as View Entries and Browse no longer borrow the active theme's primary button color, so the label stays readable instead of low-contrast text on a colored fill.
* Fix      - Smart collections with more than one rule of the same type now work. Two rules of the same kind (e.g. media type Image plus Video, or two tags) are matched with OR instead of AND, so the collection returns items and shows a real cover instead of resolving to zero and showing the placeholder; rules of different kinds still combine with AND.
* Fix      - The demo-data importer reuses an existing same-named collection instead of stacking duplicate copies when it is run more than once.
* Fix      - "Followers only" online-status visibility now hides presence from non-followers; previously the option behaved like "Everyone".
* Fix      - Video and audio play analytics record from the main media page, not only the media-player block (the player wires the Pro events endpoint when Pro is active).
* Fix      - Video tiles show the video's first frame instead of a generic placeholder on My Media, the explore-feed block, and the Pinterest/Flickr/Dribbble/Instagram layout grids (including Load More), matching the Explore grid. All client-side thumbnail renderers now follow the same video-first contract as the server.
* Fix      - The story viewer plays video and audio stories instead of showing a broken image; it renders the correct element per media type.
* Fix      - Media uploaded before a cloud service was connected now displays correctly: each file is served from where it actually lives instead of a fabricated CDN URL that returned 404. Switching between cloud services also keeps existing media readable until it is migrated.
* Fix      - Migrating storage moves a media's thumbnails and other variants alongside the original, and only flips the media to the new service once the full set has transferred, so thumbnails keep working after a Migrate all instead of 404ing on the new service.
* Fix      - "Free up server space" never deletes a local file whose cloud copy cannot be verified, preventing permanent loss of thumbnails that were not uploaded.
* Fix      - Storage paths left inconsistent by earlier versions are repaired automatically in the background after update: media imported from another plugin (which pointed at the original file in place) is copied into the library so it displays, and thumbnails left on the server after an older cloud migration are moved to the cloud. The repair runs in small batches, only touches affected media, and can be disabled with the mvs_storage_repair_enabled filter or run manually with wp mvs repair-storage.
* Fix      - The standalone /messages/ page now loads the conversation list; it enqueues the shared REST client and defers to BuddyNext when active.
* Fix      - Removed a dead webhook event (media.updated) and dead activity types that could never fire.
* Dev      - New mvs_apply_watermark_preview filter to skip the watermark for specific uploaders or roles; the default watermark position is now bottom-right.
* Dev      - New filters mvs_ai_moderation_terms (add AI flag terms in code) and mvs_ai_cost_per_call (per-provider cost estimate); the messaging transport resolves MessagingService via the container.
* Dev      - New UploadService::sideload_external_file() is the canonical way to bring an outside file into the library as a relative path; new mvs_storage_repair_enabled filter and wp mvs repair-storage command gate and run the storage-path repair.
* Dev      - New mvs_default_thumbnail_style filter and SettingsHelper::get_thumbnail_style() resolve the grid thumbnail style (escape hatch for the square-to-original default change); the original mode now renders as a CSS-column masonry.
* Dev      - New filters mvs_strip_dead_bp_links, mvs_dead_bp_link_patterns, mvs_dm_denial_message, and mvs_dm_denial_reason; MessagingService::find_or_create_conversation() gains a force_request option; WatermarkService::get_config() now exposes image_id for the Pro renderer.
* Dev      - The frontend was refactored onto a shared window.mvsRest client plus a router store and region partials for client-side navigation.
* Dev      - New mvs_collections_enabled filter lets a collections backend render a "Save to collection" control next to the favorite heart; the lightbox exposes the actions.lightboxOpenCollections action and dispatches an mvs-collections-click event carrying the current media id.
* Dev      - Inline styles in blocks, BuddyPress activity renderers, and frontend templates were moved to tokenized stylesheet classes, so theme and child-theme CSS can target them.
* Compat   - Pairs with MediaVerse Pro 1.8.0. Install both updates together.

= 1.7.0 - June 2026 =

Performance and reliability pass: a large media-grid query reduction plus seven QA-driven fixes. No database schema change.

* Improve  - Media grid render cut from about 170 database queries per page to about 6 by prefetching media meta and access rules before the grid loop.
* Improve  - Grid and feed thumbnails now honor the configured thumbnail size, and the default is now medium instead of large.
* Fix      - Updating a media item's categories no longer silently drops them on a persistent object cache miss; the editable media REST route now declares its real fields.
* Fix      - Posterless videos now show the bundled default poster in grids and REST responses instead of a blank tile.
* Fix      - Private media now records an activity row so it appears in the owner's own activity, still privacy gated for everyone else.
* Improve  - Public media served from the local driver now sends a stable URL with Cache-Control public headers so browsers and CDNs can cache it; private media stays no-store.
* Dev      - The mvs_notification_created action now passes the rendered message and link, keeping BuddyNext and other listeners in sync.
* Dev      - New filters mvs_stable_public_urls, mvs_public_media_max_age, mvs_public_local_file_url, mvs_public_local_thumbnail_url. New Site Health test for missing video posters. The mvs_thumbnail_size default changes from large to medium.
* Compat   - Pairs with MediaVerse Pro 1.7.0. Install both updates together.

= 1.6.0 - June 2026 =

Privacy hardening across every surface, a large messaging upgrade with group-conversation support, AI-assisted alt text and tagging, and a long list of QA-driven fixes.

* New      - Group-conversation messaging engine with participant roles. Pro 1.6.0 builds group DMs on top of it.
* New      - Per-user messaging controls. Members choose who can DM them and whether their online status is visible, from the dashboard profile editor.
* New      - AI describe results now double as image alt text, with an admin review surface to accept or re-run AI output per media item.
* New      - WP-CLI command wp mvs backfill_ai runs AI describe and tagging on media uploaded before AI was enabled.
* New      - Upload review step. Dashboard and block uploads stage files for a title/description/tags details screen before the upload starts.
* New      - Friends privacy option available in the frontend upload, edit, and album privacy selects.
* New      - Media poster name on grids links to the uploader's profile.
* New      - Async storage-cleanup cycle reclaims local and cloud files when media is deleted, with retry and logging for failed deletes.
* Improve  - Uploads are limited to image, video, and audio. PDF and document uploads are rejected, including via the replace endpoint, and the custom MIME types UI is removed.
* Improve  - Media filenames are hashed by default so uploaded file names no longer leak original names.
* Improve  - Message delete is idempotent, returns precise HTTP codes, and removes the message from the thread and conversation preview immediately.
* Improve  - Notifications dropdown header stays visible while scrolling, and admin data tables scroll horizontally on mobile.
* Improve  - Report UI is Pro-only. The free plugin hides report buttons behind the mvs_reports_enabled filter.
* Fix      - Members-only and private media no longer leak to logged-out or unauthorized viewers across 8 render surfaces and 2 REST routes, including BuddyPress album tabs and activity.
* Fix      - Smart collections with multiple rules resolved to 0 items because query parameters were bound out of order. Tag and category rules also survive the edit modal now instead of being corrupted to names.
* Fix      - Comment @mentions fire notifications, and duplicate reaction, DM, and mention notifications are gone.
* Fix      - Deleting media, albums, collections, or users cleans up every dependent row, including GDPR erasure paths.
* Fix      - Explore Load More renders all media types with thumbnails, and the Load More stack is registered globally for shortcode and block pages.
* Fix      - Single media pages no longer double-count video and audio views.
* Fix      - Permissions matrix covers all roles, survives updates, and can no longer lock out administrators.
* Fix      - Allowed File Types settings persist when a type is unchecked, webhook event selection cannot silently reset, and the webhook HMAC secret survives an empty save.
* Fix      - Activity composer no longer collides with the options row, and activity-form uploads surface errors and accept media tags.
* Fix      - Video poster metadata no longer writes the video URL as a thumbnail, and posters render at the large size.
* Fix      - Album creation slug collisions no longer drop privacy and album type.
* Fix      - Page creation on activation never edits site navigation menus.
* Fix      - Missing thumbnail files no longer break media grids. When a resized variant is absent on disk, the original image is served instead of an error.
* Fix      - Public media now displays correctly on page-cached hosts. Expired-but-authentic image URLs in cached HTML still serve public files; non-public media keeps the strict expiry window. Disable via the mvs_serve_expired_public_urls filter.
* Security - PDF-upload bypass through the media replace endpoint is closed, and replace honors the same type allowlist as upload.
* Dev      - New filters mvs_collection_media_ids, mvs_reports_enabled, mvs_media_alt_text, mvs_hold_uploads_for_moderation, mvs_profile_privacy_levels, and mvs_serve_expired_public_urls; new actions mvs_album_deleted and mvs_collection_deleted; mvs_media_deleted now fires once from the delete cascade.
* Compat   - Aligned with MediaVerse Pro 1.6.0. Install both updates together.

= 1.5.0 - May 2026 =

Non-public uploads now render their own thumbnails. Upload and serve pipeline unified so the bug pattern cannot recur. Legacy broken video posters heal automatically on update.

* Fix     - Non-public uploads no longer 403 their own thumbnails after upload. Members, Friends, Only Me, Group, and Custom-access media now serve correctly to the owner and to viewers granted access, on local storage and on every cloud driver.
* Fix     - Private uploads now leave zero public footprint. No BuddyPress activity entry is created for private media, the profile activity tab does not surface broken thumbnail cards, the profile media tab badge no longer counts private items for other viewers, and the explore grid stays clean. Other non-public privacy levels (Members, Friends, Group, Custom) keep their audience-discovery semantics.
* Fix     - Video poster thumbnails for items uploaded before 1.5.0 are healed on update. Database migration v15 re-derives the poster path meta from the on-disk file location for video and audio rows so cards, lightbox, and feed previews render the correct still frame.
* Improve - One unified read path for media URLs. Theme overrides and shortcode users can call the same Core MediaUrl helper that templates use, so custom integrations no longer have to know about signed URL plumbing.
* Improve - Upload pipeline produces one consistent file layout for every media type. Image variants, video posters, audio cover art, and WebP and AVIF siblings all flow through the same writer so adding a new format in the future is one extension point, not five.
* Improve - WebP and AVIF sibling generation collapsed to one shared publisher. Removes a duplicate-write footgun where the WebP and AVIF paths could disagree about the destination directory.
* Dev     - New services MediaUrl, VariantSpec, StorageRouter, MediaVariantWriter, PosterService consolidate the upload and read pipeline. Existing methods kept as shims for at least two releases per the deprecation policy.
* Dev     - Database migration to version 15 backfills thumb_size_path meta for video and audio rows where pre-1.5.0 uploads recorded the wrong subdirectory. Idempotent. Includes a posters fallback probe for sites whose URL meta also diverged.
* Dev     - New filter mvs_broadcast_thumbnail_ttl controls the TTL for thumbnails embedded in long-lived surfaces like notification emails and RSS. Defaults to one hour. Filter target for sites that cache at the CDN for longer.
* Compat  - Paired with MediaVerse Pro 1.5.0. Install both updates together when running Pro.

= 1.4.0 - May 2026 =

New cloud storage options, driver-agnostic media URLs, four release-blocking bug fixes, and a centralized media query layer.

* New     - Cloudflare R2 and DigitalOcean Spaces are now selectable cloud storage drivers from Settings, Storage. The drivers ship in MediaVerse Pro; the Storage Driver setting lists them on every install.
* New     - Driver-agnostic media URLs. Each item now resolves its display URL from the currently active storage driver every time the page renders, so switching between cloud providers (or back to local) no longer breaks images across the site. Path information is the source of truth; URLs are computed at read time.
* New     - WP-CLI command wp mvs relocalize-private heals legacy non-public media whose URL meta still points at an old cloud bucket. Idempotent and safe to re-run.
* Improve - Private and restricted media always stays on your server and is never uploaded to cloud storage. Only public media is eligible for the cloud, so private uploads cannot reach a public bucket.
* Improve - Public media stored on the cloud is served directly from its CDN automatically, with no extra display setting to enable.
* Improve - Explore, profile, and feed listings now build their database queries through one shared, centrally tested layer, so privacy and gallery-grouping rules behave identically across every view.
* Improve - BuddyPress activity uploads now capture and send a real first-frame thumbnail for videos. Safari and Bing show the actual first frame instead of a blank player when a video has no embedded cover.
* Fix     - BuddyPress activity composer privacy dropdown now actually applies. Picking Members, Friends, or Only Me no longer leaves the activity visible to logged-out viewers on the sitewide stream.
* Fix     - Non-public uploads no longer 403 their own thumbnails. Members, Friends, Only Me, and Group uploads now serve correctly through the gated endpoint regardless of which storage driver is active.
* Fix     - Bulk album uploads from the BuddyPress profile and group tabs now produce one grouped activity entry per batch instead of one per file. Matches the existing dashboard album upload behavior.
* Fix     - Enabling a cloud storage service no longer breaks existing media. Each item displays from where its file actually lives instead of being repointed at the newly selected service.
* Fix     - Videos in the BuddyPress activity feed always show a poster image. Cover-less videos previously rendered a blank player in Safari and Bing.
* Dev     - Database migration to version 14 backfills driver-agnostic path meta for every existing media item. Idempotent; safe on partial reruns.
* Dev     - New filters mvs_serve_public_cloud_direct, mvs_public_cloud_thumbnail_url, and mvs_public_cloud_file_url to control or rewrite direct cloud URLs. New mvs_explore_query_args filter to adjust the Explore and profile feed query. Integration event hooks for gamification, activity, and notification consumers are documented in the developer guide.
* Compat  - Paired with MediaVerse Pro 1.4.0. Install both updates together when running Pro.

= 1.3.0 - May 2026 =

Major release. Automatic image optimization, modern WebP and AVIF formats, cloud storage tools, FULLTEXT search at scale, security hardening, and dozens of fixes. Bundles all work from the unreleased 1.2.1 and 1.2.2 branches.

* New     - Automatic image optimization on every upload. JPEGs, PNGs, and GIFs are re-encoded for smaller file size with hidden camera data stripped. Most uploads drop 10 to 30 percent without any visible quality change.
* New     - WebP image format support. Every uploaded image gets a second copy in WebP, around 25 to 35 percent smaller than JPEG. Modern browsers automatically use the smaller file; older browsers keep using the original.
* New     - AVIF image format support for even smaller files. AVIF is roughly 30 percent smaller than WebP again. Opt in from Settings, Storage tab. Default off because AVIF encoding takes longer than WebP.
* New     - Frontend serves WebP across every surface. Explore grid, BuddyPress activity feed, dashboard cards, single-media view, and the lightbox all swap in WebP automatically when the visitor's browser supports it.
* New     - Private images now also serve WebP and AVIF. Access-rule-protected media gets the same modern-format speed boost as public media.
* New     - Cloud storage migration tools. Move existing local media to S3 or BunnyCDN in batches, then clean up the local copies after verification. New WP-CLI command "wp mvs migrate-storage --from=local --to=bunnycdn" handles the bulk move with idempotent resume support.
* New     - Direct CDN URLs for public media. New setting on the Storage tab (default off): when enabled on a cloud-storage install, public images load directly from your CDN edge instead of being proxied through WordPress. Cuts WordPress out of the hot path for image requests.
* New     - WP-CLI commands to optimize existing media. Run "wp mvs optimize 123" on one item or "wp mvs optimize-bulk" across the whole library. Resume-safe if interrupted.
* New     - New Optimization column on the All Media admin listing. Shows percent saved per file at a glance. Row actions Optimize and Details added. The Details page shows everything stored about a file with inline buttons to re-optimize, repair thumbnails, or move to trash.
* New     - Filename strategy setting. New uploads can be saved with hashed filenames or sanitized original names. Hashed mode keeps the user-facing filename visible in downloads and the REST API; only the on-disk file uses the hash. Existing files are never renamed.
* New     - Faster search at scale. The Explore search now uses a FULLTEXT index for 3+ character queries, returning results across 100,000+ media items in milliseconds instead of seconds. Sites that cannot enable FULLTEXT continue working on the existing LIKE search.
* New     - Automatic view-event cleanup. View tracking events older than 90 days are pruned daily. Window is configurable per site (0 to disable, max 730 days). Keeps the database lean on long-running sites.
* New     - Default video poster for videos without an embedded cover image. Previously these showed a black frame. Now they render a clean placeholder.
* New     - Audio card design. Audio with embedded cover art shows the cover; audio without art shows a unique waveform image generated from the file id.
* New     - Compatibility with EWWW, Imagify, Smush, and ShortPixel image optimizers through a single extension point. If you already use one of these, leave it active; it runs alongside the built-in optimization.
* New     - Opt-in usage telemetry to help us prioritize features. Default off. No personal data, file names, or content ever leaves your site. Counters stay local.
* Improve - Explore feed shows newest media first. Albums no longer pin to the top of page one because they are static containers. Album pages remain accessible by their permalinks.
* Improve - Per-request media cache for activity feeds and dashboards. Each media item is loaded from the database once per page even when rendered many times. Drops query count on busy pages.
* Improve - Production stability commitments documented for site owners. The plugin will deprecate features through proper notice periods of at least two major versions instead of removing them without warning.
* Fix     - Security: BuddyPress activity privacy now follows media privacy. Previously a non-public media uploaded to a BP activity would leak the activity card (composer text, timestamp, author) to the public stream. Activity visibility is now derived from the strictest of the media and album privacy settings.
* Fix     - Security: REST per-page hardening across all list endpoints. Callers can no longer request unbounded result sets to slow the site. Maximum is filterable for trusted environments.
* Fix     - Cloud storage uploads now generate thumbnails reliably. Some cloud-driver uploads previously failed to produce thumbnails silently.
* Fix     - Image optimization never makes a file larger. If the optimized version is bigger than the source, the original is kept.
* Fix     - Animated GIFs stay animated. The optimization pass now detects animated GIFs and skips them so they aren't flattened to their first frame.
* Fix     - Broken thumbnail icons no longer appear for videos and audio when no poster image is available. Videos fall back to their first frame; audio falls back to the music icon.
* Fix     - Most MP4 video uploads now generate proper poster images on managed WordPress hosts. Previously some uploads silently fell back to a low-quality thumbnail because of how managed hosting environments configure server binaries.
* Fix     - Cleared all PHP 8.4 and PHP 8.5 compatibility warnings. The plugin runs cleanly on the latest PHP versions.
* Dev     - New action hook mvs_media_privacy_changed fires when a media's privacy column is updated. Useful for activity adapters and audit logs.
* Dev     - New StorageDriverInterface::download($path, $local_dest) method on Local, S3, and BunnyCDN drivers. Third-party storage drivers must implement it.
* Compat  - Paired with MediaVerse Pro 1.3.0. Install both updates together when running Pro.

= 1.2.0 =
* New: Member Photos block + shortcode (`mvs/member-photos`, `[mvs_member_photos]`) - auto-detects whose photos to show: explicit `userId` → BP displayed user → post author → current user. Drop it into a BP profile, an author template, or a regular page and it just works.
* New: PDF Viewer block + shortcode (`mvs/pdf-viewer`, `[mvs_pdf_viewer]`) - embeds PDFs uploaded to MediaVerse using the browser's native PDF viewer (`#view=FitH`); inspector exposes height (200–1400 px) and toolbar toggle. Five distinct empty states (no id / not found / not a PDF / no permission / asset missing) - never a blank rectangle.
* New: More sort options on Media Grid - added "Most Popular", "Most Viewed", "Most Reactions", and "Random". Asc/Desc direction toggle exposed in the inspector (hidden when sort = Random). New `userId` attribute on `mvs/media-grid` and `user_id` attr on `[mvs_gallery]` filter to one author.
* New: Search autocomplete on the Explore feed - type two or more characters and a top-8 title-match dropdown opens (debounced 250 ms). Full keyboard support: ArrowDown / ArrowUp / Enter / ESC. ARIA combobox + listbox semantics so screen readers announce matches as you type.
* New: Lightbox Download button - toolbar button next to Share + Open. Counts each download in `mvs_media_stats.downloads`; rate-limited at 30/min/user via the central `RateLimiter`. New `POST /mvs/v1/media/{id}/download` REST endpoint.
* New: Per-media Edit modal - click the Edit button on your own dashboard cards to change title, description, privacy, and allow-download per-media. Save → live update without reload. `PUT /mvs/v1/media/{id}` now accepts `allow_download` (boolean) and `prepare_item_for_response` emits it (defaults `true` when meta absent).
* New: Member Photos card - redesigned hero card with avatar + display name + handle + bio + stats (photos / followers / following) + View Profile + Follow/Following toggle. Container-query responsive: switches to vertical stack at <520 px container width (so it fits a sidebar widget) and remains compact at 320 px.
* New: "Update URL slug" opt-in checkbox - present in the per-media Edit modal AND on `/media/{slug}/` inline-edit form, sitting beside Privacy on the same row. Off by default - title edits leave the URL stable. Tick to regenerate the slug from the new title; if you're currently viewing the old URL, the page redirects to the new one automatically (no 404 on reload).
* New: Open Graph + Twitter Card meta on every `/media/{slug}/` page - `og:title` / `og:type` / `og:url` / `og:site_name` / `og:description` / `og:image` / `og:image:alt` plus `twitter:card=summary_large_image` + `twitter:title/description/image`. Paste a media URL into Slack / Twitter / LinkedIn / Discord and it unfurls correctly.
* New: Popular tag pills in the upload modal - top-8 most-used tags surface as click-to-add chips below the tags input. Clicking a pill appends to the comma-separated input and de-dupes silently.
* New: Upload modal polish - preview tiles show filename + per-tile (×) remove button; audio files get an audio-fallback icon (no broken-image SVG).

* New: Bulk Actions on All Media - multi-select header/footer checkboxes + a Bulk Actions toolbar. Action menu is context-aware to the active filter: in the Trash filter → Restore + Delete permanently; otherwise → Move to Trash. Capability + `wp_nonce_field('mvs_bulk_media')` gates on submit; success notice with count + action.
* New: Chat panel visibility setting under Direct Messages - pick where the floating chat panel renders: Everywhere (default) / MediaVerse pages only / BuddyPress pages only / Disabled. New `mvs_should_render_chat_panel` filter wraps the resolved decision so themes / add-ons can fine-tune by URL pattern.
* New: Global "Allow downloads" toggle under Media Display - single switch that hides the new lightbox Download button site-wide AND makes the `record_download` REST endpoint refuse with 403. Per-media `allow_download` meta still gates further when the global is on.

* Fix: Lightbox Share no longer falls back to a `window.prompt()` "Copy this link:" popup when neither `navigator.share` nor clipboard write is available - instead a toast error renders. `mvs_media_stats.shares` now also increments via the new `POST /mvs/v1/media/{id}/share` REST endpoint.
* New: 6-reaction accessibility in the lightbox - Like / Love / Haha / Wow / Sad / Angry each carry sentence-form `aria-label` and `aria-pressed` toggles; the emoji span is `aria-hidden`; the wrapper carries `role="group" aria-label="Reactions"`. Toolbar buttons (Favorite / Share / Download / Open / Report) all gain `aria-label`. `:focus-visible` outline on `.mvs-lightbox-action / -close / -nav` so keyboard nav is visible.
* Fix: Lightbox toolbar fits 5 actions on one row - the previous layout used inline-flex + per-button padding 24 px + `margin-left: auto` on Report which overflowed the 380 px sidebar (~414 px content) and produced a horizontal scrollbar. Now `flex: 1` + `space-between` distributes evenly; the toolbar always fits at desktop AND on mobile. Below 768 px the lightbox stacks vertically (image on top, sidebar full-width below) and below 380 px labels collapse to icons-only.
* New: Block render forms a11y - explore-feed search input, media-upload file input + privacy select + title/description/tags inputs all gain `aria-label` (placeholder ≠ label per WCAG).
* New: Search-mode toggle a11y - Media / People toggle on `templates/explore.php` gets `role="tablist"` + `role="tab"` + `aria-selected` semantics; search input gets a screen-reader label.
* New: BuddyPress notification dedup - restored `NotificationIntegration` (mirrors `mvs_notification_created` to BP's `bp_notifications_add_notification`) and added a `function_exists('buddypress')` guard around the dashboard's `.mvs-notification-bell` markup so BP-active sites render notifications in the BP nav bell only - never twice.

* Fix: Moderation webhooks now fire reliably. Two listeners (`WebhookService::on_media_moderated` + `CacheService::on_moderation_change`) were registered against `mvs_media_moderated`, but the firer in `ModerationService::set_status()` uses `mvs_moderation_changed` (the established hook name; `LoggerService` already used it). Result: customers using outbound webhooks for moderation approve/reject events were getting zero events delivered, and the moderation-status cache stayed stale. Both listeners renamed to the correct hook name. Affected since: 1.0.0.
* Fix: `mvs_reaction_removed` action now fires when a user un-reacts. The action existed conceptually (cache invalidation listener was registered) but `ReactionService::remove()` never fired it, so the media-stat cache stayed warm with the old reaction count after an un-react. The reaction count itself was correct (re-read from DB), but cached aggregates lagged.
* Fix: `mvs_share_recorded` action now fires from the new `record_share` REST endpoint so the cache invalidation listener clears the media-stat row. Without this, share counts in feed cards lagged behind reality until the cache TTL expired.
* Fix: Search autocomplete on the Explore feed now aborts in-flight requests when a newer keystroke arrives. Previously, typing fast (e.g. "ne" then "new" within 250 ms) could leave the slower "ne" results visible if its response landed second - a classic race condition. Each keystroke now spawns an `AbortController`-equipped fetch and supersedes any in-flight request.

* Fix: Title edit no longer changes the URL slug. Editing a media title and saving used to silently regenerate the slug - meaning the URL the user just had in their address bar 404'd on reload, and any inbound links / social shares / search-engine cache pointing at the old URL stopped working. Slug now stays stable; admins can opt into a slug change explicitly via the new "Update URL slug" checkbox in the Edit modal and on `/media/{slug}/`.

* Fix: BuddyPress activity no longer renders the same image twice. A Phase 8 "linkage table" code path was appending its rendered grid even when the activity content already contained the inline grid markup - so every composer-posted activity rendered each image twice on the activity permalink page. The render filter now uses inline content as the authoritative copy and only falls back to the linkage path when content is empty.

* Fix: Author profile URLs no longer leak BuddyPress mention HTML. Five sites (Instagram feed cards, leaderboard, dashboard "View Profile" button, follower notifications, and a sibling Instagram card template) built `/media/@user/` URLs inline. When BuddyPress's `bp_activity_at_name_filter` ran on the surrounding output, the `@user` substring inside the URL was rewritten into a full BP mention `<a class='bp-suggestions-mention' …>@user</a>` - corrupting the URL with literal HTML and producing dead links. All five now route through the canonical `TemplateHelpers::get_user_profile_url()` which resolves to the BuddyPress profile when BP is active and the plugin's `/media/@user/` route otherwise.

* Fix: Lightbox `Favorite` button is no longer rendered twice in the action toolbar. Earlier 1.2.0 builds rendered a duplicate Favorite button on certain page contexts. Single button now, with the label flipping between "Favorite" and "Favorited" via the `aria-pressed` state.

* Fix: Demo data importer now runs end-to-end on every install. The `seed-demo-data.php` script (and its sibling `populate-showcase.php` + `cleanup-demo-data.php`) called `MediaRepository::*` static-style; the repository is a container service with instance methods only, so every demo seed attempt fataled with `cannot be called statically`. All 14 call sites swept to the canonical container-resolved instance API. Running the demo seeder now produces 50 media items + 5 demo users + 5 albums + 159 reactions + 30 comments + 40 favorites + 20 follows + 3 reports cleanly.

* Fix: `AlbumService::create()` added - the service had `add_items` / `get_items` / `set_cover` etc. but no top-level `create()` method, so any non-REST caller (seeder, future WP-CLI command, theme code) had to repeat the `wp_insert_post('mvs_album')` + privacy + group_id + categories meta writes inline. Centralised. The `AlbumController::create_item` REST endpoint now delegates to it.

* Fix: `PUT /media/{id}` `allow_download` flag now accepts every body encoding. The flag was previously read only from the JSON body via `$request->get_json_params()` - fine for JS apiFetch (the dominant path), but form-encoded clients and internal `$request->set_param()` calls silently dropped the flag. Now read via `$request->get_param()` which covers all sources uniformly.

* Fix: `mvs_should_render_chat_panel` filter passes the resolved visibility setting as a second argument, so callbacks can scope their override by the admin's chosen mode (`everywhere` / `mvs_pages` / `bp_pages`). Backward-compatible: existing 1-arg callbacks keep working; the new arg is just ignored if not declared.

* Fix: Stats block fits on narrow phones. The `mvs/media-stats` block grid used a 180 px minimum track which pushed the block 11 px past its container on viewports below ~390 px. Switched to `minmax(min(180px, 100%), 1fr)` so the minimum collapses gracefully; below 480 px cards stack one per row.

* Fix: DM access dropdown (Settings → Social → "Who can send me direct messages") no longer silently reverts "Nobody" or "Mutual followers only" to "Everyone" on save. Same root cause silently flipped the "Show online status" preference. The save path looked successful (admin notice "Settings saved." appeared) but the option stored a different value than the dropdown showed. After upgrading to 1.2.0, please reopen Settings → Social and confirm your preferred DM access and online-status visibility - the dropdown now reflects the saved value byte-for-byte. Affected since: 1.1.0. Commit: `d986525`.

* New: `Core\SettingsHelper` - canonical static accessor for paired-plugin settings reads. First slot covers the page-id family (`dashboard` / `explore` / `upload`) plus `mvs_thumbnail_size` and `mvs_openai_api_key`. Pro and themes must use this instead of direct `get_option('mvs_page_*')` reads (Free invariant A4).
* New: Hook signatures now carry full type-annotated arg shapes in `audit/manifest.json` (`args_signature[]` on 14 of 22 hooks); enables Pro arch-check A11 to detect cross-plugin contract drift.
* New: `SettingsContractTest` enforces register_setting whitelist alignment - settings registration drift is now caught at unit-test time rather than at customer save-time.
* New: Block standard alignment (Phase 7) - Free's 9 registered Gutenberg blocks now share the same Spacing / Border / Shadow / Visibility inspector panels as Pro and wbcom-essential. `WPMediaVerse\Blocks\StandardAttributes` injects the 20 standard layout attrs via the `block_type_metadata` filter; `WPMediaVerse\Blocks\MVS_CSS` collects per-instance scoped CSS keyed off `mvs-block-{uniqueId}` and dumps it on `wp_footer`. Pro's `src/shared/` tree (17 files) ported with text-domain swaps.
* New: `BaseBPTabIntegration` extracted (Phase 5 P2.4) from `ProfileTabIntegration` + `GroupTabIntegration` - a single bug fix on either BP tab now propagates to both. Net delta -109 lines.

= 1.1.3 =
* Fix: Lightbox now opens the original full-size image instead of the low-res grid thumbnail. New Display setting "Lightbox Image Size" lets admins pick Original / Large / Medium / Auto (defaults to Original)
* Fix: Lightbox opens full-viewport in Facebook-style layout - image fills the left panel, social sidebar on the right; close button (X) correctly positioned and visible over the image panel
* Feature: Video uploads now get a real poster thumbnail extracted from the file's embedded cover atom via WP core's getID3 - no ffmpeg required. Works for phone-shot MP4/MOV; screen recordings without an embedded cover fall through to a native `<video preload="metadata">` preview in the grid so the browser paints the first frame - matching what the single media view already does
* Refactor: Media thumbnail rendering consolidated into a single source of truth. New `TemplateHelpers::media_thumbnail()` (PHP) and `mvsCardBuilders.buildThumbnail()` (JS) helpers used by Explore, BP activity, album/collection viewer, My Media dashboard, BP profile and group tabs, Pro Pinterest/Dribbble/Flickr/Instagram layouts. One branching logic for image / video-with-poster / native video preview / audio card / generic placeholder - every surface now handles each media type identically
* Enhancement: All close, dismiss, and navigation icons in the lightbox, upload modal, and toast notifications replaced with proper Lucide icons (rounded caps, correct paths). Lightbox CSS consolidated into frontend.css as a single source of truth
* Fix: Hardcoded emoji characters (play triangle, music note) replaced with inline Lucide SVGs across grids, dashboard, BP activity audio cards, and BP upload preview. WordPress was auto-converting the Unicode chars to emoji images, which looked different across browsers and didn't match the plugin's Lucide-based design
* Fix: Video, audio, and generic placeholders now share a unified frame (aspect-ratio + gradient background) so grids never collapse based on media type - any mix of image/video/audio uploads renders with consistent cell sizing
* Fix: BuddyPress activity stream thumbnails render reliably - defensive `file_url` fallback in `MediaDisplayHelper` when custom `thumb_*` meta is missing, and a path-5 recovery in `ActivityContentIntegration` that rebuilds the grid from `_mvs_media_ids` meta when an activity's saved content lost its markup
* Fix: Delete action no longer leaks onto public grids. The per-item trash icon now only renders on BuddyPress profile and group media tabs (where `show_actions` is explicitly opted in); Explore, Albums, and Collections never show it
* Fix: Settings sidebar brand icon is now clearly visible - the eyebrow-text rule was cascading gray onto the logo SVG, making it blend into the red gradient
* Fix: Dead meta-key reads cleaned up. `ActivityContentIntegration` and Pro's `TranscriptionService` were looking up `attachment_id` meta (dropped in migration v8) - both now use `wp_attachment_id` which importers actually write
* Feature: Thumbnail pipeline centralized in `UploadService::generate_thumbnails()` (now public). Pro CLI importers and MigrationPage delegate here via `Plugin::free_service('upload')`, so Free uploads and Pro imports share identical fallback, sizing, and logging. New `mvs_thumbnail_sizes` filter lets themes/add-ons tune sizes without patching
* Fix: Every upload path now guarantees all three thumbnail sizes (`thumb_large`, `thumb_medium`, `thumb_thumb`). WP's `multi_resize()` skips sizes that would upscale the source, so small images (under 1024px) used to leave `thumb_large` empty - now the pipeline backfills any missing size with `file_url` (the original IS the largest version)
* Fix: Demo data importer (`seed-demo-data.php` / Overview admin button) now routes through `UploadService::handle()` instead of inserting rows directly, so demo content exercises the full real-upload pipeline - including thumbnail generation, video poster extraction, `mvs_media_uploaded` hook, and LoggerService
* Fix: Silent failures in the thumbnail pipeline are now logged to `mvs_error_log` via `LoggerService` - missing source file, GD/Imagick unavailable, and `multi_resize()` returning empty each write a warning with the media ID for diagnostics
* Fix: Missing "Upload Page" setting added to Settings → General → Pages. The option was read in 3 places but had no admin UI, so custom [mvs_upload] shortcode pages could not be assigned
* Fix: Album cover selection now persists - picking a cover from the album edit page writes to the post meta instead of silently no-op'ing, and the album preview shows the chosen image
* Fix: Albums without an explicitly pinned cover fall back to the first image in the album so they never render with a broken/placeholder cover
* Fix: Lightbox "Favorite" label no longer ships with a duplicated heart emoji prefix - the Lucide icon renders alone as intended
* Fix: 5 free bug cards carried over from 1.1.2 - grid columns=5 rendering, stats page filter date ranges, tag cloud count accuracy, lightbox Favorite visibility for signed-in users, lightbox Share double-icon
* Fix: Thumbnails no longer return 403 errors for logged-in users; album cover thumbnails go through signed URL service for consistent access control
* Build: shared-ui Gutenberg blocks (view.js) now build as true ES modules via `npm run build` so the Interactivity API hydrates correctly - fixes `window.wp.interactivity is undefined` on block-rendered pages
* Security: `uninstall.php` now has an `ABSPATH` guard alongside the existing `WP_UNINSTALL_PLUGIN` check
* Docs: Service method docblocks (@param / @return) restored across Album, Moderation, and Tag services

= 1.1.2 =
* Fix: Setting Grid Columns to 5 now actually renders 5 columns on the Explore page, single-album view, collections, and dashboard grids (was collapsing to a single column because the 5-column CSS rule was missing)
* Fix: Stats page Today / This Week / This Month / All Time filters now change the Media count and Albums count - previously these cards ignored the date range and looked identical for every filter
* Fix: New tags now show up in the Explore tag cloud immediately after upload (tag count used to stay at 0 because WordPress couldn't count media stored in our custom table - now counted correctly for both tags and categories, plus a one-time backfill for existing tags)
* Fix: Favorite button in the lightbox is now visible to all signed-in users, including the media owner (matches the behaviour of the single-media page)
* Fix: Lightbox Share button no longer shows two icons - now uses the same clean Lucide icon set as the single-media page (Favorite / Share / Open / Report all unified)
* New: Add New Tag button on the Tags admin screen
* New: Sortable columns on the Tags admin table
* New: Back button on every detail page on mobile
* New: Touch targets now meet Apple's 44×44 minimum everywhere on mobile
* New: Floating upload button respects the iOS safe area (no more overlap with the home bar)
* New: Bottom-sheet modals on mobile - slide up from the bottom with a drag handle, like native iOS apps
* New: Sticky action bar on the single-media page on mobile - Like, Share, Edit, and Delete stay pinned to the bottom with a blurred backdrop
* New: Skeleton loaders while content is loading (smoother than spinners)
* New: Instant visual feedback when you tap Like, Favorite, or Follow - the button rolls back automatically if the action fails
* New: Tab strips on mobile now scroll horizontally with an edge fade and snap to the active tab
* New: Compact icon-with-tooltip buttons on dense action rows on mobile
* New: Lucide icons now ship with the plugin - no longer dependent on the active theme to load them
* New: Filters to let extensions register custom notification types (`mvs_notification_types`, `mvs_notification_message`)
* Fix: Bulk-deleting tags no longer produces an error
* Fix: Tag admin pagination count now matches the actual number of tags
* Fix: Sort order is preserved when using bulk actions on tags
* Fix: Deleting a tag now redirects back to a valid page instead of an error page
* Fix: Lightbox opens instantly from media grids - no extra loading delay
* Fix: Moderation queue's AI Flagged tab now correctly lists flagged media (was showing empty)
* Fix: Duplicate-upload "Warn" mode now actually shows a warning when a matching file already exists
* Fix: Fresh installs now have the default Allowed File Types ticked on first visit
* Fix: Album categories are now fully wired - create, update, filter by category, and see category links on single-album pages
* Fix: Demo data cleanup now also removes the tags created by the demo seeder
* Fix: "Allow per-upload privacy" admin setting is now honoured on every upload surface - block editor, BuddyPress activity form, and the backend upload handler
* Fix: BuddyPress activity upload now shows a privacy selector once a file is selected, when per-upload privacy is enabled
* Fix: User deletion and GDPR erasure now clean up all related data - access rules, access grants, view history, direct messages, and conversation participants - so no orphan records are left behind
* Security: Tag management screens now verify user capability and nonce on every action
* Enhancement: Updated translation template (POT) with all new strings

= 1.1.1 =
* Fix: Single media page - comments, reactions, favorites, follow, and report now work (Interactivity API store loading)
* Fix: Signed URL serving for all media files - images and videos load correctly with .htaccess protection
* Fix: Anonymous users can now view public media in lightbox without 401/403 errors
* Fix: Notification titles show correct media name from mvs_media_index (not WordPress post title)
* Fix: Notification owner lookup uses MediaRepository instead of get_post_field()
* Fix: DM notifications now fire when messages are sent via REST API
* Fix: Favorite notifications now fire on toggle
* Fix: Reaction counts properly sync to mvs_media_index on add/remove
* Fix: Delete cascade cleans up reactions, favorites, comments, mentions, album items, notifications, and activity
* Fix: Privacy enforcement on REST API - anonymous users blocked from members/private media
* Fix: Block bypass prevented - cannot follow a blocked user
* Fix: Profile Message button respects recipient-level DM privacy setting
* Fix: Messaging page dark mode uses theme data-theme attribute instead of OS prefers-color-scheme
* Fix: Messages page auto-loads conversations on /messages/ (was blank)
* Fix: Chat header avatar hidden when no conversation selected (no broken image)
* Fix: Report modal spacing between dropdown and buttons
* Fix: Allowed file types admin setting wired to frontend upload UIs
* Fix: Album upload links files to album after creation
* Fix: Album mode allows multiple file selection
* Fix: Admin grid columns setting is now the source of truth for all media-grid blocks
* Fix: Thumbnail style setting applied to explore and dashboard grids
* Fix: ID column added to admin All Media table
* Fix: Video thumbnail preview in upload modal (canvas frame capture)
* New: CLI command `wp mvs generate-video-thumbnails` - batch generates video thumbnails via ffmpeg
* New: Auto-generate video thumbnails from browser during upload
* New: Improved audio placeholder in media grid (gradient background, larger icon)
* Enhancement: Social settings docs updated to match actual implementation
* Enhancement: 609 CLI test assertions across 30 suites (was 271 across 14)

= 1.1.0 =
* New: Unified Load More across all layouts (event delegation, no page reloads)
* New: Full-grid lightbox navigation (prev/next browses all loaded items)
* New: Unified Moderation page - AI Flagged, Pending, User Reports (Pro), Resolved tabs
* New: Unified Stats page - Overview + Video Analytics (Pro) tab
* New: Activity logging for uploads, moderation, reports, and user actions
* New: Settings page header bar with version badge and Setup Wizard link
* New: Lightbox video and audio playback - native player controls for all media types
* New: Upload capabilities granted to all roles on activation (including custom and BuddyPress roles)
* Enhancement: Complete admin UX overhaul following wbcom-modern-admin rulebook
* Enhancement: CSS design token system - 20 semantic tokens replace 90+ hardcoded hex values
* Enhancement: Lightbox works for logged-out users (read-only reactions, comments visible)
* Enhancement: REST API tag, category, search, scope, group_covers filters + stats in response
* Enhancement: Cleaner admin menu - Migration, Reports, Analytics hidden from sidebar
* Enhancement: FAB upload button only shows on MVS pages for focused UX
* Enhancement: BuddyPress activity lightbox supports video and audio inline playback
* Fix: Delete button not working (state binding mismatch in confirm dialog)
* Fix: Media single URLs with underscores redirecting to wrong page
* Fix: Setup wizard page mapping using wrong page IDs after site reset
* Fix: Grid columns setting ignored due to block.json default override
* Fix: Toast notification bindings across all templates
* Fix: Notification items missing clickable links
* Fix: Album cover image quality upgraded from medium to large
* Fix: Share button link generation with proper error handling
* Fix: Default privacy not applied to new uploads
* Fix: BP Activity form script loading from wrong path
* Fix: Stats REST endpoint returns zeros for new media (was 404)
* Fix: Confirm dialog dynamic button labels (Report/Delete)
* Fix: Report dialog with reason dropdown selector
* Fix: Third-party notice suppression on all admin pages including CPTs
* Fix: Interactivity API shared-ui loading from build path
* Fix: moderation_status filter on explore page
* Fix: Unified per_page to use mvs_items_per_page setting everywhere
* Fix: Accessibility - visible focus rings, aria-current, aria-label, reduced-motion
* Fix: Removed all inline styles from admin PHP templates (14 instances)
* Security: Sanitized $_SERVER['REQUEST_URI'] in login redirect
* Security: Webhook SSL verify uses wp_is_local_environment for local dev
* Cleanup: Removed dead infinite scroll code
* Cleanup: Removed unused setup wizard permissions step

= 1.0.0 =
* Initial release - complete media platform for WordPress
* Custom database tables (mvs_media_index, mvs_media_meta, mvs_media_stats) - zero wp_posts pollution
* 38 features across core platform, social layer, BuddyPress integration, and developer tools
* 6-level privacy system with BuddyPress-aware fallback
* Full social layer: reactions (6 types), threaded comments, favorites, follows, DMs, @mentions, sharing
* AI moderation with OpenAI Vision - flag, quarantine, or reject uploads automatically
* 9 Gutenberg blocks powered by WordPress Interactivity API
* 8 shortcodes for embedding media features anywhere
* BuddyPress integration: activity uploads (1-6 per post), profile/group media tabs, lightbox in activity feed
* 80+ REST API endpoints across 23 controllers
* 18 WP-CLI commands for bulk operations and maintenance
* Outbound webhooks with HMAC-SHA256 signing via Action Scheduler
* Template override system
* GDPR data export and erasure

== Upgrade Notice ==

= 2.8.2 =
Comment counts are repaired in the background after the update; if a count still looks wrong, run `wp mvs recount-comments`. Update together with WPMediaVerse Pro 2.8.2.

= 2.8.1 =
All ten languages translated, comments can be turned off per item, and private photos stay out of shared feeds. Update together with WPMediaVerse Pro 2.8.1.

= 2.8.0 =
iPhone photos and voice memos upload, uploads follow the owner's file settings everywhere, and Replace no longer waits on cloud storage. Update together with WPMediaVerse Pro 2.8.0.

= 2.7.1 =
Phone-recorded videos (.mov and QuickTime .mp4) upload, and rejecting or trashing a public photo on cloud storage removes its CDN copy. Update together with WPMediaVerse Pro 2.7.1.

= 2.7.0 =
Contains a security fix: a plain WordPress Editor is no longer a media moderator. Sites on 2.6.1 to 2.6.4: update to 2.7.0 before you delete the plugin, because deleting those versions can fail. Update together with WPMediaVerse Pro 2.7.0.

= 2.6.1 =
Contains security fixes. Private albums and collections were listed to visitors, the tag cloud named tags used only on private media, and the Media Grid block could list an item a moderator had removed. This release also stops the plugin contacting the licence server on every admin request. Update together with WPMediaVerse Pro 2.6.1.

= 2.6.0 =
Contains security fixes. Block style fields accepted CSS that could inject into the page, and draft media could be read through the API by signed-out visitors. Update together with WPMediaVerse Pro 2.6.0.

= 2.5.1 =
Contains security fixes. A public album or collection listed the private items inside it to people who cannot open them, gallery data for a private item was returned to anyone who asked, and a private community could be read by typing its address with different capitalisation. Update as soon as you can, together with WPMediaVerse Pro 2.5.1.

= 2.4.1 =
Contains a security fix. If your site runs nginx, stored media may be downloadable by anyone with the address; after updating, open Tools > Site Health and follow the Media privacy item.

= 1.3.0 =
Major release. Automatic image optimization, WebP and AVIF support, cloud storage migration tools, FULLTEXT search at scale, and a security fix for BuddyPress activity privacy. Strongly recommended for all sites.

= 1.2.0 =
Restores DM-access and online-status privacy preferences - they previously silently reverted to "Everyone" on save. Reopen Settings → Social after upgrading to confirm your saved values.

= 1.1.3 =
Fixes lightbox full-resolution images and full-viewport layout. Upgrade recommended for all users.

= 1.0.0 =
Initial release.
