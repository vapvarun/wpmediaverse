# Media Upload

> **Free + Pro** - Core functionality is included free. Features marked with **(Pro)** require MediaVerse Pro.

Share photos, videos, and audio with your community - no admin access needed, straight from any page on your site.

## What You Can Do

- Drag and drop files directly onto the upload zone
- Paste an image from your clipboard to upload instantly
- Select multiple files at once for bulk upload
- Set a title, description, and tags for each file before submitting
- Choose who can see each file: public, members only, friends, or private
- Upload JPEG, PNG, GIF, WebP and HEIC images; MP4 and WebM videos; MP3, OGG and M4A audio

## How It Works (for Users)

1. Go to the upload page your site administrator set up (often `/upload/` or `/media/upload/`)
2. Drag your files onto the upload zone, or click **Browse** to pick files from your device
3. To paste a screenshot or copied image, click inside the upload zone and press Ctrl+V (Cmd+V on Mac)
4. For each file, enter a title and optional tags. Select a privacy level from the dropdown
5. Click **Upload** - a progress bar shows each file uploading
6. When finished, your files appear in your media dashboard and your profile page
7. Find all your uploads anytime under **My Media** or your profile's Media tab

![Upload Media page with the drag-and-drop area and the privacy selector](../images/upload-page.webp)

## For Site Owners

1. Go to **MediaVerse > Settings > General** and confirm the allowed file types match what your community needs
2. Add the upload form to any page: in the block editor, insert the **Media Upload** block; in the classic editor, add `[mvs_upload]`
3. Set the default privacy level and maximum file size for your site
4. Keep **Remove location from photos** on (it is on by default) to strip GPS coordinates from photos before storage
5. Users see the upload form immediately on that page when logged in

## Supported File Formats

| Type | Formats |
|------|---------|
| Images | JPEG, PNG, GIF, WebP, HEIC (saved as JPEG) |
| Video | MP4, WebM |
| Audio | MP3 (MPEG), OGG, M4A |

Customize allowed types in **MediaVerse > Settings > General**.

## Upload Settings

These are on **MediaVerse > Settings > General**.

| Setting | What it does | Default |
|---------|--------------|---------|
| Max Upload Size | Largest single file a member can upload. | 100 MB |
| Fair-use storage limit per member (MB) | Total storage one member can use, across all file types. You can give one member a different limit on their user profile. Administrators are never limited. | 0 (no limit) |
| Allowed File Types | The image, video and audio formats members can upload. | JPEG, PNG, GIF, WebP, MP4, WebM, MP3, OGG |
| Who can upload media | Roles that can upload. Administrators can always upload. Unticking a role deletes nothing. | - |
| Default Privacy Level | Privacy given to new uploads: Public, Members Only, Followers, Friends (with BuddyPress friends) or Private. | Public (Members Only on a private community) |
| Allow Users to Set Privacy | Lets members pick the privacy of each upload. When off, every upload uses the default. | On |
| Duplicate Detection | What happens when a member uploads a file that already exists: Warn (allow upload), Block the upload, or Allow (no check). | Warn |
| Remove location from photos | Removes GPS position from new JPEG, PNG and WebP uploads. | On |

## Upload Modal (1.9.0, 2.0.0)

The upload modal no longer asks you to pick a media type tab first - drop in an image, video, or audio file and MediaVerse auto-detects the type (1.9.0).

When uploading into an album, you can create a brand-new album right from the upload modal instead of leaving to create one first, then switching back to upload into it (2.0.0).

Since 2.6.1 you can pick several videos or audio files at once and they upload together, and a progress bar shows how much of each file has been sent.

While you type in **Tags**, the modal shows "Matching tags" pills that complete the word you are typing. The full upload page shows the picked file's thumbnail and name.

MP4 files that iPhones and some editors brand as M4V upload like any other MP4.

## Galleries (2.6.2)

Several files uploaded together form a gallery. Explore, the Media Grid block, the feeds and the BuddyPress profile and group tabs show one tile per gallery, with a badge that counts the items you are allowed to see.

- The tile stays in the list when its first item is private or deleted. The next item you can see fronts it.
- Under a filter (Explore > Videos, a tag, a category or a search), the gallery is one tile fronted by its first matching item. The badge counts the matching items, and the lightbox steps through those.
- The lightbox shows each item's own reactions and comments.

## Bulk Album Upload (1.2.0)

When uploading multiple files at once into an album, MediaVerse now creates **one** activity entry for the whole batch ("Varun uploaded 3 photos to album Portrait Series") with a thumbnail grid, instead of one separate activity per file. Single-file uploads and ad-hoc photo posts retain their existing per-post behaviour.

## Per-Media Edit Modal (1.2.0)

