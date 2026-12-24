# Gutenberg Blocks

> **Included in Free** - This feature is available in the free version of MediaVerse.

MediaVerse registers **8** Gutenberg blocks. In the inserter, Media Upload, Media Grid, Media Player, Album Viewer and Explore Feed sit under **Media**, Member Photos under **MediaVerse**, and Media Stats under **Widgets**. PDF Viewer is not in the inserter (see below). All blocks use the WordPress Interactivity API for reactive front-end behavior without a separate JavaScript framework.

## Block List

![The block inserter in the page editor with the MediaVerse and MediaVerse Pro block groups](../images/block-inserter.webp)

| Block Name | Handle | Description |
|------------|--------|-------------|
| Media Upload | `mvs/media-upload` | Frontend file upload form with drag-and-drop |
| Media Grid | `mvs/media-grid` | Filterable, paginated media gallery grid |
| Media Player | `mvs/media-player` | Single-item audio/video player with controls |
| Album Viewer | `mvs/album-viewer` | Displays a single album's media in a grid |
| Member Photos | `mvs/member-photos` | Auto-detects the user (explicit `userId` → BuddyPress displayed user → post author → current user) and renders their media grid |
| PDF Viewer | `mvs/pdf-viewer` | Browser-native PDF embed using the `#view=FitH` URL fragment. Configurable height, optional toolbar, five distinct empty states |
| Media Stats | `mvs/media-stats` | Site-wide media statistics |
| Explore Feed | `mvs/explore-feed` | Infinite-scroll explore feed (all public media) with search autocomplete |

*Story Viewer is not in this list of 8. The block source and the server-side `StoryService` that used to ship here were relocated to Pro in 1.9.0 along with a complete Stories feature (create-flow toggle, viewer, REST API, view receipts). See [Stories (Pro)](../pro-features/stories.md).*

## Interactivity API Architecture

Each block ships with a `view.js` module registered via `wp_enqueue_script_module()`. Blocks communicate through shared state in the `mvs` interactivity store. The `shared-ui` module provides common utilities (REST fetching, nonce management) shared by all blocks.

## Using Blocks in Templates

All registered blocks can be used in Full Site Editing (FSE) templates, template parts, and block patterns. They are fully compatible with query blocks and block themes.

## Media Upload Block

**Block Settings:**
- Max Files per Upload (default: 10)
- Show Privacy Selector (default: on)

**Upload modal polish (1.2.0):**
- Preview tiles show the filename (truncated tastefully) and a per-tile remove (×) button.
- Audio files render with a dedicated audio fallback icon instead of a broken thumbnail.
- A row of eight popular tag pills appears below the tags input - click to append, no duplicates.

## Media Grid Block

![The Media Grid block in the editor with its Grid Settings panel: layout, columns, items per page and gap](../images/block-media-grid.webp)

**Block Settings:**
- Layout - site default (follows **MediaVerse > Settings > Display**), grid, justified rows or list; with MediaVerse Pro the Pro layouts are also offered
- Media Type Filter (image/video/audio/all)
- Category Filter
- Tag Filter
- Sort Order - `date`, `title`, `popular`, `views`, `reactions`, `random`
- Sort Direction - `asc` / `desc`
- User ID filter (`userId`) - restrict the grid to a single author
- Lightbox (default: on)
- Show pagination (default: on) - page links under the grid. Turn it off for a short strip, such as the latest uploads on a home page. Grids saved before this setting existed keep their page links. Two grids on one page turn their pages separately.
- Show Reactions (default: on)

Grid columns and pagination inherit from **MediaVerse > Settings > Display**.

**Narrow places:** the block follows its own width, not the screen. In a sidebar, widget area or narrow column (under about 420px wide) the tiles are square and use the Columns setting, up to three across. A grid placed in a widget area never shows page links, since a sidebar strip is a teaser; a narrow content column keeps them.

