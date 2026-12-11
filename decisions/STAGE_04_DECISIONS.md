# Stage 04: Messaging (draft)

Outbox relay, RabbitMQ with publisher confirms, consumer and email.

## Implemented functionality

- **`App\Queue\ConfirmingRabbitMQQueue`** (connection option `worker`). Puts the main channel into confirm mode once per channel (`getChannel()` is overridden, helper channels from `createChannel()` stay normal), publishes every message with `mandatory=true` and waits with `wait_for_pending_acks_returns(confirm_timeout)`. A nack, a `basic.return` (unroutable) or a missing confirm raises `PublishNotConfirmedException`. The nack/return handlers only record the fact and the exception is thrown after the wait returns, because a return is followed by an ack and throwing inside the handler would leave php-amqplib's pending-confirm list dirty. After a timeout or any other publish error the channel is closed and dropped, so a late ack cannot be taken for the confirm of the next message. The delayed retry publish of the library (`laterRaw`, used by `release()`) goes through the same method, so retries are confirmed too.
- **Connection settings** (`config/queue.php`): `heartbeat` 30 (`RABBITMQ_HEARTBEAT`), `read_timeout` and `write_timeout` = 2 x heartbeat (php-amqplib takes the minimum of the two and refuses less than 2 x heartbeat; the library has no `read_write_timeout` key), `connection_timeout` 3 s (new optional variable `RABBITMQ_CONNECTION_TIMEOUT`), `channel_rpc_timeout` 10 s, `confirm_timeout` 5 s (`RABBITMQ_CONFIRM_TIMEOUT`, already in the plan). The connection is lazy, so nothing connects until the first publish or consume.
- **Topology** (`App\Queue\MessagingTopology`, command `php artisan messaging:setup [connection]`). Declares the durable `notifications.failed` first and then the durable `notifications` with the arguments the library itself uses for `reroute_failed=true` (`x-dead-letter-exchange=""`, `x-dead-letter-routing-key="notifications.failed"`). The arguments are not copied: `ConfirmingRabbitMQQueue::queueArguments()` returns what `getQueueArguments()` of the library returns. Delay queues (`notifications.delay.<ms>`, TTL + DLX back into `notifications`, `x-expires`) stay with the library. The `queue-worker` command runs `messaging:setup` instead of `rabbitmq:queue-declare` (which created `notifications` without any dead-letter argument, so `reroute_failed` had no effect); the relay ensures the topology before its first publish of a run.
- **Outbox relay** (`App\Services\Outbox\OutboxRelay`, command `outbox:relay {--batch=}`, default `OUTBOX_BATCH_SIZE`). One transaction per run: due rows (`published_at IS NULL AND (next_attempt_at IS NULL OR next_attempt_at <= now)`, ordered by id, `limit batch`) are selected `FOR UPDATE SKIP LOCKED`, each is pushed as `SendDocumentDeletedNotification(payload v1)` to the queue `notifications` of the `rabbitmq` connection, then `published_at` is set. Nothing touches the broker when no row is due. The schedule is `outbox:relay --quiet` every 10 s, `withoutOverlapping(1)`, `onOneServer()`, output appended to `/proc/1/fd/1` (same as the cleanup).
- **Job** `SendDocumentDeletedNotification`: `$tries = 5`, `$backoff = [10, 30, 60, 120]`, `$timeout = 45`, `$failOnTimeout`, `failed()` writes the structured error `notifications.failed` (event id, document id, reason, exception). Idempotent by `event_id` (`notification_deliveries`, read before sending, `insertOrIgnore` after the send). The mail is sent synchronously. Missing or invalid `NOTIFICATION_EMAIL` raises `InvalidNotificationException` (retries, then the dead-letter queue, errors in the log). An event with another `schema` or without `event_id` is dead-lettered at once (`$this->fail()`): retrying cannot repair it.
- **Mail** `DocumentDeletedMail` (not `ShouldQueue`): subject `Document deleted: <name>` (control characters in the name replaced by spaces, so no header injection), HTML view `resources/views/mail/document-deleted.blade.php` (`{{ }}` escapes user data) and plain-text view `document-deleted-text.blade.php` (`{!! !!}` on purpose, otherwise `&` would arrive as `&amp;`). Content: name, reason (`Deleted manually` / `Expired: the retention period ended and the document was removed automatically`), uploaded and deleted time in UTC, document id, event id.
- **Consumer**: `queue-worker` runs `messaging:setup && exec php artisan rabbitmq:consume rabbitmq --queue=... --tries=5 --timeout=60 --max-time=3600 --sleep=1 --prefetch-count=1`. `--prefetch-count=1` (library default 1000) keeps at most one unacknowledged message in the worker. **`App\Queue\RabbitMQConsumer`**: see decisions below, the library's own consume loop does not run on this Laravel version.
- `config/mail.php`: smtp `timeout` is now `MAIL_TIMEOUT` (default 20 s) instead of null, so a hanging SMTP server ends before the job timeout.

