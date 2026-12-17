# Template: Landing

Scaffold for new DËBRAIN PHP projects. It carries the same shared base modules
as debrain-spaces, debrain-shorturl, debrain-media and debrain-quickapi
(`modules/SHARED.md`), so a project started from it is in step with them from
day one.

Requirements: PHP 8.5.12, MySQL 8, Apache with mod_rewrite, Composer.

## Starting a project

1. Copy this repository and install the PHP dependencies (not committed):
   ```bash
   cd lib && composer install
   ```
2. Copy `configuration-template.php` (or `dev-configuration-template.php` for a
   local checkout) to `configuration.php` and fill in the `[placeholders]`:
   `_CFG_BASE`, `_CFG_NAME`, `_CFG_BASEDIR` and a `_CFG_COOKIE_PREFIX` no other
   project uses.
3. Set the environment variables (vhost `SetEnv`): `DB_HOST`, `DB_PORT`,
   `DB_USER`, `DB_PASS`, `DB_NAME`, `JWT_APP`, `JWT_KEY`, `JWT_LOCAL_KEY`
   (64+ characters, different from `JWT_KEY`), `SSO_APPID`, `SSO_SECRET`, and
   as needed `HERMES_API_KEY`, `HERMES_API_SECRET`, `SLACK_IR_URL`,
   `SLACK_NOTIFICATION_URL`, `AES_KEY`.
4. Load `db/schema.sql` into the new database. It creates every base table:
   `sec_apikeys`, `sec_sessions`, `sec_dpop_proofs` and `sys_migrations`.
   Later schema changes go in `db/migrations/` and are applied with
   `POST admin/migrations` (`X-Migrate-Database: <database name>`).
5. Check `GET admin/health` answers `ok`, and run the tests.

## Layout

| Path | What it is |
|---|---|
| `public/index.php` | Bootstrap: config, CORS allowlist, `Auth`, `AppAuthorization`, Router |
| `routes.php` | Routes by class (`public`, `protected`, `private`), Router 3 format |
| `configuration-template.php`, `dev-configuration-template.php` | Settings: `_ENV_*` from the environment, `_CFG_*` in the file |
| `functions.php` | App helpers (SQL helpers, Hermes email, Slack alerts); loads the shared modules |
| `controllers/authorization.php` | `AppAuthorization`: this project's `routePolicy()` and other hooks |
| `controllers/controller-template.php` | Starting point for a controller returning `AppResponse` |
| `modules/` | Shared base modules; never edited here alone (see `modules/SHARED.md`) |
| `db/schema.sql` | Base schema (security tables and `sys_migrations`); `db/migrations/` for later changes |
| `tests/` | `shared-modules.php`, `route-classes.php`, `migrations.php` |
| `pages/` | HTML pages (`test`, `instructions`) |
| `lib/` | Third-party code only; `lib/vendor` comes from Composer |

## Tests

```bash
php tests/shared-modules.php
```

```bash
php tests/route-classes.php
```

```bash
TEST_DB_HOST=127.0.0.1 TEST_DB_USER=root TEST_DB_PASS= php tests/migrations.php
```

## Rules

- Every route has a method prefix; every private route has a `routePolicy()`
  entry (`_CFG_PRIVATE_ROUTES_REQUIRE_POLICY`), checked by
  `tests/route-classes.php`.
- Handlers return `AppResponse`; the router sends `data` on success and
  `error` on failure with the response's status code.
- A change to a shared module is made in every project with a version bump
  (`modules/SHARED.md`).
- `lib/vendor` and `configuration.php` are never committed. Line endings are
  LF (`.gitattributes`).