The settings cog on dashboard cards now opens a prefilled edit modal - change title, description, privacy level, and per-media **Allow Downloads** in place. Save updates the row live without a page reload. The matching `PUT /mvs/v1/media/{id}` REST endpoint accepts an `allow_download` boolean.

Editing a media item looks and works the same everywhere: on its own page (a panel under the photo), from My Media, from the lightbox and from a BuddyPress media tab. The form has the title, description, tags (type a tag and press Enter, or pick a suggestion), privacy, the option to update the URL slug, the download switch and **Replace File**. A photo in an album shows that its privacy follows the album. If a save fails the message appears in the form and nothing you typed is lost.

On a site that stores media in cloud storage, **Replace File** removes the old file from your server at once; its cloud copy and CDN cache are cleared by a background job a few moments later, so the old CDN link can keep working until that job runs.

When you change the title, the URL slug stays stable by default. Tick the new **Update URL slug** checkbox if you want the slug regenerated from the new title - the page redirects to the new URL automatically so existing tabs and bookmarks don't 404.

## What Happens After Upload

- Thumbnails are generated automatically for images and videos (videos: a poster is taken from the embedded cover atom (getID3); cover-less videos use a default poster)
- EXIF GPS data is stripped from JPEG files (other metadata like camera model is kept)
- A SHA-256 hash is computed to detect duplicate files
- If AI moderation is enabled, the file is queued for automatic review
- BuddyPress activity is recorded if BuddyPress is active on your site

## Adding the Upload Form

**Gutenberg Block:** Add the **Media Upload** block to any page or post.

**Shortcode:**
```
[mvs_upload]
[mvs_upload max_files="5" show_privacy="true"]
```

| Attribute | Default | Description |
|-----------|---------|-------------|
| `max_files` | `10` | Maximum number of files the user can upload at once |
| `show_privacy` | `true` | Whether to show the privacy level selector |

## Upload Validation

Every upload goes through these checks in order:

1. **MIME type check** - file content is inspected (not just the extension) against your allowed types list.
2. **File size check** - measured server-side against `mvs_max_upload_size` (default 100 MB).
3. **Duplicate detection** - computes a SHA-256 hash and compares against existing uploads. Behavior depends on your **Duplicate Detection** setting (warn, skip, or allow).
4. **Extension block list** - blocks PHP, shell, and other executable extensions even if the MIME passes.
5. **Double extension block** - rejects filenames like `photo.php.jpg`.
6. **Storage limit** - refuses the upload if it would take the member over their fair-use storage limit (when one is set).

## EXIF Stripping

When **Remove location from photos** is enabled (default), the GPS position is removed from uploaded photos before storage. Other details (camera model, focal length, photo credits) are kept.

## Storage Path

Files are stored at:

```
wp-content/uploads/wpmediaverse/YYYY/MM/filename.ext
```

WordPress's `wp_unique_filename()` prevents filename collisions.

## Programmatic Upload

Use the `UploadService` to upload files from code:

```php
$upload_service = WPMediaVerse\Core\Plugin::container()->get( 'upload' );

$result = $upload_service->handle(
    $_FILES['my_file'],
    get_current_user_id(),
    array(
        'title'       => 'My File',
        'privacy'     => 'public',
        'description' => 'Optional description',
    )
);

if ( is_wp_error( $result ) ) {
    // Handle error.
} else {
    $media_id = $result; // int - new mvs_media post ID.
}
```

## Actions Fired During Upload

- `mvs_before_media_insert` - fires before the `mvs_media` post is created.
- `mvs_before_upload_form` - fires before the upload form HTML is rendered.
- `mvs_media_uploaded` - fires after the post is created and indexed. Passes `$media_id` (int), an array of file metadata (`file_url`, `file_path`, `file_size`, `file_type`, `file_hash`, `media_type`, `privacy`, etc.), `$user_id` (int), and `$media_type` (string).

## Media Metadata

Media metadata is stored in MediaVerse's own `mvs_media_meta` table (keyed by media ID), not in WordPress post meta. Access it through the `MediaRepository` (`->get( $media_id, $key )`). Common keys:

| Meta Key | Type | Description |
|----------|------|-------------|
| `file_url` | string | Public URL of the stored file |
| `file_path` | string | Relative storage path |
| `media_type` | string | `image`, `video`, `audio`, or `document` |
| `file_type` | string | Full MIME type (e.g., `image/jpeg`) |
| `file_size` | int | File size in bytes |
| `privacy` | string | Privacy level (see Privacy & Access Control) |
| `file_hash` | string | SHA-256 hash for duplicate detection |
| `group_id` | int | BuddyPress group ID (for group privacy) |
