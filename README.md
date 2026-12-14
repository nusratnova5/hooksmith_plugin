# Hooksmith (developer notes)

Code snippets for WordPress: PHP, CSS, JS and HTML snippets compiled to integrity-checked PHP files and run at chosen hooks, with automatic isolation of failing snippets. v0.1.0 is an internal milestone.

## How it works

- `includes/class-store.php`: the `{prefix}hksm_snippets` table, CRUD, and the autoloaded `hksm_manifest` option (only what the runtime needs, no code). A missing or damaged manifest (after a database restore, say) is rebuilt on the next request.
- `includes/class-compiler.php`: every snippet becomes `uploads/hooksmith/{id}-{hash12}.php`. PHP code is wrapped in a closure and syntax-checked by including a temp file. Other types are exported as inert strings. Writes are atomic. Bump `Compiler::VERSION` whenever the generated file changes: every snippet is then recompiled on the next `admin_init`. `test_compiled_output_is_pinned_to_the_compiler_version` fails when the output changes without a bump; record the new hash under the new version.
- `includes/class-runner.php`: runs when the plugin file loads. Verifies each file's SHA-256 (restores tampered or missing files from the DB; a snippet whose code no longer compiles is switched off instead of retried on every request), attaches placements, and isolates errors. `\Error` and fatals disable a snippet (including a fatal in another file whose stack trace leads back to a snippet); `\Exception` is only recorded.
- `includes/class-snippets.php`: validating, saving, duplicating and deleting snippets, and their history. `class-bulk.php`, `class-transfer.php` and `class-folders.php` do what their names say.
- `includes/class-revisions.php`: the `{prefix}hksm_revisions` table. `Snippets::save()` keeps the newest 20 versions (code, type, placements, author, time) of each snippet; the History box under the editor reads them. Never read on the front end.
- `includes/class-conditions.php`, `class-rules.php`: a snippet's conditions. Conditions handles the groups, Rules one kind of rule at a time. Saved as a JSON column and checked on save (`Snippets::save()`); copied in compact form into the manifest only for snippets that have them, and checked in memory inside each hook, shortcode and CSS/JS group callback. A check that fails for any reason doesn't match. `class-conditions-box.php` is the editor box. See Conditions below.
- `includes/class-condition-code.php`: custom PHP rules, each compiled to `uploads/hooksmith/c{id}-{hash12}.php` and checked by hash before it runs.
- `includes/class-admin.php`: the menu, assets and notices, and which screen to show.
- `includes/class-actions.php`: everything that changes data. Every action checks the capability and a nonce, then redirects (Post/Redirect/Get).
- `includes/class-list-table.php`, `class-form.php`, `class-screens.php`: the list, the add/edit form, and the Folders and Import screens.
- `assets/js/admin.js`, `assets/css/admin.css`: jQuery for the code editor, placement rows, page, term and user search, condition groups, confirmations, the unsaved-changes warning and the draft copy.

Front-end requests run no database queries: the manifest is autoloaded and files are opcache-cached.

## Conditions

A snippet's conditions are a list of groups. It runs when **any** group matches, and a group matches when **all** its rules do. Without groups it runs wherever its placements run. Limits: 10 groups, 10 rules in a group, 100 items in a list, 50 URL rules of 200 characters.

| Rule | Operators | Matches |
|---|---|---|
| Where | is, is not | Front end or admin. AJAX counts as both |
| Login status | is | Logged in or logged out |
| User, User role | is, is not | The chosen users or roles |
| Page, Page parent | is, is not | The viewed page, or its direct parent |
| Post type | is, is not | The viewed post's type |
| Taxonomy term | is, is not | The viewed post has one of the terms (not their child terms) |
| URL | is, is not | The request path; `*` matches anything |
| Device | is | Mobile (which includes tablets, as `wp_is_mobile()` does) or desktop |
| Time | is, is not | From a time up to, not including, another, in the site's timezone. May cross midnight |
| Day of week | is, is not | In the site's timezone |
| PHP code | is | The code returns something truthy |

**A rule that can't be checked fails, with "is" and with "is not".** That covers: visitor rules before WordPress knows the visitor; content rules in the admin, AJAX, REST, cron, WP-CLI or before `wp`; a value an import didn't find on this site; a taxonomy whose plugin is off; damaged stored conditions.

On the front end an archive, search or 404 page views no post. There a content rule's "is" fails and "is not" passes, so "everywhere except the Contact page" includes archives.

