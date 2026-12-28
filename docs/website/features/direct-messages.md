# Direct Messages

> **Included in Free** - This feature is available in the free version of MediaVerse.

Send private messages, share photos, record voice notes, and have real conversations - all without leaving your media community.

## What You Can Do

- Send a private message to any member directly from their profile
- Attach photos, videos, or audio, or share a media item from the gallery straight into chat
- Record and send short voice messages
- React to individual messages with any emoji
- See typing indicators and read receipts in real time
- Mute noisy conversations, pin important ones, or archive old chats
- Search across all your messages to find anything instantly
- Control who can message you: everyone, followers only, mutual followers only, or nobody
- Start a group chat with several people (needs MediaVerse Pro)

A visitor who is not logged in and opens the Messages page sees a **Log in** screen (and **Create an account**, when your site takes sign-ups). After logging in, they land back on their messages.

## How It Works (for Users)

### Starting a Conversation

![A member profile with Follow, Message and the more menu that holds Block and Report](../images/profile-other.webp)

1. Visit any member's profile page
2. Click **Message** - the chat panel opens in the bottom-right corner with that conversation ready
3. Type your message and press Enter to send

To start a conversation without visiting a profile:
1. Click the chat icon at the bottom of any page
2. Click the compose icon inside the chat panel
3. Search for the member by display name and select them. Search never matches login names

### Sending a Voice Message

1. Open a conversation
2. Click the microphone icon in the message bar
3. Hold to record your message, then release to send
4. The recipient sees a playable audio clip in the conversation

### Sharing a Photo in Chat

1. Open a conversation
2. Click the media icon (photo frame) in the message bar
3. Browse your uploaded media and click any item to share it directly into the chat

Files you attach in a chat stay in that conversation. They do not appear in **My Media**, the media list or the WordPress Media Library, and only the people in the conversation can open them. A file you attach but never send is deleted after a day. Developers can change that with the `mvs_unsent_chat_file_hours` filter.

### Managing Conversations

| Action | How to do it |
|--------|-------------|
| Mute | Open the conversation menu and click **Mute** - notifications are suppressed |
| Pin | Click **Pin** to keep the conversation at the top of your list. Only pinned conversations show the "Pinned" label |
| Archive | Click **Archive** to hide it from the main list. Find archived chats under the Archive tab |
| Search | Click the search icon in the panel header and type any word or phrase |

### Message Requests

If a member has restricted who can message them to followers only, your message goes to their **Requests** tab rather than their main inbox. They can accept or decline the request.

The **Requests** tab shows a count of pending requests. In the conversation list, a pending conversation carries a **Request** label.

- **Accept** - Your conversation moves to their main inbox and messaging continues normally
- **Decline** - The request is removed. You are not notified of the decline

### Group chats

> **Requires Pro** - The **New group** button only appears when MediaVerse Pro is active.

**To start a group chat:**

1. Open the chat panel and click the compose icon.
2. Click **New group**.
3. Optional: type a **Group name**.
4. Search for people and click each name to add them. A group needs at least two other people, and holds up to 50 members including you.
5. Click **Create**.

Everyone you add must be someone you could message directly. If any of them restricts who can message them, or would only get a message request from you, MediaVerse refuses the group and does not say who or why.

By default every member can start a group. A site owner or a membership plugin can turn that off for chosen members with the `mvs_can_create_group` filter, which hides **New group** for them.

**To manage a group:**

1. Open the group and click its name to open **Group info**.
2. A group admin can click **Rename** to change the name, **Add people** to search for and add members, or the remove button next to a member to take them out.
3. Admins are marked **Admin** in the list.

Whoever creates the group is its admin. Everyone added later is a member. Changing a member's role to admin or back to member is done through the REST API only (see "Group chats (Pro)" in the REST API section).

**To leave a group:**

1. Open **Group info**.
2. Click **Leave group** and confirm. You stop receiving its messages.

When a group is created, or someone is added, the thread shows a line such as "Aisha added Ben and Carol". It is not counted as unread and MediaVerse sends no notification for it. A space chat or an imported group posts no line.

When someone types, a two-person chat shows "typing...". A group chat shows "Ben is typing..." with the person's name.

### What to expect in a conversation

- A conversation opens at the newest message and stays there while photos and videos load.
- A new conversation with no message yet is not shown to the other member until you send the first message.
- The typing indicator clears as soon as the message is sent.
- If a message is refused, the reason appears on the message and there is no **Retry** button.
- If you block a member, or they block you, neither of you can reopen the conversation, and neither sees the other's online status.
- A deleted message has no menu, reactions or Reply.
- With MediaVerse Pro you can edit your own message for 15 minutes after sending it. Everyone in the conversation sees the new words and the note **Edited**, on an open screen too. Only site moderators can read the earlier wording, and only when the message is reported.
- With MediaVerse Pro you can use **Remove for me** on any message, yours or not. It leaves your view and your search. Everyone else still sees it, and it cannot be brought back.

