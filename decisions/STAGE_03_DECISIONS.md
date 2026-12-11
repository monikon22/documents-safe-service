# Stage 03: Domain core (draft)

## Implemented functionality

- **Schema** (three migrations, plan 3.2): `documents`, `document_deletion_events` (outbox, unique `document_id`), `notification_deliveries`. ULID keys (`char(26)`), `timestamp(6)` for all time columns, the three indexes from the plan. `created_at`/`updated_at` are also `timestamp(6)` (the plan only says `timestamp`; this avoids MySQL rounding the fraction). The MySQL connection now sets `timezone => +00:00`, so `timestamp` columns are UTC whatever the server zone is.
- **Models and enums**: `Document` (HasUlids, casts, scopes `active()`, `expired()`, `awaitingPurge()`), `DocumentDeletionEvent`, `NotificationDelivery`, `DeletionReason` (`manual`, `expired`), `DocumentType` (`pdf`, `docx`, with the canonical MIME type). `App\Support\Timestamp` formats DB literals and ISO-8601 strings.
- **Validation** (`StoreDocumentRequest`, `DocumentContent` rule, `app/Services/Documents/Validation/*`): extension whitelist from the client name, exact byte limit, then content inspection. The type comes from magic bytes (`%PDF-`, `PK\x03\x04`), libmagic (`finfo`) has to agree, and `PdfInspector` / `DocxInspector` check the structure. The name's extension must equal the detected type. Client MIME is never read.
- **Services**: `DocumentUploadService` (stream write, then insert, file removed if the insert fails, `DocumentStorageException` mapped to a JSON 503), `DocumentDeletionService` (conditional claim plus outbox row in one transaction, physical delete after the commit, `purge()` reusable for retries), `DocumentCleanupService` (bounded batch of expired claims, then reconciliation of `deleted_at NOT NULL AND purged_at NULL`). Helpers: `DocumentStoragePath`, `OriginalNameSanitizer`, `DeletionEventPayload` (payload v1), `CleanupResult`.
- **HTTP** (plan 3.6): `GET/POST /api/documents`, `DELETE /api/documents/{id}` in `routes/web.php` under prefix `api`; `DocumentResource`, `DocumentCollection` (meta has exactly `current_page, last_page, per_page, total`); limiter `uploads` (per IP, `UPLOAD_RATE_LIMIT_PER_MINUTE`, default cache store = Redis in staging). Non-active documents give 404 (`whereUlid` makes malformed ids 404 as well).
- **Cleanup**: `php artisan documents:cleanup {--batch=}`, scheduled every minute with `withoutOverlapping(10)` and `onOneServer()`. Logs `documents.cleanup` with the counts.
- **Testing endpoints** `POST /_testing/documents/{id}/expire` and `POST /_testing/cleanup` (`routes/testing.php`, `DocumentTestingController`).
- **Staging seeder**: two active documents with fixed ULIDs (`01seed...pdf`, `01seed...dcx`) and real files on the `documents` disk.
- **Carried-forward items from Stage 02**: `serve => false` on the skeleton `local` disk (`/storage/x` is a plain 404), skeleton `users`/`cache`/`jobs`/`job_batches` migrations deleted, `User` model and factory removed, `config/auth.php` reduced to nothing (no guards, no providers; the app has no login).

## Decisions and rationale

### DOCX limits (all in `DocxInspector`, never extracts to disk)

| Check | Limit |
|---|---|
| open | `ZipArchive::RDONLY \| CHECKCONS` (corrupted or truncated zip is rejected) |
| entries | `DOCX_MAX_ENTRIES` (1000) |
| uncompressed total | `DOCX_MAX_UNCOMPRESSED_BYTES` (100 MiB), summed from the central directory |
| compression ratio | an entry larger than 1 MiB uncompressed with more than 100:1 is rejected. Office text parts compress 5:1 to 20:1; the bomb fixture is about 1000:1 |
| names | no `..` path segment, no leading `/`, no backslash, no drive letter, no NUL. `some..file.xml` is fine (segment check, not substring) |
| encryption | any entry with an encryption method is rejected |
| required parts | `[Content_Types].xml` and `word/document.xml` |
| macros | a part named `*vbaProject.bin` or `*vbaData.xml`, or `macroEnabled` / `vbaProject` in `[Content_Types].xml` (that file is read with a hard 1 MiB cap) |

