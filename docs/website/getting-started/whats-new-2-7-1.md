# What's New in 2.7.1

MediaVerse 2.7.1 lets a host plugin stop a suspended member on every message path, accepts videos recorded on phones, and makes a takedown on cloud storage remove the public copy.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.7.1 - install and test both together. Pro 2.7.1 requires Free 2.7.1.

## Members

- Videos recorded on a phone or a screen recorder (a QuickTime-branded .mp4, or a .mov) upload wherever MP4 is allowed, from the feed, the dashboard and the Upload Media page. The file dialog lists .mov too. A site that removes .mov from the WordPress upload types keeps refusing it.
- On a member's profile, the tag chips filter that member's media and stay on the profile. Only the tags that member used are offered, and a member with no tags shows a short message.
- Creating a collection or saving an album the server refuses no longer says it worked; the dialog stays open and shows the reason.
- In My Media the bulk Add to album list is ready when you select items, the item count drops straight after a delete, and tags typed with commas in the edit dialog become separate tags.
- Following someone from their profile header or from a post in the Instagram layout updates every Follow button for that member.
- A reaction or comment that fails to save no longer looks saved in the lightbox, and a failed Add to album step after an upload says so.
- Keyboard focus rings show on the lightbox Close and Fullscreen buttons, dashboard thumbnails, the edit dialog checkboxes and chat rows.
- On the BuddyPress profile, the Upload Media and Create Album buttons have about 24px of space above them on every theme and profile layout, so they no longer touch the sub-tabs.

- An album cover is always a public item. A private or friends-only photo inside a public album is never the cover; the next public item stands in, and the pin you set is kept.
- A held upload says it is waiting for a moderator and does not offer a View link.
- A reaction or favourite tapped twice quickly no longer logs a database error.

## Site owners

- On a site running BuddyBoss Platform, the profile Media, Albums and Documents pages no longer end in a fatal error. MediaVerse does not support BuddyBoss, so its BuddyPress integration stays off there.

- Rejecting, flagging or trashing a public photo on cloud storage (Bunny, S3, R2, Spaces) now brings its files back to the server and removes the CDN copy, so the old link stops working. This is the same thing that already happened when a photo was made private.
- The Max Upload Size field shows a value your server can take, so the first Save on the General tab works. A new install defaults to the lower of 100 MB and your host's limit.
- BunnyCDN setup is now a guided step-by-step with screenshots, the settings use Bunny's own wording for each value, and the connection test checks the storage zone, the pull zone and the optional Account API Key one by one with a fix for each. The new Account API Key clears a removed or private photo from the CDN cache straight away.
- Public media is served from your CDN or as a plain file link, and everything else (members, friends, private, held, rejected) through signed links. Making a photo private or taking it down now deletes the copy the CDN really holds.
- How private media is protected: MediaVerse never hands out a plain file link for a photo that is not public, published and approved; members, friends, private, held and taken-down items are given signed links that expire. The stored file name itself is long and random, and the file is renamed when it is taken down or made private, but a web server will still answer a request for the exact stored name, so a link someone already saved keeps working until that rename happens. If you need signed-only delivery for every file, add `add_filter( 'mvs_direct_media_delivery', '__return_false' );`, which keeps every local file on the signed route.
- A member's Media tab shows and counts the same items for each viewer. Owners and moderators also see held uploads.
- Photos larger than 64 megapixels (or 20000 px on a side) are refused with a clear message instead of exhausting the server, and an image that carries a PHP tag in its metadata or after the image is refused on the upload, replace and avatar routes. Real photos are never refused for what their compressed pixels contain. Raise the limits with `mvs_max_image_pixels` and `mvs_max_image_side`.
- A cloud sync no longer records a CDN link for a photo size the CDN does not hold.

## Developers

- New filter `mvs_can_create_conversation` lets a host plugin refuse group creation. See [Hooks and filters](../developer-guide/hooks-filters.md).
- `mvs_message_content_check` now also runs for attachment-only messages, with an empty text.
- New filter `mvs_can_upload( $allowed, $user_id, $file, $args )` lets a host plugin refuse an upload, a replacement, an avatar or a chat attachment; return false or a WP_Error with your own sentence.
- A host plugin such as BuddyNext can use these seams to stop a suspended member. They do nothing until a host registers a callback.

## Pro

- The Pinterest feed sits on the theme background in dark mode.
- On the Instagram profile, Follow is a filled button, Following and Message have a visible outline, and the row wraps on a phone.
- A shortcode placed without its id shows editors a plain heading, where to find the id and an example.
- The `[mvs_pro_leaderboard]` shortcode keeps rows and names readable in dark mode.