## For Site Owners

1. Go to **MediaVerse > Settings > Messages**.
2. **Messages** turns private messaging on or off for the whole site (on by default). Off, the chat, the /messages/ page, Message buttons, the messaging API and Pro group chat all disappear, and so do the Messages pages of integrations built on MediaVerse, such as BuddyNext. Conversations are kept for when you turn it back on.
3. **Who can send messages** sets who may start a conversation: everyone, followers, mutual followers, or nobody. Nobody stops new messages while members keep reading the conversations they already have.
4. A member can make their own setting stricter than the site's (for example, mutual followers only), never looser.
5. Set a **Minimum Account Age** (in days) to stop brand-new accounts from sending messages.
6. The chat panel appears automatically for signed-in members, no shortcode needed. **Chat Panel Visibility** limits where it shows: everywhere (default), MediaVerse pages only, BuddyPress pages only (when BuddyPress is active), or never (members use only the /messages/ page).
7. **Online Status Visibility** sets who can see that a member is online, and when they read a direct message: everyone (default), followers only, or nobody. How often the chat checks for new messages is set in code, see Transport below.

Messaging yourself is refused with "You can't send a message to yourself".

## Database Tables

| Table | Purpose |
|-------|---------|
| `mvs_conversations` | One row per conversation, stores metadata (muted, pinned, archived state per participant) |
| `mvs_conversation_participants` | Maps users to conversations (one row per member, with a role and status, for direct and group chats) |
| `mvs_messages` | Individual messages with content, type, read status, and soft-delete flag |
| `mvs_message_reactions` | Emoji reactions attached to individual messages |

## Opening a Conversation

There are three ways to start or open a conversation:

- **From a profile page** - Click the **Message** button on any user's profile. The chat panel opens with that conversation pre-loaded. No searching required.
- **From the chat panel** - Click the compose icon inside the chat panel and search by display name.
- **Deep links** - Link directly to a conversation or user using a URL fragment:

| Fragment | Opens |
|----------|-------|
| `#mvs-chat/{conversationId}` | A specific conversation by ID |
| `#mvs-chat/user/{userId}` | The conversation with a specific user (creates one if none exists) |

## Chat Panel Features

| Feature | Description |
|---------|-------------|
| Text messages | Plain text with @mention support |
| Media attachments | Attach images, video, or audio. With MediaVerse Pro and Documents turned on, members can also send a PDF, Word, Excel, PowerPoint, OpenDocument, text, Markdown, CSV or RTF file (Pro, since 2.8.3). Only the people in that conversation can open it: a PDF opens in the browser, other files download, and the file does not appear in anyone's document library. When downloads are off, only PDFs can be sent. ZIP files are not accepted. While a file uploads, the composer shows an "Uploading..." chip and Send waits for the upload to finish |
| Media sharing | Share a MediaVerse media item directly into a conversation |
| Voice messages | Record and send short audio clips |
| Emoji reactions | React to individual messages with any emoji |
| Typing indicators | Shows a live indicator when the other user is typing |
| Read receipts | Delivered and read timestamps shown per message |
| Message deletion | One "for everyone" control on your own message: **Unsend** within 15 minutes of sending removes the message and any attached file; after that, **Delete** removes the message. Both leave "This message was deleted" in its place, with no reactions, and ask before they act |

## Conversation Management

| Action | How |
|--------|-----|
| Mute | Suppress notifications for a conversation without leaving it |
| Pin | Keep a conversation at the top of the conversation list |
| Archive | Hide a conversation from the main list; accessible via the Archive tab |
| Search | Full-text search across all your messages via the search icon in the panel header |

## Privacy Settings

Each user controls their DM privacy under **My Media > Edit profile** (see [Edit Your Profile](edit-profile.md)). Admins set the site-wide defaults at **MediaVerse > Settings > Messages**. A member's own choice can be stricter than the site setting, never looser.

| Option | Key | Values |
|--------|-----|--------|
| Who can message me | `mvs_dm_access` | `everyone`, `followers`, `mutual`, `nobody` |
| Minimum account age | `mvs_dm_min_age` | Integer (days). Prevents newly registered accounts from sending DMs. |
| Show online status | `mvs_show_online_status` | `everyone`, `followers`, or `nobody` |

