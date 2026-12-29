# REST API Reference

> **Included in Free** - Everything documented below ships in the free plugin. Pro adds routes under its own namespace, see the Pro REST API reference.

**Base URL:** `/wp-json/mvs/v1/`

All routes below use the `mvs/v1` namespace (the messaging routes share the same namespace). The messaging routes exist only while **Settings > Messages > Messages** is on; with it off they are not registered and answer WordPress's standard `404 rest_no_route`, so check `features.messaging` in `GET /app/config` first.

**Authentication.** Reads of public data are open. Every write - and every `/me/*` route - requires an authenticated user. Pass the `X-WP-Nonce` header with a nonce generated via `wp_create_nonce( 'wp_rest' )` and send cookies with `credentials: 'same-origin'`, or use a WordPress Application Password for non-browser clients.

**Private-community gate (2.2.0).** When the host community is private, the *entire* `mvs/v1` surface - including public reads - requires authentication, and with Pro active the `mvs-pro/v1` namespace is covered by the same gate. Unauthenticated requests get `401` with code `mvs_community_private`. The gate is off by default and controlled by three filters: `mvs_rest_require_auth` (return `true` to arm the gate; BuddyNext arms it automatically when its private-community mode is on), `mvs_rest_can_access` (defaults to `is_user_logged_in()`; override to allow specific unauthenticated callers, e.g. a trusted server-to-server integration), and `mvs_rest_gated_route_prefixes` (the covered route prefixes; Pro appends its own namespace here, and sites can add more).

**Authorization model.** Three levels are used throughout:

- **Public** - no auth; privacy is enforced inside the query so private rows never leak.
- **Authenticated** - any logged-in user (`is_user_logged_in()`).
- **Capability** - a specific capability such as `upload_mvs_media`, `moderate_mvs_media`, or `manage_mvs_access`.

**Update methods.** Every route documented below with `PUT` also accepts `PATCH` and `POST`. WordPress registers these three together as its "editable" method group, so all three reach the same handler with the same arguments and the same response. `PUT` is used throughout this page as the canonical form; pick whichever your HTTP client handles most comfortably.

**Timestamps.** Datetime fields such as `created_at`, `updated_at` and `last_read_at` are stored in UTC and sent as `YYYY-MM-DD HH:MM:SS` with no timezone marker, the shape the mobile app and older clients parse. Every one of them also has an ISO-8601 sibling ending in `_gmt` (`created_at_gmt: "2026-09-24T17:56:07Z"`), in every `mvs/v1` response including messaging and the poll endpoint. Read the `_gmt` field: passing the bare value to JavaScript's `new Date()` reads it as the browser's local time and shifts the clock by the viewer's UTC offset. Add your own UTC keys to the list with the `mvs_rest_timestamp_keys` filter.

**Titles, names and comments.** Titles, member and tag names, and comment text are sent as WordPress stores them: a member who types `5 < 6` or `Tom & Jerry` may come back as `5 &lt; 6` or `Tom &amp; Jerry`. Decode the HTML entities once, then show the value as plain text. Never print the decoded value as HTML. Media and album descriptions are filtered HTML.

**Rate limiting.** Many routes are throttled per user/IP (the limit is noted where it is unusually tight). Exceeding a limit returns `429 Too Many Requests` with the code `mvs_rate_limited`, a `retry_after` field (seconds) in `data`, and the standard headers `Retry-After` (seconds), `X-RateLimit-Limit` (requests allowed per window) and `X-RateLimit-Remaining` (`0`). Wait `Retry-After` seconds before trying again.

**Retries (2.8.2).** `POST /media`, `POST /media/{id}/comments` and `POST /conversations/{id}/messages` take an optional idempotency key: send `client_request_id` (8 to 64 letters, digits, `-` or `_`; a UUID works) or the same value in an `Idempotency-Key` header. The first success answers `201`. A repeat with the same key from the same member within 24 hours answers `200` with the same item instead of creating a second one. A repeat that arrives while the first is still saving answers `409` with code `mvs_request_in_progress`; retry after a moment. A header in the wrong shape answers `400`. If the first item was deleted in the meantime, the repeat creates it again. No key: nothing changes.

---

## Media

### GET /media

**Auth:** Public (privacy enforced in query). Rate-limited to 120/min.

List media items. Returns only rows the caller is allowed to see.

**Parameters:**

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `page` | int | `1` | Page number |
| `per_page` | int | `20` | Items per page (max: 100, filterable via `mvs_rest_pagination_max`) |
| `media_type` | string | (all) | Filter by type: `image`, `video` or `audio`, or a comma list such as `video,audio`. `document` answers `400 mvs_document_route` (documents have their own routes) |
| `author` | int | (all) | Filter by user ID |
| `slug` | string | (none) | Fetch a single item by post slug |
| `tag` | string | (all) | Filter by `mvs_tag` slug |
| `category` | string | (all) | Filter by `mvs_category` slug |
| `orderby` | string | `date` | Sort: `date`, `trending`, `popular`, `created_at`, `title`, `views` (filterable via `mvs_feed_sort_options`) |
| `order` | string | `desc` | `asc` or `desc` |
| `include` | int[] | `[]` | Return only these media IDs |
| `scope` | string | `all` | `all` returns everything the caller may see; `public` limits the list to public items; `self` returns the caller's own uploads; `followers` returns media from members the caller follows. `self` and `followers` need a logged-in caller |
| `s` | string | (none) | Full-text search term |
| `group_covers` | bool | `false` | Collapse gallery groups to a single cover item |
| `group` | int | (none) | Only one BuddyPress group's media (2.6.2). Members of that group also get items shared with the group. In a private or hidden group, everyone else gets an empty list. In a public group they get what they may see anyway |

An unknown `media_type`, `orderby` or `order` value (values are lower case) answers `400 rest_invalid_param`, the same as core routes.

