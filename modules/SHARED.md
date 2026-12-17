# Shared modules

These modules exist in **debrain-spaces, debrain-shorturl, debrain-media and
debrain-quickapi, as separate copies**. Nothing is linked, packaged or read across projects: each
codebase owns its files and can be checked out, tested and deployed on its own.

The copies are kept in step **through versions**. Each row below records a
file's version and a fingerprint of its content at that version. The same
version of a file in any two projects means the same content.

This file is kept the same in every project too, so each project's copy also
says which versions the others should have.

| File | Version | Fingerprint | What it is |
|---|---|---|---|
| `modules/router/router.php` | 3.5.0 | 940b3b4a8c3f7d85 | Router: route classes, per-class response type, authorization hook, handler try/catch, 401 (not SSO redirect) for json/text routes, trailing catch-all `:name*`, public `gates` and `limits` (429), Auth after matching |
| `modules/router/router.md` | 3.5.0 | de6ec8043ab4fea5 | Router reference and HTTP status table |
| `modules/router/errors/400.php` | 3.5.0 | b949117ba55558cc | Router error body; carries router.php's version |
| `modules/router/errors/400html.php` | 3.5.0 | 206c1f369add3512 | Router error body; carries router.php's version |
| `modules/router/errors/400json.php` | 3.5.0 | 731a067e6091a542 | Router error body; carries router.php's version |
| `modules/router/errors/401.php` | 3.5.0 | 79c1799490e2db50 | Router error body; carries router.php's version |
| `modules/router/errors/401expired.php` | 3.5.0 | 374fd64365636faf | Router error body; carries router.php's version |
| `modules/router/errors/401expiredhtml.php` | 3.5.0 | 2ec9cc93aefc1e99 | Router error body; carries router.php's version |
| `modules/router/errors/401expiredjson.php` | 3.5.0 | c223243bb1c1a8fd | Router error body; carries router.php's version |
| `modules/router/errors/401html.php` | 3.5.0 | 0602f4a6f28ad8e9 | Router error body; carries router.php's version |
| `modules/router/errors/401json.php` | 3.5.0 | 933c8d1e589381a5 | Router error body; carries router.php's version |
| `modules/router/errors/403.php` | 3.5.0 | 0c48bb7d637e6f71 | Router error body; carries router.php's version |
| `modules/router/errors/403html.php` | 3.5.0 | f20b1c6967749b81 | Router error body; carries router.php's version |
| `modules/router/errors/403json.php` | 3.5.0 | 98bd93d9f556880c | Router error body; carries router.php's version |
| `modules/router/errors/404.php` | 3.5.0 | fbcb358a0e050e8a | Router error body; carries router.php's version |
| `modules/router/errors/404html.php` | 3.5.0 | 75fe2cf8d49db5f7 | Router error body; carries router.php's version |
| `modules/router/errors/404json.php` | 3.5.0 | a7b4268701862baa | Router error body; carries router.php's version |
| `modules/router/errors/429.php` | 3.5.0 | 4d8f4a7030a408fa | Router error body; carries router.php's version |
| `modules/router/errors/429html.php` | 3.5.0 | 669709f6a89f66e7 | Router error body; carries router.php's version |
| `modules/router/errors/429json.php` | 3.5.0 | b25132871e5fa28b | Router error body; carries router.php's version |
| `modules/router/errors/gate.php` | 3.5.0 | 913d780c7aaa0782 | Router error body; carries router.php's version |
| `modules/router/gate.php` | 1.0.0 | caa2bd9066aa2f78 | `RouterGate`: a password in front of public routes (`gates` in routes.php); cookie derived from the password, no storage |
| `modules/authentication.php` | 2.3.0 | cf0b9a76ff95f29b | `Auth`: tokens (sso, api, local, bff, app, upload), SSO login/refresh/logout, cookies (origin-checked on non-GET), API keys, sessions, DPoP enforcement, `authenticateRoute()` (run by the router once the route is matched) |
| `modules/authorization.php` | 1.1.1 | 02aca96a43ecff16 | `Authorization`: route-class gate, `routePolicy()` evaluation, role ladder, owner scope |
| `modules/dpop.php` | 1.2.0 | 5785213a934f5523 | DPoP (RFC 9449): proof verification and replay cache; client keys (finds an openssl.cnf on Windows) and proofs for outgoing calls |
| `modules/crypto.php` | 1.0.0 | a3659827aa5bd7b7 | Random keys/ids, password hashing, AES |
| `modules/database.php` | 2.2.0 | ad8b633d0b635dff | `Database` (mysqli, prepared statements); `multiQuery()` runs a multi-statement script; one log line per failure (code, SQLSTATE, query, caller) |
| `modules/response.php` | 1.0.0 | b52cc6ebc8936298 | `AppResponse` - what a handler returns |
| `modules/network.php` | 1.0.0 | 2bf3a469b79224c2 | `getIp()` behind `_CFG_TRUSTED_PROXIES`, CIDR matching |
| `modules/attempts.php` | 1.0.0 | 9151364f99eb2080 | `Attempts`: failed credential checks per caller (`limits` and gates in routes.php), fixed windows in `sec_attempts`; 429 |
| `modules/http.php` | 1.1.0 | 5d31d90654090e86 | Outbound HTTP: `APICall()`, `AuthAPICall()` (sends DPoP proofs) |
| `modules/schema.php` | 1.0.0 | fc81e0357b0555e2 | `Schema->backup()`: base route `GET::admin/backup-schema` (protected), DDL snapshot to `db/schema.sql` |
| `modules/migrations.php` | 1.1.0 | c9ed950c70926e96 | `Migrations`: base routes `GET`/`POST::admin/migrations`, `POST::admin/migrations/baseline/:file` (protected; POSTs need `X-Migrate-Database`); applies `db/migrations/*.sql` once each, tracked in `sys_migrations` |
| `modules/health.php` | 1.2.0 | c3c6b7c111df0004 | `Health->check()`: base route `GET::admin/health` (protected); PHP, extensions, config, database, migrations, writable folders (db in development only), disk, shared modules; `projectChecks()` and `advisories()` hooks (`AppHealth extends Health`) |
| `modules/email/email.php` | 2.1.0 | ad4d17919b09990d | `Email`: the gateway for every outgoing email; `send()` through a driver (default hermes, `_CFG_EMAIL_DRIVER`), `addContact()` for audiences, `register()` for a project-only driver |
| `modules/email/email.md` | 2.1.0 | 8b57d4c52e7e6c2f | Email module reference: drivers, message keys, configuration, adding a service |
| `modules/email/drivers/hermes.php` | 1.0.0 | 22d3e7ad96623ca7 | Hermes (api.emails.debrain.cloud): template emails by campaign and template; the default driver |
| `modules/email/drivers/mandrill.php` | 1.0.0 | f108ed62bc539ea5 | Mailchimp Transactional (formerly Mandrill): send, ping |
| `modules/email/drivers/smtp.php` | 1.0.0 | 84f2986c36d9b242 | Sends from this server: SMTP through PHPMailer when installed, else PHP `mail()` |
| `modules/email/drivers/mailchimp.php` | 1.0.0 | 68debfd83e590541 | Mailchimp Marketing audiences: add or update a contact |

