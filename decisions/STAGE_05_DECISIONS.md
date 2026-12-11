# Stage 05: Frontend UI (draft)

Branch `worktree-agent-a5038372a2a37169a`, built against HTTP contract 3.6 only. The API (Stage 03) does not exist in this branch, so the real end-to-end behaviour can only be confirmed after the merge (see Known limitations).

## Implemented functionality

- **Layout** (`resources/views/layouts/app.blade.php`): Bootstrap 5.3 navbar (brand, `nav-upload` to `/`, `nav-documents` to `/documents`, active state with `aria-current`), `<meta name="csrf-token">`, `@vite(['resources/css/app.css','resources/js/app.js'])` (no CDN), skip link, footer with retention time read from `config('documents.retention_seconds')` (so it also works on the 404 page, which has no controller).
- **Pages**: `GET /` (`documents.upload`) and `GET /documents` (`documents.index`) through `DocumentPageController`. The controller only passes `upload_max_bytes`, `retention_seconds`, `per_page` from `config('documents.*')`; the views expose them as `data-upload-max-bytes`, `data-retention-seconds`, `data-per-page` on the page root. Custom `errors/404.blade.php` uses the layout.
- **Upload page** (`upload.blade.php`, `resources/js/upload.js`): file input (`accept=".pdf,.docx"`) inside a drag and drop zone, client pre-check (no file, extension, empty, size over the limit; UX only), jQuery `$.ajax` multipart POST to `/api/documents` with `X-CSRF-TOKEN` and `Accept: application/json`, `xhr.upload` progress, form disabled while uploading, success alert (name, size, local expiry time, link to `/documents`), error alert listing messages. The form is reset after success, so another file can be uploaded without reload.
- **Management page** (`index.blade.php`, `resources/js/documents.js`): AJAX list with loading, empty, error (with retry) and table states; type badge, `size_human`, local dates with the ISO UTC value in `title`; live countdown; pagination; Bootstrap delete modal; async delete.
- **Shared JS** (`common.js`): `apiRequest` (CSRF + JSON headers), `errorMessages` (status-first error mapping), formatters. `app.js` stays the single Vite entry and dispatches on `data-page` (`upload` / `documents`), so `vite.config.js` is unchanged.
- **CSS** (`resources/css/app.css`): Bootstrap import, drop zone styles, and a stacked "card per row" table layout below 576 px (checked at 375 px: no horizontal overflow).
- Removed `resources/views/welcome.blade.php` and the skeleton `tests/Feature/ExampleTest.php` (it requested `/` and needed a real Vite build; the page tests replace it).

## Decisions and rationale

