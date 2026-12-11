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

Блоки между комментариями `<!-- SYNC: stage-NN -->` и `<!-- /SYNC -->` описывают то, что на момент написания ещё не реализовано. Они составлены по контрактам из `decisions/IMPLEMENTATION_PLAN.md`, и перед релизом их нужно сверить с кодом.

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
| PHPUnit, Larastan, Pint | PHPUnit 12.5, Larastan 3.16, Pint 1.32 | тесты, статический анализ (уровень 6), стиль |

Почему predis, а не phpredis: расширение phpredis не собирается под PHP 8.6 (ошибка компиляции в `redis_cluster.c`), поэтому во всех шаблонах стоит `REDIS_CLIENT=predis`. Predis написан на PHP и обычно чуть медленнее, для этого проекта разница несущественна.

Фронтенд собран на Bootstrap и jQuery без Vue, React и Livewire. CDN не используются: все файлы отдаёт само приложение.

<a id="architecture"></a>
## Архитектура

Все PHP-сервисы работают из одного образа. HTTP обслуживает только FrankenPHP: он отдаёт файлы из `public/` и передаёт остальные запросы воркеру Octane. Отдельного Nginx или PHP-FPM нет.

<!-- SYNC: stage-04 -->

На схеме показаны и Traefik (stage 07), и outbox relay (stage 04).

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
    worker --> files
    worker --> smtp["SMTP или Mailpit"]
```

<!-- /SYNC -->

<a id="services"></a>
## Сервисы Docker

| Сервис | Где | Ответственность |
|---|---|---|
| `app` | всегда | Octane на FrankenPHP: страницы, JSON API, статика. Публикует хешированные ассеты в общий том. Единственный сервис с `build:` |
| `scheduler` | всегда | `php artisan schedule:work`: каждую минуту `documents:cleanup` |
| `queue-worker` | всегда | потребитель RabbitMQ, отправка писем |
| `rabbitmq` | всегда | официальный образ `rabbitmq:4.4.1-management-alpine`, данные в томе |
| `mysql` | профиль `internal-dbs` | `mysql:9.7.4`, utf8mb4 / `utf8mb4_0900_ai_ci` |
| `redis` | профиль `internal-dbs` | `redis:8.12.2-alpine`, AOF, обязательный пароль |
| `init` | staging | одноразово: ждёт MySQL, выполняет `migrate --force` и `StagingSeeder` |
| `mailpit` | staging | приём почты, веб-интерфейс и API |
| `tests` | профиль `tests`, staging | контейнер для lint, анализа и тестов (цель `dev`, без bind mount) |

`app`, `scheduler`, `queue-worker` и `init` работают из одного образа. Секция `build:` есть только у `app`, остальные берут образ `${APP_IMAGE}:${IMAGE_TAG}`, поэтому `docker compose build` собирает его один раз. Контейнеры работают от пользователя `app` (UID 1000) с `cap_drop: ALL` и `no-new-privileges`. Порты MySQL, Redis и RabbitMQ наружу не публикуются. В staging на `127.0.0.1` открыты только приложение, Mailpit и интерфейс RabbitMQ.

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

<!-- SYNC: stage-03b -->

За один запуск `documents:cleanup` обрабатывает одну пачку из `CLEANUP_BATCH_SIZE` просроченных файлов (обычно 100), затем столько же строк для повторного удаления. Если просрочек в минуту больше, очередь физической очистки растёт. Stage 03b меняет это поведение на цикл пачек в пределах времени, меньшего интервала расписания.

<!-- /SYNC -->

<a id="notifications"></a>
## Уведомления через RabbitMQ

<!-- SYNC: stage-04 -->

Запрос на удаление ничего не знает о RabbitMQ и SMTP. Он только записывает событие в outbox, поэтому недоступность брокера или почтового сервера не ломает удаление и не теряет уведомления.

```mermaid
sequenceDiagram
    autonumber
    participant C as Браузер или команда cleanup
    participant A as app / DocumentDeletionService
    participant DB as MySQL
    participant R as outbox relay (scheduler)
    participant Q as RabbitMQ, очередь notifications
    participant W as queue-worker
    participant M as Laravel Mail, Mailpit

    C->>A: DELETE /api/documents/:id или просрочка
    A->>DB: транзакция: claim документа и строка outbox
    A->>A: удалить файл, поставить purged_at
    A-->>C: 204
    loop каждые 10 секунд
        R->>DB: выбрать неопубликованные строки FOR UPDATE SKIP LOCKED
        R->>Q: персистентное сообщение
        Q-->>R: publisher confirm
        R->>DB: published_at
    end
    alt брокер недоступен или нет confirm
        R->>DB: attempts + 1, next_attempt_at по backoff, last_error
    end
    Q->>W: сообщение
    W->>DB: событие уже обработано? (notification_deliveries)
    W->>M: отправить письмо
    W->>DB: записать event_id
    W-->>Q: ack
    alt ошибка в задаче
        W-->>Q: повтор с задержкой 10, 30, 60, 120 с
        Q->>Q: после 5 попыток в notifications.failed
    end
