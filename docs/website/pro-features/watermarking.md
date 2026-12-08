# Watermarking

> **PRO** - Requires MediaVerse Pro. This feature is not in the free plugin.

MediaVerse Pro stamps a text, logo, or combined watermark onto uploaded images using PHP's GD library, so your brand or credit travels with every photo members share.

![Image Watermarking setting on the Storage tab](../images/settings-watermark.webp)

## How it works (read this first)

The watermark is **baked into the image at upload time** - it is composited directly onto the stored file, so **everyone who views the image sees it**, on the page, in the feed, and in any download.

Because of that, three things are important to understand before you turn it on:

- **It is permanent.** The watermark alters the stored image. There is no separate "clean" copy kept, and no un-watermark step. Turning the setting off later does not remove the watermark from images that were already uploaded.
- **It applies to new uploads only.** Existing media is not re-stamped, and changing the text, logo, position, or opacity later only affects images uploaded after the change.
- **Images only.** Video and audio are never watermarked.

If you need the original files kept pristine, do not enable watermarking - keep your own unwatermarked copies before uploading.

## Requirements

- PHP GD extension enabled (verify with `phpinfo()` - look for the `gd` section). If GD is unavailable the watermark is not applied and the failure is recorded on **Tools > MediaVerse Logs**.
- For logo watermarks: a PNG file with a transparent background is recommended.

## Enabling watermarks

Go to **MediaVerse > Settings > Storage**, find the **Image Watermarking** section, and configure the options below. (Before 2.6.0 these were on the Display tab.)

| Option | Option Key | Default | Description |
|--------|-----------|---------|-------------|
| Enable Watermark | `mvs_watermark_enabled` | `0` | Stamp a watermark onto uploaded images |
| Apply to | `mvs_watermark_apply` | `all` | `all` = every uploaded image; `roles` = only images uploaded by the roles selected below |
| Watermark uploads from | `mvs_watermark_roles` | (none) | The uploader roles to watermark. Only used when **Apply to** is `roles`; with none selected, nothing is watermarked |
| Watermark Type | `mvs_watermark_type` | `text` | **Text** overlays a text string, **Image (logo)** overlays a logo, **Logo + text** stamps the logo and the `@username` text in opposite corners |
| Watermark Text | `mvs_watermark_text` | site title | The text to overlay (used when type is `text`); defaults to your site name. Supports the `{site}` and `{username}` tokens |
| Watermark Image | `mvs_watermark_image_id` | `0` | WordPress attachment ID of the logo image (used when type is `image`) |
| Position | `mvs_watermark_position` | `bottom-right` | Where on the image to place the watermark |
| Opacity (%) | `mvs_watermark_opacity` | `40` | Watermark opacity, 0 (transparent) to 100 (opaque) |
| Logo size (% of image width) | `mvs_watermark_logo_size` | `20` | How wide the logo is compared with the photo, 5 to 50 (used when type is `image` or `both`) |
| Text Size | `mvs_watermark_font_size` | `24` | Base size for text watermarks, calibrated for an image about 1000px wide; scales with the image |
| Text Color | `mvs_watermark_color` | `#ffffff` | Hex colour for text watermarks |

## Who gets watermarked

Watermarking is controlled by **Apply to**, not by a photo's privacy level:

- **All uploads** (`all`, the default) - every image any member uploads is watermarked.
- **Uploads from selected roles** (`roles`) - only images uploaded by the roles you tick under **Watermark uploads from** are watermarked. If you choose this and tick no roles, nothing is watermarked (the settings screen warns you when that happens).

## Watermark positions

| Value | Location |
|-------|----------|
| `top-left` | Top-left corner with padding |
| `top-right` | Top-right corner with padding |
| `center` | Centred on the image |
| `bottom-left` | Bottom-left corner with padding |
| `bottom-right` | Bottom-right corner with padding (default) |
| `tile` | Repeated across the whole image (labelled **Tiled** on the screen) |

## Text watermarks

When **Watermark Type** is **Text**, MediaVerse Pro renders the string in **Watermark Text**. Two tokens are supported:

- `{site}` - your site name.
- `{username}` - the uploader's public handle (their `user_nicename`, e.g. `@jane`). It never uses the WordPress login name.

The text size comes from **Text Size** and scales with the image so it stays proportional on any photo. When a TrueType font is available it is measured for accurate placement; otherwise the built-in GD bitmap font is used. Supply your own TTF with the `mvs_watermark_font_path` filter:

```php
add_filter( 'mvs_watermark_font_path', function ( $path, $config ) {
    return '/path/to/your-font.ttf';
}, 10, 2 );
```

## Logo watermarks

When **Watermark Type** is **Image (logo)**, select an image from your WordPress Media Library using the **Watermark Image** field (its attachment ID is stored in `mvs_watermark_image_id`). MediaVerse Pro scales the logo to the **Logo size** share of the base image width (20% by default, 5 to 50) before compositing. A PNG with a transparent background is recommended: its transparent areas stay transparent at every opacity, so a round logo prints as a round logo, not inside a box.

## Both (logo and text)

When **Watermark Type** is **Logo + text**, MediaVerse Pro stamps the logo watermark and the `@username` text watermark together, placed in opposite corners so they do not overlap. With the Center or Tiled position there is no opposite corner, so the text goes bottom-left. With no logo image selected, the logo is skipped. Both draws use the same opacity, font, and image settings described above.

## For developers

The stamp is applied by Pro's `Watermarker` through the `mvs_watermark_stamp_file` filter, fired by the free plugin's upload pipeline on each new image before its thumbnails and WebP/AVIF variants are generated - so every derived size inherits the mark from a single draw.

To disable watermarking programmatically (for example on a staging site) without changing the stored setting, filter `mvs_watermark_enabled`:

```php
add_filter( 'mvs_watermark_enabled', '__return_false' );
```