Every shared PHP file carries `// Version x.y.z` on its second line
(`router.md` in its header). The error pages carry the router's version.

## Checking

```bash
php tests/shared-modules.php
```

Run in each project. It reads only that project's files and this table:

- a file whose content no longer matches its recorded fingerprint fails, so a
  change without a version bump is caught;
- a file whose version line disagrees with the table fails.

`php tests/shared-modules.php --print` prints each file's current version and
fingerprint, to paste into the table after a bump.

## Changing a shared module

1. Change it in one project and bump its version (patch for a fix, minor for
   new behaviour, major for a breaking change).
2. Update its row here: `php tests/shared-modules.php --print`.
3. Make the same change in every other project's own copy, with the same
   version, and update each project's `modules/SHARED.md` the same way.
4. Run `php tests/shared-modules.php` and the test suite in **each** project.
   If they all pass with the same version in every table, the copies match.

## Rules for a shared module

- No project table names, no project vocabulary, no `if (project == ...)`.
- Configuration only through `_CFG_*` / `_ENV_*` constants, read with
  `defined()` and a safe default where one exists.
- Project behaviour goes through a hook the project overrides in its own class
  (`controllers/authorization.php` → `AppAuthorization extends Authorization`):
  `routePolicy()`, `hierarchy()`, `elevatedRole()`, `resolveUserId()`,
  `ownerColumns()`, `tokenIsRevoked()`, `recordProtectedAccess()`,
  `authorizeSdkRoute()`. If a project needs something no hook covers, add the
  hook to the module (new minor version) rather than editing it in one project
  only.

## What is not shared

`public/index.php`, `routes.php`, `configuration.php`, `functions.php` (app
helpers), `controllers/authorization.php` and every other controller, the
front end, and project-only modules (ShortURL: `qr.php`, `spaces.php`,
`logs.php`; Media: `users.php`, `logs.php`;
QuickAPI: `qr.php`, `verification.php`).
