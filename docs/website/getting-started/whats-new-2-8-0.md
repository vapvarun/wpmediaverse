# What's New in 2.8.0

MediaVerse 2.8.0 accepts iPhone photos and voice memos, makes every upload follow the file settings you choose, opens the lightbox on the photo you clicked, and no longer makes members wait on cloud storage when they replace a file.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.0 - install and test both together. Pro 2.8.0 requires Free 2.8.0.

## Members

- iPhone photos (HEIC) and voice memos (M4A) upload as media. A HEIC photo is converted so every browser can show it, on upload and on Replace. See [Media Upload](../features/media-upload.md).
- The upload window takes photos, videos and audio together as one gallery. Each picked file gets its own row, details can be applied to all of them, and a duplicate is named instead of skipped silently.
- A file that is too big, or of a type the site does not allow, is refused in the browser before it uploads, and the message names the file.
- An album page can add media you already shared, not only new uploads.
- Your own uploads that are waiting for a moderator show on your Media tab, marked **Under review**. Other members do not see them.
- The lightbox opens on the photo you clicked. On a phone the photo and the details panel share the screen, so Like, Comment and the other actions stay in view.
- You are told when someone adds you to a group chat. **New group** shows only if the site lets you start one. A two-person chat shows "typing...", and a group chat names who is typing.
- Searching members with an @handle finds that member.
- Opening the unsubscribe link in an email no longer unsubscribes you by itself: the page asks first.

## Site owners

- Chat attachments, avatars, Replace and every file picker follow the file types and size limit in **MediaVerse > Settings > General**. The settings say when WordPress itself refuses a type, so you can tell why it is not offered.
- Replacing a file stores the new one on your server and copies it to cloud storage in the background, the same way a new upload works. Old copies leave your server at once and the cloud shortly after. On a Bunny site this took a Replace from about 20 seconds to well under one.
- Removing a file from the CDN cache runs in a background job.
- **Moderation** opens on the tab that has work, shows each report's details and reason, and can remove the media and resolve the report in one step.
- In **MediaVerse > All Media**, a draft or trashed item reads **Not visible** instead of its privacy. The privacy badges are shorter, the AI column shows only when an AI provider is set, and the Draft view explains what drafts are.
- The **Overview** sends you to the Upload page and lists every MediaVerse page.
- On the Plugins screen, the licence activation warning sits in MediaVerse's own row instead of stacking with other plugins' notices.
- Documents have their own download switch, separate from Media. See [Display settings](../settings/display.md).
- One daily maintenance job replaces the polling background events.
- Making a large album private on cloud storage moves the first rows at once and the rest in the background.
- The unsubscribe page names your site and links back to it. See [General settings](../settings/general.md).

## Developers

- New filter `mvs_can_create_group( $allowed, $user_id )` and `MessagingController::can_create_group()` decide who may start a group chat. See [Hooks and filters](../developer-guide/hooks-filters.md).
- `mvs_display_timezone` accepts a timezone string or a DateTimeZone everywhere.
- `Jobs::at_once()` queues a timed job once, even when two requests run in the same second.
- `wp mvs cloud-thumbs-backfill --verify` restores a size the CDN does not have. See [WP-CLI](../developer-guide/wp-cli.md).

## Pro

- Taking a photo down clears it from the CloudFront (Amazon S3) and Cloudflare R2 edge cache as well as BunnyCDN. See [Cloud storage](../pro-features/cloud-storage.md).
- My Drive has a Size column, sorting in one menu, a bulk bar when files are selected and a page count on PDFs.
- A deleted Space no longer sends members' documents to the trash: each goes back to its uploader's own drive as private. A visitor can no longer read an open Space's folder names or Space-only documents through the API.
- Challenge and tournament dates save in the timezone their edit field shows.
- User Reports shows reason labels and full report details, and can remove the media and resolve the report in one step.
- Autopilot shows a read-only status, picks its next theme predictably and runs at the hour you set.