The sizes come from the zip headers, which an attacker controls. That is fine because nothing is ever unpacked here; the only inflated stream is `[Content_Types].xml`, and its read is capped at 1 MiB. Whoever opens the file later has to apply its own limits.

### Type detection

finfo is a sanity check, not the decider. libmagic reports a valid DOCX either as the Office type or as `application/zip`, depending on entry order, so both are accepted for the DOCX branch; PDF must be exactly `application/pdf`. Laravel's `mimes` rule was not used for that reason. The stored `mime_type` is the canonical one for the detected type. The PDF check requires `%PDF-` at offset 0 (stricter than Acrobat's 1024-byte tolerance) and `%%EOF` in the last 1024 bytes.

### Size limit in bytes

`max:` counts kilobytes. A closure rule compares the real byte size with `UPLOAD_MAX_BYTES`, so exactly the limit passes and limit + 1 fails even when the limit is not a multiple of 1024 (tested with 4096 and 1500). Stage 02 already lets files up to limit + 1 MiB through PHP and Caddy, so Laravel is the one that answers.

### Microseconds

Query-builder bindings format dates as `Y-m-d H:i:s` and drop the fraction of `timestamp(6)` columns. Builder `where`/`update` calls (scopes, the claim, `purged_at`) therefore pass strings from `Timestamp::db()` (`Y-m-d H:i:s.u`, UTC). Models set `$dateFormat = 'Y-m-d H:i:s.u'`. Time always comes from PHP `now()`, never SQL `NOW()`, so `Carbon::setTestNow` works. A test round-trips a non-zero fraction through the database and the JSON.

### Deletion and concurrency

