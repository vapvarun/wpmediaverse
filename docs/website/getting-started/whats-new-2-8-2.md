# What's New in 2.8.2

MediaVerse 2.8.2 makes Specific People privacy work, shows what members type exactly as they typed it, keeps comment counts right, tightens group chats and messages, and completes the app connection for sign-in, push and offline sync.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.2 - install and test both together. Pro 2.8.2 requires Free 2.8.2.

## Members

- **Specific People** privacy now opens an item to the people you list. Before, nobody on the list could see it. See [Privacy and access control](../features/privacy-access-control.md).
- Text shows as you typed it. An "&" or a "<" in a title, description, album name, comment or notification no longer shows as `&amp;` or `&lt;`, and saving it again unchanged keeps it as it was.
- A caption or message typed on several lines keeps its lines, in the lightbox as on the media page.
- A two-word tag in the lightbox, such as "lake district", opens its Explore page.
- Every empty Explore feed says why it is empty: an unknown tag or category, no search results, nothing of that type, or no media yet.
- Member search leaves out people you blocked or who blocked you, suspended members and spam accounts.
- An expired link to members-only, followers or private media still opens for a signed-in member who may see it.
- Editing a **Followers** album shows its real privacy and offers every level the site allows.
- Picking your own message reaction again takes it off. A deleted message leaves no words in a reply that quoted it. See [Direct messages](../features/direct-messages.md).
- A member who left or was removed from a group chat can no longer read it or get its notifications, and a group chat always keeps an admin.
- Pinning more conversations than allowed says so instead of failing.
- On a phone, the chat list scrolls inside the panel, and My Media no longer scrolls sideways when the bell shows an unread count.
- A "<" typed in the title or description of a photo, album, collection or document is kept, and comments and the details of a report keep everything you type.
- The number of unread messages is correct after every message, and the small texts in a chat message are easier to read.
- **Load More** on Explore works while the member suggestion box is shown. In the upload block on a phone, the privacy list stays inside its box.
- **Save** is the one word for keeping an item. My Media, collections and notifications say Saved instead of Favorites.
- The photo viewer shows the date, and a file that is too large is refused with the real limit.
- A member whose account is waiting to be deleted can sign in to the app again to cancel it.

## Site owners

- Every block has a **Typography** panel, and **Hide on Desktop, Tablet and Mobile** now works on every block. A block that was already set to hide starts hiding after the update. See [Blocks](../features/blocks.md).
- The BuddyPress composer's **Who can see this post** shows from the start and also applies to a text-only update.
- Comment counts stay right on every delete, unapprove, spam and trash. After the update a background job repairs counts that older versions left wrong; if one still looks wrong, run `wp mvs recount-comments`.
- A camera file named only with digits, such as `1000136963.jpg`, opens the right item. New uploads like it get a name such as `media-1000136963`.
- Edit, tags, replace, share, report and download work on a site installed in a subfolder.
- Push and notification text arrive in each member's own language.
- A suspended member may delete their own comment but not edit it.
- A renamed or deleted category or tag shows correctly on its media at once. After the update, a background job corrects category names that were stored before.
- Deleting media also deletes its statistics. The update removes statistics whose media is already gone.
- With **Members Only** or a private community on, album and collection lists, tag and category pages and their feeds ask visitors to sign in, and WordPress's own media list leaves out members' profile pictures.
- The page links under a **Media Grid** block open the next items, and two grids on one page turn separately.
- The **Documents** screen lists live documents, with Trash as its own view. Overview totals update as soon as an item is trashed, restored or approved.
- Buttons in dark mode have white text on a deeper colour.
- Security: a private or members-only album or collection has no embed card, and its short address no longer shows its name to a visitor who may not open it. Message moderation reads link addresses and titles too, so a hidden link or a coded word cannot pass the word filter. The app sign-in field accepts the account password only.

## Developers

- `GET /mvs/v1/me/counts` returns every badge in one call: `notifications`, `messages` and `requests`. See the [REST API](../developer-guide/rest-api.md).
- `GET /mvs/v1/app/config` carries the app contract: `app`, `contract_version`, `app_enabled`, `links`, `messaging.max_pinned`, `report_reasons` and the shared branding block. The app connects only when a plugin answers `mvs_app_enabled` with true; Pro does while its licence is active.
- List routes take `since` and `after` cursors, send the next page in `X-MVS-Next-Cursor`, and answer the app's reads with ETag and `304 Not Modified`. Messages page by message id.
- An `Idempotency-Key` header makes a retried upload, comment or message return the first result.
- `POST /mvs/v1/media` takes `allow_comments` and `allow_download`, so an app sets both at upload. On the site they stay in the Edit media window.
- Push keeps one device row per app install, names the app with `app_id`, and answers the host's `mediaverse_app_reaches_user` filter.
- New `wp mvs recount-comments`, `TemplateHelpers::render_explore_empty_state()` and `TemplateHelpers::as_typed()`.
- REST output is unchanged for saved text: it still arrives as stored (`&amp;`, `&lt;`), so a client that inserts it as HTML stays safe. Show it as text after decoding.
- Apps set Specific People privacy with `custom_users` on upload, edit and bulk privacy. A change without anyone named is refused. See the [REST API](../developer-guide/rest-api.md).
- Templates updated (2.8.2): `album.php`, `explore.php`, `media-single.php`, `partials/chat-media-card.php`, `partials/chat-message.php`, `partials/chat-panel.php`, `partials/dashboard-content.php`. A theme copy of one of these is flagged in Site Health.

## Pro

- Compete blocks have a **Display** panel: show or hide the heading, pick its level, set the number of items, and show one status without tabs. The **Compete Hub** can turn off any of its five sections.
- Pinterest, Dribbble, Flickr and Instagram feed blocks can hide the heading, search, tags, sort and Dribbble's join banner; Pinterest and Dribbble take a desktop column count. They no longer add spacing nobody set. See [Layout modes](../pro-features/layout-modes.md).
- Every Pro block has a **Typography** panel, and Stories, Document List and Document Embed get the full style panel.
- The Stories block's **Your story** tile posts a story in one upload, so it is never briefly a public post, and stories are sharp in the apps.
- A finished or cancelled challenge card shows no countdown, a card with one entry says "1 entry", and the Compete Hub counts an active challenge down to its entry deadline.
- Instagram feed cards show titles and captions with "&" or "<" as typed.
- Document shares: only someone who can open a document, or manages its drive, sees or removes its shares. Sharing again at a lower level lowers the share, and sharing with yourself is refused. See [Documents](../pro-features/documents.md).
- Group chats: a suspended member cannot be added, and demoting the only admin is refused.
- App push: a direct message push opens that conversation, and signing out of the app stops that phone's pushes.
- A player whose photo is deleted stays in the tournament, and a tournament that started without matches is cancelled instead of closing without a champion. A match shows both photos during and after the vote, and whom you voted for.
- A photo battle ends when one of its photos is deleted, and shows who won. A battle opened by its link lists your photos.
- A story upload that was cut off before the story started is deleted after a day. See [Stories](../pro-features/stories.md).
- The page links of a document work on sites with plain permalinks, and a "<" typed in a folder name or document title is kept.
- Challenges made by the autopilot show their theme's name.
- The Instagram layout follows your theme's colours in dark mode, and its bookmark button is named **Save**.
- Developers: stories carry the viewer's reaction and `can_reply`; `POST /mvs-pro/v1/media/{id}/collections` takes `collection_ids`; push register returns the device id and takes `app_id`.