```

Что гарантируется:

- Событие появляется в `document_deletion_events` в той же транзакции, что и пометка о удалении. Запись и событие либо есть обе, либо нет ни одной.
- `outbox:relay` публикует события из outbox с publisher confirms и отмечает `published_at` только после подтверждения брокера. При ошибке растёт `attempts`, а `next_attempt_at` сдвигается по экспоненциальному backoff с потолком. Публикация не бросает попыток: сбои пишутся в лог на уровне `error`.
- Очередь `notifications` durable, сообщения персистентные, потребитель подтверждает их явным ack. Неудачная доставка повторяется до 5 раз с паузами 10, 30, 60 и 120 секунд, после чего сообщение попадает в durable-очередь `notifications.failed`.
- Потребитель пропускает событие, если его `event_id` уже есть в `notification_deliveries`.
- При SIGTERM воркер заканчивает текущую задачу и завершается с кодом 0.

Гарантия доставки: at-least-once от outbox до письма. Если воркер упал после отправки письма, но до записи в `notification_deliveries`, событие придёт повторно и письмо будет отправлено ещё раз. Ровно одного письма система не обещает. Адрес получателя берётся из `NOTIFICATION_EMAIL`, пустое значение вызывает явную ошибку в логе.

Параметры, которые можно менять: `RABBITMQ_QUEUE`, `RABBITMQ_CONFIRM_TIMEOUT`, `OUTBOX_BATCH_SIZE`. В `docker-compose.yml` потребитель запускается командой `php artisan rabbitmq:consume rabbitmq --queue=notifications --tries=5 --timeout=60 --max-time=3600 --sleep=1`. Раз в час процесс завершается сам, Compose его перезапускает, и это ограничивает рост памяти.

<!-- /SYNC -->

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

<!-- SYNC: stage-07 -->

Production запускается из образа, опубликованного в GHCR, за уже работающим внешним Traefik. Сборка на сервере не нужна.

Требования: Docker с Compose v2, плагин [`docker-rollout`](https://github.com/wowu/docker-rollout) v0.14, внешний Traefik с Docker-провайдером и общей сетью, MySQL и Redis (внешние или профиль `internal-dbs`).

```bash
cp .env.example .env
# заполните все значения CHANGE_ME, укажите APP_IMAGE, IMAGE_TAG, APP_URL, TRAEFIK_* и NOTIFICATION_EMAIL
make install-rollout
make production
```

`make production` проверяет `.env` и Compose-конфигурацию, генерирует пустой `APP_KEY` на месте, запускает недостающую инфраструктуру и приложение. Production-сервис `app` не публикует порты и не имеет фиксированного `container_name`: это требование `docker rollout`. Миграции выполняются отдельным шагом (`make production-migrate`), сидер на production не запускается никогда.

Образ закрепляется неизменяемым тегом (релиз или SHA коммита), а не `latest`. Подробности процедуры выкатки и отката в разделе [Обновление и откат образов](#updating).

<!-- /SYNC -->

<a id="make-targets"></a>
## Команды make

Список с описаниями выводит `make help`. Переменные, которые можно переопределять: `STAGING_ENV_FILE`, `PROD_ENV_FILE`, `STAGING_PROJECT`, `PROD_PROJECT`, `IMAGE_TAG`, `TEST_IMAGE`, `SERVICE` (для логов). Пример: `make staging-logs SERVICE=queue-worker`.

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
| `make test-image` | собирает образ для тестов (цель `dev`) |
| `make test-unit` | unit-тесты |
| `make test-integration` | Feature- и Integration-тесты на MySQL (`documents_test`) |
| `make test` | сборка образа, unit и integration |
| `make lint` | `pint --test` |
| `make analyse` | PHPStan (Larastan) |
| `make ci` | локальный CI: lint, analyse, unit, integration |

<!-- SYNC: stage-06 -->

| Цель | Что делает |
|---|---|
| `make test-e2e` | полный набор Playwright-тестов в контейнере на сети staging |
| `make test-e2e-affected` | только затронутые изменениями спеки (см. [выбор затронутых E2E-тестов](#e2e-affected)) |

<!-- /SYNC -->

<!-- SYNC: stage-07 -->

| Цель | Что делает |
|---|---|
| `make production` | подготавливает и запускает production |
| `make production-deploy` | выкатка новой версии без простоя (`docker rollout`) |
| `make production-rollback TAG=<tag>` | откат на опубликованный тег или SHA |
| `make production-pull` | скачивает образы из GHCR |
| `make production-stop` | останавливает production |
| `make production-logs` | логи контейнеров |
| `make production-status` | состояние сервисов |
| `make production-migrate` | миграции на production |
| `make install-rollout` | устанавливает закреплённую версию плагина `docker-rollout` |
| `make smoke-rollout` | smoke-тест выкатки под непрерывной нагрузкой |

Сложная логика лежит в `scripts/*.sh`: они завершаются с понятными кодами, не требуют ввода и не печатают секреты.

<!-- /SYNC -->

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
| `APP_IMAGE` | `ghcr.io/OWNER/documents-safe-app` | имя образа (staging: `documents-safe-app`) |
| `IMAGE_TAG` | `CHANGE_ME` | тег образа (staging: `staging`) |

Laravel и Octane:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `APP_NAME`, `APP_URL` | `Documents Safe`, `https://documents.example.com` | имя и публичный адрес |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` | окружение и отладка |
| `APP_KEY` | пусто | ключ шифрования, генерируется скриптом `scripts/ensure-app-key.sh` |
| `APP_TIMEZONE` | `UTC` | часовой пояс приложения |
| `LOG_CHANNEL`, `LOG_LEVEL` | `stderr`, `info` | JSON-логи в stderr |
| `TRUSTED_PROXIES` | частные сети RFC 1918 | CIDR прокси, которым верят `X-Forwarded-*` |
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
| `OUTBOX_BATCH_SIZE` | `100` | размер пачки публикации из outbox |
| `UPLOAD_RATE_LIMIT_PER_MINUTE` | `30` | загрузок в минуту с одного IP |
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

RabbitMQ и почта:

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `QUEUE_CONNECTION` | `rabbitmq` | соединение очереди |
| `RABBITMQ_HOST`, `RABBITMQ_PORT` | `rabbitmq`, `5672` | брокер |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | `documents`, `CHANGE_ME` | учётная запись |
| `RABBITMQ_VHOST`, `RABBITMQ_QUEUE` | `/`, `notifications` | vhost и очередь |
| `RABBITMQ_HEARTBEAT`, `RABBITMQ_CONFIRM_TIMEOUT` | `30`, `5` | heartbeat и ожидание publisher confirm, секунды |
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
| `TRAEFIK_ENTRYPOINTS` | `web` | точки входа |
| `TRAEFIK_TLS_ENABLED` | `false` | HTTPS |
| `TRAEFIK_CERT_RESOLVER` | пусто | ACME-резолвер, пусто значит без ACME |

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

<!-- SYNC: stage-04 -->

Проверка всей цепочки: очистите ящик (`curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages`), удалите файл кнопкой на странице http://127.0.0.1:8080/documents и посмотрите письма (`curl -s http://127.0.0.1:8025/api/v1/messages`).

Через несколько секунд в ящике появляется письмо с именем файла, причиной (`manual` или `expired`) и временем загрузки и удаления. Просрочку без ожидания суток вызывают служебные эндпоинты staging: `POST /_testing/documents/<id>/expire` и `POST /_testing/cleanup`. Если RabbitMQ был остановлен, письмо придёт после его запуска.

<!-- /SYNC -->

<a id="traefik"></a>
## Интеграция с Traefik

<!-- SYNC: stage-07 -->

Приложение рассчитано на работу за уже существующим внешним Traefik. Метки Docker-провайдера навешиваются на сервис `app`, а настраивается всё переменными `TRAEFIK_ENABLED`, `TRAEFIK_ROUTER_NAME`, `TRAEFIK_DOMAIN`, `TRAEFIK_NETWORK`, `TRAEFIK_ENTRYPOINTS`, `TRAEFIK_TLS_ENABLED`, `TRAEFIK_CERT_RESOLVER`.

Compose не умеет условную интерполяцию, поэтому метки лежат в отдельных override-файлах, а Makefile выбирает нужные по значениям из env: `docker-compose.traefik.yml` (метки и внешняя сеть), `docker-compose.traefik-tls.yml` (HTTPS), `docker-compose.traefik-acme.yml` (HTTPS с автоматическим сертификатом). При `TRAEFIK_ENABLED=false` внешняя сеть не нужна, так что локальный и staging-запуск работают без Traefik.

Что важно для работы за прокси:

- Production `app` не публикует порты, трафик идёт только через Traefik в сети `TRAEFIK_NETWORK`.
- Laravel доверяет `X-Forwarded-*` только адресам из `TRUSTED_PROXIES`. Сузьте значение до подсети сети Traefik, если она известна.
- Traefik отправляет трафик на healthy-контейнеры. Healthcheck `app` проверяет `/health` и падает, когда в контейнере создан файл `/tmp/drain`. На этом строится вывод старого контейнера из ротации при выкатке.

<!-- /SYNC -->

<a id="tls"></a>
## Настройка TLS

<!-- SYNC: stage-07 -->

TLS завершается на Traefik, внутри FrankenPHP слушает обычный HTTP на порту 8000 и сертификаты не запрашивает (`auto_https off`). Поддерживаются три режима:

| Режим | Переменные |
|---|---|
| HTTP без TLS | `TRAEFIK_TLS_ENABLED=false`, `TRAEFIK_CERT_RESOLVER` пусто |
| HTTPS с готовым сертификатом | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER` пусто |
| HTTPS с автоматическим сертификатом (ACME) | `TRAEFIK_TLS_ENABLED=true`, `TRAEFIK_ENTRYPOINTS=websecure`, `TRAEFIK_CERT_RESOLVER=<имя резолвера из конфигурации Traefik>` |

Метки с резолвером добавляются только в режиме ACME. Для HTTPS также поставьте `OCTANE_HTTPS=true` и `APP_URL=https://…`, чтобы Laravel строил ссылки со схемой https.

<!-- /SYNC -->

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
make test               # образ один раз, затем unit и integration
make ci                 # образ один раз, затем lint, analyse, unit, integration
```

Агрегатные цели (`test`, `ci`) собирают тестовый образ один раз и передают дальше `SKIP_BUILD=1`. Запускайте их без `-j`: образ должен появиться до первого шага. Имя образа задаётся `TEST_IMAGE` (по умолчанию `documents-safe-dev:local`).

Тесты не трогают данные staging: они работают в базе `documents_test` (создаётся скриптом `docker/mysql/init/01-test-database.sql` при первой инициализации тома MySQL) и в базе Redis номер 15, кеш и сессии в них хранятся в памяти, очередь синхронная. Тесты, которым нужны брокер или Redis, используют настоящие сервисы стека.

<!-- SYNC: stage-03b -->

Параллельный запуск: наборы Unit, Feature и Integration выполняются через `php artisan test --parallel` (число процессов по умолчанию равно числу ядер), каждому процессу достаётся своя база `documents_test_test_N`. Замеры времени `make lint`, `make analyse`, `make test-unit`, `make test-integration` и `make ci` на холодном и тёплом кеше берутся из `decisions/STAGE_03B_DECISIONS.md`.

<!-- /SYNC -->

<!-- SYNC: stage-06 -->

E2E-тесты на Playwright (`make test-e2e`, `make test-e2e-affected`) работают в контейнере с образом `mcr.microsoft.com/playwright:v1.66.0-noble` в сети staging. Они покрывают навигацию, загрузку PDF и DOCX с прогрессом, ошибки валидации, список, удаление с подтверждением и отменой, автоматическое истечение, пагинацию, адаптивность и письма в Mailpit через настоящие RabbitMQ и consumer. Ожидание суток не нужно: просрочку создают эндпоинты `/_testing/*`. Полный набор запускается в Chromium, Firefox и WebKit, ночной прогон проходит все три.

<!-- /SYNC -->

<a id="e2e-affected"></a>
## Выбор затронутых E2E-тестов

На push запускаются не все E2E-спеки, а только те, что могла затронуть правка. Выбор делает `scripts/e2e-affected.mjs` (Node 24+, без npm-пакетов) по карте `tests/e2e/affected-map.json`.

Почему карта, а не одно `--only-changed`: Playwright строит граф импортов только по TypeScript, а изменение контроллера, миграции или Blade-шаблона он не увидит. Поэтому знание о PHP и фронтенде лежит в карте, а `--only-changed` применяется только к E2E-коду вне `tests/e2e/support/**` и `tests/e2e/specs/**`.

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

Пока файлов спеков в репозитории нет, любой реальный запуск заканчивается режимом `full`: селектор считает отсутствие спеки дрейфом карты. Тесты самого селектора:

```bash
docker run --rm -v "$PWD:/app" -w /app node:26.15.0-alpine \
  sh -c 'apk add --no-cache git >/dev/null && git config --global --add safe.directory "*" && node --test scripts/tests/'
```

<a id="ci"></a>
## CI/CD

<!-- SYNC: stage-08 -->

Workflow `.github/workflows/ci.yml` запускается на `push`, `pull_request`, `workflow_dispatch` и по расписанию каждую ночь в `0 2 * * *` UTC. Для веток и PR действует `concurrency` с отменой устаревших запусков, для публикации образов отмены нет.

Задания, где это возможно, параллельны и вызывают те же цели make, что и локальная работа:

1. checkout с историей, достаточной для выбора затронутых спеков;
2. установка зависимостей с кешем;
3. Pint и PHPStan (`make lint`, `make analyse`);
4. unit и integration (`make test-unit`, `make test-integration`);
5. сборка фронтенда и образов через Buildx, кеш GitHub Actions раздельно для `app` и `dev`;
6. запуск staging, проверка миграций, сидера и `/health`;
7. E2E: затронутые спеки на push и PR, полный кросс-браузерный набор ночью и по `workflow_dispatch`;
8. отчёты, трассы, скриншоты и логи Compose как артефакты без секретов;
9. публикация образа в GHCR только после успешных тестов и только не для PR;
10. ночью дополнительно `composer audit`, `npm audit` и сканирование образа Trivy.

CI использует тот же staging, что и локальная работа, и тот же образ для всех сервисов.

<!-- /SYNC -->

<a id="ghcr"></a>
## Публикация в GHCR

<!-- SYNC: stage-08 -->

Публикуется один собственный образ: `ghcr.io/<owner>/<repository>-app`. MySQL, Redis, RabbitMQ и Mailpit берутся из официальных образов и не переопубликовываются. Теги: SHA коммита (неизменяемый), семантическая версия, имя ветки и `latest` только для проверенных сборок основной ветки. Права `GITHUB_TOKEN` выдаются явно и минимально, а для pull request публикации и доступа к реестру нет. В образе есть метки `org.opencontainers.image.revision` и `org.opencontainers.image.version`: по ним `make production-deploy` убеждается, что скачанный тег соответствует запрошенному релизу.

<!-- /SYNC -->

<a id="retention"></a>
## Политика хранения образов

Старые версии пакета чистит отдельный workflow `.github/workflows/ghcr-retention.yml` (логика в `scripts/ghcr-retention.mjs`). Он запускается по воскресеньям в 03:17 UTC и вручную. По умолчанию он только пишет в лог, что удалил бы.

| Версия | Правило |
|---|---|
| тег `latest`, стабильная semver (`vX.Y.Z`, `X.Y.Z`) | хранится всегда |
| тег подходит под `protected_tags_regex` (`prod`, `production`, `release`, `rollback`, `deploy` и производные) | хранится всегда |
| без тега | удаляется, если старше 30 дней |
| временные теги (`pr-*`, `tmp-*`, `cache-*` и подобные) | удаляются, если старше 30 дней |
| остальные теги (SHA, ветки, pre-release) | хранятся 10 самых новых, остальные удаляются только если ещё и старше 30 дней |
| версия, на которую ссылается хранимая | хранится |

Многоплатформенные манифесты и attestation (provenance, SBOM) защищены: скрипт читает манифесты хранимых версий и не трогает те, на которые они ссылаются. Если какой-то манифест прочитать не удалось, прогон останавливается до первого удаления.

Параметры workflow: `dry_run` (по умолчанию `true`), `keep_recent`, `untagged_max_age_days`, `protected_tags_regex`. Для расписания их заменяют переменные репозитория `GHCR_RETENTION_KEEP_RECENT`, `GHCR_RETENTION_UNTAGGED_MAX_AGE_DAYS`, `GHCR_RETENTION_PROTECTED_TAGS_REGEX`, `GHCR_RETENTION_TEMPORARY_TAGS_REGEX`. Запланированные запуски остаются dry-run, пока переменная `GHCR_RETENTION_DRY_RUN` не равна `false`.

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

<!-- SYNC: stage-07 -->

Production обновляется командой:

```bash
make production-deploy IMAGE_TAG=<тег-или-SHA>
```

Скрипт выполняет шаги по порядку и останавливается на первой ошибке:

1. проверяет env и Compose-конфигурацию;
2. берёт блокировку (`flock`), параллельная выкатка невозможна;
3. скачивает образ из GHCR и сверяет метки `revision` и `version` с запрошенным релизом;
4. запускает недостающие сервисы без пересоздания существующих (`--no-recreate`);
5. выполняет миграции один раз одноразовым контейнером из нового образа;
6. выкатывает `app` через `docker rollout`: новый контейнер должен стать healthy, старый выводится из ротации (healthcheck падает после `touch /tmp/drain`), ждёт завершения запросов, включая загрузки, и останавливается;
7. пересоздаёт `scheduler` и `queue-worker`: планировщик без пересечения запусков, воркер после завершения текущей задачи;
8. проверяет готовность и записывает релиз в `.deploy/` для отката.

MySQL, Redis и RabbitMQ при обычной выкатке не перезапускаются. Если новый контейнер не прошёл healthcheck, выкатка завершается с ненулевым кодом, а старые контейнеры продолжают работу.

Откат:

```bash
make production-rollback TAG=<тег-или-SHA>
```

Команда использует тот же механизм и те же проверки образа. Миграции назад она не откатывает. Поэтому схема должна быть совместима и со старой, и с новой версией приложения: потенциально несовместимые изменения делают в два релиза по схеме expand and contract, а разрушающие миграции в обычную выкатку не включают. Если миграция всё же изменила схему несовместимо, откат образа может потребовать ручных действий в базе.

Что подтверждает отсутствие простоя, определяет `make smoke-rollout`: он гоняет страницы, ассеты и загрузки во время выкатки и проверяет отсутствие 502 и 503, сохранность файлов и поведение при сломанном образе.

<!-- /SYNC -->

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

<!-- SYNC: stage-04 -->

Письма не приходят. Проверьте по порядку: `make staging-logs SERVICE=queue-worker` (потребитель запущен, нет ошибок SMTP), `make staging-logs SERVICE=scheduler` (relay публикует события), интерфейс RabbitMQ на http://127.0.0.1:15672 (сообщения в `notifications` и `notifications.failed`) и значение `NOTIFICATION_EMAIL`.

<!-- /SYNC -->

<a id="limitations"></a>
## Ограничения и компромиссы

- Нет аутентификации (по условию задания): все файлы доступны любому, кто открыл адрес.
- Содержимое загруженных файлов не проверяется антивирусом. Проверяется только структура PDF и DOCX. Лимиты DOCX опираются на заголовки zip, а распаковки нет. Если файлы когда-нибудь станут открываться программой, у неё должны быть свои лимиты.
- Весь env-файл передаётся во все контейнеры приложения, значит секреты из него видят и `scheduler`, и `queue-worker`.
- Брошенный файл (процесс убит между записью на диск и вставкой строки) никто не удаляет. Обычный сбой вставки файл убирает.
- Демо-файлы staging живут 24 часа и не пересоздаются, пока не уничтожен том базы.
- Время в интерфейсе показывается в локали и часовом поясе браузера, хранится и передаётся в UTC.
- Rate limiter считает по IP. За прокси счётчик корректен только при верном `TRUSTED_PROXIES`.
- Все сервисы запускаются на одном хосте Compose. Отказоустойчивости MySQL, Redis и RabbitMQ проект не добавляет.
- Predis написан на PHP и чуть медленнее phpredis, но phpredis на PHP 8.6 не собирается.

<!-- SYNC: stage-03b -->

- Физическая очистка делает одну пачку в минуту. При потоке просрочек больше `CLEANUP_BATCH_SIZE` в минуту очередь на удаление с диска растёт, при этом на логическое истечение это не влияет.

<!-- /SYNC -->

<!-- SYNC: stage-04 -->

- Уведомления доставляются at-least-once, поэтому после сбоя потребителя возможно повторное письмо. Задержка уведомления в норме измеряется секундами (интервал relay 10 секунд), а при недоступном брокере растёт до его возвращения. События в `notifications.failed` разбираются вручную.

<!-- /SYNC -->

<!-- SYNC: stage-08 -->

- У репозитория нет удалённого сервера, поэтому workflow проверялись локально (`actionlint`, запуск целей make) и ещё не выполнялись на GitHub Actions.

<!-- /SYNC -->

<!-- SYNC: stage-07 -->

- Откат образа не откатывает миграции. Совместимость схемы между соседними релизами обеспечивает разработчик (expand and contract).
- Выкатка без простоя зависит от внешнего Traefik и плагина `docker-rollout`, который нужно установить на сервер.

<!-- /SYNC -->
