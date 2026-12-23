# Wbcom Abilities Standard (draft, updated 2026-12-23 against WP 7.2 core)

Goal: every Wbcom product registers what it offers once, on the WordPress core Abilities API. The core AI plugin's chat, MCP clients (MCP Adapter) and REST then use it, and no product builds its own chat, connector or AI screen.
Reference products: Reign, Wbcom Essential and Wbcom Demo Installer. The other Wbcom Collection products follow once the three pass QA.

## Rules
1. **Name:** `<product-slug>/<verb>-<noun>`.
   - Core enforces lowercase letters, digits and dashes, with exactly one slash.
   - Verbs: list, get, preview, create, update, apply, insert, build, finish, delete.
   - One category per product: slug = product slug, with a label and description, registered on `wp_abilities_api_categories_init` before any ability.
   - Pro adds to Free's category; it never registers its own.
2. **Exposure (core model, WP 7.2):**
   - Set `meta.public: true`. Core uses it to seed `show_in_rest`; MCP Adapter falls back to it when `mcp.public` is unset; the AI plugin reads it when `ai-workspace.public` is unset. All core abilities use `public: true` and nothing else.
   - Per-channel keys (`show_in_rest`, `mcp.public`, `ai-workspace.public`) only to switch one channel OFF.
   - The product filter (Listora pattern) decides `public`.
   - Site owners can already override any of it with core's `wp_register_ability_args` filter. Document it; don't build a settings screen for it.
3. **Annotations:** set all four explicitly, true to behaviour.
   - Core knows readonly, destructive and idempotent; each defaults to null, meaning "unknown".
   - `open_world` is read by MCP Adapter (`openWorldHint`) and the AI plugin. Core ignores it, but set it anyway.
   - An overwrite with no undo counts as destructive; `destructive: false` means additive only.
   - Anything that calls the network or an LLM counts as open_world.
   - **Never pick annotations to get a nicer HTTP method.**
4. **REST method follows the annotations (core `validate_request_method`):**
   - readonly gives GET;
   - destructive + idempotent gives DELETE;
   - everything else gives POST, including destructive but not idempotent.
   - GET and DELETE take input in the query string as `input[...]`; POST takes `{"input":{...}}` in a JSON body.
   - Every product's developer docs list the method for each ability (Reign c5fae4766 does this).
5. **Schemas:**
   - Input: `type: object`, `additionalProperties: false`, and `default: {}` when every field is optional, so a no-input call works (core get-site-info).
   - Output: a full schema with `required` keys. Core validates output on every run (`validate_output`), so an output that drifts from its schema is an error, not a warning.
   - Enums for fixed choices. No bare `object`. No free HTML unless it goes through the admin field's own sanitiser.
6. **Permission:**
   - A fixed capability goes in `required_capabilities` (core checks it before the callback, as core get-site-info and settings-get do).
   - `permission_callback` is only for checks that depend on the input: row-level checks such as edit_post on the given id (core content-query), and a field's own capability such as `unfiltered_html`.
   - Use the same capability as the matching admin screen. Test that a subscriber is refused.
7. **Let core do what core already does:**
   - Content: register our post types with `show_in_abilities` (7.2) so `core/content-query` lists courses, listings and jobs. Then no `<product>/list-<cpt>` duplicate.
   - Settings: register real options with `register_setting( ..., show_in_abilities )` so `core/settings-get` covers them. Product abilities cover only what core can't: theme mods, custom tables, composite actions.
   - No duplicates of core abilities (site, user, environment info, users and content query, settings-get) or of the AI plugin's (search, read bodies, find admin screens).
8. **One door:** an ability runs the same service as the REST route and the WP-CLI command, either through `rest_do_request` or a shared service class (BuddyNext Registry and WP Sell Services `register_route_ability()` patterns). It never writes models directly beside a REST route that does the same job.
9. **Reads first:** every product ships list/get/preview reads. Those are what reach the AI chat.
10. **Safe writes:**
    - return the old and new values;
    - accept `dry_run`;
    - destructive writes need an explicit `confirm`;
    - consent inputs are never defaulted;
    - batches are all-or-nothing (Reign update-settings);
    - long jobs use start + step abilities, never one blocking call;
    - content writes save a revision first.
11. **Logging and policy use core hooks, never our own layer:**
    - audit logging: `wp_after_execute_ability`;
    - blocking or policy: `wp_ability_permission_result` / `wp_pre_execute_ability`;
    - input normalisation: `wp_ability_normalize_input`.
    - Products add no audit table or permission framework of their own for abilities.
