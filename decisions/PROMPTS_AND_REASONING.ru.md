[English](PROMPTS_AND_REASONING.md) | **Русский**

# Промпты и решения, принятые при разработке с ИИ

Проект я делал с ИИ-агентами. Здесь собрано всё, что для этого понадобилось: какими промптами я ставил задачи, как распределил работу между моделями и почему проект устроен именно так. Технические подробности каждого этапа лежат в `STAGE_##_DECISIONS.md`, а прогресс и контракты между этапами в [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md).

## 1. Исходные материалы

| Файл | Что это |
|---|---|
| [`MAIN_PROMPT.md`](MAIN_PROMPT.md) | Основной промпт. Он превращает тестовое задание в production-ready сервис: Octane + FrankenPHP, Docker, Traefik, zero-downtime деплой, тесты, CI, документация. Это главный источник требований и критериев приёмки. |
| [`IMPLEMENTATION_PLAN.md`](IMPLEMENTATION_PLAN.md) | План по этапам, который составил оркестратор: зависимости, критерии приёмки и контракты (схема БД, формат события, HTTP API, `data-testid`, переменные окружения). |

## 2. Промпт оркестрации

Этим промптом я запустил работу. Он задаёт роли и правила процесса, а требования к продукту берутся из `MAIN_PROMPT.md`:

```text
Act as the lead technical architect, orchestrator, and independent code reviewer for this project.

Read `decisions/MAIN_PROMPT.md` in full and treat it as the primary source of requirements and acceptance criteria.

Follow this workflow:

1. Initialize a Git repository in the current directory if one does not already exist. Inspect the initial files, configure `.gitignore`, and create an initial commit before starting implementation. Preserve existing Git history if present.
2. Analyze the requirements and existing repository. Create a stage-by-stage implementation plan in `decisions/IMPLEMENTATION_PLAN.md`, defining dependencies, deliverables, and acceptance criteria for each stage.
3. Delegate implementation tasks to subagents running the **Sonnet** model. Provide each subagent with relevant requirements, architectural decisions, context from previous stages, and clearly defined acceptance criteria.
4. Parallelize independent tasks where possible, while respecting dependencies and preventing conflicting file modifications. Use isolated Git worktrees or branches when concurrent changes may conflict.
5. Require every subagent to commit its completed work using meaningful, atomic commits following the Conventional Commits specification. Do not allow unrelated changes, generated artifacts, credentials, or temporary files to be committed.
6. After each stage, act as an independent code reviewer. Inspect the implementation and Git diff for bugs, security vulnerabilities, architectural issues, regressions, and discrepancies with the original requirements. Execute relevant tests and validation commands.
7. Delegate identified issues back to Sonnet subagents for correction. Require separate commits for review fixes. Repeat the review and correction cycle until all stage acceptance criteria are satisfied.
8. Document each stage in `decisions/STAGE_##_DECISIONS.md` (zero-padded stage number), including:
   - Implemented functionality.
   - Architectural and technical decisions with rationale.
   - Modified components.
   - Review findings and applied corrections.
   - Test and validation results.
   - Relevant Git commit hashes.
   - Known limitations and unresolved issues.
9. Update `decisions/IMPLEMENTATION_PLAN.md` with the current progress and commit the stage documentation. Integrate reviewed changes into the main working branch. Do not proceed to dependent stages until the preceding stage has passed review and all its changes have been committed.
10. After completing all stages, perform a comprehensive final review against `decisions/MAIN_PROMPT.md`, execute the full available test suite, and document the results in `decisions/FINAL_REVIEW.md`. Commit the final documentation and verify that the Git working tree is clean.

Your primary responsibility is orchestration, architectural consistency, quality control, requirement compliance, and Git history integrity. Delegate implementation work to Sonnet subagents rather than implementing everything yourself.
Do not squash or rewrite existing commit history. Do not push changes to a remote repository unless explicitly requested.
Do not stop after planning or require confirmation between stages. Continue autonomously until all requirements are implemented, reviewed, validated, and committed. Never claim successful validation without actual execution.
```

## 3. Модели и их роли

| Роль | Модель | Что делает |
|---|---|---|
| Оркестратор, архитектор, ревьюер | Claude Opus 5.5 | Составляет план и контракты, ставит задачи агентам, делает ревью каждого этапа, сам перезапускает проверки, сливает ветки, ведёт документы решений. Сам код почти не пишет. |
| Исполнители этапов | Claude Sonnet 5.5 (субагенты) | Реализуют этапы и исправления после ревью, сами прогоняют проверки, делают атомарные коммиты и пишут черновик `STAGE_##_DECISIONS.md`. |
| Советник | Claude Fable 5.2 (advisor) | Видит всю историю работы оркестратора и даёт короткие рекомендации в ключевые моменты: перед выбором архитектуры и перед тем, как объявить работу завершённой. |

