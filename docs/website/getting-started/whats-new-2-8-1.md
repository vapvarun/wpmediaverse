# What's New in 2.8.1

MediaVerse 2.8.1 speaks all ten of its languages, lets owners turn comments off for one item, keeps a member's private photos out of shared feeds, and lets members withdraw from challenges and tournaments.

> **Included in Free** unless marked Pro. Paired with MediaVerse Pro 2.8.1 - install and test both together. Pro 2.8.1 requires Free 2.8.1.

## Members

- You are told when someone replies to your comment, on the MediaVerse bell and, with BuddyNext, on the BuddyNext bell. If the reply or a mention is deleted, its notification goes too.
- Your own **Only me** media no longer shows in Explore or the shared feeds. It stays on your profile and in My Media.
- The album page asks before a privacy change that would hide its photos or show them to more people, the same as **My Media > Albums**. On a BuddyNext space album, where each photo keeps its own privacy, there is nothing to warn about, so it does not ask. See [Albums](../features/albums.md).

## Site owners

- MediaVerse ships complete translations for German, Spanish, French, Italian, Japanese, Korean, Dutch, Brazilian Portuguese, Russian and Simplified Chinese. Set the site language under **Settings > General**. In wp-admin, each user's own **Language** in their profile wins over the site language, so set it to **Site Default** to follow the site.
- French translations load on the front end and in wp-admin, in the formal "vous".
- Turn comments off for a single item in its edit window (**Allow comments on this media**). The item then says "Comments are turned off for this item." and comments already posted stay visible.
- A `[mvs_gallery]` shortcode or Media Grid block with no layout set now uses the site's feed layout, the same as Explore. `layout="grid"` still forces the grid.
- A cloud-stored photo made private comes back to the site under a new file name, so its old public link stops working.
- With BuddyNext active, the battle invite and document share emails follow their switches under **MediaVerse > Settings > Emails**.

## Developers

- `GET /mvs/v1/app/config` carries `privacy_choices` (value and label) and `default_privacy`.
- Member responses (`/users/{id}`, `/users/search`, `/users/suggested`) carry `follow_requested`.
- Album responses carry `inherits_privacy`, `false` when the album's photos keep their own privacy (`mvs_album_inherit_privacy`).
- Community notification payloads for a reply or a mention carry the comment as `item_type` `comment` and `item_id`, and `mvs_community_notification_visible` answers for each comment.

## Pro

- Members can withdraw their own challenge entry while entries are open, freeing the slot for another photo. New route `DELETE /mvs-pro/v1/challenges/{id}/entries/{entry_id}` and action `mvs_challenge_entry_withdrawn`.
- Members can leave a tournament while registration is open, from the list card or the tournament page. Once the bracket has started, the page says why they cannot.
- A tournament match's photo panel lets a member upload a new photo, so a member with no photos can still compete.
- With BuddyNext active, a photo battle invite reaches the BuddyNext bell.
- The Instagram layout hides its comment box on an item with comments turned off, and a gallery with no layout draws the site's chosen feed layout, Stories bar included.
- MediaVerse Pro ships complete translations in the same ten languages.