## Decisions and rationale

### Classic durable queues, not quorum

The broker is a single node, so replication (the point of quorum queues) gives nothing here. The retry design of the library (delay queues with TTL and dead-lettering back into the main queue) and the failure path (`reject` -> DLX -> `notifications.failed`) rely on dead-lettering; quorum queues dead-letter at-most-once unless `x-dead-letter-strategy=at-least-once` (which also needs `overflow=reject-publish`). Durable queues plus persistent messages (`delivery_mode=2`, set by the library) survive a broker restart, and publisher confirms cover the hand-over to the broker. RabbitMQ 4.4 reports `x-queue-type: classic` on every queue declared without the argument; declaring with and without it is equivalent.

### Topology: one source of truth, no PRECONDITION_FAILED

`MessagingTopology::ensure()` is the only code that declares `notifications` and `notifications.failed`. The library declares the main queue only when a passive check says it does not exist, with the same `getQueueArguments()`; tests cover both orders (library first, then setup; setup first, then publish and retry) and a repeated setup. The dead-letter target is the default exchange, so no exchange or binding is needed; a non-empty `failed_exchange` is rejected with a `LogicException`.

**Existing environments.** A `notifications` queue created by the Stage 02 command (no arguments) is incompatible. `messaging:setup` fails loudly (non-zero exit, so the `queue-worker` container restarts and the log shows the reason) and names the fix: `docker compose exec rabbitmq rabbitmqctl delete_queue notifications` (safe while empty) and start again. It never deletes a queue on its own. The staging stack of the orchestrator has such a queue, so this step is needed once after merging.

### The library's consumer is incompatible with Laravel 13.46

`laravel-queue-rabbitmq` 15.0.2 `Consumer::daemon()` calls `Worker::registerTimeoutHandler($job, $options)` and treats the result of `stopIfNecessary()` as an exit code; Laravel 13.x changed both (four arguments, `[status, reason]`). With `pcntl` loaded, `rabbitmq:consume` died with `ArgumentCountError` on the first message (found by the process test, not by reading). No newer library version exists (15.0.2 is the latest). `App\Queue\RabbitMQConsumer` is the same loop on the current Worker API and replaces the `rabbitmq.consumer` binding in `AppServiceProvider` (package providers register first). `composer.json`/`composer.lock` stay untouched (Stage 03b owns them). Remove the class when the library catches up.

### Backoff formulas

- **Outbox publish** (`OutboxBackoff`): `min(300, 5 * 2^(n-1))` seconds after the n-th failed attempt: 5, 10, 20, 40, 80, 160, 300, 300, ... Attempts are unbounded (an event is never dropped); the cap keeps the wait after an hour-long outage to five minutes.
- **Job retries**: 5 attempts, waits 10, 30, 60, 120 s (library delay queues), then the dead-letter queue and a `failed_jobs` row.

### Relay semantics

- The batch runs in one transaction and ends at the first failed publish (only that row gets `attempts++`, `next_attempt_at`, truncated `last_error` (1000 characters), a structured `outbox.publish_failed` error). With the broker down this costs one connection timeout (3 s, in practice immediate: DNS or connection refused) instead of one per row while rows are locked, and the scheduler loop is not blocked. The remaining rows are due at the next run. One failing row cannot starve the others: it leaves the due set until its backoff passes.
- `FOR UPDATE SKIP LOCKED` makes concurrent relays safe (they take different rows); `onOneServer()` is kept only to avoid pointless runs. Laravel keys the one-server mutex by minute but memoises the result in the `schedule:run` process, so it does not turn the 10-second repetition into one run per minute (checked in the vendor source and in the scheduler log: runs at :00, :10, :20, ...).
- Time comes from `now()` and comparisons use `Timestamp::db()` strings (microseconds, UTC), as in Stage 03.

### Delivery guarantees and limitations

