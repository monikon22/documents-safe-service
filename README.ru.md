[English](README.md) | **Русский**

# Documents Safe

Веб-приложение для хранения PDF и DOCX с ограниченным сроком хранения. Файл загружается через браузер без перезагрузки страницы, по умолчанию живёт 24 часа, потом удаляется автоматически. О каждом удалении, ручном или автоматическом, уходит email-уведомление через RabbitMQ.

![Демо: загрузка DOCX, список документов, удаление с подтверждением и письмо об удалении в Mailpit](docs/demo.gif)

Содержание:

1. [Назначение проекта](#purpose)
2. [Что реализовано](#features)
3. [Технологический стек](#stack)
4. [Архитектура](#architecture)
5. [Сервисы Docker](#services)
6. [Загрузка и срок хранения файла](#lifecycle)
7. [Уведомления через RabbitMQ](#notifications)
8. [Установка staging](#staging)
9. [Установка production](#production)
10. [Команды make](#make-targets)
11. [Внешние базы данных и профиль internal-dbs](#databases)
12. [Переменные окружения](#env)
13. [Инициализация базы данных](#db-init)
14. [Постоянные тома](#volumes)
15. [Mailpit](#mailpit)
16. [Интеграция с Traefik](#traefik)
17. [Настройка TLS](#tls)
18. [Версионирование и кеширование фронтенда](#assets)
19. [Запуск тестов](#tests)
20. [Выбор затронутых E2E-тестов](#e2e-affected)
21. [CI/CD](#ci)
22. [Публикация в GHCR](#ghcr)
23. [Политика хранения образов](#retention)
24. [Обновление и откат образов](#updating)
25. [Решение проблем](#troubleshooting)
26. [Ограничения и компромиссы](#limitations)

<a id="purpose"></a>
## Назначение проекта

Проект выполняет тестовое задание Middle PHP: хранилище PDF и DOCX с автоматическим удалением через 24 часа, страница управления файлами и уведомления о каждом удалении через RabbitMQ. Задание расширено до приложения, которое можно выкатить в production: оно работает на Octane и FrankenPHP, собирается в один Docker-образ, разворачивается за Traefik и покрыто тестами.

Авторизации в приложении нет, этого не требовало задание. Любой, кто открыл адрес, видит все файлы и может удалить любой из них. Для публичного адреса это нужно закрыть снаружи, например базовой авторизацией на уровне Traefik.

Проект разработан с ИИ-агентами: Claude Opus 5.5 был оркестратором и ревьюером, Claude Sonnet 5.5 реализовывал этапы, а Claude Fable 5.2 подключался советником. Промпты, распределение ролей и обоснование решений собраны в [`decisions/PROMPTS_AND_REASONING.ru.md`](decisions/PROMPTS_AND_REASONING.ru.md), требования к проекту лежат в [`decisions/MAIN_PROMPT.md`](decisions/MAIN_PROMPT.md).

<a id="features"></a>
## Что реализовано

- Асинхронная загрузка PDF и DOCX через jQuery AJAX с индикатором прогресса. Ошибки валидации и результат показываются без перезагрузки.
- Серверная проверка: расширение, содержимое (сигнатура файла и `finfo`), структура PDF, безопасный разбор DOCX без распаковки на диск. Максимальный размер по умолчанию 10 МиБ, настраивается.
- Файл хранится под сгенерированным именем `<ulid>.<ext>` на приватном диске. Исходное имя остаётся только в метаданных, в MySQL.
- Страница `/documents`: список с пагинацией, размер, дата загрузки, срок жизни и обратный отсчёт, удаление с подтверждением в модальном окне. Состояния загрузки, пустого списка и ошибки тоже есть.
- Срок хранения задаётся `FILE_RETENTION_SECONDS` (по умолчанию 86400). Просроченный файл исчезает из приложения сразу, физически его удаляет планировщик.
- Ручное и автоматическое удаление идёт через один сервис. Параллельные попытки удалить один файл дают ровно одно событие.
- Уведомление о каждом удалении через RabbitMQ: transactional outbox, publisher confirms, повторы с задержкой, dead-letter очередь.
- Лимит загрузок по IP, CSRF-защита, вывод пользовательских данных только через `.text()`, JSON-логи в stderr, эндпоинты `/up` и `/health`.

<a id="stack"></a>
## Технологический стек

| Компонент | Версия | Зачем |
|---|---|---|
| PHP | 8.6.0 (ZTS, из образа FrankenPHP) | рантайм |
| Laravel | 13 (framework ^13.46) | приложение |
| Laravel Octane + FrankenPHP | Octane ^2.27, FrankenPHP 1.14.1 (Caddy 2.11.9) | единственный HTTP-сервер: динамика и статика |
| MySQL | 9.7.4 | метаданные, outbox |
| Redis | 8.12.2 (AOF) + predis 3.x | кеш, сессии, блокировки планировщика, rate limiter |
| RabbitMQ | 4.4.1 (management) | очередь уведомлений |
| vladimir-yuldashev/laravel-queue-rabbitmq | ^15.0.2 | интеграция Laravel с AMQP |
| Mailpit | v1.35.0 | тестовый SMTP, веб-интерфейс и API (staging) |
| Vite | 8.4.x | сборка фронтенда |
| Bootstrap | 5.3.9 (+ Popper 2.11.8) | интерфейс |
| jQuery | 4.1.0 | AJAX и работа со страницей |
| Playwright | 1.66.0 | E2E-тесты |
| Node.js | 26.15.0 | только на этапе сборки образа |
| PHPUnit, Paratest, Larastan, Pint | PHPUnit 13.5, Paratest 7.31, Larastan 3.16, Pint 1.32 | тесты, статический анализ (уровень 6), стиль |

Почему predis, а не phpredis: расширение phpredis не собирается под PHP 8.6 (ошибка компиляции в `redis_cluster.c`), поэтому во всех шаблонах стоит `REDIS_CLIENT=predis`. Predis написан на PHP и обычно чуть медленнее, для этого проекта разница несущественна.

Фронтенд собран на Bootstrap и jQuery без Vue, React и Livewire. CDN не используются: все файлы отдаёт само приложение.

<a id="architecture"></a>
## Архитектура

Все PHP-сервисы работают из одного образа. HTTP обслуживает только FrankenPHP: он отдаёт файлы из `public/` и передаёт остальные запросы воркеру Octane. Отдельного Nginx или PHP-FPM нет.

```mermaid
flowchart LR
    user(["Браузер"]) --> traefik["Traefik (внешний)"]
    traefik --> app["app: FrankenPHP + Octane, порт 8000"]
    app --> mysql[("MySQL")]
    app --> redis[("Redis")]
    app --> files["том documents-storage"]
    sched["scheduler: schedule:work"] --> mysql
    sched --> files
    sched --> redis
    mysql -. "таблица outbox" .-> sched
    sched -- "outbox:relay" --> rmq["RabbitMQ"]
    rmq --> worker["queue-worker"]
    worker --> mysql
    worker --> smtp["SMTP или Mailpit"]
```

Traefik в стек не входит: он работает отдельно, а `app` только размечает себя метками (см. [Интеграция с Traefik](#traefik)).

<a id="services"></a>
## Сервисы Docker

| Сервис | Где | Ответственность |
|---|---|---|
| `app` | всегда | Octane на FrankenPHP: страницы, JSON API, статика. Публикует хешированные ассеты в общий том. Единственный сервис с `build:` |
| `scheduler` | всегда | `php artisan schedule:work`: `documents:cleanup` каждую минуту и `outbox:relay` каждые 10 секунд |
| `queue-worker` | всегда | `rabbitmq:consume`, отправка писем |
| `rabbitmq` | всегда | официальный образ `rabbitmq:4.4.1-management-alpine`, данные в томе |
| `mysql` | профиль `internal-dbs` | `mysql:9.7.4`, utf8mb4 / `utf8mb4_0900_ai_ci` |
| `redis` | профиль `internal-dbs` | `redis:8.12.2-alpine`, AOF, обязательный пароль |
| `init` | staging | одноразово: ждёт MySQL, выполняет `migrate --force` и `StagingSeeder` |
| `mailpit` | staging | приём почты, веб-интерфейс и API |
| `tests` | профиль `tests`, staging | контейнер для lint, анализа и тестов (цель `dev`, без bind mount) |

`app`, `scheduler`, `queue-worker` и `init` работают из одного образа. Секция `build:` есть только у `app`, остальные берут образ `${APP_IMAGE}:${IMAGE_TAG}`, поэтому `docker compose build` собирает его один раз. Контейнеры работают от пользователя `app` (UID 1000) с `cap_drop: ALL` и `no-new-privileges`. Порты MySQL, Redis и RabbitMQ наружу не публикуются. В staging на `127.0.0.1` открыты только приложение, Mailpit и интерфейс RabbitMQ. Health check у `scheduler` и `queue-worker` проверяет, что нужный процесс жив, у `app` проверяет `/health`.

Цели Dockerfile: `base` (FrankenPHP и расширения) → `vendor` (Composer без dev-пакетов) → `assets` (Node, сборка Vite) → `app` (production-образ без Node и dev-инструментов). Цель `dev` добавляет dev-зависимости и тесты. Слои с зависимостями зависят только от lock-файлов, поэтому правка кода не запускает повторную установку пакетов. В образ не попадают `.env`-файлы и секреты (`.dockerignore`).

<a id="lifecycle"></a>
## Загрузка и срок хранения файла

Загрузка:

1. Браузер отправляет `POST /api/documents` (multipart, заголовок `X-CSRF-TOKEN`, лимит `UPLOAD_RATE_LIMIT_PER_MINUTE` на IP).
2. Сервер проверяет расширение, точный размер в байтах и содержимое. Тип определяется по сигнатуре (`%PDF-`, `PK\x03\x04`), `finfo` должен с ней согласиться. Расширение из имени обязано совпасть с найденным типом. MIME от клиента игнорируется.
3. DOCX проверяется через `ZipArchive` без распаковки: не больше `DOCX_MAX_ENTRIES` записей, не больше `DOCX_MAX_UNCOMPRESSED_BYTES` в сумме, степень сжатия не выше 100:1 для записей крупнее 1 МиБ, нет `..` в путях, нет шифрования и макросов, есть `[Content_Types].xml` и `word/document.xml`.
4. Файл пишется потоком под именем `<ulid>.<ext>`, затем в `documents` добавляется строка. Если вставка не удалась, файл удаляется.

Лимит размера задаётся одной переменной `UPLOAD_MAX_BYTES`. Из неё при старте контейнера выводятся `upload_max_filesize` (+1 МиБ), `post_max_size` и лимит тела запроса в Caddy (+2 МиБ). Файл чуть больше лимита доходит до Laravel и получает понятное сообщение, а всё, что превышает лимит больше чем на 2 МиБ, Caddy отвечает 413 ещё до PHP.

Срок хранения. Файл считается активным, пока `deleted_at IS NULL AND expires_at > now()`. Это условие стоит в каждом запросе на чтение и удаление, поэтому после `expires_at` файл пропадает из списка и перестаёт удаляться вручную сразу, не дожидаясь очистки. Физически его убирает планировщик:

| | Логическое истечение | Физическая очистка |
|---|---|---|
| Что это | момент `expires_at` = `uploaded_at` + `FILE_RETENTION_SECONDS` | команда `documents:cleanup` |
| Когда | точно по таймеру | раз в минуту (`withoutOverlapping(10)`, `onOneServer()`) |
| Эффект | файл недоступен приложению | файл удалён с диска, строка помечена, событие записано в outbox |

Между двумя запусками очистки просроченный файл может ещё до минуты лежать на диске, но приложение его уже не отдаёт и не показывает. Интервал очистки не влияет на срок хранения, только на то, как скоро освободится место.

Удаление (общий сервис для ручного и автоматического):

1. В транзакции выполняется условный `UPDATE documents SET deleted_at, deletion_reason WHERE id = ? AND deleted_at IS NULL` (для `expired` дополнительно `expires_at <= now`, для `manual` `expires_at > now`). Если затронуто 0 строк, документ не найден или уже удалён: события нет, API отвечает 404.
2. В той же транзакции вставляется строка в `document_deletion_events`. Уникальный `document_id` не даёт создать второе событие для одного файла.
3. После коммита удаляется файл (отсутствующий файл считается успехом) и ставится `purged_at`. Если удалить не вышло, ошибка пишется в лог, а следующий запуск `documents:cleanup` повторит попытку по строкам с `deleted_at IS NOT NULL AND purged_at IS NULL`.

MySQL не может откатить файловую систему или брокер, поэтому порядок такой: сначала запись о намерении в базе, потом файл, потом, независимо от запроса, публикация события из outbox.

За один запуск `documents:cleanup` сначала разбирает одну пачку строк, которые нужно удалить повторно (`deleted_at IS NOT NULL AND purged_at IS NULL`), потом берёт просроченные файлы пачками по `CLEANUP_BATCH_SIZE` (по умолчанию 100) и продолжает, пока просрочки не кончатся или не выйдет бюджет `CLEANUP_TIME_BUDGET_SECONDS` (по умолчанию 45 секунд, меньше интервала расписания). Бюджет 0 даёт одну пачку, `--budget` переопределяет его для ручного запуска. Всё, что не успело попасть в бюджет, ждёт следующего запуска.

<a id="notifications"></a>
## Уведомления через RabbitMQ

Запрос на удаление ничего не знает о RabbitMQ и SMTP. Он только записывает событие в outbox, поэтому недоступность брокера или почтового сервера не ломает удаление и не теряет уведомления.

```mermaid
sequenceDiagram
    autonumber
    participant C as Браузер или команда cleanup
    participant A as app / DocumentDeletionService
    participant DB as MySQL
    participant R as outbox:relay (scheduler)
    participant Q as RabbitMQ, очередь notifications
    participant W as queue-worker (rabbitmq:consume)
    participant M as Laravel Mail, Mailpit

    C->>A: DELETE /api/documents/:id или просрочка
    A->>DB: транзакция: claim документа и строка outbox
    A->>A: удалить файл, поставить purged_at
    A-->>C: 204
    loop каждые 10 секунд
        R->>DB: выбрать неопубликованные строки FOR UPDATE SKIP LOCKED
        R->>Q: персистентное сообщение (mandatory)
        Q-->>R: publisher confirm
        R->>DB: published_at
    end
    alt брокер недоступен, nack, return или нет confirm
        R->>DB: attempts + 1, next_attempt_at по backoff, last_error
    end
    Q->>W: сообщение
    W->>DB: событие уже обработано? (notification_deliveries)
    W->>M: отправить письмо
    W->>DB: записать event_id
    W-->>Q: ack
    alt ошибка в задаче
        W-->>Q: повтор с задержкой 10, 30, 60, 120 с
        Q->>Q: после 5 попыток в notifications.failed, строка в failed_jobs
    end
```

Как событие идёт от удаления до письма:

1. Событие попадает в `document_deletion_events` в той же транзакции, что и пометка об удалении. Либо есть обе записи, либо ни одной.
2. `outbox:relay` запускает планировщик каждые 10 секунд. В одной транзакции он берёт готовые строки (`FOR UPDATE SKIP LOCKED`, не больше `OUTBOX_BATCH_SIZE`), публикует каждую задачей `SendDocumentDeletedNotification` в очередь `notifications` и ставит `published_at`. Если готовых строк нет, к брокеру он не обращается.
3. Publisher confirms даёт класс `App\Queue\ConfirmingRabbitMQQueue`: он переводит канал в confirm-режим и публикует с флагом `mandatory`. Ошибкой публикации считаются `nack`, возврат неотмаршрутизированного сообщения и отсутствие подтверждения за `RABBITMQ_CONFIRM_TIMEOUT` (5 секунд). Тем же путём идут и отложенные повторы.
4. При ошибке публикации пачка прерывается на первой же строке. У неё растёт `attempts`, а `next_attempt_at` сдвигается на 5, 10, 20, 40, 80, 160 секунд и дальше на 300. В `last_error` записывается причина, а в лог уходит ошибка `outbox.publish_failed`. Остальные строки ждут следующего запуска. Событие не отбрасывается при любом числе попыток.
5. Очереди создаёт `php artisan messaging:setup`: durable `notifications.failed` и durable `notifications`, у которой dead-letter ведёт в `notifications.failed`. Команду запускает `queue-worker` перед стартом, а relay проверяет топологию перед первой публикацией. Очереди обычные (classic), не quorum: брокер один, и репликация ему ничего не даёт, а повторы и dead-letter построены на dead-lettering. Сообщения персистентные.
6. `queue-worker` выполняет `php artisan messaging:setup && exec php artisan rabbitmq:consume rabbitmq --queue=notifications --tries=5 --timeout=60 --max-time=3600 --sleep=1 --prefetch-count=1`. `--prefetch-count=1` оставляет в воркере не больше одного неподтверждённого сообщения. Раз в час `--max-time` завершает процесс, Compose его перезапускает, и это ограничивает рост памяти. На SIGTERM воркер заканчивает текущую задачу, подтверждает её и выходит с кодом 0.
7. Задача проверяет `event_id` в `notification_deliveries`, отправляет письмо через Laravel Mail (SMTP, таймаут `MAIL_TIMEOUT`, по умолчанию 20 секунд) и записывает `event_id`. Уже обработанное событие пропускается и подтверждается.
8. `SendDocumentDeletedNotification` делает до 5 попыток с паузами 10, 30, 60 и 120 секунд. После пятой неудачи сообщение уходит в `notifications.failed`, в `failed_jobs` появляется строка, а в логе ошибка `notifications.failed` с id события и документа. Задача, не уложившаяся в 45 секунд, падает сразу и повторов не получает, контейнер после этого перезапускается. Событие с неизвестной схемой или без `event_id` уходит в dead-letter сразу: повтором его не починить. Пустой или неверный `NOTIFICATION_EMAIL` даёт явную ошибку и те же повторы.

Что гарантируется:

- От outbox до брокера доставка at-least-once. `published_at` ставится после подтверждения брокера. Если relay упал между подтверждением и коммитом, строка уйдёт повторно, но потребитель отбросит дубль по `event_id`.
- От брокера до письма тоже at-least-once. Сообщение подтверждается после возврата из задачи, а письмо передаётся SMTP до записи `event_id`. Поэтому сбой между этими шагами или два потребителя, которые одновременно берут один дубль, могут отправить письмо дважды. Ровно одного письма система не обещает.
- Порядок после повторов не гарантируется, и он здесь не нужен.
- Брокер недоступен: загрузка и удаление отвечают как обычно, `/health` остаётся `ok` (RabbitMQ в нём не участвует), события ждут в outbox и уходят, когда брокер вернётся. Проверено на staging: при остановленном RabbitMQ `DELETE` ответил 204 за 31 мс, relay писал `outbox.publish_failed` с растущей паузой, после запуска брокера письмо пришло.
- Почтовый сервер недоступен: задача повторяется по расписанию из пункта 8, потом попадает в `notifications.failed`.

Проверено на staging: relay тикает каждые 10 секунд, включая смену минуты; письма о ручном и автоматическом удалении пришли в Mailpit в ту же секунду; при `NOTIFICATION_EMAIL=not-an-address` в настоящем воркере попытки шли в +10, +30, +60 и +120 секунд, после пятой сообщение оказалось в `notifications.failed`, строка в `failed_jobs`. SIGTERM во время задачи даёт завершение задачи и подтверждение, SIGKILL возвращает сообщение в очередь.

Параметры: `RABBITMQ_QUEUE`, `RABBITMQ_CONFIRM_TIMEOUT`, `RABBITMQ_HEARTBEAT`, `OUTBOX_BATCH_SIZE`, а также `RABBITMQ_CONNECTION_TIMEOUT` и `MAIL_TIMEOUT` (их нет в `.env.example`).

Известное ограничение. Библиотека `laravel-queue-rabbitmq` 15.0.2 не работает с Laravel 13.46: её собственный цикл потребителя падает на первом сообщении с `ArgumentCountError`, потому что Laravel 13 изменил API Worker, а более новой версии библиотеки нет. Поэтому потребитель запускает `App\Queue\RabbitMQConsumer`, тот же цикл на текущем API. Класс подменяет привязку `rabbitmq.consumer` в `AppServiceProvider`, и его нужно удалить, когда библиотека догонит Laravel.

<a id="staging"></a>
## Установка staging

Staging самодостаточен: приложение, scheduler, RabbitMQ, потребитель, MySQL, Redis и Mailpit в одном Compose-проекте `documents-safe-staging`. Нужны только Docker с Compose v2, GNU make и bash. Ставить PHP, Composer, Node.js, MySQL, Redis или RabbitMQ на хост не нужно.

```bash
git clone <repository-url> documents-safe-service
cd documents-safe-service
make staging
```

`make staging` генерирует `APP_KEY` (один раз, в файл `.env.staging.local`, который не попадает в git), собирает образ, запускает `init` (миграции и сидер), поднимает остальные сервисы и ждёт, пока они станут healthy. В конце команда печатает адреса:

| Что | Адрес |
|---|---|
| Приложение | http://127.0.0.1:8080 |
| Mailpit | http://127.0.0.1:8025 |
| RabbitMQ management | http://127.0.0.1:15672 |

Логин и пароль RabbitMQ лежат в `.env.staging` (`RABBITMQ_USER`, `RABBITMQ_PASSWORD`), это тестовые значения. Порты меняются переменными `STAGING_HTTP_PORT`, `MAILPIT_UI_PORT`, `RABBITMQ_UI_PORT`.

То же без make:

```bash
make staging-key
docker compose --env-file .env.staging --env-file .env.staging.local \
  -p documents-safe-staging -f docker-compose.yml -f docker-compose.staging.yml \
  up -d --build --wait
```

Проверка:

```bash
curl -fsS http://127.0.0.1:8080/up
curl -fsS http://127.0.0.1:8080/health
make staging-status
```

`/health` возвращает `{"status":"ok","checks":{"database":"ok","redis":"ok","storage":"ok"}}`. RabbitMQ в этой проверке намеренно не участвует: недоступный брокер не должен выводить приложение из ротации.

Windows. `make` и bash там нет, поэтому команды запускаются из WSL (например Debian) при включённой в Docker Desktop интеграции с этим дистрибутивом:

```powershell
wsl -d Debian -- bash -lc 'cd "/mnt/c/Users/me/my projects/documents-safe-service" && make staging'
```

Путь с пробелами нужно брать в кавычки внутри `bash -lc`. Репозиторий удобнее держать в файловой системе WSL (например в `~/`), контекст сборки оттуда передаётся быстрее, чем из `/mnt/...`.

Остановка и очистка: `make staging-stop` удаляет контейнеры и сохраняет тома, `make staging-destroy` удаляет ещё и тома (база, файлы).

<a id="production"></a>
## Установка production

Production запускается из образа, опубликованного в GHCR, за уже работающим внешним Traefik. Собирать образ на сервере не нужно.

Что понадобится: Docker с Compose v2, bash, GNU make, плагин [`docker-rollout`](https://github.com/wowu/docker-rollout) v0.14, внешний Traefik с Docker-провайдером и общей сетью, MySQL и Redis (внешние или профиль `internal-dbs`).

```bash
cp .env.example .env
# заполните значения CHANGE_ME: пароли, APP_URL, SMTP, NOTIFICATION_EMAIL, TRAEFIK_*
# APP_IMAGE=ghcr.io/monikon22/documents-safe-service-app
# IMAGE_TAG=sha-<полный SHA коммита> или номер релиза без v, например 1.2.3
make install-rollout
make production
```

В `.env.example` у `APP_IMAGE` стоит `ghcr.io/OWNER/documents-safe-service-app`: замените `OWNER` на владельца репозитория (для этого репозитория это `monikon22`). CI публикует образ под именем `ghcr.io/<владелец>/<репозиторий>-app`.

`make install-rollout` скачивает `docker-rollout` v0.14 по закреплённому адресу и сверяет SHA-256, повторный запуск ничего не меняет. `make production` заполняет пустой `APP_KEY` (существующий не перезаписывается) и запускает `scripts/deploy.sh`. Первый запуск идёт тем же путём, что и обычная выкатка: `docker rollout` просто запускает сервис, если контейнеров ещё нет. Скрипт скачивает образ, проверяет его метки, поднимает инфраструктуру, один раз выполняет миграции и запускает приложение (шаги описаны в разделе [Обновление и откат образов](#updating)). Вручную миграции запускает `make production-migrate`, сидер на production не запускается никогда. Production-сервис `app` не публикует порты и не имеет фиксированного `container_name`: этого требует `docker rollout`.

Образ закрепляется неизменяемым тегом, а не `latest`: `latest` скрипт отвергает. Состояние смотрят командами `make production-status` и `make production-logs SERVICE=app`.

<a id="make-targets"></a>
## Команды make

Список с описаниями выводит `make help`. Переменные, которые можно переопределять: `STAGING_ENV_FILE`, `PROD_ENV_FILE`, `STAGING_PROJECT`, `PROD_PROJECT`, `IMAGE_TAG`, `TAG`, `TEST_IMAGE`, `TEST_PROCESSES`, `E2E_SCOPE`, `LOG_DIR` и `SERVICE` (для логов). Пример: `make staging-logs SERVICE=queue-worker`.

| Цель | Что делает |
|---|---|
| `make help` | показывает список целей |
| `make staging` | собирает образ, запускает `init` и стек, ждёт healthy, печатает адреса |
| `make staging-key` | создаёт `APP_KEY` в `.env.staging.local`, существующий не перезаписывает |
| `make staging-build` | собирает образ приложения один раз |
| `make staging-deploy` | пересобирает и пересоздаёт все контейнеры (тома остаются) |
| `make staging-stop` | останавливает и удаляет контейнеры, тома остаются |
| `make staging-destroy` | то же и удаляет тома |
| `make staging-logs` | следит за логами (`SERVICE=app` для одного сервиса) |
| `make staging-status` | показывает сервисы и их состояние |
| `make staging-migrate` | выполняет миграции |
| `make staging-seed` | выполняет идемпотентный `StagingSeeder` |
| `make staging-verify` | проверяет миграции, строки сидера и готовность запущенного стека |
| `make staging-collect-logs` | пишет логи сервисов в `LOG_DIR` (по умолчанию `staging-logs`), значения секретов заменяет на `***` |
| `make install-rollout` | устанавливает закреплённую версию плагина `docker-rollout` (проверяет SHA-256) |
| `make production-key` | заполняет пустой `APP_KEY` в env-файле production, существующий не трогает |
| `make production` | первый запуск: проверки, образ, инфраструктура, миграции, приложение |
| `make production-deploy TAG=<тег>` | выкатка новой версии без простоя (`docker rollout`) |
| `make production-rollback TAG=<тег>` | откат на опубликованный тег, базу не откатывает |
| `make production-pull` | скачивает образ приложения из GHCR |
| `make production-stop` | останавливает и удаляет контейнеры production, тома остаются |
| `make production-logs` | логи контейнеров |
| `make production-status` | состояние сервисов |
| `make production-migrate` | миграции на production (сидеры никогда) |
| `make smoke-rollout` | smoke-тест выкатки под непрерывной нагрузкой с локальным Traefik (по требованию, в CI его нет) |
| `make test-image` | собирает образ для тестов (цель `dev`) |
| `make test-unit` | unit-тесты |
| `make test-integration` | Feature- и Integration-тесты на MySQL, параллельно |
| `make test-e2e` | полный набор Playwright на staging (пока без спеков) |
| `make test-e2e-affected` | только спеки, затронутые изменениями (см. [выбор затронутых E2E-тестов](#e2e-affected)) |
| `make test` | образ, unit, integration и полный E2E |
| `make lint` | `pint --test` |
| `make analyse` | PHPStan (Larastan) |
| `make audit` | `composer audit` и `npm audit` (нужна сеть) |
| `make ci` | локальный CI: lint, analyse, unit, integration, затронутые E2E (`E2E_SCOPE=full` для всех) |

Сложная логика лежит в `scripts/*.sh`: они завершаются с понятными кодами, не требуют ввода и не печатают секреты.

<a id="databases"></a>
## Внешние базы данных и профиль internal-dbs

По умолчанию `docker-compose.yml` не запускает MySQL и Redis, приложение подключается к серверам из `DB_HOST` и `REDIS_HOST`. Секции `depends_on` на `mysql` и `redis` помечены `required: false`, поэтому конфигурация корректна и без профиля. Проверить обе формы можно так:

```bash
docker compose --env-file .env.example -f docker-compose.yml config -q
COMPOSE_PROFILES=internal-dbs docker compose --env-file .env.example -f docker-compose.yml config -q
```

Внешний сервер. В `.env` задайте `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` и `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, а `COMPOSE_PROFILES` оставьте пустым. Нужна MySQL 8.0 или новее: схема использует кодировку `utf8mb4_0900_ai_ci`. Проект проверялся только на MySQL 9.7. Учётной записи нужны права на создание и изменение таблиц в своей базе. Время хранится в UTC, соединение само выставляет `+00:00`.

Встроенные базы. `COMPOSE_PROFILES=internal-dbs` запускает `mysql` и `redis` с именованными томами. В этом случае `DB_HOST=mysql` и `REDIS_HOST=redis`. MySQL получает базу и пользователя из `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, а пароль root генерируется случайно и в окружение приложения не попадает. Redis работает с `--appendonly yes` и не стартует с пустым `REDIS_PASSWORD`. Staging всегда включает этот профиль.

<a id="env"></a>
## Переменные окружения

Один env-файл питает и интерполяцию Compose (`--env-file`), и контейнеры приложения (`env_file`). Шаблоны: `.env.example` (production, значения `CHANGE_ME` нужно заполнить) и `.env.staging` (готов к использованию, учётные данные тестовые). Правила: без пробелов вокруг `=`, без комментариев после значения, без символа `$` в значениях (Compose воспринимает его как подстановку). Читает переменные только `config/*.php`, вне конфигов `env()` не вызывается.

Compose и образ:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_ENV_FILE` | `.env` | env-файл, который грузится в контейнеры |
| `COMPOSE_PROJECT_NAME` | `documents-safe` | имя проекта (staging: `documents-safe-staging`) |
| `COMPOSE_PROFILES` | пусто | `internal-dbs` запускает MySQL и Redis |
| `APP_IMAGE` | `ghcr.io/OWNER/documents-safe-service-app` | имя образа (staging: `documents-safe-app`) |
| `IMAGE_TAG` | `CHANGE_ME` | тег образа (staging: `staging`) |

Laravel и Octane:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_NAME`, `APP_URL` | `Documents Safe`, `https://documents.example.com` | имя и публичный адрес |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` | окружение и отладка |
| `APP_KEY` | пусто | ключ шифрования, генерируется скриптом `scripts/ensure-app-key.sh` |
| `APP_TIMEZONE` | `UTC` | часовой пояс приложения |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | JSON-логи в stderr |
| `TRUSTED_PROXIES` | частные сети RFC 1918 | CIDR прокси, которым верят `X-Forwarded-*`; в production сузьте до подсети сети Traefik |
| `OCTANE_SERVER` | `frankenphp` | сервер Octane |
| `OCTANE_WORKERS` | `4` (staging 2) | воркеры на контейнер, примерно 50–100 МБ каждый, допустимо `auto` |
| `OCTANE_MAX_REQUESTS` | `500` | воркер перезапускается после стольких запросов |
| `CADDY_LOG_LEVEL` | `INFO` | уровень логов Caddy |

Документы:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `DOCUMENTS_DISK` | `documents` | диск для файлов (корень `storage/app/private`) |
| `UPLOAD_MAX_BYTES` | `10485760` | максимальный размер файла, от него считаются лимиты PHP и Caddy |
| `FILE_RETENTION_SECONDS` | `86400` | срок хранения |
| `DOCUMENTS_PER_PAGE` | `10` | размер страницы списка |
| `CLEANUP_BATCH_SIZE` | `100` | размер пачки очистки |
| `CLEANUP_TIME_BUDGET_SECONDS` | `45` | сколько секунд один запуск очистки обрабатывает пачки |
| `OUTBOX_BATCH_SIZE` | `100` | размер пачки публикации из outbox |
| `UPLOAD_RATE_LIMIT_PER_MINUTE` | `30` | загрузок в минуту с одного IP |
| `DELETE_RATE_LIMIT_PER_MINUTE` | `60` | удалений (`DELETE /api/documents/{id}`) в минуту с одного IP, сверх лимита ответ `429` |
| `DOCX_MAX_ENTRIES` | `1000` | лимит записей в DOCX |
| `DOCX_MAX_UNCOMPRESSED_BYTES` | `104857600` | лимит распакованного размера DOCX |
| `TESTING_ENDPOINTS_ENABLED` | `false` | служебные `/_testing/*` (только staging, на production не регистрируются в любом случае) |
| `ASSET_RETAIN_RELEASES` | `5` | сколько последних сборок ассетов хранить в общем томе |

MySQL и Redis:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `DB_CONNECTION` | `mysql` | драйвер |
| `DB_HOST`, `DB_PORT` | `mysql.example.com`, `3306` | сервер (`mysql` для internal-dbs) |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `documents`, `documents`, `CHANGE_ME` | база и учётная запись |
| `DB_CHARSET`, `DB_COLLATION` | `utf8mb4`, `utf8mb4_0900_ai_ci` | кодировка |
| `DB_CONNECT_TIMEOUT` | `5` | таймаут подключения, секунды |
| `REDIS_CLIENT` | `predis` | клиент |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | `redis.example.com`, `6379`, `CHANGE_ME` | сервер (`redis` для internal-dbs) |
| `CACHE_STORE`, `SESSION_DRIVER` | `redis` | кеш и сессии |
| `SESSION_SECURE_COOKIE` | `true` (staging `false`) | cookie сессии уходит только по HTTPS; `false` нужен лишь для режима Traefik по обычному HTTP, иначе браузер не сохранит cookie и CSRF-проверка не пройдёт |

RabbitMQ и почта:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `QUEUE_CONNECTION` | `rabbitmq` | соединение очереди |
| `RABBITMQ_HOST`, `RABBITMQ_PORT` | `rabbitmq`, `5672` | брокер |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | `documents`, `CHANGE_ME` | учётная запись |
| `RABBITMQ_VHOST`, `RABBITMQ_QUEUE` | `/`, `notifications` | vhost и очередь |
| `RABBITMQ_HEARTBEAT`, `RABBITMQ_CONFIRM_TIMEOUT` | `30`, `5` | heartbeat и ожидание publisher confirm, секунды |
| `RABBITMQ_CONNECTION_TIMEOUT`, `MAIL_TIMEOUT` | `3`, `20` | таймаут подключения к брокеру и таймаут SMTP, секунды (в `.env.example` нет) |
| `NOTIFICATION_EMAIL` | `CHANGE_ME@example.com` | получатель уведомлений |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT` | `smtp`, `smtp.example.com`, `587` | SMTP (staging: `mailpit`, `1025`) |
| `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | `CHANGE_ME`, `CHANGE_ME`, `null` | `smtps` для неявного TLS на порту 465 |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.com`, `Documents Safe` | отправитель |

Traefik (подробнее в [разделе о Traefik](#traefik)):

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `TRAEFIK_ENABLED` | `false` | включить метки и внешнюю сеть |
| `TRAEFIK_ROUTER_NAME` | `documents-safe` | имя роутера |
| `TRAEFIK_DOMAIN` | `documents.example.com` | домен |
| `TRAEFIK_NETWORK` | `traefik` | внешняя Docker-сеть Traefik |
| `TRAEFIK_ENTRYPOINTS` | `websecure` | точки входа (`web` для обычного HTTP) |
| `TRAEFIK_TLS_ENABLED` | `true` | HTTPS; `false` значит обычный HTTP и требует `SESSION_SECURE_COOKIE=false` и `APP_URL` с `http://` |
| `TRAEFIK_CERT_RESOLVER` | пусто | ACME-резолвер; пусто значит готовый сертификат, который уже есть у Traefik |

Только staging: `STAGING_HTTP_PORT` (8080), `MAILPIT_UI_PORT` (8025), `RABBITMQ_UI_PORT` (15672), все привязаны к `127.0.0.1`.

<a id="db-init"></a>
## Инициализация базы данных

В staging этим занимается одноразовый сервис `init` из того же образа. Он ждёт healthy MySQL, выполняет `php artisan migrate --force` и `php artisan db:seed --class=StagingSeeder --force`. Сервисы `app`, `scheduler` и `queue-worker` стартуют только после его успешного завершения (`service_completed_successfully`), так что миграции идут один раз за запуск, а не в каждом контейнере. `migrate:fresh` не вызывается нигде.

`StagingSeeder` создаёт два документа с фиксированными ULID и реальными файлами (`sample.pdf`, `sample.docx`) на томе `documents-storage`. Он идемпотентен: если строка с таким id уже есть в любом состоянии, ничего не происходит. Поэтому повторные запуски не плодят дубликаты, а удалённые или просроченные демо-файлы не восстанавливаются, пока том базы не пересоздан.

Вручную: `make staging-migrate` и `make staging-seed`. `DatabaseSeeder` вызывает staging-сидер только вне production. В production сервиса `init` нет, поэтому сидеры там не запускаются.

<a id="volumes"></a>
## Постоянные тома

| Том | Где монтируется | Кто использует |
|---|---|---|
| `documents-storage` | `/app/storage/app/private` | `app`, `scheduler`, `queue-worker`, `init` |
| `static-assets` | `/app/public/build/assets` | `app` |
| `mysql-data` | `/var/lib/mysql` | `mysql` |
| `redis-data` | `/data` | `redis` |
| `rabbitmq-data` | `/var/lib/rabbitmq` | `rabbitmq` |

Тома именованные, в Docker они называются с префиксом проекта (`documents-safe-staging_documents-storage` и т. д.). Перезапуск, `--force-recreate` и обновление образа их не затрагивают. Данные пропадают только при `make staging-destroy` или `docker compose down -v`. Загруженные файлы нигде не лежат в записываемом слое контейнера.

<a id="mailpit"></a>
## Mailpit

Mailpit входит в staging и принимает всю исходящую почту: SMTP-сервер доступен приложению как `mailpit:1025` внутри сети Compose, наружу этот порт не открыт. Веб-интерфейс и REST API слушают `127.0.0.1:8025`.

- Интерфейс: http://127.0.0.1:8025
- Список писем: `curl -s http://127.0.0.1:8025/api/v1/messages`
- Очистка ящика: `curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`

Реальной отправки наружу в staging нет. Адрес получателя задаётся `NOTIFICATION_EMAIL` (в staging `admin@documents-safe.test`).

Проверка всей цепочки: очистите ящик (`curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`), удалите файл кнопкой на странице http://127.0.0.1:8080/documents и посмотрите письма (`curl -s http://127.0.0.1:8025/api/v1/messages`).

Письмо приходит через несколько секунд, потому что relay работает раз в 10 секунд. Сразу после старта стека планировщик может молчать до минуты. В теме письма `Document deleted: <имя файла>`, в теле имя файла, причина (`Deleted manually` или `Expired: the retention period ended and the document was removed automatically`), время загрузки и удаления в UTC, id документа и id события. Просрочку без ожидания суток вызывают служебные эндпоинты staging: `POST /_testing/documents/<id>/expire` и `POST /_testing/cleanup`. Если RabbitMQ был остановлен, письмо придёт после его запуска.

<a id="traefik"></a>
## Интеграция с Traefik

Приложение рассчитано на работу за уже существующим внешним Traefik. Метки Docker-провайдера стоят только на сервисе `app`, а Traefik идёт прямо во FrankenPHP на порт 8000: другого веб-сервера в стеке нет. Настраивается всё переменными `TRAEFIK_ENABLED`, `TRAEFIK_ROUTER_NAME`, `TRAEFIK_DOMAIN`, `TRAEFIK_NETWORK`, `TRAEFIK_ENTRYPOINTS`, `TRAEFIK_TLS_ENABLED`, `TRAEFIK_CERT_RESOLVER`.

Compose не умеет условную интерполяцию, поэтому метки лежат в отдельных override-файлах, а нужные из них по значениям env-файла добавляет `scripts/compose.sh` (только для production): `docker-compose.traefik.yml` (метки роутера и сервиса, внешняя сеть `TRAEFIK_NETWORK`), `docker-compose.traefik-tls.yml` (`tls=true`) и `docker-compose.traefik-acme.yml` (`tls.certresolver`). Какие файлы подключаются в каком режиме, показывает таблица в разделе [Настройка TLS](#tls). При `TRAEFIK_ENABLED=false` (по умолчанию) внешняя сеть не нужна, поэтому staging и локальный запуск работают без Traefik. Конфигурацию, наличие внешней сети и выбранный режим проверяет `bash scripts/compose.sh production --preflight`.

Что важно для работы за прокси:

- Production `app` не публикует порты, трафик идёт только через Traefik в сети `TRAEFIK_NETWORK`.
- Laravel доверяет `X-Forwarded-*` только адресам из `TRUSTED_PROXIES`. По умолчанию это все частные сети RFC 1918. В production сузьте значение до CIDR сети Traefik (его показывает `docker network inspect <TRAEFIK_NETWORK>`): так заголовки не сможет подставить чужой контейнер из соседней сети.
- Caddy добавляет в каждый ответ `Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`. Скрипты, стили и запросы разрешены только со своего origin, `data:` открыт для картинок, потому что иконки Bootstrap лежат в CSS как data-URI. Из-за этого в Blade-шаблонах страниц нет встроенных `<script>`, `<style>` и атрибутов `style=`: стили живут в `resources/css/app.css`, а ширину полосы загрузки JS задаёт через jQuery `.css()`, что политике не мешает. Заголовок настраивается в `docker/app/Caddyfile`.
- Docker-провайдер Traefik не направляет трафик на контейнер, пока его health check не `healthy`, и убирает контейнер из ротации, как только статус перестаёт быть `healthy`. Healthcheck `app` проверяет `/health` и падает, когда в контейнере создан файл `/tmp/drain`. На этом строится вывод старого контейнера при выкатке. Не включайте `providers.docker.allowEmptyServices` в расчёте на то, что unhealthy-контейнеры останутся в ротации, и не отключайте `providers.docker.watch`.

Nginx. В стеке его нет, это выбор владельца проекта. FrankenPHP построен на Caddy, поэтому Caddy сам отдаёт статику: запрос к JS или CSS не доходит до PHP и не занимает воркеры Octane. Nginx между Traefik и приложением добавил бы ещё один прокси на пути запроса и ещё один образ, который нужно собирать и выкатывать вместе с приложением. Тому, кто разворачивает приложение, Nginx или Apache никто не запрещает. Совет владельца проекта: поднять Traefik отдельным проектом docker compose, а если на сервере уже работает внешний Nginx или Apache, пробросить им порт Traefik. Traefik сам направит трафик на нужный контейнер приложения.

<a id="tls"></a>
## Настройка TLS

TLS завершается на Traefik, внутри FrankenPHP слушает обычный HTTP на порту 8000 и сертификаты не запрашивает (`auto_https off`). Режим выбирают переменные env-файла, а нужные override-файлы добавляет `scripts/compose.sh`. Поддерживаются три режима:

| Режим | Переменные | Файлы поверх `docker-compose.yml` |
|---|---|---|
| HTTP без TLS | `TRAEFIK_ENABLED=true`, `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_CERT_RESOLVER` пусто | `docker-compose.traefik.yml` |
| HTTPS с готовым сертификатом | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER` пусто | `docker-compose.traefik.yml`, `docker-compose.traefik-tls.yml` |
| HTTPS с автоматическим сертификатом (ACME) | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER=<имя резолвера из конфигурации Traefik>` | `docker-compose.traefik.yml`, `docker-compose.traefik-tls.yml`, `docker-compose.traefik-acme.yml` |

Метка с резолвером добавляется только в режиме ACME. Значения в `.env.example` соответствуют первому HTTPS-режиму: `OCTANE_HTTPS=true`, `APP_URL=https://…` и `SESSION_SECURE_COOKIE=true` идут вместе с `TRAEFIK_TLS_ENABLED=true`. Для обычного HTTP поставьте `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_ENTRYPOINTS=web`, `OCTANE_HTTPS=false`, `SESSION_SECURE_COOKIE=false` и `APP_URL` с `http://`, иначе браузер выбросит Secure-cookie и каждый POST/DELETE упадёт с 419. `compose.sh --preflight` отклоняет обе противоречивые комбинации: TLS выключен при Secure-cookie и TLS включён при `APP_URL` с `http://`. Резолвер без `TRAEFIK_TLS_ENABLED=true` или значение `TRAEFIK_*_ENABLED`, отличное от `true` и `false`, скрипт не игнорирует: он останавливается с сообщением.

Что проверено: `bash scripts/compose.sh production --preflight` собирает конфигурацию во всех режимах (Traefik выключен, HTTP, TLS, ACME, каждый с профилем `internal-dbs` и без него), а в режиме ACME метки объединяются в ожидаемый набор. Что не проверялось: выпуск сертификата и маршрутизация по TLS на настоящем Traefik с ACME. Работу за Traefik в режиме HTTP подтверждает smoke-тест выкатки (см. [Обновление и откат образов](#updating)).

<a id="assets"></a>
## Версионирование и кеширование фронтенда

Vite собирает Bootstrap, jQuery, CSS и JavaScript в `public/build/assets/` с хешем содержимого в имени (`app-DgNAE5od.js`), а Blade подключает файлы через манифест. Любое изменение ресурса меняет его имя, поэтому инвалидировать кеш вручную не нужно.

Заголовки отдаёт Caddy:

- `/build/assets/*` получает `Cache-Control: public, max-age=31536000, immutable`, но только если файл существует. Отсутствующий файл (например, при выкатке) отвечает 404 с `no-cache, private`, и этот ответ не кешируется как неизменяемый.
- Заголовки HTML и JSON-ответов остаются теми, что выставил Laravel (`no-cache, private`).
- Включено сжатие `zstd` и `gzip`.

Проверка:

```bash
asset=$(curl -s http://127.0.0.1:8080/ | grep -o '/build/assets/[^"]*\.js' | head -n 1)
curl -sI -H 'Accept-Encoding: gzip' "http://127.0.0.1:8080$asset"
```

Манифест и собранные файлы всегда из одной сборки: Vite запускается на стадии `assets` того же Dockerfile, а `manifest.json` остаётся внутри образа. Сами хешированные файлы лежат в образе вне веб-корня (`/app/build-assets`), а при старте `app` копируются в общий том `static-assets` (без перезаписи, через временное имя). Благодаря этому во время выкатки, когда живут и старый, и новый контейнеры, любой из них отдаст ассеты другой версии. Для каждого запуска в томе сохраняется копия манифеста (`.manifests/<ревизия>-<хеш>.json`), а файлы, на которые не ссылается ни один из последних `ASSET_RETAIN_RELEASES` манифестов, удаляются. Копирование идёт под `flock`, поэтому два контейнера, стартующие одновременно, друг другу не мешают.

<a id="tests"></a>
## Запуск тестов

Все проверки идут в контейнере `tests` на основе цели `dev`: исходники и dev-зависимости запечены в образ, bind mount не используется. Так PHP не тормозит на файловой системе Windows и WSL. Слои собраны так, что правка кода пересобирает только копирование исходников и автозагрузчик, а `composer install` запускается лишь при изменении lock-файла.

```bash
make test-unit          # unit, сервисы не нужны
make test-integration   # Feature и Integration на MySQL, Redis и RabbitMQ staging-стека
make lint               # pint --test
make analyse            # phpstan, уровень 6
make test-e2e           # полный набор Playwright на staging
make test-e2e-affected  # только затронутые спеки
make test               # образ один раз, затем unit, integration и полный E2E
make ci                 # образ один раз, затем lint, analyse, unit, integration и затронутые E2E
```

Агрегатные цели (`test`, `ci`) собирают тестовый образ один раз и передают дальше `SKIP_BUILD=1`. Запускайте их без `-j`: образ должен появиться до первого шага. Имя образа задаётся `TEST_IMAGE` (по умолчанию `documents-safe-dev:local`). `make test` и `make ci` оставляют стек staging запущенным, как и `make staging`. `E2E_SCOPE=full make ci` гоняет полный E2E вместо затронутых спеков.

Запускайте тесты только через `make`: цели собирают образ и подключают MySQL, Redis и RabbitMQ. Голый `php artisan test` возьмёт SQLite из `phpunit.xml`, а проект рассчитан на MySQL.

Тесты не трогают данные staging: они работают в базе `documents_test` (создаётся скриптом `docker/mysql/init/01-test-database.sql` при первой инициализации тома MySQL) и в базе Redis номер 15, кеш и сессии в них хранятся в памяти, очередь синхронная. Тесты, которым нужны брокер или Redis, используют настоящие сервисы стека.

Параллельный запуск. Feature и Integration идут через `php artisan test --parallel --processes=${TEST_PROCESSES:-2}` на paratest 7.31 и PHPUnit 13.5, Unit остаётся последовательным. Каждый процесс работает в своей базе `documents_test_test_N` (права на `documents_test%` выдаёт `docker/mysql/init/01-test-database.sql`). Процессов по умолчанию два, а не число ядер: каждый загружает приложение и выполняет `migrate:fresh` в своей базе, а MySQL выполняет эту DDL по очереди. Меняется переменной: `TEST_PROCESSES=4 make test-integration`, `1` значит последовательно. Замер одних тестов на 16 ядрах: 2 процесса 2,5–2,8 с, 3 процесса 3,1–3,3 с, 4 процесса 3,3–3,8 с, последовательно 3,5 с, 8 процессов 11,6–12,0 с, 16 процессов 7,8–9,7 с. Сейчас выигрыш около секунды на 92 тестах и растёт вместе с набором. Тест гонки при удалении раньше ждал по 4 секунды на сценарий, теперь дочерние процессы стартуют по сигналу, и наборы сократились с 17 до примерно 5 секунд.

Время, секунды (WSL поверх Docker Desktop, 16 ядер, замеры шумные, не все ячейки перемерялись; до появления E2E-шага в `make ci`):

| Цель | До, тёплый кеш | После, тёплый кеш |
|---|---|---|
| `make lint` | 8,9 | 7,2 (2,9 при готовом образе) |
| `make analyse` | 14,3 | 11,3 (6,5 при готовом образе) |
| `make test-unit` | 10,0 | 7,6 (2,6 при готовом образе) |
| `make test-integration` | 28,4 | около 10 |
| `make ci` | 65,1 (холодный 101,9) | 42,2 |

Подробности и объяснения: [`decisions/STAGE_03B_DECISIONS.md`](decisions/STAGE_03B_DECISIONS.md). Как писать тесты, которые безопасно идут параллельно, описано в [`AGENTS.md`](AGENTS.md): база по номеру процесса, суффиксы общих ресурсов, никаких фиксированных `sleep`.

Каркас E2E на Playwright готов, но самих E2E-спеков в репозитории пока нет. Каталог `tests/e2e/specs/` пуст: владелец проекта решил выпустить первую версию без спеков и написать их последним этапом. Поэтому E2E-покрытия у проекта сейчас нет. Что уже сделано:

- `playwright.config.ts`: проекты `chromium`, `firefox`, `webkit` и `mobile-chromium` (Pixel 7), 60 секунд на тест, два повтора только при `CI`, отчёты `playwright-report/` и `test-results/junit.xml`;
- образ-раннер `tests/e2e/Dockerfile` на `mcr.microsoft.com/playwright:v1.66.0-noble` и сервис `e2e` в `docker-compose.test.yml`;
- типизированные хелперы `tests/e2e/support/`: клиент API документов, служебные `/_testing/*`, клиент Mailpit с ожиданием письма по условию, общий `test` с фикстурами;
- `make test-e2e` (поднимает staging, ждёт первый тик планировщика, проверяет типы, запускает Playwright с `--pass-with-no-tests`, копирует отчёты) и `make test-e2e-affected`.

Сейчас прогон с нулём спеков проверяет только то, что стек поднимается, хелперы компилируются и отчёты создаются. Хелперы проверены одноразовым спеком, который в репозиторий не попал: загрузка, список, удаление, просрочка и письмо в Mailpit через настоящие outbox, RabbitMQ и потребитель прошли во всех четырёх проектах. Планируемые сценарии описаны в `decisions/IMPLEMENTATION_PLAN.md`.

<a id="e2e-affected"></a>
## Выбор затронутых E2E-тестов

На push запускаются не все E2E-спеки, а только те, что могла затронуть правка. Выбор делает `scripts/e2e-affected.mjs` (Node 24+, без npm-пакетов) по карте `tests/e2e/affected-map.json`.

Почему карта, а не одно `--only-changed`: Playwright строит граф импортов только по TypeScript, а изменение контроллера, миграции или Blade-шаблона он не увидит. Поэтому знание о PHP и фронтенде лежит в карте, а `--only-changed` применяется только к E2E-коду вне `tests/e2e/support/**` и `tests/e2e/specs/**`. На деле он почти не используется: в образе-раннере нет `.git`, и без истории селектор подменяет такой запрос полным набором. Правки бэкенда покрывает карта, а всё, что она не разобрала, ведёт к полному прогону.

Скрипт сравнивает `HEAD` с merge-base и относит каждый изменённый файл к правилу карты (первое совпадение побеждает, а список игнорируемых файлов проверяется раньше правил). Результат один из трёх:

| Режим | Когда |
|---|---|
| `full` | запустить все спеки |
| `subset` | запустить перечисленные спеки, а при `only_changed` ещё и `--only-changed` |
| `none` | пропустить E2E: изменены только игнорируемые файлы (документация, PHPUnit-тесты, конфиги стиля, сам селектор) |

Примеры правил: `resources/views/documents/index.blade.php` выбирает спеки списка, удаления, истечения, навигации и адаптивности. `resources/js/upload.js` выбирает спеки загрузки и адаптивности. Миграции, модели, `config/**`, `routes/**`, Docker, Makefile, workflows и lock-файлы выбирают весь набор.

Скрипт переключается на `full`, когда:

- событие `schedule` или `workflow_dispatch` (ночной прогон всегда полный);
- базовая ссылка не найдена или это нулевой SHA новой ветки, нет merge-base (shallow clone) или `git diff` завершился ошибкой;
- файл не подошёл ни к одному правилу или попал под правило `ALL`;
- набор изменений пуст (push в `main` без базы пропускать нельзя);
- удалён файл спеки или общий хелпер;
- карта указывает на спеку, которой нет на диске.

Если изменены только E2E-хелперы вне `support/**`, остаётся `--only-changed`, а ошибка в самой карте завершает скрипт с кодом 2. Скрипт не молчит: в stderr он пишет базу, каждый файл с правилом и причиной, итоговый режим и список спеков. В режиме `full` пустой `specs` означает «запустить всё», а не «пропустить».

Ручной запуск (в контейнере, хост-Node не нужен):

```bash
printf 'resources/js/upload.js\n' | docker run --rm -i -v "$PWD:/app" -w /app node:26.15.0-alpine \
  node scripts/e2e-affected.mjs --files - --format json
```

Пока файлов спеков в репозитории нет, любой выбор, в котором есть хотя бы одна спека, заканчивается режимом `full`: селектор считает отсутствие спеки дрейфом карты. Правка только документации даёт `none`. Тесты самого селектора:

```bash
docker run --rm -v "$PWD:/app" -w /app node:26.15.0-alpine \
  sh -c 'apk add --no-cache git >/dev/null && git config --global --add safe.directory "*" && node --test scripts/tests/'
```

<a id="ci"></a>
## CI/CD

Workflow `.github/workflows/ci.yml` запускается в четырёх случаях:

- push в `main` и в теги `v*`;
- `pull_request`;
- каждую ночь в 02:00 UTC (`0 2 * * *`);
- вручную (`workflow_dispatch`): на выбор объём E2E (`full` или `affected`) и браузеры (по умолчанию `chromium,firefox,webkit`).

Push-запуск есть только у `main` и тегов `v*`, рабочие ветки проверяются через pull request. Ветка без открытого pull request своего запуска не получает: иначе ветка с PR запускалась бы дважды. Права по умолчанию `contents: read`. Все actions закреплены по SHA коммита.

```text
quality, unit, integration, assets, build   стартуют вместе
build   --> staging-e2e                      образ из build, стек staging, E2E
build   --> security                         только ночью и вручную
остальные, кроме security --> publish        только push в main и теги v*
```

| Задание | Что делает |
|---|---|
| `quality` | `make lint`, `make analyse` |
| `unit` | `make test-unit` |
| `integration` | `make test-integration`, потом `make staging-destroy` |
| `assets` | `npm ci`, `npm run build`, проверка `public/build/manifest.json`, `npm run typecheck` |
| `build` | собирает образ `app` один раз и сохраняет его как артефакт `app-image` (хранится 1 день) |
| `staging-e2e` | загружает артефакт, проверяет id и метку `revision`, поднимает staging (`make staging`) из этого образа, `make staging-verify`, затем E2E, всегда `make staging-collect-logs` и `make staging-destroy` |
| `security` | `make audit` (composer audit и npm audit) и Trivy по образу (только HIGH и CRITICAL, уязвимости без исправления игнорируются) |
| `publish` | публикует тот же образ в GHCR (см. [Публикацию в GHCR](#ghcr)) |

Образ собирается один раз, тестируется и публикуется неизменным: между заданиями ходит только артефакт, до зелёных тестов в реестр ничего не попадает. `make staging-verify` проверяет, что `app`, `scheduler`, `queue-worker` и `init` запущены ровно из загруженного образа. Задания вызывают те же цели make, что и локальная работа, поэтому `make ci` повторяет конвейер на машине разработчика. Staging в CI такой же, как локальный, отличается только `STAGING_NO_BUILD=1`.

E2E на push и pull request идёт в Chromium и выбирает только затронутые спеки (`make test-e2e-affected`, база сравнения: `origin/<base>` для PR и `github.event.before` для push). Ночью и при ручном запуске `full` идёт полный набор: по умолчанию в Chromium, Firefox и WebKit. Спеков пока нет, поэтому E2E-шаг проходит с нулём тестов: время уходит на сборку образа раннера, запуск стека и ожидание планировщика (до минуты).

Ночью дополнительно работает задание `security`: `composer audit`, `npm audit` и сканирование образа Trivy. Оно не входит в условия `publish`: новая уязвимость может покраснить ночной запуск без единого изменения в коде, а несвязанный релиз из-за этого останавливаться не должен.

Отмена устаревших запусков настроена по заданиям: новый push или обновление PR отменяет тесты предыдущего запуска, но не `publish` (у него своя группа без отмены), а ночные и ручные запуски не отменяются никогда.

Первый запуск на GitHub (run 48836492350) упал на `make staging`: Compose 2.38.2 на раннере отвечает `has no healthcheck configured` для сервисов без health check в Compose-файле. Исправление: процессные health check у `scheduler` и `queue-worker`. Следующий запуск (run 48840754920, коммит `dae7396`) прошёл целиком, образ опубликован. Задание `security` в нём пропущено: оно работает только ночью и вручную.

Когда CI не запускается. Изменения, которые затрагивают только `README*.md`, `decisions/**`, `docs/**`, `AGENTS.md` и `CLAUDE.md`, не запускают `push` и `pull_request` (`paths-ignore`). Если среди файлов push есть хоть один вне списка, конвейер идёт. Ночной и ручной запуски фильтрам путей не подчиняются. Для тегов `v*` фильтры путей GitHub не проверяет, поэтому тег запускает CI всегда; на практике это ещё не проверялось, потому что тегов пока нет.

Второй способ: `[skip ci]` в конце темы коммита (`docs(readme): fix typo [skip ci]`). GitHub принимает также `[ci skip]`, `[no ci]`, `[skip actions]` и `[actions skip]`. При push из нескольких коммитов учитывается последний, поэтому метку ставят в последнем коммите. У pull request учитывается HEAD. Метка нужна для изменений, которых не знает `paths-ignore` (например, комментарий в скрипте), и никогда для кода, конфигурации, зависимостей, Dockerfile и workflow: для них тесты и сборка образа должны идти. Правило записано в [`AGENTS.md`](AGENTS.md).

Что из этого следует:

- Пропущенный запуск оставляет обязательные проверки в статусе Pending. Если для `main` включат защиту ветки и потребуют задания CI, pull request только с документацией нельзя будет смержить. Решения: не требовать CI для документации, пушить её прямо в `main` или добавить always-running workflow с теми же именами заданий. Защиты ветки пока нет, и поддельную зелёную проверку добавлять заранее не стали.
- Пропущенный push не собирает и не публикует образ, поэтому у коммита с документацией нет тега `sha-<коммит>`. Выкатывайте релизный тег или SHA последнего коммита, который прошёл CI.
- Ночной запуск следит за `main` независимо от пропусков: если `[skip ci]` по ошибке попал на коммит поверх сломанного кода, его найдёт следующая ночь.

<a id="ghcr"></a>
## Публикация в GHCR

Публикуется один собственный образ: `ghcr.io/<owner>/<repository>-app`, для этого репозитория `ghcr.io/monikon22/documents-safe-service-app` (имя в нижнем регистре). MySQL, Redis, RabbitMQ и Mailpit берутся из официальных образов и не переопубликовываются.

Образ собирается один раз (задание `build`), тестируется в `staging-e2e` и уходит в реестр без пересборки: `publish` загружает тот же tar-архив, сверяет id образа и выполняет `docker tag` и `docker push`. Публикация идёт только на push в `main` и на теги `v*`, и только когда зелёными закончили все остальные задания. Pull request и запуски по расписанию или вручную образ не публикуют: пересборка того же коммита не побайтово совпадает с первой и дала бы тегу `sha-<коммит>` второй digest.

| Тег | Когда |
|---|---|
| `sha-<полный SHA коммита>` | всегда, существующий тег не перезаписывается |
| имя ветки | push в ветку (`main`) |
| `1.2.3` (без `v`) | push тега `v1.2.3` |
| `latest` | только основная ветка |

Метки образа: `org.opencontainers.image.revision` равна полному SHA, `org.opencontainers.image.version` равна `sha-<SHA>` или номеру релиза. По ним `make production-deploy` убеждается, что скачанный тег соответствует запрошенному релизу. Право `packages: write` есть только у задания `publish`, для pull request реестр недоступен. Provenance и SBOM образ не несёт: он пушится из tar-архива, а не из buildx.

Проверено после первого зелёного запуска: образ `ghcr.io/monikon22/documents-safe-service-app:latest` скачивается без авторизации, его метки `revision` и `version` указывают на коммит `dae7396` (`sha-dae7396ed5aaae4d2614afd92f48022a5d76b073`).

<a id="retention"></a>
## Политика хранения образов

Старые версии пакета чистит отдельный workflow `.github/workflows/ghcr-retention.yml` (логика в `scripts/ghcr-retention.mjs`). Он запускается по воскресеньям в 03:17 UTC и вручную. По умолчанию он только пишет в лог, что удалил бы. Почему написан свой планировщик, а не готовый action, объяснено в [`decisions/STAGE_08A_DECISIONS.md`](decisions/STAGE_08A_DECISIONS.md).

| Версия | Правило |
|---|---|
| тег `latest`, стабильная semver (`vX.Y.Z`, `X.Y.Z`) | хранится всегда |
| тег подходит под `protected_tags_regex` (`prod`, `production`, `release`, `rollback`, `deploy` и производные) | хранится всегда |
| без тега | удаляется, если старше 30 дней |
| временные теги (`pr-*`, `tmp-*`, `cache-*` и подобные) | удаляются, если старше 30 дней |
| остальные теги (SHA, ветки, pre-release) | хранятся 10 самых новых, остальные удаляются только если ещё и старше 30 дней |
| версия, на которую ссылается хранимая | хранится |

Многоплатформенные манифесты и attestation (provenance, SBOM) защищены: скрипт читает манифесты хранимых версий и не трогает те, на которые они ссылаются. Если какой-то манифест прочитать не удалось, прогон останавливается до первого удаления.

Параметры workflow: `dry_run` (по умолчанию `true`), `keep_recent`, `untagged_max_age_days`, `protected_tags_regex`. Для расписания их заменяют переменные репозитория `GHCR_RETENTION_KEEP_RECENT`, `GHCR_RETENTION_UNTAGGED_MAX_AGE_DAYS`, `GHCR_RETENTION_PROTECTED_TAGS_REGEX`, `GHCR_RETENTION_TEMPORARY_TAGS_REGEX`. Запланированные запуски остаются dry-run, пока переменная `GHCR_RETENTION_DRY_RUN` не равна `false`: до этого ничего не удаляется. После включения теги `sha-*` за пределами `keep_recent` самых новых не защищены, если не подходят под `protected_tags_regex`. Образы релизов, на которые вы можете откатиться, заранее пометьте защищённым тегом (например `release-1.2.3` или `rollback-1.2.3`), иначе через 30 дней их уберут.

```bash
gh workflow run ghcr-retention.yml -f dry_run=true
gh run watch
gh run view --log                                      # строки KEEP и REMOVE, итог
gh variable set GHCR_RETENTION_DRY_RUN --body false    # включить удаление для расписания
```

Сначала просмотрите dry-run. Не ставьте `untagged_max_age_days=0`: тогда сразу удалятся и ещё не привязанные дочерние версии образа, который сейчас публикуется. Для удаления через `GITHUB_TOKEN` у пакета должен быть доступ Admin для репозитория, у пакетов из workflow этого репозитория он есть по умолчанию.

<a id="updating"></a>
## Обновление и откат образов

Staging пересобирается из рабочего дерева: `make staging-deploy` пересоздаёт все контейнеры, тома остаются. Несовместимые изменения схемы лечатся командой `make staging-destroy`, см. [Решение проблем](#troubleshooting).

Production обновляется командой:

```bash
make production-deploy TAG=<тег-или-SHA>
```

Подходят теги, которые есть в реестре: `sha-<полный SHA коммита>` или номер релиза без `v` (например `1.2.3`). Тег ветки и `latest` не годятся: это не релизы. Тег обязателен: `TAG` или `IMAGE_TAG`. Образ, собранный для коммита, пропущенного CI (например, только с документацией), в реестре не появляется, и `deploy.sh` на таком SHA завершается с кодом 5.

Скрипт `scripts/deploy.sh` выполняет шаги по порядку и останавливается на первой ошибке:

1. проверяет env-файл, выбор Traefik-override и `compose config`;
2. берёт блокировку (`flock`), параллельная выкатка невозможна;
3. проверяет, что установлен `docker-rollout` нужной версии;
4. скачивает образ из GHCR;
5. сверяет метки `org.opencontainers.image.version` и `revision` с запрошенным релизом;
6. запускает недостающую инфраструктуру (`rabbitmq`, а также `mysql` и `redis` при профиле `internal-dbs`) без пересоздания существующих;
7. выполняет миграции один раз одноразовым контейнером из нового образа. Старая версия в это время продолжает отвечать;
8. выкатывает `app` через `docker rollout`;
9. пересоздаёт `scheduler` и `queue-worker`: Compose сначала останавливает старый контейнер, потом создаёт новый, так что два планировщика не работают одновременно, а воркер заканчивает текущую задачу или брокер отдаёт её заново;
10. проверяет готовность (две подряд чистые проверки: все контейнеры запущены и healthy, три PHP-сервиса работают ровно из нужного образа, `/health` отвечает в каждом `app`) и записывает релиз в `.deploy/`.

MySQL, Redis и RabbitMQ при обычной выкатке не перезапускаются. Коды выхода: `5` образ не скачался, `6` метки не совпали с релизом, `8` миграции упали (ничего не выкатывалось), `9` выкатка не удалась (старые контейнеры продолжают работать, новые удалены), `11` проверка готовности после выкатки не прошла (новый релиз остаётся, сообщение подсказывает `make production-rollback`). Полный список в заголовке `scripts/deploy.sh`.

Как работает выкатка без простоя. `docker rollout` поднимает вдвое больше контейнеров `app` из нового образа и ждёт, пока новые станут healthy. Если за `ROLLOUT_TIMEOUT` (120 секунд) этого не случилось, новые контейнеры удаляются, а старые не тронуты. Затем скрипт выдерживает паузу, чтобы Traefik узнал о новых контейнерах, и запускает в каждом старом pre-stop hook: `touch /tmp/drain && sleep N`. Healthcheck `app` (каждые 5 секунд, таймаут 3, три попытки) падает, пока существует `/tmp/drain`, контейнер становится unhealthy, и Traefik перестаёт слать на него трафик. Только после этого `docker rollout` останавливает его: SIGTERM, затем 25 секунд grace period Caddy (`stop_grace_period` 35 секунд). Пауза `N` вычисляется из настроек healthcheck старого контейнера (интервал × попытки + таймаут + запас 10 секунд) и по умолчанию равна 28 секундам, `DRAIN_SECONDS` её переопределяет. Запросы, которые уже идут, продолжаются в течение паузы и остановки, поэтому загрузка файла не обрывается. Так же работают ассеты: новые контейнеры публикуют хешированные файлы в общий том до того, как станут healthy, и страница любой версии найдёт свои файлы в любом контейнере.

Откат:

```bash
make production-rollback TAG=<тег-или-SHA>
```

Команда скачивает неизменяемый образ, проверяет метки, выкатывает его тем же путём и записывает `action=rollback` в `.deploy/releases.log`. Базу она не откатывает. Откат работает, когда каждая миграция после целевого релиза была обратно совместима. Для этого изменения схемы делают по схеме expand and contract: сначала добавляют nullable-колонки или новые таблицы, потом выкатывают код, который пишет в оба места, а удаляют или переименовывают только в одном из следующих релизов, когда ни одна запущенная версия не читает старую форму. Если релиз удалил или переименовал колонку или таблицу, нужную старому коду, изменил тип или ограничение, которое старый код нарушает, или перенёс данные так, что старый код читает их неверно, нужно вручную восстановить схему из резервной копии или выпустить исправляющую миграцию вперёд, а потом откатывать образ. Разрушающие миграции в обычную выкатку не входят.

Что проверено. `make smoke-rollout` (около 10 минут, нужен только Docker; запускается вручную, ни один workflow его не вызывает) собирает два образа: B отличается от A одним правилом CSS, то есть хешем стилей. Он поднимает локальный Traefik `traefik:v3.8.2` на `127.0.0.1:18081` и отдельный проект Compose, а во время выкатки гоняет четыре параллельных потока: страницы, ассеты по ссылкам из свежего HTML, быстрые загрузки `sample.pdf` и медленные загрузки (около 13 секунд в пути, чтобы одна пересекала момент переключения). Результат одного прогона:

| Сценарий | Запросов | Ошибок | Остальное |
|---|---|---|---|
| выкатка A на B | 3200 | 0 (ни одного 502, 503, 504) | 268 из 268 загрузок вернули 201, из них 10 медленных шли во время выкатки; все файлы остались в списке; выкатка заняла 115 секунд |
| образ, который никогда не становится healthy | 2390 | 0 | `deploy.sh` завершился с кодом 9 через 82 секунды, контейнер `app` остался прежним, сломанный удалён, `scheduler` и `queue-worker` не тронуты, запись о релизе не изменилась |

Вместе это около 5600 запросов без единой ошибки. Тест подтвердил на `traefik:v3.8.2`, что новый контейнер не получает трафик, пока `starting`, а выведенный старый не даёт 502 и 503.

Не проверено: TLS и ACME на настоящем Traefik, скачивание образа из реестра внутри `deploy.sh` (smoke идёт с `SKIP_PULL=1`), `rollback.sh` целиком (он идёт тем же путём, что `deploy.sh --rollback`), внешние MySQL и Redis. Всё остальное подтверждено одним прогоном на Docker Desktop, WSL, один хост.

<a id="troubleshooting"></a>
## Решение проблем

Старый том staging после изменения миграций. Если миграции переписаны задним числом, `init` может упасть с `table already exists`, а `make test-integration` сообщает, что том `mysql-data` старее `docker/mysql/init`. Выход: `make staging-destroy`, затем `make staging`. Данные staging при этом удаляются.

`$` в env-файлах. Compose считает `$` началом подстановки и портит значение. Не используйте его в паролях и других значениях env-файлов.

Порт занят. Сообщение вроде `address already in use` значит, что 8080, 8025 или 15672 заняты. Задайте другие порты на время запуска:

```bash
STAGING_HTTP_PORT=18080 MAILPIT_UI_PORT=18025 make staging
```

`APP_URL` в `.env.staging` при этом остаётся `http://localhost:8080`, поправьте его, если нужны абсолютные ссылки.

Не хватает памяти в Docker Desktop. Контейнеры с кодом 137 в `make staging-status` убил OOM. Увеличьте лимит памяти в настройках Docker Desktop или уменьшите `OCTANE_WORKERS` в `.env.staging`. Не держите одновременно несколько стеков.

Путь с пробелом в WSL. Без кавычек `cd /mnt/c/my projects/...` ломается на пробеле. Берите путь в кавычки внутри `bash -lc '...'`, как в примере в разделе про [staging](#staging). Если PowerShell не находит `make`, команду нужно запускать через `wsl`.

`up --wait init` падает с `init exited (0)`. Одноразовый сервис завершается штатно, но Compose считает это ошибкой, когда `init` назван единственным. Запускайте весь стек (`make staging`), а не `init` отдельно.

`/health` отвечает 503. В теле ответа видно, какая из проверок (`database`, `redis`, `storage`) не прошла, подробности ошибки лежат в `make staging-logs SERVICE=app`. После возвращения MySQL или Redis воркер восстанавливается без перезапуска.

Загрузка файла отвечает «слишком большой файл». Так выглядит 413 от Caddy: тело больше лимита больше чем на 2 МиБ. Проверьте `UPLOAD_MAX_BYTES`.

`docker compose exec app php -i` показывает другие лимиты. `exec` обходит entrypoint, поэтому php.ini берёт значения по умолчанию (11 и 12 МиБ). Чтобы увидеть реальные, запустите через `/usr/local/bin/docker-entrypoint php -i`.

Письма не приходят. Проверьте по порядку:

1. `make staging-logs SERVICE=queue-worker`: потребитель запущен, в логе нет ошибок SMTP. Если контейнер перезапускается и в логе `messaging:setup` жалуется на несовместимые аргументы очереди `notifications`, это очередь, созданная старой версией без dead-letter. Удалите её (`rabbitmqctl delete_queue notifications` в контейнере `rabbitmq`, очередь должна быть пустой) или пересоздайте стек через `make staging-destroy`.
2. `make staging-logs SERVICE=scheduler`: relay работает каждые 10 секунд. Если брокер недоступен, там строки `outbox.publish_failed` с `attempts` и `next_attempt_at`. На только что поднятом стеке планировщик может молчать до минуты.
3. Интерфейс RabbitMQ на http://127.0.0.1:15672: сообщения в `notifications` и `notifications.failed`. Событие в `notifications.failed` значит, что пять попыток отправки не удались, причина в логе `queue-worker` (ошибка `notifications.failed`) и в таблице `failed_jobs`.
4. Значение `NOTIFICATION_EMAIL`: пустой или неверный адрес даёт ту же цепочку повторов и dead-letter.

<a id="limitations"></a>
## Ограничения и компромиссы

- Нет аутентификации (по условию задания): все файлы доступны любому, кто открыл адрес.
- Содержимое загруженных файлов не проверяется антивирусом. Проверяется только структура PDF и DOCX. Лимиты DOCX опираются на заголовки zip, а распаковки нет. Если файлы когда-нибудь станут открываться программой, у неё должны быть свои лимиты.
- Весь env-файл передаётся во все контейнеры приложения, значит секреты из него видят и `scheduler`, и `queue-worker`.
- Брошенный файл (процесс убит между записью на диск и вставкой строки) никто не удаляет. Обычный сбой вставки файл убирает.
- Демо-файлы staging живут 24 часа и не пересоздаются, пока не уничтожен том базы.
- Время в интерфейсе показывается в локали и часовом поясе браузера, хранится и передаётся в UTC.
- Rate limiter (у загрузок и удалений свои лимиты) считает по IP. За прокси счётчик корректен только при верном `TRUSTED_PROXIES`.
- Удалённые документы остаются в таблице `documents` строками с `deleted_at`. Опубликованные строки outbox (`document_deletion_events`) и записи `notification_deliveries` тоже не удаляются. Очистки этих таблиц пока нет, они растут вместе с числом загрузок.
- Octane держит соединение с MySQL внутри воркера. Если сервер его закрыл или перезапустился, переподключение делает стандартный повтор Laravel при потере соединения, своего кода для этого в проекте нет.
- CSP запрещает встроенные скрипты и стили. Новый шаблон с `style=` или `<script>` в тексте страницы сломается в браузере, а поймать это сможет только ручная проверка или E2E.
- Все сервисы запускаются на одном хосте Compose. Отказоустойчивости MySQL, Redis и RabbitMQ проект не добавляет.
- Predis написан на PHP и чуть медленнее phpredis, но phpredis на PHP 8.6 не собирается.
- Физическая очистка за один запуск работает в пределах бюджета `CLEANUP_TIME_BUDGET_SECONDS` (45 секунд) и не обещает опустошить очередь просрочек за минуту. Если файлы истекают быстрее, очередь удаления с диска растёт. На логическое истечение это не влияет.
- Уведомления доставляются at-least-once, поэтому после сбоя потребителя возможно повторное письмо. В норме письмо приходит через секунды (relay работает раз в 10 секунд), а при недоступном брокере оно ждёт его возвращения. События из `notifications.failed` разбираются вручную.
- Библиотека `laravel-queue-rabbitmq` 15.0.2 не работает с Laravel 13.46: её цикл потребителя падает на первом сообщении с `ArgumentCountError`, более новой версии нет. Поэтому в проекте лежит `App\Queue\RabbitMQConsumer`, копия этого цикла под текущий API Worker. Когда выйдет исправленная версия библиотеки, класс нужно удалить.
- Health check у `scheduler` и `queue-worker` проверяет, что процесс есть, а не что он работает. Зависший, но живой процесс остаётся `healthy`. Docker перезапускает контейнер только после завершения процесса, не по статусу `unhealthy`.
- E2E-спеков в репозитории пока нет (см. [Запуск тестов](#tests)): каркас готов, а покрытия E2E у проекта сейчас нет. Спеки пишутся последним этапом, так решил владелец проекта.
- CI на GitHub подтверждён одним запуском по push в `main` (run 48840754920). Ночной запуск по расписанию, публикация по тегу `v*` и retention-workflow в эту проверку не входили.
- Образ `sha-<коммит>` есть не у каждого коммита: новый push в `main` отменяет тесты предыдущего запуска, а коммиты только с документацией CI пропускает. Опубликованный образ не несёт provenance и SBOM. Trivy проверяет только HIGH и CRITICAL и игнорирует уязвимости, для которых нет исправления.
- Откат образа не откатывает миграции. Совместимость схемы между соседними релизами обеспечивает разработчик (expand and contract).
- Выкатка без простоя зависит от внешнего Traefik и плагина `docker-rollout`, который нужно поставить на сервер. Запросы дольше 53 секунд при выкатке обрываются (пауза 28 секунд плюс grace period Caddy 25 секунд).
- Выкатка проверена одним smoke-прогоном на Docker Desktop (WSL, один хост). Не проверялись: TLS и ACME на настоящем Traefik, скачивание образа из реестра внутри `deploy.sh` (smoke идёт с `SKIP_PULL=1`), `rollback.sh` целиком (он идёт тем же путём, что `deploy.sh --rollback`), внешние MySQL и Redis.