Почему так. Объём кода большой, и писать его целиком на самой дорогой модели невыгодно, поэтому реализацию я отдал Sonnet. Ошибки дороже всего обходятся на уровне архитектуры и ревью. Там работает Opus: он держит контракты между этапами и проверяет результат агентов своими прогонами, а не верит их отчётам. Fable 5.2 подключён как advisor. Это способ получить взгляд более старшей модели там, где он важнее всего, и не тратить её токены на генерацию кода. Советник читает уже накопленный контекст и отвечает коротко, поэтому консультация стоит заметно меньше, чем если бы старшая модель вела всю работу.

Первую консультацию оркестратор провёл до того, как написал план. Советы сразу превратились в конкретные действия:

- **Проверить PHP 8.6 до планирования.** Пробная сборка расширений показала, что phpredis на PHP 8.6 не компилируется. В проекте используется Predis.
- **Проверить по исходникам, есть ли в `laravel-queue-rabbitmq` publisher confirms.** Их там нет. Подтверждения публикации реализует собственный класс очереди.
- **Отсортировать теги образов по версии, а не по дате обновления.** Это поменяло выбор версий Redis и RabbitMQ.
- **Защитить историю Git технически, а не только формулировкой в задаче.** Появился локальный `commit-msg` hook. Он пропускает только Conventional Commits и отклоняет трейлеры атрибуции вроде `Co-Authored-By`.
- **Зафиксировать контракты до параллельной работы.** В плане появились схема БД, формат события, HTTP API, `data-testid`, имена переменных и портов.
- **Не запускать больше одного-двух Docker-стеков одновременно.** На машине 8 ГБ памяти.
- **Перезапускать тесты самому после каждого этапа.** Отчёт агента не доказывает, что проверка прошла.

## 4. Как шла работа

Каждый этап проходил один и тот же цикл:

1. Оркестратор пишет агенту задачу: обязательные документы для чтения, границы ответственности по файлам, критерии приёмки, правила коммитов.
2. Агент реализует этап, прогоняет проверки в контейнерах и коммитит.
3. Оркестратор читает diff и ключевые файлы и сам заново запускает проверки: `make ci`, поднимает staging, делает HTTP-запросы.
4. Найденные проблемы уходят Sonnet-агенту на исправление, отдельным коммитом.
5. Итог ревью дописывается в `STAGE_##_DECISIONS.md`, статус обновляется в плане.

Независимые этапы шли параллельно в отдельных git worktree. Когда двум агентам одновременно нужен был Docker, каждый работал в своём compose-проекте со своими портами и тегами образов (`STAGING_PROJECT`, `IMAGE_TAG`, `TEST_IMAGE`). Ветки после ревью сливал в `main` оркестратор.

Примеры того, что нашло ревью:

- пароль root от MySQL через общий env-файл попадал в контейнеры приложения (исправлено: MySQL генерирует случайный root-пароль, переменная убрана);
- очистка просроченных файлов обрабатывала только один batch в минуту, и при большом потоке копилось отставание (исправлено: batch-и обходятся в пределах временного бюджета);
- `laravel-queue-rabbitmq` 15.0.2 падает на первом сообщении под Laravel 13.46 из-за изменившейся сигнатуры `Worker`. Оркестратор подтвердил это по исходникам и принял адаптированную копию цикла consumer с условием её удаления.

## 5. Мои указания по ходу работы

По ходу работы я несколько раз корректировал курс. Каждое указание оркестратор фиксировал в плане и передавал агентам.