**Galleries (2.6.2):** Files uploaded together show as one tile with a badge counting the items the viewer may see. With a media type, category or tag filter set, the tile is fronted by its first matching item and the badge counts the matching items. See [Media Upload](media-upload.md#galleries-262).

**Sorting (1.2.0):** Most Popular and Most Reactions sorts join the `mvs_media_stats` table to rank by aggregate engagement. Random sort reshuffles each page load.

## Media Player Block

**Block Settings:**
- Media ID (required - use the picker to select)
- Autoplay (default: off)
- Loop (default: off)
- Show Download Button (default: off)

## Album Viewer Block

**Block Settings:**
- Album (select from a dropdown of your albums)
- Columns override
- Show Title / Show Description

## Story Viewer (Pro)

Stories moved to Pro in 1.9.0 as a complete feature: the `mvs/pro-stories` block (stories bar + fullscreen viewer), a create-from-the-bar upload tile, `mvs-pro/v1` REST routes, and view receipts. It is a Pro-registered block, not one of the 8 free blocks above. See [Stories (Pro)](../pro-features/stories.md) for the full reference.

## Document Blocks (Pro)

With Pro Documents on, two more blocks appear: **Document** (`mvs/pro-document-embed`, one document with its preview) and **Document List** (`mvs/pro-document-list`, a folder or filtered set as rows). Both check access for whoever is reading the page. See [Documents (Pro)](../pro-features/documents.md#blocks).

## Member Photos Block

The Member Photos block renders a single member's media grid. The block resolves the user automatically using a four-step fallback chain so the same block works in profile templates, member-specific pages, author archives, and BuddyPress profile tabs without per-page wiring.

**Resolution order:**
1. Explicit `userId` attribute on the block
2. BuddyPress displayed user (when on a BP profile)
3. Post author (when in a single-post context)
4. Current logged-in user

**Block Settings:**
- User ID (optional - leave empty to auto-detect)
- Media Type filter
- Items Per Page
- Show Header
- Show Actions

## PDF Viewer Block

The PDF Viewer block embeds a PDF using the browser's native viewer via the `#view=FitH` URL fragment - no third-party JS, no licensing concerns.

> **Note:** Since 2.6.3 the block is hidden from the inserter. The media library no longer accepts PDF uploads, and the block cannot show Pro Documents (they have their own viewer and sharing rules), so on a new site it has nothing to show. Pages that already use it keep working, and the `[mvs_pdf_viewer]` shortcode is unchanged. To share PDFs with members, use Documents (Pro).

**Block Settings:**
- Media ID (required - a PDF media item uploaded before PDF uploads were turned off)
- Height (200–1400 px, default 600)
- Show Toolbar (default: on)

**Empty states:** the block emits five distinct empty states - no media selected, wrong media type, missing file, access denied, and a generic fallback.

## Media Stats Block

**Block Settings:**
- Show Views (default: on)
- Show Downloads (default: on)
- Show Reactions (default: on)
- Show Top Media (default: on)
- Top Media Count (default: 5)

## Explore Feed Block

The Explore Feed block provides an infinite-scroll feed of all public media. Its settings are Layout (site default unless chosen), Columns, Items Per Page, Show Type Filters and Show Search. It supports URL-based filtering via `?mvs_tag=slug` and `?s=search-term` query parameters.

**Search autocomplete (1.2.0):** the search input now shows a type-ahead dropdown - top eight title matches, debounced 250 ms, full keyboard navigation (Arrow keys, Enter, Escape) and ARIA combobox semantics for screen reader users.

## Internal Interactivity modules (not blocks)

Four directories under `src/blocks/` carry a `block.json` but are **not** registered as editor blocks - `BlockRegistrar::BLOCKS` lists the eight above and nothing else. Each is an Interactivity API store that the plugin's templates bind to (enqueued as a script module via `wp_enqueue_script_module()`), which is how a page rendered by a shortcode still gets a fully reactive interface.

| Block | Purpose |
|---|---|
| `mvs/dashboard-view` | Dashboard store for the My Media, Albums and Favorites tabs |
| `mvs/explore-view` | Explore page tag-cloud store |
| `mvs/media-social` | Social interactions store for single media and album pages |
| `mvs/shared-ui` | Shared UI store - toasts, confirm dialogs, tag autocomplete |

Each declares `"supports": { "inserter": false }` in its `block.json`, and none of them is passed to `register_block_type()`, so none appears in the editor. You do not add these to a page and there is nothing to configure. They are listed here so that a `block.json` count of the source tree (12) is not mistaken for a registered-block count (8).

> **Do not remove these from a custom build.** The dashboard, explore and single-media templates bind to these stores by name. Dropping one leaves the matching interface inert - buttons render but nothing responds.
