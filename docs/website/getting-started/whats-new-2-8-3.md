# What's New in 2.8.3

MediaVerse 2.8.3 lets members reorder album photos and delete their own account, keeps messages and unread counts right, and tightens who can see media. Pro adds documents in messages, message editing, and a check on uploads before they appear.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.3 - install and test both together. Pro 2.8.3 requires Free 2.8.3.

## Members

- **Reorder album photos** on your album page by dragging, or with buttons on a phone and by keyboard. See [Albums](../features/albums.md).
- **Delete account** is on the Edit Profile page. Confirm with your password, or by an emailed link if you have none. The account is paused for 7 days with a Cancel link, then everything you posted is deleted. See [Edit profile](../features/edit-profile.md).
- Every upload box says which file types it takes and how large a file can be, and so does the chat attach button.
- A private document someone shared with you is marked **Shared with you**.
- The unread message total drops at once when a message is deleted or unsent, and searching a conversation finds text with `&`, `<` or `>`.
- A chat list shows the message before one that was deleted. An unsent or deleted message shows one note, with no reactions.
- Online status also covers when you read a direct message. See [Direct messages](../features/direct-messages.md).
- Deleting a post deletes every photo or file in it, not only the photo on screen.
- Changing your profile photo deletes your old picture only when it is your own file on this site.
- A photo on a BuddyPress Media tab opens one viewer, not two.

## Site owners

- **Users > Deletion pending** lists the accounts waiting to be deleted, soonest first, each with Cancel. See [GDPR and privacy](../features/gdpr-privacy.md).
- Deleting a member always deletes their photos, albums and collections, also when you pick **Attribute all content to**. Their WordPress posts still go to that person, and messages they sent stay in the other person's conversation, from a deleted account.
- Deleting a very active member works in small background steps, so it does not time out. With no administrator on the site, nothing is erased until there is one.
- The Stats screen shows downloads, and its figures are at most 5 minutes old.
- After a decision, the moderation screen stays on the tab you were working through. An item's moderation history keeps every decision.
- The mobile app shows your site logo when no app logo is set. The abuse contact in the app is only the address you set, and leaving it blank hides the row.
- With BuddyNext active, its account deletion setting also decides whether the MediaVerse app can delete an account.
- Security: a mobile app key can no longer be exchanged for a website login cookie. App login with a password sends administrators, editors and members with two-factor login to the website.
- Privacy: saved links follow who can see an item now, and albums, collections, documents and comments leave out members in a block with the viewer.

## Developers

- `PATCH /mvs/v1/messages/{id}` edits a message, with the filters `mvs_message_edit_window` and `mvs_message_remove_for_me` and the action `mvs_message_edited`.
- **Channels**: a plugin that owns a place can give it one conversation and decide who reads, writes, reacts and moderates through `mvs_channel_access`.
- `mvs_can_take_part` and `mvs_can_react` decide who may react, comment, save and share. `GET /media/{id}` answers with `can_take_part`, `can_comment` and `can_react`.
- `mvs_member_text_check` and `mvs_member_text_saved` let a host plugin check captions, comments and names in one place.
- `mvs_message_changed` and `mvs_message_typing` fire for live updates.
- `GET /media` without `author` no longer sends `X-WP-Total`. Use `X-WP-TotalPages` to see whether more follow.
- `UserDeletionService::purge_member_rows()`, `process_cascade_batch()` and `cascade_pending()` are deprecated.

See [Hooks and filters](../developer-guide/hooks-filters.md) and the [REST API](../developer-guide/rest-api.md).

## Pro

- **Documents in messages.** Members can send a PDF, Word, Excel or other document. Only the people in that conversation can open it.
- **Edit a message** for 15 minutes after sending it. It is marked Edited, and moderators can read the earlier wording of a reported message.
- **Remove for me** takes a message out of your own view without touching anyone else's.
- **Check uploads before they appear.** Hold a member's first upload, or every upload, until a moderator approves it. Off by default, under **Settings > Moderation**. See [AI moderation](../features/ai-moderation.md).
- Challenge, tournament and battle pages show points only on a site that gives points, with the amounts you set. A reward set to 0 gives no points. See [Challenges](../gamification/challenges.md).
- A photo entered in a challenge, battle or tournament follows its own privacy when that changes later, and the entry shows as missing.
- Both photos of a battle have the same size on a phone, and a tournament opens on the round being played.
- A renewed license is picked up within the hour, and the app stays on for up to 7 days while the store has not answered.