- **Hardcoded relative API paths** (`/api/documents`), not `route('api.documents.*')`: those routes do not exist in this branch and the views would fail with a 500. The paths are fixed by contract 3.6.
- **Upload starts only on submit**, never on file select or drop (a dropped file is placed into the input). Client pre-check failures are rendered in `upload-error`.
- **Progress bar semantics** (for the Stage 06 specs): `upload-progress` carries `role=progressbar` and `aria-valuenow`; it is `d-none` until a valid upload starts, visible during it (0 to 100 from `xhr.upload` events), stays visible at 100 after success (until a new file is chosen or submitted), and is hidden again on error. Note that 100 only means "bytes sent"; the server may still answer 422.
- **Error mapping checks the HTTP status before touching the body**: 0 = network error, 413 = fixed "file is too large" text (the HTTP server may send an empty or HTML body), 419 = session expired, 422 = `errors.*[]` messages, 429 = server message plus hint, 5xx = generic text, anything else = `message` or `HTTP n`.
- **State containers are static in Blade** (hidden with `d-none`), row and page-link prototypes live inside `<template>`; so the test ids exist in the HTML but hidden prototypes never match Playwright locators. `documents-alert` sits outside everything the list re-renders, so it survives the refresh after delete and the previous-page load.
- **Countdown** is computed from `expires_in_seconds` at receipt (not from `expires_at` against the browser clock). One 1 s interval; at 0 the cell shows `expired` and the list reloads silently (cooldown 5 s against reload loops if clocks disagree).
- **Pagination**: only numeric links carry `data-testid="page-link"` and `data-page`; Previous/Next use `page-prev` / `page-next` with `data-nav`, so `[data-page="2"]` is unique. Window = first, last, current +-1 with ellipses. The nav is hidden when there is one page. The URL is updated with `history.replaceState` (`?page=N`) after every load. If the server answers with an empty page beyond the last page, the last page is loaded. Stale responses are ignored (sequence counter plus `abort()`).
- **Delete flow**: the modal stays open during the request (confirm shows a spinner, cancel is disabled, Escape/backdrop are blocked via `hide.bs.modal`). 204 removes the row and shows `documents-alert[data-state=success]`; 404 shows `data-state=error` ("already deleted or has expired"); both then refresh the list silently, loading the previous page when the last row of a page was removed. Other errors keep the row and show the error alert. Focus: after cancel or error it returns to the row's delete button, after 204/404 it moves to the alert. No `window.confirm`/`alert`.
- **Security**: all server data goes in via `.text()`, `textContent`, `title` and `setAttribute`; no `.html()` with data, no inline handlers; Blade uses `{{ }}` only. Checked in a browser with a file name `<img src=x onerror=...>`: rendered as text, no execution.
- **Test infrastructure**: `tests/Feature/Pages/PageTestCase` points `public_path` at a temporary directory containing a fixture `manifest.json`, so page tests do not need `npm run build` and never touch `public/build`; it also sets a throw-away `app.key` when none is configured. Test class names contain `Page` so `--filter=Page` selects them.

## Selector map (plan 3.7)

| `data-testid` | Where | Rendered by |
|---|---|---|
| `nav-upload`, `nav-documents` | navbar links | `layouts/app.blade.php` |
| `upload-form`, `upload-input`, `upload-submit` | upload form | `documents/upload.blade.php` |
| `upload-progress` (`aria-valuenow` 0-100) | progress bar (`.progress`, role=progressbar) | `upload.blade.php`, updated by `upload.js` |
| `upload-success` | success alert (name, size, expires, link) | `upload.blade.php`, filled by `upload.js` |
| `upload-error` | error alert (list of messages) | `upload.blade.php`, filled by `upload.js` |
| `documents-loading`, `documents-empty`, `documents-error`, `documents-retry` | state containers | `documents/index.blade.php`, toggled by `documents.js` |
| `documents-table` | `<table>` inside `.table-responsive` | `index.blade.php` |
| `document-row` (`data-document-id`), `document-name`, `document-type`, `document-size`, `document-uploaded-at`, `document-expires-at`, `document-remaining`, `document-delete` | row cloned from `<template>` | `index.blade.php` prototype, `documents.js` `buildRow` |
| `documents-pagination` (`ul`), `page-link` (`data-page`) | pagination | `index.blade.php`, `documents.js` `renderPagination` (also `page-prev` / `page-next`) |
| `documents-alert` (`data-state=success\|error`) | alert (no `data-state` and hidden when idle) | `index.blade.php`, `documents.js` `showAlert` |
| `delete-modal`, `delete-confirm`, `delete-cancel` | Bootstrap modal | `index.blade.php`, `documents.js` |
| (extra) `not-found` | 404 content | `errors/404.blade.php` |

## Modified components

New: `app/Http/Controllers/DocumentPageController.php`, `resources/views/{layouts/app,documents/upload,documents/index,errors/404}.blade.php`, `resources/js/{common,upload,documents}.js`, `tests/Feature/Pages/*`.
Changed: `routes/web.php` (welcome route replaced by a "Pages" block with two routes), `resources/js/app.js`, `resources/css/app.css`.
Removed: `resources/views/welcome.blade.php`, `tests/Feature/ExampleTest.php`.

## Validation

PHP checks run in a dev image built from the worktree (`docker build --target dev -t documents-safe-dev:stage05 .`), per the orchestrator's rule 3.12; Vite in a one-off Node container.