When `mvs_dm_access` is set to `nobody`, the **Message** button is hidden on that user's profile.

## Content Moderation (1.9.0)

Every outgoing DM passes through the `mvs_message_content_check` filter before it is stored, the same seam other content types on the site already use to reject disallowed words. On its own, MediaVerse Free doesn't ship a word-blocklist for messages - the filter is what lets a host (a full community stack like BuddyNext, or your own mu-plugin) block a message the moment it's sent, so a member can't route banned words through a DM that would otherwise be caught in a comment or activity post. A blocked send returns an error instead of saving the message.

```php
add_filter( 'mvs_message_content_check', function( $result, $content, $sender_id, $conversation_id ) {
    if ( str_contains( strtolower( $content ), 'bannedword' ) ) {
        return new WP_Error( 'content_blocked', 'That word is not allowed.' );
    }
    return $result; // true lets the message through.
}, 10, 4 );
```

## Transport

The chat panel polls the REST API to fetch new messages. There are three intervals (in milliseconds), chosen by context: an open conversation polls fastest, the conversation list slower, and a closed panel slowest. The defaults are `active` 3000, `list` 10000, and `background` 30000.

Filter the intervals with `mvs_messaging_poll_intervals`:

```php
add_filter( 'mvs_messaging_poll_intervals', function( $intervals ) {
    $intervals['active'] = 2000; // Poll the open conversation every 2 seconds.
    return $intervals;
} );
```

## REST API

**Base URL:** `/wp-json/mvs/v1/`

All endpoints require a logged-in user. Pass the `X-WP-Nonce` header with a nonce from `wp_create_nonce( 'wp_rest' )`.

### POST /conversations

Start a new conversation.

**Body:**

```json
{ "recipient_id": 42 }
```

**Response:** `201 Created` with the new conversation object, or `200 OK` with the existing conversation if one already exists between the two users.

---

### GET /me/conversations

`GET /conversations` answers the same.

List all conversations for the current user. Excludes archived conversations unless `?include_archived=1` is passed.

**Parameters:**

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `include_archived` | int | `0` | Set to `1` to include archived conversations |
| `per_page` | int | `20` | Conversations per page |
| `page` | int | `1` | Page number |

---

### GET /conversations/{id}/messages

List messages in a conversation. The current user must be a participant.

**Parameters:**

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `per_page` | int | `30` | Messages per page |
| `before` | int | `0` | Return messages with ID lower than this value (for pagination). `0` means no cursor. |

---

### POST /conversations/{id}/messages

Send a message. The current user must be a participant and must satisfy the recipient's `mvs_dm_access` setting.

**Body (JSON or multipart/form-data for file attachments):**

| Field | Required | Description |
|-------|----------|-------------|
| `content` | No | Text content. Defaults to empty string. |
| `message_type` | No | Message type: `text` (default), `media_share`, `image`, `video`, `audio`, `voice`, `file`, `system`. Unknown values fall back to `text`. |
| `media_id` | No | MediaVerse media ID when `message_type=media_share` |
| `attachment_id` | No | WordPress attachment ID from a prior `POST /messages/upload`, used for `image`/`video`/`audio`/`voice`/`file` messages |
| `parent_id` | No | Message ID to reply to. Creates a threaded reply visible under the parent message. |
| `metadata` | No | Object of extra data (e.g. `{ "duration": 12 }` for voice messages). |

**Response:** `201 Created` with the new message object.

---

### GET /conversations/{id}/messages/search

Search message content within a single conversation (1.9.0). The current user must be a participant.

**Parameters:**

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `q` | string | (required) | Search term matched against message content |
| `per_page` | int | `50` | Matching messages per page |

**Response:** Array of matching message objects, same shape as `GET /conversations/{id}/messages`.

---

### POST /messages/upload

Upload a file to use as a DM attachment. Returns the WordPress attachment ID to pass as `attachment_id` in a subsequent `POST /conversations/{id}/messages` call.

**Body:** `multipart/form-data` with a `file` field.

**Allowed types:** media - `image/jpeg`, `image/png`, `image/gif`, `image/webp`, `audio/webm`, `audio/mp4`, `audio/mpeg`, `audio/ogg`, `video/mp4`, `video/webm`. The real MIME is sniffed server-side (`finfo`), so renaming a file does not bypass the check; anything else returns `400 File type not allowed.` MediaVerse Pro adds the document types its Documents settings allow (2.8.3). Extend the list with the `mvs_dm_allowed_file_types` filter; a plugin that stores a type itself answers `mvs_dm_store_file`. `GET /app/config` lists the accepted types and size under `uploads.chat`. A document message carries `media_share.url`, `media_share.download_url` and `media_share.detail` (for example `PDF, 240 KB`).