The claim is `UPDATE documents SET deleted_at, deletion_reason WHERE id = ? AND deleted_at IS NULL AND expires_at > now` (`<=` for the expired reason). Affected rows 0 means "not found, already deleted or wrong state": no event, the controller answers 404. The outbox insert is in the same transaction; the unique `document_id` is a second guard. The physical delete happens after the transaction closure returns, and a missing file counts as removed (Flysystem's local `delete` is a no-op for a missing file). A failed delete is logged (`documents.purge_failed`) and picked up by the next cleanup run; `failed=N` in the cleanup summary counts only reconciliation failures.

Concurrency tests (`ConcurrentDeletionTest`, `DatabaseTruncation` instead of transaction wrapping, because a transaction hides rows from other connections): four real PHP processes boot the application with their own connections, wait for the same start timestamp and call the service. Exactly one prints `won` and exactly one outbox row exists, for both reasons. A manual delete racing an expired document loses. There is also a deterministic double-call test and a test that the unique index rejects a second event. The child processes take `DB_DATABASE` from the running config so they stay compatible with per-process databases (contract 3.12).

### One cleanup run

Per run: at most `--batch` (default `CLEANUP_BATCH_SIZE`, 100) expired claims, ordered by `expires_at` (uses the `(deleted_at, expires_at)` index), then at most `--batch` reconciliations. Throughput is one batch per minute; raise the batch size if a backlog is expected. Documents claimed in the same run are not retried in the reconciliation of that run. The logical expiry (`expires_at`) hides a document immediately; the file may stay on disk for up to one schedule interval.

`withoutOverlapping(10)`: the default mutex lives 24 hours and Redis persistence keeps it across restarts, so a scheduler killed mid-run would block cleanups for a day. 10 minutes is far above the run time. The schedule runs the command with `--quiet` and `appendOutputTo('/proc/1/fd/1')`: Laravel sends scheduled output to `/dev/null`, which hid the structured log line. Now `docker compose logs scheduler` shows the JSON line `documents.cleanup {batch, claimed, lost, reconciled, failed}` and no plain text.

### Testing endpoints and CSRF

The routes are loaded from `bootstrap/app.php` (`then:` callback, same place as `/health`) only when `config('documents.testing_endpoints')` is true and the environment is not `production`. They live outside the `web` middleware group, so they have no session, cookies or CSRF check, and no global CSRF exception exists. Since they are never registered in production, this does not weaken CSRF anywhere that matters. Tests prove: routes absent with the flag off, absent in production with the flag on, present in staging with an empty middleware list, and that in the same staging-like app a web-group `DELETE` without a token gets 419 (so CSRF is active for everything else). The gating tests boot the application with the settings before the routes load (`afterBootstrapping(LoadConfiguration::class, ...)`); `config()` inside a test would be too late.

### Fixtures

`tests/Fixtures/generate-fixtures.php` writes `sample.pdf`, `sample.docx`, `fake.pdf` (MZ header), `corrupted.docx` (60 % of a valid file), `macro.docx` (`word/vbaProject.bin` plus macro content types), `bomb.docx` (20 MiB of zeros, 21 KB on disk), `plain.txt`, `docx-content.pdf`. Zip mtimes are fixed and `[Content_Types].xml` is the first entry; two runs gave identical SHA-256 hashes. The dev image has no bind mount, so the generator is run with the fixtures directory mounted (command in the file header). The files are binary in `.gitattributes`.

For the seeder the app image needs `sample.pdf` and `sample.docx`, but `tests/` is not part of it. The `app` stage of the Dockerfile copies those two files from `tests/Fixtures/files` into `database/seeders/fixtures/` at build time: one source of truth, no committed duplicates, and a test checks the two locations are byte-identical.

### Seeder

Fixed ULIDs, skipped when the row exists in any state, so after the seeded documents expire (24 h) or are deleted they are not recreated until the database volume is destroyed. The staging `init` service did not mount `documents-storage`, so on the first run the seeded files landed in a throw-away container filesystem and the rows pointed at nothing. Fixed in `4c809a1` (the volume is now mounted into `init`). `DatabaseSeeder` still skips the staging seeder in production (tested).

### Smaller choices

- Original names: control characters, bidi overrides and line separators are removed, both separators count as path separators, basename only, whitespace collapsed, leading/trailing dots and spaces trimmed, 200 characters (extension kept), unicode kept, fallback `document.<ext>`. HTML is not escaped on the server; the UI renders names with `.text()`.
- Storage failures: any error while writing (including a non-writable root) becomes `DocumentStorageException`, rendered as `503 {"message": "The document could not be stored..."}`. The path stays in the log only.
- Document ids are generated lowercase (Laravel's `HasUlids`); the plan's examples show upper case. The `ai_ci` collation makes lookups case-insensitive anyway.
- No foreign key from the outbox to `documents` (not in the plan); the relation exists in Eloquent only.
- `size_human`: `Number::fileSize($bytes, 0, 1)` (`1.2 KB`, `5 MB`). Laravel rounds anything above 0.9 KB up, so 999 bytes shows `1 KB`.

## Modified components

New: migrations (4), `app/Enums/*`, `app/Models/{Document,DocumentDeletionEvent,NotificationDelivery}.php`, `app/Support/Timestamp.php`, `app/Services/Documents/**`, `app/Rules/DocumentContent.php`, `app/Http/{Requests,Resources}/*`, `app/Http/Controllers/{DocumentController,Testing/DocumentTestingController}.php`, `app/Console/Commands/CleanupDocuments.php`, `routes/testing.php`, `database/factories/DocumentFactory.php`, `tests/Fixtures/**`, `tests/Concerns/InteractsWithDocuments.php`, tests under `tests/Unit/Documents`, `tests/Feature/Documents`, `tests/Feature/Testing`, `tests/Feature/{StagingSeederTest,StorageNotServedTest}.php`.
Changed: `config/{auth,database,filesystems}.php`, `app/Providers/AppServiceProvider.php` (DOCX inspector binding, `uploads` limiter), `bootstrap/app.php` (testing routes, 503 rendering), `routes/{web,console}.php`, `database/seeders/StagingSeeder.php`, `Dockerfile` (sample files), `docker-compose.staging.yml` (`init` mounts the documents volume).
Removed: skeleton `users`/`cache`/`jobs` migrations, `App\Models\User`, `UserFactory`.

Pre-release migration note: the skeleton migrations were deleted, not reversed. An existing staging database that ran them keeps the unused tables and a `failed_jobs` table; a new `failed_jobs` migration would then fail with "table exists". Staging volumes are disposable (`make staging-destroy`), no production database exists yet.

## Validation

All commands from WSL Debian in the repository root; Docker Desktop, MySQL 9.7.4 `documents_test`.

| Command | Result |
|---|---|
| `make lint` | PASS, 81 files |
| `make analyse` | `[OK] No errors` |
| `make test-unit` | 61 passed (95 assertions), 0.4 s |
| `make test-integration` | 80 passed (399 assertions), about 17 s |
| `make ci` | exit 0, 1 m 03 s warm (1 m 23 s when the image had to be rebuilt) |

Unit suite: inspectors with fixtures and generated zips (entry count, total size, ratio, traversal names, encrypted, VBA, content types, missing parts), name sanitiser, storage path, payload v1, resource shape. Feature/Integration suite on MySQL: upload (PDF, DOCX, client MIME ignored, 10 rejection cases, size boundary exact and +1 byte, metadata with microseconds in UTC, retention, unique internal names, name sanitising, storage failure 503 without paths, DB failure removes the file, per-IP 429), listing (order and tie-break, pagination meta, `per_page` from config, expired hidden before cleanup, scope boundary at the microsecond), deletion API (event payload, 404 cases, no second event, expired document not deletable, missing file), cleanup command (expired reason, batch bound, oldest first, invalid `--batch`, missing file, reconciliation, failed removal retried, schedule definition), concurrency (4 processes), real local disk, seeder (idempotent, fixtures identical), testing endpoint gating, `/storage/x` 404.

Staging (`make staging-destroy && make staging`, exit 0, all services healthy, `init` exited 0):

```
GET /api/documents                      -> total 2 (the seeded documents), files present in the volume
POST /api/documents sample.pdf          -> 201  (X-XSRF-TOKEN from the XSRF-TOKEN cookie of GET /)
POST /api/documents sample.docx         -> 201
POST fake.pdf / macro.docx / bomb.docx  -> 422 "Only PDF and DOCX documents are allowed." /
                                           "DOCX files with macros are not allowed." / "...suspicious compression ratio."
POST without a CSRF token               -> 419
GET /api/documents                      -> total 4
DELETE /api/documents/{id}              -> 204; outbox row with reason "manual", published_at NULL
DELETE again                            -> 404, still one event
GET /storage/x                          -> 404
POST /_testing/documents/{id}/expire    -> 200, list total drops at once, file still on the volume
POST /_testing/cleanup                  -> {"claimed":1,"lost":0,"reconciled":0,"failed":0}; row reason "expired", purged_at set, file gone
make staging-seed (twice more)          -> still 2 rows
```

Scheduler: expired a document through the endpoint at 15:35:16 without calling `/_testing/cleanup`; the scheduler claimed it at 15:36:00 (`deletion_reason=expired`, `purged_at` set, file removed). After the log fix the scheduler container logs `{"message":"documents.cleanup","context":{"batch":100,"claimed":0,...}}` every minute.

Timing note for contract 3.12 (not part of this stage): cold `make ci` with a rebuilt image 1 m 23 s, warm 1 m 03 s; the integration suite itself runs in about 17 s serially.

`make staging-stop` was run at the end.

## Commits

| Hash | Subject |
|---|---|
| `ba458cb` | fix(storage): stop serving the local disk |
| `b29c8c9` | chore(db): drop unused skeleton tables and the User model |
| `a848640` | feat(documents): add schema and models |
| `8166618` | feat(upload): validate PDF and DOCX content |
| `6a547fa` | feat(upload): store documents and expose upload API |
| `819c4b3` | feat(documents): add listing and manual deletion API |
| `1473f20` | feat(cleanup): expire documents through the scheduler |
| `66e51b0` | feat(seed): seed staging documents with real files |
| `c6462d7` | test(documents): cover upload, listing, deletion, cleanup and seeding |
| `4c809a1` | fix(compose): mount the documents volume into the staging init service |
| `2980731` | fix(documents): give the 404 on delete a message |
| `8256ba5` | fix(cleanup): keep the scheduled run's log line in the container log |

## Known limitations

- No RabbitMQ code: outbox rows stay unpublished (`published_at NULL`) until the Stage 04 relay exists.
- One cleanup batch per minute (`CLEANUP_BATCH_SIZE`); a large backlog drains over several runs.
- `failed` in the cleanup summary counts reconciliation failures only; a failed removal right after a claim is only visible in the `documents.purge_failed` log.
- CSRF is not exercised by PHPUnit (Laravel skips it in the `testing` environment); it is verified by the staging `curl` run (419 without token) and by the 419 test in an app booted as `staging`.
- DOCX size limits trust the zip headers (nothing is unpacked here); downstream consumers must re-check if they ever extract.
- Seeded staging documents expire after 24 h and are not recreated until the database volume is destroyed.
- Orphan files (a crash between file write and row insert) are not swept; the insert-failure path removes the file, a process kill in between would leave it.
- Staging databases created before this stage need `make staging-destroy` (see the migration note above).
- Pint's `php_unit_method_casing` rewrites `test*` method names in test classes, so helper methods in tests must not start with `test`.

## Orchestrator review

Reviewed `ba458cb..866e7fc`: `DocumentDeletionService` (conditional claim + outbox insert in one transaction with deadlock retries, file removal after commit, missing file = success, reconciliation via `purge()`), `DocumentCleanupService`, `DocxInspector` (no extraction; entry count, total uncompressed size, per-entry ratio > 100:1 above 1 MiB, unsafe names, encryption, macro parts and content types; bounded read of `[Content_Types].xml`), `DocumentController` (thin), routes, schedule (`withoutOverlapping(10)`, `onOneServer()`).

Validation re-executed by the orchestrator on merged `main` (`215aacf`, Stages 03 + 05 + 06a + 08a): `make ci` → exit 0; Pint PASS (85 files), PHPStan no errors, Unit 61 passed (95 assertions), Feature+Integration 87 passed (459 assertions). Warm timings before Stage 03b: `make ci` 72 s, `make test-unit` 8 s.

Findings:
1. **Cleanup throughput** — `documents:cleanup` processes one bounded batch per minute; with more than `CLEANUP_BATCH_SIZE` expirations per minute the physical-cleanup backlog grows without bound. Correction: loop over bounded batches within a time budget shorter than the schedule interval (delegated with Stage 03b as a separate `fix(cleanup)` commit).
2. Merge conflict in `routes/web.php` with Stage 05 resolved by the orchestrator in `215aacf` (skeleton welcome route removed; page block first, API block second).
3. Process deviation: PHP edits were made with direct file tools rather than Serena (approved fallback; no functional impact).
4. Accepted limitations: seeded documents are not recreated after expiry; existing staging volumes need `make staging-destroy` because skeleton migrations were deleted pre-release.
