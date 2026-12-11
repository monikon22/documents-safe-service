# Final review fixes

Plan row `fr`. Six commits on `main`, one per item group.

| Commit | Change |
|---|---|
| `fix(env): use the published image name in the production template` | `APP_IMAGE=ghcr.io/OWNER/documents-safe-service-app` in `.env.example`; both READMEs and `STAGE_09_DECISIONS.md` no longer mention the old name |
| `fix(env): mark session cookies secure behind tls` | `SESSION_SECURE_COOKIE=true` in `.env.example` (comment: `false` only for the plain-HTTP Traefik mode), `false` in `.env.staging`; `config/session.php` already reads it |
| `chore(octane): remove the unused swoole table stub` | `config/octane.php`: `'tables' => []` |
| `build(deps): declare bundled frontend libraries as runtime dependencies` | `bootstrap`, `jquery`, `@popperjs/core` moved to `dependencies`; the lock file was regenerated in `node:26.15.0-alpine` (`npm install --package-lock-only --ignore-scripts`), every `resolved` URL is on registry.npmjs.org |
| `feat(security): add a content security policy and throttle deletions` | CSP header in `docker/app/Caddyfile`; limiter `deletions` (`DELETE_RATE_LIMIT_PER_MINUTE`, default 60, per IP) on `DELETE /api/documents/{id}`; inline `style=` attributes moved into `resources/css/app.css` |
| `docs(readme): document final review limitations [skip ci]` | both READMEs |

## Content security policy

```
default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

The views had two inline `style=` attributes (`upload.blade.php`: the page width and the initial progress bar width). They would be blocked by `style-src 'self'`, so they became the classes `.upload-page` and `.progress-bar { width: 0 }`. The only other style writing is `$bar.css('width', ...)` in `upload.js`, which goes through the CSSOM and is not covered by the policy. No inline `<script>` exists. The mail templates keep their inline styles (mail clients, not a browser page).

## Validation

Isolation variables for every Docker command: `STAGING_PROJECT=documents-safe-s10 IMAGE_TAG=s10 TEST_IMAGE=documents-safe-dev:s10 STAGING_HTTP_PORT=18080 MAILPIT_UI_PORT=18025 RABBITMQ_UI_PORT=25672 E2E_IMAGE=documents-safe-e2e:s10`. Make ran in WSL (Debian).

| Check | Result |
|---|---|
| `make ci` (isolated) | exit 0: Pint 109 files, PHPStan no errors, unit 88 passed (178 assertions), integration 131 tests / 728 assertions OK, E2E typecheck OK, Playwright finished with no specs (the selector chose `full`, the spec files are not written yet) |
| New tests | `DocumentDeletionApiTest::test_deletions_are_rate_limited_per_ip` (429 with `Retry-After`, another IP keeps its own budget); `ConfigurationTest` knows `delete_rate_limit_per_minute` |
| `make audit` | composer: no advisories; `npm audit --omit=dev`: 0 vulnerabilities (now covers bootstrap, jquery, popper) |
| `npm ci && npm run build` (node:26.15.0-alpine) | OK, Vite 8.4.2 built `app-*.css` and `app-*.js` |
| `actionlint` (`rhysd/actionlint:1.7.12`) | exit 0, no output |
| `grep -rn "OWNER/documents-safe-app"` | no matches |
| `curl -I http://127.0.0.1:18080/` on the isolated stack | the CSP header above; the session cookie has no `Secure` flag (staging) |

### CSP browser check

A throwaway Playwright script (not committed) ran in the E2E runner image (`documents-safe-e2e:s10`, Chromium) against the isolated staging stack: load `/`, upload `sample.pdf` under a unique name, check the success alert, load `/documents`, open the delete modal for that row, confirm, wait for the row to disappear. It listened for console errors and warnings, page errors and `securitypolicyviolation` events on both pages.

Result: `upload ok; bar width: 100% max-width: 640px`, `delete ok`, `PASS: no console errors or securitypolicyviolation events`.

Finding for the E2E stage: `E2E_BASE_URL` is `http://app:8000` in `docker-compose.test.yml`, and Chromium fails on it with `net::ERR_SSL_PROTOCOL_ERROR` (most likely the HSTS preload of the `.app` top-level domain upgrades the bare host `app` to HTTPS). The check used the container IP instead (`http://172.28.0.8:8000`). The specs of the last stage need a base URL that is not called `app` (for example a network alias such as `web`).

## E2E base URL fix

`fix(e2e): reach the app through an alias outside the hsts preload list`. The `app` service gets the network alias `documents-app` in `docker-compose.staging.yml` (staging only, production is unaffected), and `E2E_BASE_URL` in `docker-compose.test.yml` is now `http://documents-app:8000`. The default in `playwright.config.ts` stays `http://localhost:8080` for runs outside the runner; its comment and `STAGE_06S_DECISIONS.md` name the new value.

Laravel builds the `/build/...` URLs from the request host, so no `APP_URL` or `ASSET_URL` change was needed: the assets are fetched from `documents-app:8000` with status 200.

Check (throwaway script, not committed) in the normal runner image `documents-safe-e2e:s10`, with `E2E_BASE_URL` from the compose file: Chromium upload and delete flow, plus one load of `/` and `/documents` in Firefox and WebKit. Result: no console errors, no `securitypolicyviolation` events, assets 200 from `documents-app:8000` in all three. `make ci` (s10 variables): exit 0, unit 88 passed, integration 131 tests OK, typecheck OK. `make staging-destroy` ran afterwards.