| Указание | Что изменилось |
|---|---|
| «nginx давай уберём, раз frankenphp и так работает с caddy» | Nginx убран из `MAIN_PROMPT.md` и плана. FrankenPHP (Caddy) теперь единственный HTTP-сервер и сам отдаёт статику, Traefik маршрутизирует прямо в `app`, публикуется один образ. Чтобы во время rollout старый и новый `app` отдавали ассеты друг друга, хешированные файлы лежат в общем volume с учётом последних N релизов. |
| «некоторые стадии можно запускать параллельно, чтобы дело шло быстрее» | UI, отбор затронутых E2E-спек и очистка GHCR пошли параллельно с бэкендом в отдельных worktree. |
| Проконтролировать bind mount в Docker и параллелизм unit-тестов | Отдельный этап 03b. Исходники запекаются в образ без bind mount, зависимости вынесены в отдельный слой, тестовый образ собирается один раз за `make ci`, интеграционные тесты идут через paratest с отдельной базой MySQL на каждый процесс. Тёплый `make ci` сократился с 72 до 42–47 секунд. |
| «7 этап можно поставить пораньше чем e2e, как и документацию» | Деплой и черновик документации пошли до E2E и CI. Smoke-тест деплоя ждал, пока освободится Docker. |
| Документацию писать через скилл `human-writing` на русском, потом перевести на английский | `README.ru.md` пишется первым и считается основным, `README.md` его перевод. Этот файл сделан так же. |
| Попросить агента, оптимизирующего тесты, написать правило о параллельных тестах для других ИИ-агентов | Появился [`AGENTS.md`](../AGENTS.md): как запускать тесты, отдельные БД для worker-ов, суффиксы `ParallelTesting::token()`, никаких фиксированных `sleep`. `CLAUDE.md` ссылается на него. |
| «03b делает слишком много замеров, подгони его» | Замеры остановлены, в отчёт вошли уже снятые цифры. |
| «давай первую версию без e2e. Только CI и каркас для тестов» | Первая версия выходит с CI и каркасом E2E (конфиг Playwright, образ-раннер, хелперы, make-цели). Сами спеки перенесены на последний этап. |

## 6. Ключевые технические решения

- **PHP 8.6 и Predis.** Задание требует последнюю стабильную версию PHP 8.x. Расширение phpredis на 8.6 не собирается, а Predis написан на чистом PHP и поддерживается Laravel.
- **Транзакционный outbox.** Удаление документа и запись события в outbox происходят в одной транзакции MySQL, а физический файл удаляется уже после коммита. Транзакция не может откатить ни файловую систему, ни RabbitMQ, поэтому граница согласованности проведена явно. Если RabbitMQ недоступен, событие ждёт в таблице и публикуется позже.
- **Ровно одно событие на документ.** Удаление начинается с условного `UPDATE ... WHERE deleted_at IS NULL`, побеждает один вызов. Уникальный ключ в outbox страхует от дублей. Ручное и автоматическое удаление идут через один сервис.
- **Доставка «как минимум один раз».** Relay публикует с publisher confirms, consumer отбрасывает повторы по `event_id`. Если процесс упадёт между отправкой письма и записью об этом, письмо может прийти дважды. Это ограничение задокументировано.
- **Логическое и физическое истечение срока.** Просроченный файл исчезает из приложения сразу по `expires_at`, а планировщик удаляет его физически раз в минуту.
- **Проверка содержимого, а не имени файла.** PDF и DOCX определяются по сигнатурам и `finfo`. DOCX разбирается без распаковки на диск, с лимитами на число записей, общий размер и степень сжатия, макросы запрещены.
- **Zero-downtime деплой.** `docker rollout` поднимает новый контейнер. Перед остановкой старого pre-stop hook создаёт `/tmp/drain`, healthcheck становится unhealthy, и Traefik перестаёт слать туда трафик. Smoke-тест под непрерывной нагрузкой прошёл около 5600 запросов без единой ошибки. Отдельно проверено, что при образе, который не проходит health check, деплой завершается с ошибкой, а старая версия продолжает работать.
- **Выбор затронутых E2E-спек.** Карта путей к спекам дополнена фолбэком на полный прогон: изменения в инфраструктуре, lock-файлах или неизвестных путях запускают все спеки. Полагаться только на `--only-changed` нельзя, потому что Playwright не видит изменений в PHP.
- **Очистка GHCR.** Готовые actions не умеют одновременно сохранять semver-теги и N последних версий и защищать дочерние манифесты и аттестации, поэтому написан собственный планировщик с dry-run по умолчанию.

## 7. Дисциплина Git

- Все коммиты в формате Conventional Commits. Локальный hook отклоняет другие сообщения и любые трейлеры атрибуции ИИ.
- История не переписывается. Если в сообщении коммита была неточность, она отмечена в документе этапа, а коммит остался как есть.
- Ветки из worktree сливаются в `main` через `--no-ff`, только после ревью.
- В репозиторий не попадают `.env`, ключи, `vendor/`, `node_modules/` и результаты сборки.

## 8. Что не проверено

Здесь только то, что нельзя было проверить в локальном окружении:

- GitHub Actions не запускались на GitHub: у репозитория нет remote. Workflow проверены через `actionlint`, а make-цели, которые они вызывают, прогнаны локально.
- Не проверялись маршрутизация TLS/ACME через настоящий Traefik, pull из реального GHCR, полный `rollback.sh` и внешние MySQL/Redis.
- E2E-спеки на Playwright по моему решению отложены на последний этап.

Итог проверки первой версии будет в [`FINAL_REVIEW.md`](FINAL_REVIEW.md).
