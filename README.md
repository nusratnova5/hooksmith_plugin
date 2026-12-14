# Hooksmith (developer notes)

Code snippets for WordPress: PHP, CSS, JS and HTML snippets compiled to integrity-checked PHP files and run at chosen hooks, with automatic isolation of failing snippets. v0.1.0 is an internal milestone.

## How it works

- `includes/class-store.php`: the `{prefix}hksm_snippets` table, CRUD, and the autoloaded `hksm_manifest` option (only what the runtime needs, no code). A missing or damaged manifest (after a database restore, say) is rebuilt on the next request.
- `includes/class-compiler.php`: every snippet becomes `uploads/hooksmith/{id}-{hash12}.php`. PHP code is wrapped in a closure and syntax-checked by including a temp file. Other types are exported as inert strings. Writes are atomic. Bump `Compiler::VERSION` whenever the generated file changes: every snippet is then recompiled on the next `admin_init`. `test_compiled_output_is_pinned_to_the_compiler_version` fails when the output changes without a bump; record the new hash under the new version.
- `includes/class-runner.php`: runs when the plugin file loads. Verifies each file's SHA-256 (restores tampered or missing files from the DB; a snippet whose code no longer compiles is switched off instead of retried on every request), attaches placements, and isolates errors. `\Error` and fatals disable a snippet (including a fatal in another file whose stack trace leads back to a snippet); `\Exception` is only recorded.
- `includes/class-snippets.php`: validating, saving, duplicating and deleting snippets, and their history. `class-bulk.php`, `class-transfer.php` and `class-folders.php` do what their names say.
- `includes/class-revisions.php`: the `{prefix}hksm_revisions` table. `Snippets::save()` keeps the newest 20 versions (code, type, placements, author, time) of each snippet; the History box under the editor reads them. Never read on the front end.
- `includes/class-conditions.php`: a snippet's conditions (Where, Who, Specific pages, Specific URLs). Saved as a JSON column and checked on save (`Snippets::save()`); copied in compact form into the manifest only for snippets that have them, and checked in memory inside each hook, shortcode and CSS/JS group callback. A check that fails for any reason doesn't match: the snippet doesn't run and gets one warning. Export carries pages by post type and path, never by id.
- `includes/class-admin.php`: the menu, assets and notices, and which screen to show.
- `includes/class-actions.php`: everything that changes data. Every action checks the capability and a nonce, then redirects (Post/Redirect/Get).
- `includes/class-list-table.php`, `class-form.php`, `class-screens.php`: the list, the add/edit form, and the Folders and Import screens.
- `assets/js/admin.js`, `assets/css/admin.css`: jQuery for the code editor, placement rows, page search, confirmations, the unsaved-changes warning and the draft copy.

Front-end requests run no database queries: the manifest is autoloaded and files are opcache-cached.

## CSS and JS as files

A CSS or JS snippet can load as a linked file (Output: File) instead of printing inline. The files are in `uploads/hooksmith-assets/`, named `<snippet id>-<content hash>.css|js`, so each version has its own URL. The newest 5 versions per snippet are kept. The files are public whatever the snippet's conditions say. If a file can't be written, the code prints inline.

Hooksmith writes no PHP there, and its `.htaccess` blocks every other file on Apache and LiteSpeed. nginx and Caddy ignore `.htaccess`, so block PHP there in the server configuration. nginx, above the PHP `location`:

```nginx
location ~* /hooksmith-assets/.*\.(php|phtml|phar) {
    deny all;
}
```

Caddy, inside the site block:

```caddy
@hooksmith_php path_regexp /hooksmith-assets/.*\.(php|phtml|phar)
respond @hooksmith_php 403
```

## Screens

| Screen (`admin.php?page=`) | What it does |
|---|---|
| `hooksmith` | The list: filters, search, sorting, on/off, bulk actions, export, the Safe Mode link. With `&id=` it edits one snippet and shows its history |
| `hooksmith-new` | Add a snippet |
| `hooksmith-folders` | Add, rename and delete folders |
| `hooksmith-import` | Upload an export file, pick snippets, import them switched off |

## Setup

Requirements: PHP 8.3+, WordPress 6.6+, and the PHP extensions tokenizer and mbstring.

There is nothing to install or build: copy the folder into `wp-content/plugins` and activate it. The JavaScript and CSS are written by hand and served as they are.

The tests and code checkers live in a separate folder, `hooksmith-tests`, outside the plugin.

## Changes in Phase 2c (read before upgrading)

### Breaking: a PHP snippet's return value now counts

Until 2c, a snippet's return value on a hook was thrown away. Now any value other than `null` replaces the filtered value.

| Snippet on a filter hook ends with | Before 2c | From 2c |
|---|---|---|
| No `return`, `return;`, `return null;` | Value unchanged | Value unchanged |
| `return $args[0];` | Value unchanged | Value unchanged |
| `return false;` | Value unchanged | **Value becomes `false`.** On `the_content` or `the_title` the text disappears; on a boolean filter such as `comments_open` the answer becomes "no" |
| `return true;` / `return 1;` / `return '';` / `return array();` | Value unchanged | **Value replaced** by that value |
| `return $new_value;` | Value unchanged (the bug) | Value replaced (the fix) |

A typical case that breaks:

```php
// Custom hook: the_content
if ( ! is_single() ) {
    return false;   // Meant "do nothing here". From 2c: content is blank on every other page.
}
return $args[0] . '<p>Thanks for reading.</p>';
```