**PHP rules** are function bodies: `return current_user_can( 'edit_posts' );`. They run each time the snippet would run, after the group's cheaper rules passed. What they print is thrown away, except while PHP's output buffers are being flushed (in WordPress's page filter, or at shutdown while one is still open), where opening a buffer to catch it is not possible. They can't declare functions or classes, at most 5 per snippet and 10 KB each. An error is recorded against the snippet ("In a PHP condition (line 2): ...", where the line is one of the rule, not of the snippet's code) and a fatal or `Error` switches it off. They never run in Safe Mode. Imported snippets arrive off and are marked when they contain PHP rules.

**Conditions are not a security check.** A snippet that handles AJAX actions, forms or other sensitive requests must still check capabilities and nonces itself.

**Page caches** keep one copy of a page for everyone. Output that depends on the visitor, device, time, day or PHP can be shown to the wrong people; the editor warns but can't detect a cache.

**No downgrade.** Conditions are stored as groups from this version on. An older Hooksmith runs none of the snippets that have them.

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
- **Warnings are recorded:** the first warning, notice or deprecation a snippet raises in a request is shown on the snippet, which stays on. A snippet that stays on has a new error written only when it comes from somewhere else: a warning from another line or of another kind, an exception from another line. So the stored message is the first one seen, a warning never replaces a stored exception, and changing text causes no database writes. Clear error, or saving new code, starts over. Every error still reaches any error handler installed before Hooksmith, unchanged.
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

- **Secret link:** any URL with `?hksm_safe_mode=<key>`. The admin page shows the link with Copy and Regenerate buttons. A valid key sets an HttpOnly, SameSite=Lax cookie for one hour (an HMAC of the key, never the key), so you can browse wp-admin and fix things. A browser is then redirected to the same address without the key, so it doesn't stay in the history (a tool that keeps no cookies, such as `curl` without a cookie jar, needs the constant below). It can still appear in the web server's access log: Regenerate if that matters. `?hksm_safe_mode=off` clears it. When a snippet causes a fatal error, admins also see this link on WordPress's error page (nobody else does).
- **Constant:** add `define( 'HKSM_SAFE_MODE', true );` to `wp-config.php`.

Snippets also never run on Hooksmith's own admin pages, so a broken snippet can't break the editor used to fix it.

If you've lost the link, the key is the `hksm_safe_mode_key` option. Use the constant instead if you can't reach the database.

## Known limits (v1)

- Conditions are execution filters, not security boundaries (see Conditions).
- Under WP-CLI, Where conditions match neither front end nor admin. This is not covered by an automated test (the test runner can't define `WP_CLI` in a separate process).
- PHP snippets run inside a closure. `namespace`, `use` imports and `declare` are rejected on save.
- Top-level named functions, classes, interfaces, traits and enums in a PHP snippet are declared once per request, even when the snippet runs on a hook that fires many times. A name that clashes with other code is still a fatal on the first run, and isolation disables the snippet. Declarations inside braces (for example `if ( ... ) { function x() {} }`) are left as written. The variable `$hksm_declared` is reserved for this.
- Saving an enabled PHP snippet rejects a function or class name that already exists or that another enabled snippet declares. A declaration counts as guarded when it sits in braces, after a brace-less `if`/`else`, in an `if: ... endif;` block, or after an early return whose condition checks that same name: `if ( function_exists( 'x' ) ) return;` (or `{ ...; return; }`), with one positive `function_exists()`, `class_exists()`, `interface_exists()`, `trait_exists()` or `enum_exists()` call and a literal name, or several joined by `||`. Any other early return, such as `if ( is_admin() ) return;`, guards nothing. Names that exist only in some requests (loaded lazily by another plugin, or by a class autoloader) are not seen.
- If an upgrade recompile ends the request with a fatal PHP cannot catch, that admin page shows the error once; the snippet keeps its previous file and the next page load finishes the upgrade without it.
- Manifest rebuilds take turns on a MySQL user lock (`GET_LOCK`), which only works within one database server. On Galera clusters the lock covers one node, the SQLite Database Integration plugin treats it as a no-op, and Percona XtraDB Cluster's default strict mode rejects it. In each case the rebuild runs without the lock (silently, as before the lock existed), so two rebuilds at the same moment can still leave the older list. It then stays until the next rebuild (any save, switch or automatic disable), and a snippet switched off in that moment may keep running until then; saving any snippet fixes it.
- On a front-end fatal after output has started (or when `display_errors` is on), WordPress shows no error page. Hooksmith's shutdown fallback still disables the snippet, and the next request is clean.