12. **Coverage comes from the product's own registry** (Customizer fields, block catalog, providers, REST routes), never a hand-kept list.
13. **Capability gates are not abilities.** Gate tokens with a no-op execute (MediaVerse, WP Career Board) become capabilities or real actions.
14. **One helper per product** for meta, category and permission, the same shape across products. Reign and Essential each keep one copy, because they install independently.
15. **Tests per product:**
    - MCP from Claude Code;
    - the AI chat with its switch on locally (`wpai_workspace_tool_admission_enabled`);
    - REST with the right method per ability (GET, DELETE or POST);
    - subscriber and bad-input refusals;
    - the dry run leaves the site unchanged;
    - upgrade from the last release with saved data unchanged;
    - live HTTPS with an application password.
    - **every write is run for real (not only as a dry run) over REST and over MCP, never only through WP-CLI or `wp eval`.** WP-CLI loads wp-admin includes that REST and MCP requests do not, so a call to an admin-only function (for example `wp_check_post_lock()`) passes in CLI and fatals for every AI client.
16. **Admin-only functions:** before calling a function from `wp-admin/includes/*`, guard on that exact function and require its file (`if ( ! function_exists( 'wp_check_post_lock' ) ) require_once ABSPATH . 'wp-admin/includes/post.php';`). Never guard on a different function: core moves functions between files (WP 7.2 moved `use_block_editor_for_post_type()` into wp-includes).
18. **Choice fields are checked against their own choices.** A select, radio or page dropdown only accepts a value from its list (a published page or 0 for page pickers; an existing menu for menu locations). One check serves every route to the same setting, so a bulk settings ability can never skip the check a dedicated ability makes.
19. **Coverage follows the admin screen (owner, 2026-12-23):** every option the owner can set in the product's admin is available to AI tools, behind the same capability as that screen (for example `unfiltered_html` for custom JS, `edit_css` for custom CSS).
20. **Admin only (owner, 2026-12-23).** Abilities are the site owner's setup and management surface, used by the admin, the Demo Installer (central command) and the admin's AI assistant. Every ability requires the capability of the plugin's own admin screen (`manage_options` or the product's manage capability, for example `manage_listora_settings`), declared in `required_capabilities`. There are no member, guest or "my-" abilities (my-profile, my-subscriptions, enroll-me, book-appointment...). Member and visitor actions stay on the plugin's REST routes and screens; mobile apps use REST. An admin ability that acts for a member takes an explicit `user_id` (for example the installer seeding as a sample person) and is still admin-only. Reads that return member data are allowed because the caller is an admin, and `public` stays true so the admin's AI and MCP clients can use them; the capability check is what protects them. Tests: a subscriber, an author and an editor without the product capability are all refused on every ability.
17. **No PHP notices on any input.** Test with WP_DEBUG and WP_DEBUG_LOG on, and require an empty debug.log after the test run. Customizer choices can be arrays (image choices), not only strings.

## How WordPress defines it (reference, WP 7.2 core, MCP Adapter 0.7.4, AI plugin 1.6.0)
- `wp_register_ability( $name, $args )`:
  - required: label, description, category, execute_callback;
  - permission_callback is required unless `required_capabilities` is set;
  - optional: input_schema, output_schema, meta (annotations, public, show_in_rest), ability_class (a custom subclass of WP_Ability).
- Execution order in `WP_Ability::execute()`:
  1. `wp_ability_invoked`;
  2. normalize input (filter);
  3. validate input (filter);
  4. required_capabilities, then permission_callback (filter `wp_ability_permission_result`);
  5. `wp_pre_execute_ability`, which can short-circuit;
  6. `wp_before_execute_ability`;
  7. execute (filter `wp_ability_execute_result`);
  8. validate output (filter);
  9. `wp_after_execute_ability`.
- Core abilities: core/get-site-info and core/settings-get (manage_options), core/get-user-info, core/get-environment-info (view_site_health_checks), core/users-query, core/content-query (row-level checks). All are readonly, all `public: true`.
- MCP Adapter:
  - exposes an ability when `mcp.public` is set, else when `public === true`; a malformed `mcp` value fails closed;
  - `mcp.type` is tool, resource or prompt (default tool);
  - annotations map to readOnlyHint, destructiveHint, idempotentHint and openWorldHint.
- AI plugin chat:
  - admits only abilities that are public, readonly, destructive:false and open_world:false;
  - the release switch is off until WordPress/ai #354;
  - core info and user abilities are never admitted;
  - writes go through proposal kinds, which are @internal for now.
