# Hooksmith (developer notes)

Code snippets for WordPress: PHP, CSS, JS and HTML snippets compiled to integrity-checked PHP files and run at chosen hooks, with automatic isolation of failing snippets. v0.1.0 is an internal milestone.

## How it works

- `includes/class-store.php`: the `{prefix}hksm_snippets` table, CRUD, and the autoloaded `hksm_manifest` option (only what the runtime needs, no code). A missing or damaged manifest (after a database restore, say) is rebuilt on the next request.
- `includes/class-compiler.php`: every snippet becomes `uploads/hooksmith/{id}-{hash12}.php`. PHP code is wrapped in a closure and syntax-checked by including a temp file. Other types are exported as inert strings. Writes are atomic. Bump `Compiler::VERSION` whenever the generated file changes: every snippet is then recompiled on the next `admin_init`. `test_compiled_output_is_pinned_to_the_compiler_version` fails when the output changes without a bump; record the new hash under the new version.
- `includes/class-runner.php`: runs when the plugin file loads. Verifies each file's SHA-256 (restores tampered or missing files from the DB; a snippet whose code no longer compiles is switched off instead of retried on every request), attaches placements, and isolates errors. `\Error` and fatals disable a snippet (including a fatal in another file whose stack trace leads back to a snippet); `\Exception` is only recorded.
- `includes/class-rest.php`: `hooksmith/v1` routes for the admin app.
- `includes/class-admin.php`: menu page, assets, notices.
- `src/`: React + CodeMirror 6 admin app, built into `build/`.

Front-end requests run no database queries: the manifest is autoloaded and files are opcache-cached.

## Setup

Requirements: PHP 8.3+, WordPress 6.6+, and the PHP extensions tokenizer and mbstring. Development uses PHP 8.x, Composer 2, Node 20+, and a local MySQL.

```bash
composer install
npm install
npm run build
php tests/bin/create-test-db.php
```

`create-test-db.php` reads the site's `wp-config.php` credentials and creates the `hooksmith_tests` database. The tests never touch the site database. Uploads go to `sys_get_temp_dir()/hksm-tests-uploads`.

## Commands

| Command | What it does |
|---|---|
| `composer test` | PHPUnit integration tests (single site) |
| `composer test:ms` | the same suite as multisite |
| `composer lint` | PHPCS (WordPress-Extra + WordPress-Security) on shipped PHP |
| `composer stan` | PHPStan level 6. Run `npm run build` first: it resolves `build/index.asset.php` |
| `npm run test:js` | Vitest unit tests for `src/utils.js` |
| `npm run build` / `npm start` | production build / watch mode |
| `npx wp-scripts lint-js src` | ESLint for the admin app |

## Safe Mode

Safe Mode stops every snippet from running, without needing to log in. Turn it on in either of these ways:

- **Secret link:** any URL with `?hksm_safe_mode=<key>`. The admin page shows the link with Copy and Regenerate buttons. A valid key sets an HttpOnly, SameSite=Lax cookie for one hour (an HMAC of the key, never the key), so you can browse wp-admin and fix things. `?hksm_safe_mode=off` clears it. When a snippet causes a fatal error, admins also see this link on WordPress's error page (nobody else does).
- **Constant:** add `define( 'HKSM_SAFE_MODE', true );` to `wp-config.php`.

Snippets also never run on Hooksmith's own admin page or REST routes, so a broken snippet can't break the editor used to fix it.

If you've lost the link, the key is the `hksm_safe_mode_key` option. Use the constant instead if you can't reach the database.

## Known limits (v1)

- PHP snippets run inside a closure. `namespace`, `use` imports and `declare` are rejected on save.
- Top-level named functions, classes, interfaces, traits and enums in a PHP snippet are declared once per request, even when the snippet runs on a hook that fires many times. A name that clashes with other code is still a fatal on the first run, and isolation disables the snippet. Declarations inside braces (for example `if ( ... ) { function x() {} }`) are left as written. The variable `$hksm_declared` is reserved for this.
- Saving an enabled PHP snippet rejects a function or class name that already exists or that another enabled snippet declares. A declaration counts as guarded when it sits in braces, after a brace-less `if`/`else`, in an `if: ... endif;` block, or after an early return whose condition checks that same name: `if ( function_exists( 'x' ) ) return;` (or `{ ...; return; }`), with one positive `function_exists()`, `class_exists()`, `interface_exists()`, `trait_exists()` or `enum_exists()` call and a literal name, or several joined by `||`. Any other early return, such as `if ( is_admin() ) return;`, guards nothing. Names that exist only in some requests (loaded lazily by another plugin, or by a class autoloader) are not seen.
- If an upgrade recompile ends the request with a fatal PHP cannot catch, that admin page shows the error once; the snippet keeps its previous file and the next page load finishes the upgrade without it.
- Manifest rebuilds take turns on a MySQL user lock (`GET_LOCK`), which only works within one database server. On Galera clusters the lock covers one node, the SQLite Database Integration plugin treats it as a no-op, and Percona XtraDB Cluster's default strict mode rejects it. In each case the rebuild runs without the lock (silently, as before the lock existed), so two rebuilds at the same moment can still leave the older list. It then stays until the next rebuild (any save, switch or automatic disable), and a snippet switched off in that moment may keep running until then; saving any snippet fixes it.
- On a front-end fatal after output has started (or when `display_errors` is on), WordPress shows no error page. Hooksmith's shutdown fallback still disables the snippet, and the next request is clean.