| Command | Result |
|---|---|
| `docker run --rm -v <wt>:/app -w /app node:26.15.0-alpine npm ci && npm run build` | OK: `manifest.json`, `assets/app-DCWg9JO3.css`, `assets/app--I2xPFed.js` (65 modules) |
| search of `public/build` for `jsdelivr|unpkg|cdnjs|googleapis|gstatic|code.jquery.com|cdn.` | no matches (a bare `https?://` grep also hits licence and SVG namespace strings, so hosts were searched) |
| `composer install` (one-off `ds-tools:stage01`, bind mount, before rule 3.12) | OK |
| `docker run --rm documents-safe-dev:stage05 vendor/bin/pint --test` | PASS, 39 files |
| `... vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | `[OK] No errors` |
| `... php artisan test --testsuite=Feature --filter=Page` | 8 passed (61 assertions) |
| Browser smoke test, not committed: Playwright 1.65 (Chromium) with the real built assets, the rendered Blade pages and a mocked API (`page.route`) | passed: list render, XSS name, countdown ticking, expiry reload, pagination and `?page=2`, cancel/confirm delete, focus handling, last-row fallback to the previous page, 404 on delete, empty/error/retry, `?page=abc`, upload errors for 422/413 (empty body)/429/network/502, client pre-checks, success + second upload, drag and drop, no horizontal overflow at 375 px |

Notes: `artisan test` prints a PHPUnit warning `file_get_contents(): Failed to open stream` from phpdotenv because the image has no `.env`; it also appears for the existing `HealthCheckTest` and is harmless. The upload progress events themselves (`xhr.upload`) could not be exercised with a mocked route; they need the real server (Stage 06).

## Commits

| Commit | Subject | Note |
|---|---|---|
| `a6c5970` | feat(ui): add application layout and navigation | **Mislabeled:** a failed `git add` (the welcome view was already staged for deletion) made this commit contain only the removal of `welcome.blade.php` and `ExampleTest.php`. The layout and 404 view files were committed in the next two commits. History was not rewritten, per the rules. |
| `bc284f4` | feat(ui): add asynchronous upload page | upload view and JS, `common.js`, controller `upload()`, `/` route, `app.js` dispatch for `upload` |
| `1d506d2` | feat(ui): add document management page | index view, `documents.js`, `documents.index` route and controller action; also contains the layout, 404 view and `app.css` |
| `40b8917` | test(ui): cover page rendering | `tests/Feature/Pages/*` |
| (this file) | docs(stage-05): add stage decisions draft | |

## Known limitations

- Verified only against a mocked API. After merging with Stage 03, check: JSON field names of the Document resource (`original_name`, `extension`, `size_human`, `uploaded_at`, `expires_at`, `expires_in_seconds`) and `meta` keys; 422 shape `errors.file[]`; 429 JSON; DELETE 204/404; that CSRF works for POST/DELETE from jQuery; that the Caddy 413 response is rendered as "file is too large"; real `xhr.upload` progress.
- `routes/web.php` will conflict with Stage 03 (both edit it): keep the "Pages" block and add the API block below it.
- The old `ExampleTest` was removed; if Stage 03 touches it, drop it again (it needs a Vite build).
- Dates use the browser locale and time zone (`Intl.DateTimeFormat`), so formatted text differs per environment; E2E should assert on the `title` ISO value or on patterns, not exact text.
- The file size limit hint uses `Number::fileSize` (1024-based labels "KB/MB"), the client message uses the same convention.

## Orchestrator review

Reviewed `a6c5970..6d9f5f2`. No `.html()`/`innerHTML`/`eval`/`window.confirm`/`alert` in `resources/js`; user data rendered through `textContent`/`.text()`/`setAttribute`; CSRF header and `Accept: application/json` set centrally in `apiRequest()`; 413/419/422/429/5xx/network handled without assuming a JSON body. Commit `a6c5970` is mislabeled (contains only skeleton deletions) — history not rewritten. Merged into `main` in `215aacf` (routes conflict resolved by the orchestrator). Page tests run as part of `make ci` on merged `main`: pass. Real `xhr.upload` progress and the integration with the real API are verified by Stage 06 E2E.