- **Outbox to broker: at least once.** `published_at` is written after the confirm. If the relay dies (or the commit fails) between the confirm and the commit, the row is published again; the consumer dedupes by `event_id`.
- **Broker to mail: at least once.** The message is acknowledged after the job returns. The mail is handed to SMTP before the dedupe row is inserted, so a crash or kill between the two, or two consumers handling the same duplicate at the same moment, can send the email twice. A redelivery of an already recorded event is skipped and acknowledged.
- A job that exceeds its timeout (45 s) fails at once (`$failOnTimeout`), is dead-lettered without retries, and the worker process is killed by Laravel's timeout handler (the container restarts it). Without the flag a timeout would redeliver the message with an unchanged attempts header, i.e. without bound. 45 s is above the SMTP timeout (20 s) and below the 60 s after which the broker drops a connection that missed two heartbeats (nothing answers heartbeats while a job runs). Covered by `ConsumerProcessTest` (2 s timeout on a 30 s fixture job).
- A failed publish inside a consumer callback (the retry `release()` while the broker misbehaves) drops the channel; the consumer loop ends and the container restarts the worker. The unacknowledged message returns to the queue.
- `rabbitmq:consume` exits with status 0 whatever the worker status was (the library's `handle()` is `void`); the container relies on the restart policy.
- Unroutable messages cannot happen in normal operation (the topology exists before every publish), but are detected (`mandatory` + return) and reported as a failed relay attempt.
- Ordering is not guaranteed after retries; not needed here.

### Test design

Queue names in tests are unique (`test.<parallel token>.<random>`) and deleted with their `.failed` and `.delay.1000` queues before the app is torn down (`beforeApplicationDestroyed`; an `#[After]` method runs after the application is gone and silently cleaned nothing, which showed up as leftover queues in the broker). The staging worker only reads `notifications`, so tests never compete with it. The broker-outage test points a second connection at a closed port. `ConsumerProcessTest` starts the real `rabbitmq:consume` as a child process with a slow fixture job.

## Modified components

New: `app/Queue/{ConfirmingRabbitMQQueue,PublishNotConfirmedException,MessagingTopology,RabbitMQConsumer}.php`, `app/Console/Commands/{SetupMessaging,RelayOutbox}.php`, `app/Services/Outbox/{OutboxRelay,OutboxRelayResult,OutboxBackoff}.php`, `app/Jobs/{SendDocumentDeletedNotification,InvalidNotificationException}.php`, `app/Mail/DocumentDeletedMail.php`, `resources/views/mail/*`, tests (`tests/Unit/{Queue,Outbox,Mail,Jobs}`, `tests/Feature/{Notifications,Outbox}`, `tests/Integration/Messaging`, `tests/Concerns/UsesRabbitMQ.php`, `tests/Fixtures/Jobs/SlowJob.php`).
Changed: `config/queue.php`, `config/mail.php` (smtp timeout), `routes/console.php` (relay schedule), `docker-compose.yml` (`queue-worker` command), `app/Providers/AppServiceProvider.php` (consumer binding).

## Validation

Commands run from WSL Debian in the worktree with `STAGING_PROJECT=documents-safe-s04 IMAGE_TAG=s04 TEST_IMAGE=documents-safe-dev:s04 STAGING_HTTP_PORT=18080 MAILPIT_UI_PORT=18025 RABBITMQ_UI_PORT=25672`.

| # | Command | Result |
|---|---|---|
| 1 | `make lint` | PASS, 109 files |
| 2 | `make analyse` | `[OK] No errors` |
| 3 | `make test-unit` | 88 passed (178 assertions), 0.8 s |
| 4 | `make test-integration` | 125 passed (699 assertions), 28 s (includes the real broker and real `rabbitmq:consume` child processes: SIGTERM, SIGKILL and job-timeout cases) |
| 5 | `make ci` (after `git merge main`) | exit 0, 1 m 01 s with the image already built |

The first `make test-integration` run found two real problems that unit tests could not: `rabbitmq:consume` crashing on the first message (library incompatible with Laravel 13.46, see below) and `#[After]` test-queue cleanup running after the application was gone. Test queues left in the broker after the final run: none (`rabbitmqctl list_queues` shows only `notifications` and `notifications.failed`).

### Staging (`make staging`, project `documents-safe-s04`)

- Upload through the API (CSRF token from the page), `DELETE` -> 204; `POST /_testing/documents/{id}/expire` + `POST /_testing/cleanup` for the second one. Mailpit (`/api/v1/messages`) showed both emails within the same second, to `admin@documents-safe.test`: `Document deleted: manual one & <b>.pdf` with `Reason: Deleted manually` (HTML shows `manual one &amp; &lt;b&gt;.pdf`) and `Document deleted: will-expire.docx` with the expired reason.
- Scheduler log: `outbox:relay` runs every 10 s (16:14:00, :10, :20, ...), including across the minute change; the line `outbox.relay` is written only when rows were selected.
- RabbitMQ stopped: the upload and `DELETE` answered 204 in 31 ms and `/health` stayed `ok`; the relay logged `outbox.publish_failed` with attempts 1, 2, 3 and `next_attempt_at` +5 s, +10 s, +20 s (`php_network_getaddresses` error, immediate); the row stayed in MySQL with `published_at NULL`. After `docker start`, the queue-worker (restarted by its policy) re-ran `messaging:setup`, the relay published at the next due run and the email arrived (`Document deleted: during-outage.pdf`); `published_at` set, `attempts` 3.
- `rabbitmqctl list_queues name durable arguments type`: `notifications true [{"x-dead-letter-exchange",[]},{"x-dead-letter-routing-key","notifications.failed"},{"x-queue-type","classic"}]`, `notifications.failed true [{"x-queue-type","classic"}]`.
- Graceful stop: `docker stop` of an idle `queue-worker`: exit code 0 in 0.45 s, log `Worker STOPPED Interrupted`. With a running job (4 s fixture job, real `rabbitmq:consume` child process, `ConsumerProcessTest`): SIGTERM at job start -> the job ran to the end, the message was acknowledged (queue empty), exit status 0. SIGKILL at job start -> the job did not finish, the message was back in the queue (1 ready) within seconds. Both run in `make test-integration`.
- Retry and dead letter in the real worker (one-off container with `NOTIFICATION_EMAIL=not-an-address`, `rabbitmq:consume --tries=5`): attempts at 16:19:12, 16:19:22 (+10 s), 16:19:52 (+30 s), 16:20:52 (+60 s), 16:22:52 (+120 s); after the fifth the message was in `notifications.failed` (1 message), `notifications` empty, one row in `failed_jobs`, and the `notifications.failed` error with event id and exception in the container log.

## Commits

| Hash | Subject |
|---|---|
| `e3a41f1` | feat(queue): publish with rabbitmq publisher confirms |
| `4c44cf3` | feat(messaging): declare notification queues and dead-letter queue |
| `edd949d` | feat(notifications): send deletion emails from the queue consumer |
| `f34684b` | feat(outbox): relay deletion events to rabbitmq |
| `d54667e` | fix(queue): run the rabbitmq consumer on the current worker api |
| `774ab4a` | test(messaging): cover confirms, topology, relay, job, mail and consumer |
| `6fd7569` | test(messaging): delete test queues before the application is torn down |
| `79598b3` | docs(stage-04): add stage decisions draft |
| next commit | fix(notifications): dead-letter jobs that exceed their timeout, test it (this edit) |

`main` was merged into the branch twice (Stage 03b test-image and Makefile changes); no conflicts.

## Known limitations

- The suites ran serially. Paratest is not on `main` yet, so `php artisan test --parallel` is unverified; the tests were written for it (unique queue names with the parallel token, per-test temp directories, no shared keys) but not run that way.
- Files outside the Stage 04 list were touched where the work required it: `config/mail.php` (smtp timeout), `app/Providers/AppServiceProvider.php` (consumer binding). Two optional environment variables are new and not in plan 3.8: `RABBITMQ_CONNECTION_TIMEOUT` (default 3) and `MAIL_TIMEOUT` (default 20).
- The first four commits fail phpstan on their own (untyped `publishBasic()` parameters, a dead catch); the fixes landed in later commits of the same branch.
- The library's consumer is replaced by a local copy of its loop (see above); a library update that fixes the incompatibility makes `RabbitMQConsumer` redundant.
- A stale `notifications` queue without dead-letter arguments (Stage 02) must be deleted once by hand.
- `failed_jobs` rows are written by `rabbitmq:consume` (the work command's listener), not by `Worker::runNextJob`; the in-process integration tests therefore assert the dead-letter queue, and the staging check below asserts `failed_jobs`.
- Duplicate emails after a crash between send and dedupe insert (documented above).
- Notification mail is plain `smtp` with fixed 20 s timeout; no per-message retry classification (every exception retries up to 5 times).
- Container logs of the scheduler contain Laravel's two-line "Running [...]" output for every 10-second relay run (12 lines a minute); this comes from `schedule:run`, not from the relay, and could be silenced only by changing how the scheduler is run.

## Orchestrator review

Reviewed `ConfirmingRabbitMQQueue` (confirm mode per channel; nack/return handlers only record, the exception is raised after `wait_for_pending_acks_returns`; channel discarded after a failed publish so a late ack cannot confirm the next message), `MessagingTopology` (queue arguments taken from the library's own `getQueueArguments()` → no `PRECONDITION_FAILED`), `OutboxRelay` (`FOR UPDATE SKIP LOCKED`, stops the batch at the first failure, never drops rows; `after_commit => false` explicitly, so publishing inside the relay transaction is not deferred), `RabbitMQConsumer`. The library bug was verified in vendor source: `Consumer.php` calls `registerTimeoutHandler($job, $options)` while Laravel 13.46 `Worker::registerTimeoutHandler()` takes four arguments — the adapted copy is justified and documented with its removal condition. Process note: the first four commits do not pass PHPStan on their own (fixed later in the branch; history not rewritten). Merged in `a06716e`; validation on merged `main`: see Stage 03b review (130 integration tests in parallel, OK).
