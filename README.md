# Hooksmith (developer notes)

Code snippets for WordPress: PHP, CSS, JS and HTML snippets compiled to integrity-checked PHP files and run at chosen hooks, with automatic isolation of failing snippets. v0.1.0 is an internal milestone.

## How it works

- `includes/class-store.php`: the `{prefix}hksm_snippets` table, CRUD, and the autoloaded `hksm_manifest` option (only what the runtime needs, no code).
- `includes/class-compiler.php`: every snippet becomes `uploads/hooksmith/{id}-{hash12}.php`. PHP code is wrapped in a closure and syntax-checked by including a temp file. Other types are exported as inert strings. Writes are atomic.
- `includes/class-runner.php`: runs when the plugin file loads. Verifies each file's SHA-256 (restores tampered or missing files from the DB), attaches placements, and isolates errors. `\Error` and fatals disable a snippet; `\Exception` is only recorded.
- `includes/class-rest.php`: `hooksmith/v1` routes for the admin app.
- `includes/class-admin.php`: menu page, assets, notices.
- `src/`: React + CodeMirror 6 admin app, built into `build/`.

Front-end requests run no database queries: the manifest is autoloaded and files are opcache-cached.

## Setup

Requirements: PHP 7.4+, WordPress 6.6+. Development uses PHP 8.x, Composer 2, Node 20+, and a local MySQL.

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

- **Secret link:** any URL with `?hksm_safe_mode=<key>`. The admin page shows the link with Copy and Regenerate buttons. A valid key sets an HttpOnly, SameSite=Strict cookie for one hour (an HMAC of the key, never the key), so you can browse wp-admin and fix things. `?hksm_safe_mode=off` clears it.
- **Constant:** add `define( 'HKSM_SAFE_MODE', true );` to `wp-config.php`.

Snippets also never run on Hooksmith's own admin page or REST routes, so a broken snippet can't break the editor used to fix it.

If you've lost the link, the key is the `hksm_safe_mode_key` option. Use the constant instead if you can't reach the database.

## Known limits (v1)

- PHP snippets run inside a closure. `namespace`, `use` imports and `declare` are rejected on save.
- A snippet that declares a named function or class, placed on a hook that fires more than once per request, fatals on the second call ("Cannot redeclare"), and isolation then disables it. Guard declarations with `function_exists()`/`class_exists()`, or use a once-per-request hook such as `plugins_loaded`.
- On a front-end fatal after output has started (or when `display_errors` is on), WordPress shows no error page. Hooksmith's shutdown fallback still disables the snippet, and the next request is clean.