**Response:** `200 OK`

```json
{ "id": 123, "source_url": "https://yoursite.com/...", "thumbnail": "https://yoursite.com/..." }
```

---

### PATCH /conversations/{id}

Update conversation state for the current user.

**Body:**

| Field | Type | Description |
|-------|------|-------------|
| `is_muted` | bool | Set to `true` to mute, `false` to unmute |
| `is_pinned` | bool | Set to `true` to pin, `false` to unpin |
| `is_archived` | bool | Set to `true` to archive, `false` to restore |

**Response:** `200 OK` with the updated conversation object.

---

### DELETE /conversations/{id}

Delete a conversation for the current user. The conversation remains visible to the other participant.

**Response:** `204 No Content`

---

### DELETE /messages/{id}

Soft-delete a message. Requires ownership of the message. The message record is kept but its content is replaced and `is_deleted` is set to `1`.

Add `?for=me` to remove any message from your own view only (Pro, since 2.8.3).

---

### PATCH /messages/{id}

Edit your own message: `{ "content": "New text" }` (Pro, since 2.8.3). Returns the message. Codes: `not_found` (404), `not_sender` and `edit_unavailable` (403), `window_expired` (410), `empty_content` and `content_too_long` (400), `rate_limited` (429). A message carries `edited_at_gmt` ('' when never edited) and `edit_until_gmt` ('' when you cannot edit it). `messaging.edit_window` and `messaging.remove_for_me` in `GET /app/config` say what the site allows.

---

### DELETE /messages/{id}/unsend

Remove a message and its attached file for everyone. Only available within 15 minutes after sending. Requires ownership of the message. The message stays in the thread with empty content, no reactions and `deleted_for_all` set to `1`.

---

### GET /me/messages/unread-count

Return the total number of unread messages across all conversations for the current user. Used to update the chat panel badge.

**Response:**

```json
{ "unread": 4 }
```

---

### POST /messages/{id}/reactions

Add or change a reaction on a message.

```json
{ "emoji": "love" }
```

Send the reaction's name: `like`, `love`, `haha`, `wow`, `sad` or `angry`. The matching emoji is accepted too and is saved as its name, so messages always return the name. An emoji without a name is saved as it is.

To remove a reaction, call `DELETE /messages/{id}/reactions`.

---

### Group chats (Pro)

Base URL: `/wp-json/mvs-pro/v1/groups`. All routes need a logged-in user.

| Route | Who can call it | Description |
|-------|-----------------|-------------|
| `POST /groups` | A member allowed by `mvs_can_create_group` (else `403`) | Create a group. Body: `participant_ids` (array of user IDs, required), `title` (optional). Needs at least one other member and at most 50 including you |
| `PUT /groups/{id}` | Group admin | Rename. Body: `title` |
| `POST /groups/{id}/participants` | Group admin | Add a member. Body: `user_id`, optional `role` (`admin` or `member`) |
| `DELETE /groups/{id}/participants/{user_id}` | Group admin | Remove a member |
| `PUT /groups/{id}/participants/{user_id}/role` | Group admin | Set the role. Body: `role` (`admin` or `member`) |
| `POST /groups/{id}/leave` | Any member of the group | Leave the group |

Responses return `id`, `type`, `title`, `participants` and `member_count`. Two filters shape who may create a group: `mvs_can_create_group` (default `true`, return `false` to refuse a member) and `mvs_can_create_conversation`.

## Actions and Filters

### `mvs_message_sent`

Fires after a message is successfully saved.

```php
add_action( 'mvs_message_sent', function( $message_id, $conversation_id, $sender_id, $recipient_ids ) {
    // React to the new message.
}, 10, 4 );
```

### `mvs_message_types`

Filter the list of allowed message types accepted by the send endpoint.

```php
add_filter( 'mvs_message_types', function( $types ) {
    return $types; // Default: text, media_share, image, video, audio, voice, file, system.
} );
```

### `mvs_messaging_poll_intervals`

Filter the client-side polling intervals (in milliseconds) delivered to the front end. See the Transport section above.

### `mvs_message_content_check`

Filter fired before a message is stored. Return a `WP_Error` to block the send; return the passed-in `true` (or anything not a `WP_Error`) to let it through. See the Content Moderation section above.

`$content` is the message as a reader sees it (tags removed, entities decoded, so `b&#97;d` arrives as `bad`), followed by the address and title of every link in it, which a reader never sees but a link still carries. A word filter therefore cannot be passed by writing a word as character references or by hiding it in a link. An attachment-only send passes an empty string.