**Paging headers.** With `author` set (one member's listing, and `GET /me/media`), `X-WP-Total` is the exact count. Without it the site-wide feed does not count the whole library: it reads one item past the page, so `X-WP-TotalPages` is the current page + 1 while more items follow and the current page on the last one, and `X-WP-Total` is not sent (since 2.8.3; before, it was an estimate that grew with every page). Page on with `page < X-WP-TotalPages`, or until a page comes back short.

Listings show a gallery (items uploaded together) as one tile. The first item the viewer may see carries the gallery count, and the `media_type`, `tag`, `category`, `s` and `group` filters apply to it. See `GET /media/{id}/group` to open the same set.

**Response:**

```json
{
  "items": [
    {
      "id": 123,
      "title": "Sunset Photo",
      "description": "",
      "media_type": "image",
      "file_url": "https://example.com/wp-content/uploads/wpmediaverse/2025/03/photo.jpg",
      "privacy": "public",
      "author_id": 1,
      "album_id": null,
      "views": 42,
      "reactions_count": 5,
      "comments_count": 2,
      "created_at": "2025-03-27T12:00:00Z",
      "can_edit": false,
      "is_favorited": false,
      "viewer_reaction": null
    }
  ],
  "total": 50,
  "pages": 5
}
```

**Alt text (2.6.1).** Every media object includes `alt` (string): the AI description when there is one, otherwise the title. Change it with the `mvs_media_alt_text` filter.

**Viewer-aware fields.** Every media item carries three fields resolved against the requesting user, not cached statically: `can_edit` (bool - `true` when the viewer is the author or has `manage_options`), `is_favorited` (bool), and `viewer_reaction` (string reaction slug, or `null` if the viewer hasn't reacted). All three are `false`/`null` for anonymous requests. List endpoints batch-load this state per page (`MediaController::prime_viewer_state()`) rather than querying per row.

### POST /media

**Auth:** Capability - `upload_mvs_media` (or `manage_options`).

Upload a new media file.

**Body (multipart/form-data):**

| Field | Required | Description |
|-------|----------|-------------|
| `file` | Yes | The file to upload |
| `title` | No | Media title, up to 255 characters (defaults to filename). A longer one returns 400 `mvs_title_too_long` |
| `description` | No | Text description |
| `privacy` | No | Privacy level (default: site setting) |
| `custom_users` | When `privacy=custom` | User IDs who may see the item (Specific People) |
| `group_id` | No | BuddyPress group ID (required when `privacy=group`) |
| `album_id` | No | Add to this album after upload |
| `is_story` | No | `true` to mark as a story |

**Response:** `201 Created` with the new media object.

### GET /media/{id}

**Auth:** Public (privacy check in permission callback). Returns `403` if the caller cannot view it, `404` if it does not exist.

Get a single media item.

### PUT /media/{id}

**Auth:** Capability - owner with `edit_mvs_medias`, or `edit_others_mvs_medias`.

Update a media item. Also accepts `slug`, `allow_download` (bool), `tags` (array) and `categories` (array). Changing `privacy` also updates the item's BuddyPress activity post (fixed in 2.6.2). `custom_users` (user IDs) is required when `privacy` changes to `custom` (Specific People); without a member who exists the answer is `400 mvs_privacy_people_required` and nothing is saved. On an item that is already `custom`, send it again only to change the list. Any other level clears the list (2.8.2).

**Body (JSON):**

```json
{
  "title": "Updated Title",
  "description": "Updated description",
  "privacy": "private"
}
```

### DELETE /media/{id}

**Auth:** Capability - owner with `delete_mvs_medias`, or `delete_others_mvs_medias`.

Delete a media item and its stored file.

### POST /media/{id}/replace

**Auth:** Capability - same as `PUT /media/{id}` (edit permission).

Replace the underlying file of an existing media item while keeping its ID, comments, reactions, and stats. Send the new file as `multipart/form-data` with a `file` field.

### POST /media/{id}/view

**Auth:** Public.

Record a view for the item. Increments the view counter and writes a row to `mvs_media_views`.

### POST /media/{id}/download

**Auth:** Public. Rate-limited to 30/min.

Record a download event and increment `mvs_media_stats.downloads`. Refused with `403` when the global **Allow Downloads** toggle is off OR the per-media `allow_download` meta is `'0'`.

### POST /media/{id}/share

**Auth:** Public. Rate-limited to 60/min.

Record a share event and increment `mvs_media_stats.shares`. Called by the lightbox Share button after a successful `navigator.share` / clipboard copy.

### GET /media/{id}/access

**Auth:** Public.

Report whether the current user can view the item (resolves privacy rules and any access grants). Returns an access decision, not the file.

**Response:**

```json
{
  "media_id": 123,
  "can_view": true,
  "privacy": "members",
  "is_owner": false
}
```

`privacy` and `is_owner` are only populated when the caller can view the item or owns it; a caller with neither returns `403` before these fields are built.

### GET /media/{id}/group

**Auth:** Public (privacy enforced per item).

Return the items of the same gallery/upload group as `{id}` that the caller may see, in position order. It builds multi-item lightboxes. A caller who may not view `{id}` gets `404 mvs_not_found`. When the gallery has fewer than two visible members, the response is just `{id}`.

Pass the same filter as the listing so the lightbox opens the set its badge counted (2.6.2):

| Parameter | Type | Description |
|-----------|------|-------------|
| `media_type` | string | Only members of this type |
| `tag` | string | Only members with this `mvs_tag` slug |
| `category` | string | Only members in this `mvs_category` slug |
| `s` | string | Only members matching this search term |
| `group` | int | Only members shared with this BuddyPress group |

### GET /media/{id}/spaces

**Auth:** Public (privacy enforced per item). A caller who may not view `{id}`, or an `{id}` that does not exist, gets `404 mvs_not_found`.

Return the spaces a document or media item is linked into, so a host plugin such as BuddyNext can show where it lives. Only spaces the caller may open are listed. A link into a private space is left out, so an outsider cannot learn that the space exists.

| Parameter | Type | Description |
|-----------|------|-------------|
| `id` | int | Media ID (in the URL, required) |

**Response:**

```json
{
  "media_id": 123,
  "space_ids": [4, 9]
}
```

`space_ids` is an empty array when the item is in no space, or in none the caller may open.

### GET /media/{id}/signed-url

**Auth:** Authenticated with view access to the media.

Generate a time-limited signed URL for a private file. The signed URL points at `/serve` and carries an HMAC-SHA256 signature binding the request to a user, media ID, and expiry.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `download` | bool | `false` | Issue a download (attachment) URL |
| `ttl` | int | (setting) | Override the signed-URL lifetime, in seconds |

### GET /serve

**Auth:** Public - the HMAC signature on the URL is the credential (analogue of an S3 pre-signed URL). For non-public media the handler also re-checks `can_view` per request.

Stream the underlying file (full file or a thumbnail variant) for a validated signed URL. Drains output buffers and disables `zlib.output_compression` before streaming so byte counts match `Content-Length`. Honours `Range:` headers for video/audio.

| Param | Required | Description |
|-------|:--------:|-------------|
| `mvs_id` | yes | Media ID |
| `mvs_uid` | yes | User ID the URL was signed for (`0` for anonymous public media) |
| `mvs_exp` | yes | Unix expiration timestamp |
| `mvs_sig` | yes | HMAC-SHA256 signature |
| `mvs_size` | no | `large` / `medium` / `thumbnail` / `watermark` to serve a variant |
| `mvs_dl` | no | When `1`, sets `Content-Disposition: attachment` and increments the download counter |

### GET /offload-probe/{token}

**Internal - do not use.** MediaVerse calls this route on its own site to test whether your web server can serve files directly (the "server file offload" self-test). The `{token}` is a 32-character single-use value that lives for one minute and maps to a temporary probe file. It answers with headers and no useful body, and any other token returns `404 mvs_offload_probe`. The route has no login check by design, because the plugin's own request carries no session. Clients and apps must not call it, and its behavior can change without notice.

### GET /me/media

**Auth:** Authenticated.

List the current user's own media, including private and pending items. Accepts the same parameters as `GET /media`.

---

## Albums

### GET /albums

**Auth:** Public (privacy enforced in query).

List albums. Supports `page`, `per_page`, `author`, `album_type` (`default` or `playlist`), `s` (search), `orderby` (`date` or `title`) and `order` (`asc` or `desc`).

Since 2.6.2 the list carries a count for each album but omits its item ids. Pass `with_items=1` to include them. To restore the old shape for every request, return `true` from the `mvs_album_list_include_items` filter.

### POST /albums

**Auth:** Authenticated with album-create permission.

Create an album.

```json
{
  "title": "My Album",
  "description": "Optional",
  "privacy": "public"
}
```

### GET /albums/{id}

**Auth:** Public (private albums 404 for non-owners).

Get an album with its media list.

### PUT /albums/{id}

**Auth:** Authenticated - owner / edit permission.

Update an album. Besides the album fields, `cover_media_id` (int, `0` clears it) sets the cover.

### GET /albums/{id}/items

**Auth:** Public (privacy enforced in query).

List the media in an album, paged: `page` (default `1`) and `per_page` (default `20`, max 100).

### DELETE /albums/{id}

**Auth:** Authenticated - owner / delete permission.

Delete an album (does not delete the media items it contains).

### PUT /albums/{id}/reorder

**Auth:** Authenticated - owner / edit permission.

Reorder the items inside an album.

```json
{ "order": [103, 101, 102] }
```

### POST /albums/{id}/items

**Auth:** Authenticated - owner / edit permission.

Add media to an album.

```json
{ "media_ids": [101, 102, 103] }
```

### DELETE /albums/{id}/items/{media_id}

**Auth:** Authenticated - owner / edit permission.

Remove a single media item from an album.

### PUT /albums/{id}/cover

**Auth:** Authenticated - owner / edit permission.

Set the album cover.

```json
{ "media_id": 101 }
```

---

## Collections

### GET /collections

**Auth:** Authenticated. Returns the current user's collections.

Supports `page`, `per_page` (max 100), `s` (search), `orderby` (`date` or `title`) and `order` (`asc` or `desc`).

### POST /collections

**Auth:** Authenticated.

Create a collection (manual or smart).

```json
{
  "title": "Nature",
  "type": "smart",
  "rules": { "tags": ["nature"], "media_type": "image" },
  "privacy": "public"
}
```

### GET /collections/{id}

**Auth:** Public (privacy check in permission callback).

Get a collection with its resolved item list.

### PUT /collections/{id}

**Auth:** Authenticated - owner only.

Update a collection. `privacy` is `public` or `members`.

### GET /collections/{id}/items

**Auth:** Public (privacy check in permission callback).

List the items of a collection, paged: `page` (default `1`) and `per_page` (default `20`, max 100).

### DELETE /collections/{id}

**Auth:** Authenticated - owner only.

Delete a collection.

### PUT /collections/{id}/rules

**Auth:** Authenticated - owner only.

Set the smart-collection rules used to resolve its items.

```json
{ "rules": [ { "field": "tag", "value": "nature" } ] }
```

---

## Reactions

All reaction operations live on a single route that varies by HTTP method.

### GET /media/{id}/reactions

**Auth:** Public.

Get reaction counts grouped by type. When a logged-in user calls it, the response also indicates that user's own reaction.

### POST /media/{id}/reactions

**Auth:** Authenticated.

Add or change your reaction. Note the field name is `reaction_type`.

```json
{ "reaction_type": "love" }
```

### DELETE /media/{id}/reactions

**Auth:** Authenticated.

Remove your reaction.

---

## Comments

### GET /media/{id}/comments

**Auth:** Public (visibility follows the parent media's privacy).

List comments. Supports `page`, `per_page` (max 100).

### POST /media/{id}/comments

**Auth:** Authenticated. Use `@username` syntax for mentions.

```json
{
  "content": "Great photo @jane!",
  "parent": 0,
  "from_activity": 0
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `content` | Yes | Comment text |
| `parent` | No | Parent comment ID for threaded replies (default `0`) |
| `from_activity` | No | Source BuddyPress activity ID, when posted from the activity stream |

### PUT /media/{id}/comments/{comment_id}

**Auth:** Authenticated - owner (within the edit window) or `moderate_mvs_media`.

Edit a comment. Body: `content` (string, required).

### DELETE /media/{id}/comments/{comment_id}

**Auth:** Authenticated - owner or `moderate_mvs_media`.

Delete a comment. Since 2.6.2 its replies are deleted with it, however the comment is deleted (this route, moderation or the wp-admin comments screen). Return `false` from `mvs_comment_delete_replies` to keep the replies. On a BuddyPress site the activity copy of the comment and its notifications are removed too.

---

## Favorites

### GET /media/{id}/favorite

**Auth:** Authenticated.

Return whether the current user has favorited the item.

### POST /media/{id}/favorite

**Auth:** Authenticated.

Add the item to favorites (toggles on). Optional `collection_id` saves it into a specific collection.

### DELETE /media/{id}/favorite

**Auth:** Authenticated.

Remove the item from favorites.

### GET /me/favorites

**Auth:** Authenticated.

List the current user's favorites. Supports `collection_id`, `s` (search), `page`, `per_page`, `orderby` (`favorited` default, `title`, `date`) and `order` (`asc` or `desc`, default `desc`).

---

Access rules and grants (`/media/{id}/rules`, `/media/{id}/grant`, `/me/grants`, `/access/options`) were removed in 2.6.0. Access is decided by the item's privacy; documents are shared through Pro's document sharing.

---

## Follows

### POST /users/{id}/follow

**Auth:** Authenticated. Rate-limited to 30/min.

Follow a user. Answers `{ "following": true, "counts": {...} }`. When a community plugin turns the follow into a request (a private account), it answers `202` with `{ "following": false, "requested": true, "counts": {...} }`; `DELETE` withdraws the request.

### DELETE /users/{id}/follow

**Auth:** Authenticated.

Unfollow a user.

### GET /users/{id}/followers

**Auth:** Public.

List a user's followers (display name + avatar). Supports `page` and `per_page` (default `20`, max 100).

### GET /users/{id}/following

**Auth:** Public.

List who a user follows. Supports `page` and `per_page` (default `20`, max 100).

### GET /me/following

**Auth:** Authenticated.

List who the current user follows. Supports `page` and `per_page` (default `20`, max 100).

### GET /me/followers

**Auth:** Authenticated.

List the current user's followers. Supports `page` and `per_page` (default `20`, max 100).

---

## User Profile

### GET /me/profile

**Auth:** Authenticated.

Get the current user's profile.

Besides the profile fields, the response carries what a client needs to render the member's settings honestly:

| Field | Meaning |
|---|---|
| `dm_access` | "Who can message you" as the site enforces it: the member's choice, or the site setting when that is stricter |
| `dm_access_choices` | The values the member may pick: the site setting and everything stricter, least to most restrictive |
| `email_activity_available` | `false` when the owner has no member email type switched on; hide the activity-email switch then |
| `can_create_group` | Whether this member may start a group conversation (Pro; the `mvs_can_create_group` filter, which a membership plan can use). Show New group only when this and `features.groups` are both `true` (2.8.2) |

Show the messaging and online-status controls only when `features.messaging` in `GET /app/config` is `true`.

### PUT /me/profile

**Auth:** Authenticated.

Update profile fields. A `dm_access` looser than the site setting is saved as the site setting, so the stored value is always one the site honours.

```json
{
  "first_name": "Jane",
  "last_name": "Smith",
  "display_name": "jsmith",
  "description": "Photographer"
}
```

Also accepted: `dm_access` (`everyone`, `followers`, `mutual` or `nobody`), `online_status` (`everyone` or `nobody`, who can see when you are online) and `email_activity` (`on` or `off`).

### POST /me/avatar

**Auth:** Authenticated.

Upload a new profile avatar (multipart/form-data, `file` field).

### DELETE /me/avatar

**Auth:** Authenticated.

Remove the custom avatar and revert to Gravatar.

---

## Users

### GET /users/{id}

**Auth:** Public. Rate-limited to 60/min.

Get a user's public profile: bio, avatar URL, follower/following counts, and public media count, plus `is_following` and `follow_requested` for the signed-in viewer. `follow_requested` is true while the viewer's follow waits as a request; a community plugin answers it through the `mvs_follow_is_requested` filter, and without one it is always false. `/users/search`, `/users/suggested` and the followers and following lists carry the same two fields on each row. `user_login` / `user_registered` are returned only to the user themselves or to admins (enumeration hardening).

### GET /users/{id}/media

**Auth:** Public (privacy enforced in query).

List a user's visible media. Supports `page`, `per_page`.

### GET /users/search

**Auth:** Public.

Search for users by display name or username.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `q` | string | (required) | Search term |
| `per_page` | int | `10` | Results per page (max: 50) |

### GET /me/storage

**Auth:** Authenticated.

The member's storage use and limit, in bytes: `{ "used": 52428800, "limit": 524288000 }`. `limit` is `0` when no limit applies (the default). Usage counts every item the member owns that is not in the trash, plus chat attachments sent from 2.6.0 on.

### GET /users/{id}/storage and PUT /users/{id}/storage

**Auth:** `edit_users`.

Read or set one member's own limit. The response adds `limit_mb`: the member's own limit in MB, or `null` when they follow the site limit. Send `limit_mb` as a number (`0` = no limit for this member) or `null` to go back to the site limit.

---

## Reports & Blocking

### POST /media/{id}/report

**Auth:** Authenticated. Rate-limited to 10/min.

Submit a content report against a media item.

```json
{
  "reason": "inappropriate",
  "details": "Optional explanation"
}
```

`reason` must be one of `ReportService::REASONS`.

### POST /users/{id}/report

**Auth:** Authenticated.

Report a user. Same `reason` / `details` body as media reports.

### POST /comments/{id}/report

**Auth:** Authenticated. Rate-limited to 10/min. **(New in 2.6.0)**

Report a comment. Same `reason` / `details` body as media reports. A comment on media the caller cannot open answers `404 mvs_not_found`, the same as a missing one. Reporting your own comment answers `400 mvs_report_own`.

### POST /messages/{id}/report

**Auth:** Authenticated. Rate-limited to 10/min. **(New in 2.6.0)**

Report a message in a conversation the caller is an active participant of. Same body as media reports. A message in any other conversation answers `404 mvs_not_found`; your own message, including one you unsent, answers `400 mvs_report_own`; with Messages turned off it answers `404 mvs_messaging_disabled`. Moderators see the message text on the Reports screen.

### POST /users/{id}/block

**Auth:** Authenticated.

Block a user.

### DELETE /users/{id}/block

**Auth:** Authenticated.

Unblock a user.

### GET /me/blocked

**Auth:** Authenticated.

List the users the current user has blocked.

---

## Moderation

All moderation routes require the `moderate_mvs_media` capability, except `GET /ai/usage`, which requires `manage_options` or `manage_mvs_settings`.

### GET /moderation

List media items in the moderation queue. Supports `status` (`pending`, `flagged` default, or `rejected`), `page` and `per_page` (max 100).

> The route is `/moderation`, not `/moderation/queue`. Earlier revisions of this page showed `/moderation/queue`, which returns `404`.

### GET /moderation/counts

Return queue counts (pending, flagged, etc.) for building badges and tabs.

### POST /moderation/{id}/approve

Approve a media item.

### POST /moderation/{id}/reject

Reject a media item. Optional `reason` string is recorded.

### POST /moderation/{id}/analyze

Trigger AI analysis (description / tagging / safety) on a media item.

### GET /ai/usage

Return AI usage / budget figures for the moderation dashboard.

---

## Bulk Operations

### POST /media/bulk

**Auth:** Authenticated with the relevant per-action capability. Rate-limited to 10/min, max 100 IDs per call.

Perform a bulk action on multiple media items.

```json
{
  "action": "delete",
  "media_ids": [101, 102, 103]
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `action` | Yes | One of `delete`, `move_to_album`, `change_privacy`, `add_tags` |
| `media_ids` | Yes | Array of media IDs (max 100) |
| `album_id` | When `action=move_to_album` | Destination album ID |
| `privacy` | When `action=change_privacy` | New privacy value |
| `custom_users` | When `privacy=custom` | User IDs who may see the items (2.8.2) |
| `tags` | When `action=add_tags` | Array of tags to add |

---

## Stats

### GET /media/{id}/stats

**Auth:** Public for public media; `403` for media the caller cannot view.

Per-item statistics (views, reactions, comments, downloads).

### GET /me/stats

**Auth:** Authenticated.

Aggregate statistics across the current user's own media.

---

## Tags

### GET /tags

**Auth:** Public.

List / autocomplete `mvs_tag` terms. Since 2.6.1, logged-out visitors get only tags used on public items (top 200 by use); signed-in members get the full list.

> **Removed in 2.6.1:** the core routes `/wp/v2/mvs-albums`, `/wp/v2/mvs-collections` and `/wp/v2/mvs_tag`. Use the `mvs/v1` albums, collections and tags routes. `/wp/v2/mvs_category` remains.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `search` | string | (none) | Filter by name |
| `per_page` | int | `20` | Results per page (max: 100) |
| `orderby` | string | `name` | `name` or `count` |

### POST /tags

**Auth:** Capability - `create_tag_permissions_check` (any user who can upload media).

Create a new tag. Body: `name` (required), optional `slug`.

### GET /tags/cloud

**Auth:** Public.

Return top tags with usage counts for a tag cloud. Optional `limit` (default 50, max 200).

### POST /tags/merge

**Auth:** Capability - admin (`moderate_mvs_media`).

Merge one tag into another. All media on `source_id` are re-tagged with `target_id` and `source_id` is deleted.

```json
{ "source_id": 12, "target_id": 7 }
```

### PUT /tags/{id}

**Auth:** Capability - admin.

Rename a tag.

```json
{ "name": "New Tag Name" }
```

### DELETE /tags/{id}

**Auth:** Capability - admin.

Delete a tag.

---

## Notifications

### GET /me/notifications

**Auth:** Authenticated.

List the current user's notifications.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `per_page` | int | `20` | Items per page (max: 100) |
| `page` | int | `1` | Page number |
| `filter` | string | `all` | Filter set (e.g. `all`, `unread`) |

The total count is returned in the `X-WP-Total` header.

### GET /me/counts

**Auth:** Authenticated.

Every badge the app shows, in one call (since 2.8.2):

```json
{ "notifications": 3, "messages": 2, "requests": 1 }
```

`notifications` is the unread notification count, `messages` the unread messages across conversations, and `requests` the waiting message requests. `messages` and `requests` are `0` when messaging is not available. The answer carries an ETag, so a poll that sends `If-None-Match` gets `304 Not Modified` while nothing changed.

### GET /me/notifications/count

**Auth:** Authenticated.

Return the current user's unread notification count.

### POST /me/notifications/read

**Auth:** Authenticated.

Mark notifications as read. Pass an `ids` array to mark specific notifications, or omit it to mark all as read.

```json
{ "ids": [12, 13, 14] }
```

### GET /me/mentions

**Auth:** Authenticated. **(New in 2.6.0)**

Where the current user was @mentioned (comments and media descriptions), newest first. Each item is the standard media object plus a `mention` object:

```json
{
  "id": 123,
  "title": "Harbour at dusk",
  "mention": {
    "context": "description",
    "comment_id": 0,
    "created_at": "2026-09-24 10:15:00",
    "by": { "id": 7, "name": "Ana" }
  }
}
```

`by` is the comment's author for a comment mention and the media owner for a description mention. Items the caller can no longer open are left out, and `X-WP-Total` / `X-WP-TotalPages` drop with them. Supports `page` and `per_page` (max 100).

---

## Devices / push tokens

Register a member's device so the site can deliver push notifications for new in-app notifications. Added in 2.4.0. Both routes require an authenticated member and upsert into the `mvs_device_tokens` table. This is the Free generic device-token surface, backed by `Social/PushService.php`; when a new in-app notification is created, `PushService` fires the action `mvs_push_send( int $user_id, array $tokens, array $payload )` for a push-delivery integration to send, gated by the filter `mvs_push_should_send` (return `false` to suppress). Pro's Expo push at `POST /mvs-pro/v1/push/register-device` (table `mvs_pro_push_devices`) is separate and additional - neither replaces the other.

### POST /me/devices

**Auth:** Authenticated.

Register (upsert) a device push token for the current member.

| Field | Required | Description |
|-------|----------|-------------|
| `platform` | Yes | One of `ios`, `android`, `web` |
| `token` | Yes | The push token string |

```json
{ "platform": "ios", "token": "abc123..." }
```

### DELETE /me/devices

**Auth:** Authenticated.

Unregister a device push token.

| Field | Required | Description |
|-------|----------|-------------|
| `token` | Yes | The push token string to remove |

```json
{ "token": "abc123..." }
```

---

## Native App & Interests

Added in 1.9.0 to support a native mobile/headless client: a public pre-login config call, an interest-picker onboarding flow, and "people you may know" suggestions. See [`mvs_app_config_features`](hooks-filters.md#native-app-config-190) and related filters for how Free/Pro contribute to `/app/config`.

### GET /app/config

**Auth:** Public.

Single call a client makes before theming itself and deciding which feature surfaces to mount. Returns branding and feature flags. The `branding` block is the shape every Wbcom app reads on sign-in (Jetonomy and BuddyNext send the same one): `app_name` (the site title unless `mvs_app_config_branding` sets one), `accent_color`, `logo_url`, `login_bg_url` (empty string when unset) and `color_scheme_default` (`auto` or `dark`). The top-level `accent_color`, `logo_url`, `login_bg_url` and `dark_mode_default` carry the same values for older readers. The block also carries the site's own marks for the app header and sign-in, the same three fields every Wbcom app reads, each an empty string when unset: `site_icon_url` (the Site Icon at 512 px), `logo_light_url` (the owner's own app logo from Pro's Mobile App Branding when set, else the theme's Custom Logo at full size) and `logo_dark_url` (empty when the owner's own logo is used, so dark mode shows the same logo; otherwise the active theme's dark-mode logo from Reign, BuddyX or BuddyX Pro, and another theme supplies its own through `mvs_app_dark_logo_url`).

**Response:**

```json
{
  "accent_color": null,
  "logo_url": null,
  "login_bg_url": null,
  "dark_mode_default": false,
  "branding": {
    "app_name": "Shutterbugs",
    "accent_color": "",
    "logo_url": "",
    "login_bg_url": "",
    "site_icon_url": "https://example.com/wp-content/uploads/icon-512x512.png",
    "logo_light_url": "https://example.com/wp-content/uploads/logo.png",
    "logo_dark_url": "https://example.com/wp-content/uploads/logo-dark.png",
    "color_scheme_default": "auto"
  },
  "layout": "grid",
  "pro_active": true,
  "features": {
    "messaging": true,
    "reactions": true,
    "comments": true,
    "favorites": true,
    "albums": true,
    "collections": true,
    "follows": true,
    "notifications": true,
    "activity": true
  },
  "privacy_choices": [
    { "value": "public", "label": "Public: anyone can see" },
    { "value": "members", "label": "Members: logged-in users only" },
    { "value": "followers", "label": "Followers: people who follow you" },
    { "value": "private", "label": "Only me: hidden from everyone else" }
  ],
  "default_privacy": "public"
}
```

The response also carries `legal`, `auth` and `uploads` blocks (not shown above).

`privacy_choices` lists the privacy levels a member may pick for a new upload, in display order, from the same list the website's pickers print (filter `mvs_privacy_choices`); `friends` appears only when BuddyPress Friends is active, and `custom` (Specific People) only with Pro: send the chosen people as `custom_users` with the upload or edit. `default_privacy` is the level a new upload starts on. Build the upload privacy picker from these two keys, and hide it when `features.user_privacy` is `false`: the server then applies the site default to every upload. Both keys were added in 2.8.1; an older site does not send them.

`report_reasons` lists the reasons `POST /media|comments|users|messages/{id}/report` accepts, each `{ value, label }` with the label the website shows. Build a report picker from it so the app never offers a reason the server refuses. Added in 2.8.2; an older site does not send it, so hide Report on a reader that needs it.

`features.messaging` is `false` when the Messages switch is off (`mvs_messaging_enabled`) or `mvs_dm_access` is `nobody`/`disabled`/`none`. Hide the app's Messages tab when it is `false`. Pro extends `features` with its own toggles (battles, challenges, tournaments, boosts, streaks, video, stories, …) and can populate `accent_color` / `logo_url` / `login_bg_url` / `dark_mode_default` / `layout` from its Mobile App Branding settings.

### GET /app/interests

**Auth:** Public.

Available interest chips for the onboarding picker - the top 40 `mvs_category` terms by usage count, each with a representative public cover thumbnail. Cached (transient, default 1 hour, filterable via `mvs_app_interests_cache_ttl`).

**Response:**

```json
[
  { "id": 12, "name": "Nature", "slug": "nature", "count": 84, "cover_url": "https://example.com/.../serve?..." }
]
```

### GET /me/interests

**Auth:** Authenticated.

The current user's saved interest picks.

**Response:**

```json
{ "interest_ids": [12, 19] }
```

### POST /me/interests

**Auth:** Authenticated.

Save the current user's interest picks. Only valid `mvs_category` term IDs are kept; unknown IDs are silently dropped. Saving also marks the viewer as onboarded (`mvs_onboarded` user meta), so a client doesn't have to separately call `/me/onboarding/complete`.

```json
{ "interest_ids": [12, 19, 4] }
```

| Field | Required | Description |
|-------|----------|-------------|
| `interest_ids` | Yes | Array of `mvs_category` term IDs |

**Response:** `{ "interest_ids": [12, 19, 4] }` (filtered to valid term IDs).

### GET /users/suggested

**Auth:** Authenticated.

"People you may know" - ranked creators (popularity + interest overlap with the viewer's picks), excluding the viewer, users they already follow, and blocked users. Each result carries up to 3 sample public-media thumbnails for the suggestion card.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `limit` | int | (service default) | Max results, clamped to 1-50 |

**Response:**

```json
[
  {
    "id": 55,
    "name": "Jane Smith",
    "avatar": "https://example.com/avatar.jpg",
    "profile_url": "https://example.com/media/@jane/",
    "follower_count": 120,
    "is_following": false,
    "follow_requested": false,
    "sample_media": ["https://example.com/.../thumb1.jpg"]
  }
]
```

The candidate pool is cached (default 1 hour, filterable via `mvs_suggestions_cache_ttl`).

### POST /me/onboarding/complete

**Auth:** Authenticated.

Explicitly flag the current user as onboarded (`mvs_onboarded` user meta), for clients whose first-session flow doesn't end with saving interests. Idempotent.

**Response:** `{ "onboarded": true }`

---

## Admin

### POST /admin/welcome/dismiss

**Auth:** Authenticated (per-user state).

Dismiss the admin welcome banner for the current user.

---

## Dismissible notices

### POST /me/dismiss

**Auth:** Authenticated.

Record that the current member has closed a dismissible frontend banner, so it never renders again for them on any device. Server-side rather than `localStorage`, because a banner painted and then removed by JavaScript collapses the layout under the reader's cursor.

| Field | Required | Description |
|-------|----------|-------------|
| `key` | Yes | Identifier of the banner being dismissed (sanitized with `sanitize_key`) |

```json
{ "key": "profile_prompt" }
```

---

## Activity Feed

### GET /feed

**Auth:** Public (private events never appear; `following` scope is empty for anonymous callers).

Return the activity feed.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `scope` | string | `public` | `public` (all public media) or `following` (followed users) |
| `type` | string | every type | Only this kind of activity: `media_upload`, `media_reaction`, `media_comment` or `user_follow` |
| `per_page` | int | `20` | Items per page (max: 100) |
| `page` | int | `1` | Page number |

### GET /users/{id}/activity

**Auth:** Public.

Return a user's public activity (uploads, album creations, reactions). Supports `page`, `per_page`.

The feed (`mvs_activity`) keeps 90 days by default; older events are removed by the daily retention job. Change the window with the `mvs_activity_retention_days` filter (`0` keeps everything).

---

## Messaging

Direct-messaging routes share the `mvs/v1` namespace. **All require authentication.** Conversations started by users you do not follow land in the **Requests** tab until accepted or declined.

### GET /me/conversations

List the current user's conversations.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `tab` | string | `all` | `all`, `unread`, or `requests` |
| `per_page` | int | `20` | Conversations per page (max: 50) |
| `page` | int | `1` | Page number |

### POST /conversations

Start a new conversation.

```json
{ "recipient_id": 42, "as_request": false }
```

| Field | Required | Default | Description |
|-------|----------|---------|-------------|
| `recipient_id` | Yes | - | User ID to start (or resume) a conversation with |
| `as_request` | No | `false` | When `true`, force the conversation to open as a pending **message request** (lands in the recipient's Requests tab and must be accepted/declined) instead of an active thread - even if the sender/recipient relationship would otherwise allow a direct thread. Lets a native app open a "message request" flow explicitly through `mvs/v1` alone (1.8.0). |

**Response:** `201 Created` with the new conversation object, or `200` with the existing one when the two members already have a direct conversation. Refusals carry an `error` code and a readable `message`: `403 cannot_message_self` (your own ID), `403 blocked`, `403 dms_disabled`, `403 account_too_new`, `429 rate_limited`, `400 invalid_recipient`.

### GET /conversations/{id}

Get a single conversation's metadata and participants.

Conversation objects carry `is_pinned`, `is_muted` and `is_archived` as booleans (`true` or `false`), not `0` and `1` strings. Before 2.6.2 a client in JavaScript read every conversation as pinned, because `"0"` is truthy.

### PATCH /conversations/{id}

Update the current user's per-conversation preferences.

```json
{
  "is_muted": true,
  "is_pinned": false,
  "is_archived": false
}
```

### DELETE /conversations/{id}

Leave (soft-delete) the conversation for the current user.

### GET /conversations/{id}/messages

List messages in a conversation. A page holds the newest messages that match, returned oldest first (chat order).

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `per_page` | int | `30` | Messages per page (max: 100) |
| `before` | int | `0` | Return messages with ID less than this (cursor pagination) |
| `after` | int | `0` | Return the messages right after this ID, for reading forward from an older page (2.8.2) |
| `around` | int | `0` | Return a page centred on this message ID: the message, about half older and half newer. Used to jump to a search hit (2.8.2) |

**Cursors (2.8.2).** `X-MVS-Next-Cursor` is the `before` value for the next older page, and is empty on the oldest page. Pages read with `after` or `around` also send `X-MVS-Newer-Cursor`, the `after` value for the next newer page, empty once the newest message is reached. Both headers are readable from another origin. Cursors are message IDs, so a message that arrives while a member scrolls never shifts or repeats a page. A call with only `per_page` and `before` answers as before.

### POST /conversations/{id}/messages

Send a message.

```json
{
  "content": "Hey, love the photo!",
  "message_type": "text",
  "media_id": null,
  "attachment_id": null,
  "parent_id": null,
  "metadata": {}
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `content` | Yes (unless an attachment/media is sent) | Message text |
| `message_type` | No | `text` (default) or `media` |
| `media_id` | No | Attach an existing media post |
| `attachment_id` | No | Attach a file uploaded via `POST /messages/upload` |
| `parent_id` | No | Reply to this message ID |
| `metadata` | No | Arbitrary structured metadata |

### POST /conversations/{id}/read

Mark all messages in the conversation as read for the current user.

### POST /conversations/{id}/typing

Send a typing-indicator event (no persistent storage; fires a real-time event only).

### POST /conversations/{id}/accept

Accept a message request - moves the conversation from **Requests** to **All**.

### POST /conversations/{id}/decline

Decline a message request - removes the conversation from the inbox.

### DELETE /messages/{id}

Delete your own message for everyone (content hidden, record retained). `?for=me` removes any message from your own view only (Pro, since 2.8.3).

### PATCH /messages/{id}

Edit your own message while `edit_until_gmt` has not passed: `{ "content": "New text" }` (Pro, since 2.8.3). Returns the message with `edited_at_gmt` set. Changed messages also arrive in the poll's `reaction_updates`, with `content` and `edited_at_gmt`.

### DELETE /messages/{id}/unsend

Hard-delete (unsend) a message. Only available within the edit window and only for the message owner.

### POST /messages/{id}/reactions

Add an emoji reaction to a message.

```json
{ "emoji": "heart" }
```

### DELETE /messages/{id}/reactions

Remove your emoji reaction from a message.

### POST /messages/upload

Upload an attachment for use in a DM. Returns a reference ID to pass as `attachment_id` (or `media_id`) when sending the message. Body: `multipart/form-data` with a single `file` field.

```json
{ "media_id": 204, "url": "https://example.com/..." }
```

Since 2.6.2 a chat attachment lives only in its conversation. It is not listed in My Media, `GET /media` or the WordPress Media Library, and it opens only for the people in the conversation. A file uploaded but never sent is deleted after 24 hours (filter `mvs_unsent_chat_file_hours`).

### GET /me/messages/unread-count

Return the current user's unread message count and pending message requests. Requests are not counted in `unread` (they never ring the bell); `requests` is the number shown on the Requests tab.

```json
{ "unread": 3, "requests": 1 }
```

### GET /messages/poll

Long-poll for new messages. The server holds the connection open and responds as soon as a new message arrives or the timeout is reached.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `since` | int | (required) | Return messages with ID greater than this value |
| `conversation_id` | int | `0` | Scope the poll to a single conversation |

The response carries `messages`, `reaction_updates`, `typing`, `server_time` and, when `conversation_id` is set, `online_users`: one entry per other member of the conversation, keyed by user ID.

| Field | Type | Description |
|-------|------|-------------|
| `is_online` | bool | Active in the last two minutes |
| `last_active` | string\|null | Last activity, UTC |
| `last_read_at` | string\|null | When this member last read the conversation, UTC (`Y-m-d H:i:s`). Since 2.8.2 |
| `last_read_at_gmt` | string\|null | The same time as ISO 8601 with `Z`. Since 2.8.2 |

A client can refresh "Seen" from the poll alone, without reading the conversation again on every tick. Across a block (either member blocked the other) `is_online` is `false` and `last_active`, `last_read_at` and `last_read_at_gmt` are `null`, here and on `GET /conversations/{id}`.

---

## Error Responses

All errors follow the WP REST API error format:

```json
{
  "code": "mvs_invalid_type",
  "message": "This file type is not allowed.",
  "data": { "status": 400 }
}
```

Common error codes:

| Code | Status | Meaning |
|------|--------|---------|
| `mvs_invalid_type` | 400 | MIME type not in allowed list |
| `mvs_file_too_large` | 400 | File exceeds max upload size |
| `mvs_blocked_extension` | 400 | Dangerous file extension |
| `mvs_no_ids` | 400 | Bulk request had no media IDs |
| `mvs_duplicate` | 409 | Duplicate file (when duplicate_action=skip) |
| `mvs_not_found` | 404 | Resource not found |
| `mvs_user_not_found` | 404 | User not found |
| `mvs_unauthorized` | 401 | Authentication required |
| `mvs_forbidden` / `rest_forbidden` | 403 | Access denied by privacy/capability rules |
| `mvs_storage_failed` | 500 | Storage driver error |
| (rate limit) | 429 | Too many requests |

---

## Authentication

Routes for obtaining the credentials the rest of the API expects. The app-auth filters that govern this flow (`mvs_app_password_login_enabled`, `mvs_app_connect_schemes`, `mvs_app_scheme`, `mvs_app_credential_issued`) are documented in [Hooks & Filters](hooks-filters.md).

### GET /auth/nonce

Return a fresh `wp_rest` nonce for the current session.

**Auth:** Authenticated (cookie).

```json
{ "nonce": "a1b2c3d4e5" }
```

Browser clients that keep a page open longer than the nonce lifetime call this to refresh rather than reloading the page.

### POST /auth/app-password

Exchange a WordPress username and password for an Application Password - the credential a mobile or desktop client actually stores.

**Auth:** Public by necessity. This is how a member obtains their *first* credential, so there is nothing to authenticate with yet.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `username` | string | yes | Email address or username. |
| `password` | string | yes | Account password. |
| `app_name` | string | no | Name shown beside this credential in the member's profile. |
| `app_id` | string | no | Stable per-install id, so a repeat sign-in replaces the existing row instead of adding another. |

Because it is unauthenticated, this route is guarded harder than any other: a site-owner switch (`mvs_app_password_login_enabled`), a TLS requirement, uniform failure responses that do not reveal whether a username exists, the suspension gate, and rate limiting applied *before* any credential is read. Accounts with two-factor authentication receive `409` rather than a silent 2FA bypass.

Always send this over HTTPS. Store the returned credential in the platform keychain, never in plain preferences.

---

## Account

### POST /account/delete

Start deleting the authenticated member's own account. The app (or website) shows a warning first; this call is the final confirm.

**Auth:** Authenticated. Not available to administrators (`403` `mvs_delete_forbidden`).

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `password` | string | yes, unless `method` is `email` | The account password. |
| `method` | string | no | `password` (default) or `email`. With `email`, WordPress emails its privacy confirmation link to the account address; opening it starts the wait. For members who signed up with Google or Apple, or forgot their password. |

Responses:

- `200` with `status: scheduled`: the account is paused at once and deleted after a 7-day wait (`mvs_account_delete_wait`, seconds). The member gets one email with the date and a Cancel link.
- `200` with `status: pending`: (`method=email`) the confirmation link was sent; nothing changes until it is opened.
- `403` `mvs_bad_password`: wrong password.
- `429` `mvs_rate_limited`: too many tries. Password tries (5 an hour) and email links (3 an hour) are counted per member, before the password is checked.
- `409` `mvs_request_open`: the site owner already filed an erasure request for this address.
- `403` `mvs_account_deletion_disabled`: the site turned account deletion off (`mvs_account_deletion_allowed`, which BuddyNext answers with its own setting). `features.account_deletion` in `/app/config` says the same, and `features.account_deletion_notice` holds the wording for the warning screen.

A legacy `confirm` field is ignored. While paused, the member's sessions and app passwords may read, but every write on any REST route, core's included, answers `403` `mvs_account_paused`, except the account deletion routes, `/me/devices` and core's `DELETE /wp/v2/users/me/application-passwords/<uuid>` (signing out). WordPress's emailed confirmation link starts the wait only when the member opens it signed in, and only while the request's address is still the account's address; changing the address withdraws an unconfirmed link. The email's Cancel link opens a page with one **Cancel deletion** button: only pressing it (a POST) cancels. Cancelling from any entry point emails the member that the deletion was cancelled, with a link to change their password, and their profile, media and messages are hidden from everyone else. After the wait, one background job deletes everything they posted in pages and then deletes the account; content they authored outside MediaVerse goes to the first administrator. Messages they sent stay in the other person's conversation, from a deleted account.

### GET /account/delete

Where the member's deletion stands: `status` is `active`, `scheduled` (with `delete_after`, `scheduled_for` and `can_cancel`) or `deleting` (started, no way back), plus `message`, the plugin's wording.

### POST /account/delete/cancel

Cancel a pending deletion: the account works again at once. `409` once deleting has started, `404` when nothing is waiting.

### DELETE /me, GET /me/deletion, DELETE /me/deletion

The 2.1 names of the three calls above, kept for apps already installed. `DELETE /me` takes `password`.

> These routes are the member-facing half of GDPR erasure. The admin-facing export and erasure tools are covered in [GDPR & Privacy](../features/gdpr-privacy.md).

### GET /me/transactions

The authenticated member's own usage ledger - one row per upload.

**Auth:** Authenticated.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `per_page` | integer | `20` | Rows per page. |
| `page` | integer | `1` | Page number. |

Pairs with the `[mvs_usage_history]` shortcode, which renders the same data.

---

## Conversation media and search

These sit alongside the messaging routes documented above.

### GET /conversations/{id}/media

Every media attachment shared in one conversation, newest first. This is what backs the "shared media" panel in a chat.

**Auth:** Authenticated, and the caller must be a participant.

| Parameter | Type | Default | Range | Description |
|-----------|------|---------|-------|-------------|
| `per_page` | integer | `60` | 1-200 | Attachments per page. |
| `before` | integer | `0` | - | Attachments from messages older than this message ID: the `X-MVS-Next-Cursor` of the previous page (2.8.2). |

The response carries `X-MVS-Next-Cursor`, empty on the last page.

### GET /conversations/{id}/messages/search

Full-text search within a single conversation.

**Auth:** Authenticated, and the caller must be a participant.

| Parameter | Type | Required | Default | Range | Description |
|-----------|------|----------|---------|-------|-------------|
| `q` | string | yes | - | - | Search term. |
| `per_page` | integer | no | `50` | 1-100 | Results per page. |
| `before` | integer | no | `0` | - | Matches older than this message ID: the `X-MVS-Next-Cursor` of the previous page (2.8.2). |

Results are newest first, and each carries the message `id`. Open the hit in the thread with `GET /conversations/{id}/messages?around={id}`. The response carries `X-MVS-Next-Cursor`, empty on the last page.

Search is scoped to the one conversation in the path. There is no cross-conversation search endpoint.