Fix: use `return;` or `return $args[0];` instead of `return false;`. To return `null` on purpose, call `add_filter()` from a Plugins loaded snippet.

On upgrade, every existing PHP snippet that returns a value at its own level and has a hook or shortcode placement gets a "Review" note (`returns_value`). The snippet keeps running with the new behaviour; saving it clears the note.

### Other changes

- **Shortcodes:** PHP shortcode snippets get `$atts`, `$content` and `$tag`, exactly as WordPress passes them. They can `echo` or `return` their output; echoed output comes first. An array or object return adds nothing and is recorded as a warning.
- **Root runs first:** Hooksmith keeps itself first in each site's `active_plugins`, so Root snippets run before other plugins load. Other plugins' functions aren't available there yet: use Plugins loaded for that. Network-active plugins and mu-plugins always load earlier. `active_sitewide_plugins` is never changed.
- **Warnings are recorded:** the first warning, notice or deprecation a snippet raises in a request is shown on the snippet, which stays on. The same warning again causes no database write. Every error still reaches any error handler installed before Hooksmith, unchanged.
- **Save rules:**
  - CSS, JS and HTML can't be placed on hooks that run before the page prints (`init`, `wp_loaded`, `template_redirect`, `wp_ajax_*`, `rest_*` and others; the list is `Snippets::NON_OUTPUT_HOOKS`).
  - A shortcode name that WordPress, the theme or another plugin registered is refused.
  - Duplicate placements are merged.
  - One pasted `<style>`/`<script>` wrapper is removed; a wrapper with attributes that would be lost is refused.
  - Turning a snippet off is never refused by these rules.
- **Upgrade:** compiled files move to format 2 on the first admin page load. Nothing is switched off and no code or placement is changed. Snippets that need a look get a "Review" note (option `hksm_review`).
- **New options:** `hksm_disabled_ids` (autoloaded, the switched-off list for admin notices) and `hksm_review` (not autoloaded). Both are removed on uninstall.
- **Requirements:** PHP 8.3+ and the tokenizer and mbstring extensions; activation stops with a message when one is missing.

## Safe Mode

Safe Mode stops every snippet from running, without needing to log in. Turn it on in either of these ways:

- **Secret link:** any URL with `?hksm_safe_mode=<key>`. The admin page shows the link with Copy and Regenerate buttons. A valid key sets an HttpOnly, SameSite=Lax cookie for one hour (an HMAC of the key, never the key), so you can browse wp-admin and fix things. `?hksm_safe_mode=off` clears it. When a snippet causes a fatal error, admins also see this link on WordPress's error page (nobody else does).
- **Constant:** add `define( 'HKSM_SAFE_MODE', true );` to `wp-config.php`.

Snippets also never run on Hooksmith's own admin pages, so a broken snippet can't break the editor used to fix it.

If you've lost the link, the key is the `hksm_safe_mode_key` option. Use the constant instead if you can't reach the database.

## Known limits (v1)

- Conditions are execution filters, not security boundaries. Front end only and Admin only both match requests through `admin-ajax.php`, and Logged in only says that some user is logged in. A snippet that handles AJAX actions, forms or other sensitive requests must still check capabilities and nonces itself.
- Logged in / Logged out output can be cached by a full-page cache and shown to the wrong visitors; the editor warns about this but can't detect a cache. Snippets whose own code varies by visitor have the same risk.
- Under WP-CLI, Where conditions match neither front end nor admin. This is not covered by an automated test (the test runner can't define `WP_CLI` in a separate process).
- PHP snippets run inside a closure. `namespace`, `use` imports and `declare` are rejected on save.
- Top-level named functions, classes, interfaces, traits and enums in a PHP snippet are declared once per request, even when the snippet runs on a hook that fires many times. A name that clashes with other code is still a fatal on the first run, and isolation disables the snippet. Declarations inside braces (for example `if ( ... ) { function x() {} }`) are left as written. The variable `$hksm_declared` is reserved for this.
- Saving an enabled PHP snippet rejects a function or class name that already exists or that another enabled snippet declares. A declaration counts as guarded when it sits in braces, after a brace-less `if`/`else`, in an `if: ... endif;` block, or after an early return whose condition checks that same name: `if ( function_exists( 'x' ) ) return;` (or `{ ...; return; }`), with one positive `function_exists()`, `class_exists()`, `interface_exists()`, `trait_exists()` or `enum_exists()` call and a literal name, or several joined by `||`. Any other early return, such as `if ( is_admin() ) return;`, guards nothing. Names that exist only in some requests (loaded lazily by another plugin, or by a class autoloader) are not seen.
- If an upgrade recompile ends the request with a fatal PHP cannot catch, that admin page shows the error once; the snippet keeps its previous file and the next page load finishes the upgrade without it.
- Manifest rebuilds take turns on a MySQL user lock (`GET_LOCK`), which only works within one database server. On Galera clusters the lock covers one node, the SQLite Database Integration plugin treats it as a no-op, and Percona XtraDB Cluster's default strict mode rejects it. In each case the rebuild runs without the lock (silently, as before the lock existed), so two rebuilds at the same moment can still leave the older list. It then stays until the next rebuild (any save, switch or automatic disable), and a snippet switched off in that moment may keep running until then; saving any snippet fixes it.
- On a front-end fatal after output has started (or when `display_errors` is on), WordPress shows no error page. Hooksmith's shutdown fallback still disables the snippet, and the next request is clean.
