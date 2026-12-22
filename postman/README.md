# Postman / Newman: безопасный сценарий MinskFound

Импорт: [collection](MinskFound.postman_collection.json) и [environment](local/demo.postman_environment.json). Полный API — [API](../docs/API.md); интеграционная передача — [TEAM_HANDOFF](../docs/TEAM_HANDOFF.md).

**Запускать только top-level folder `Exam flow`. Не запускать всю collection целиком.** Root `Examples` содержит отдельные cookie/session и ручные profile/password recovery действия; смена пароля отзовёт доступ, а забытый cookie может подменить bearer principal. Никакого `skipRequest` или фонового `pm.sendRequest` не требуется: каждый шаг — явный collection request, выбор folder задаёт границу.

Эти файлы содержат **написанные** examples/assertions. Подготовка документации не выполняла install, команды, HTTP calls или Newman; финальный факт прогона/версии runner/счётчики фиксирует Lead validation report.

## 1. Environment без секретов

[Поставляемое environment](local/demo.postman_environment.json) содержит только безопасные aliases/settings; все password/PAT/CSRF/reset-token values **пустые**.

| Variable | Как заполнить |
|---|---|
| `base_url` | Origin без `/api` и trailing `/`, default `http://localhost:8000` |
| `user1_email`, `user2_email`, `moderator_email`, `admin_email` | `user1@example.test`, `user2@example.test`, `moderator@example.test`, `admin@example.test` |
| `demo_password` | Только local/current **secret** value из **вашего локального DEMO_PASSWORD**; не Shared/Initial value и не export |
| `photo_path` | Реальный file; relative default `postman/assets/sample.png` (GD demo asset предоставляет Lead). Рабочий каталог — корень проекта |
| `photoPath` | Необязательный camelCase alias: непустое local значение переопределит `photo_path` для собственного реального файла |
| `invalid_photo_path` | Реальная [text fixture](fixtures/not-an-image.txt), должна дать422, не fake image |
| Captured IDs / `*_token` / `csrf_token` | Не заполнять в export; scripts захватывают в local `pm.variables` на время **одного Runner run** |
| `current_password`, `new_password`, `reset_token`, `manual_token`, `new_email` | Только для явно выбранного manual request; blank по умолчанию |

Postman sandbox **не читает серверный .env**. Пароль переносит человек из доверенного локального источника либо владелец CLI окружения внедряет его runtime; scripts его не печатают и не сохраняют в collection/environment. Тип `secret` скрывает UI, но не является гарантией, что экспорт очищен: **проверить export перед передачей**, очистить local values/cookies после демонстрации, не сохранять token response как Example и не включать response bodies в отчёт.

`pm.variables.set` — runtime scope, предназначен для последовательного Collection Runner/Newman; отдельные ручные Send не обязаны сохранять его между запросами. Для manual Send можно временно ввести нужный bearer/ID в **local/current** environment, после работы очистить; экспорт остаётся пустым. Не переносить PAT в Shared values или collection defaults.

## 2. Реальная фотография

File field называется **`photos[]`**, collection `src={{photo_path}}`. Это multipart upload bytes, не JSON строка пути. Pre-request подставляет локальный путь; не hardcode'ить server storage или private user home. Не задавать Content-Type boundary вручную.

- Использовать существующий JPEG/JPG/PNG/WebP ≤5120 KB, ≤6000×6000/20 MP; сервер реально проверяет MIME/extension/GD decode.
- Стандартный file asset — [sample.png](assets/sample.png), согласован и генерируется Lead. Перед прогоном убедиться, что asset присутствует. Если ещё не предоставлен, указать **своё настоящее изображение**, а не выполнять сценарий с отсутствующим файлом.
- Для своей UUID-названной фото безопасный пример формы переменной: `photoPath=<your-fixtures>/74ae45ab-9c7d-45d2-a777-6bc0a4887001.jpg`; `<your-fixtures>` заменить реальной локальной папкой. Это **placeholder**, не обещание, что файл существует. Исходное имя сервер не сохраняет.
- Newman: запускать из project root с `--working-dir "."`; relative src разрешается из этой папки.
- Postman Desktop: установить Working directory на project root / разрешить выбранный local file. Если версия GUI не умеет file-variable selection, выбрать реальный файл picker в create lost, create found и photo-replace requests либо задать абсолютный **local** путь; не экспортировать private absolute path. Desktop Agent нужен для local files; web/cloud Runner не имеет доступа к локальной ФС.
- Negative upload использует отдельный существующий text file, а не отсутствующий image path. Ошибка runner «file not found» — не successful422 test.

## 3. Основной Runner: `Exam flow`

Предусловия: MySQL local schema migrated/seeded, aliases существуют с текущим DEMO_PASSWORD; сервер доступен на base_url; реальная photo fixture доступна; свежая rate-limit minute window. Одна iteration, порядок collection не перемешивать, не запускать parallel requests/две демонстрации одновременно.

| Folder / порядок | Что доказывает сценарий |
|---|---|
| `Reference` | Инициализирует run_id/event_date и получает category/district/metro IDs **по slug**, проверяет limits/meta/query negatives |
| `Auth` | Четыре независимых expiring stateless tokens, own profile, unknown credentials401, privileged fields422, guest401/invalid bearer401 |
| `Items` | User1 создаёт lost, user2 found с одним реальным фото; карточка/photo/контакт; JSON и method-spoof multipart PATCH, replace photo/old URL404, validation/ownership negatives |
| `Matches` | Оба source owners видят объяснимую пару, score100 для одинаковых controlled fields; чужой source403; directed dismissal и unchanged recalc |
| `Responses` | Самоотклик403; user2→lost, active duplicate409, outgoing/incoming isolation, only target owner updates; viewed→rejected→new ID→accepted, terminal409; reverse user1→found |
| `Favorites` | Add/repeat200, list/meta, delete/repeat204, повторное сохранение для проверки hidden visibility |
| `Reports` | Open report, duplicate409, invalid reason422, guest401, второй report на found |
| `Moderation` | User403; moderator resolves+hide, чужие card/photo404, owner still sees but cannot republish, restore; dismissed cannot hide422; repeat decision409; новый report после dismissal; admin logs/metrics, **не author bypass** close/matches |
| `Lifecycle` | Owners закрывают lost/found с returned/owner_found, nonpublic/photo404, closed PATCH422/reclose403, matches invalidated, soft delete/privacy/**item=null history tombstones**, favorite cleanup withTrashed, post-flow metrics |
| `Revocation` | Current logout/revoked bearer401, logout-all/revoked bearer401, invalid bearer on public401; elevated tokens logout; local captures очищены |

Items содержат одинаковые category/date/station/keywords/color/brand и пять distinct features: 30+20+15+15+8+7+5=100. Это контролируемая проверка формулы, **не accuracy100%**. run_id делает новые titles уникальными. Не требовать конкретного seed ID, количества общих published items или benchmark latency. Main flow удаляет **только свои захваченные объявления**, не seed records; interaction/audit history сохраняется, metrics после run могут измениться.

Postman Desktop Runner: выбрать environment, отметить **только `Exam flow`**, iteration1, normal order, не сохранять response bodies с secrets. Для stateless requests cookie jar отключён в profile; `Origin/Referer/Cookie` не отправляются. Убедиться в Request Settings, что Disable cookie jar действительно применён вашей версией. `Examples` не выбирать.

Если Newman уже установлен владельцем окружения, PowerShell пример (команда здесь **не исполнялась**):

```powershell
newman run postman/MinskFound.postman_collection.json `
  --folder "Exam flow" `
  --environment postman/local/demo.postman_environment.json `
  --working-dir "." `
  --env-var "demo_password=$env:DEMO_PASSWORD" `
  --delay-request 500 `
  --reporters cli
```

`$env:DEMO_PASSWORD` должен быть заранее получен владельцем из доверенного локального .env/environment, не из committed file value; команда не экспортирует заполненное environment. CLI `--env-var` может быть виден другим локальным процессам/в transcript: для чувствительного deployment предпочтительнее local Postman/Vault-approved input и безопасный runner wrapper владельца. Не печатать environment, не передавать literal пароль в shell history, не использовать `--export-environment`/`--export-collection` после captures или reporters, сохраняющих secret responses. Node/Newman — **не dependency backend startup**; эта документация не устанавливает их.

## 4. Assertions и сохранённые Examples

Collection-level tests проверяют expected HTTP из имени request, JSON Content-Type, safe error `{message,errors:{}}`, success `data`, standard pagination `meta`/четыре `links`, 12/page, private/no-store/nosniff, binary WebP вместо JSON, resource allowlist/privacy и отсутствие trace/internal fields. Token tests проверяют Bearer type, UTC expiry примерно120мин, own account и отсутствие Set-Cookie. Request-level tests capture IDs/tokens, owners, transitions, exact controlled match score, no duplicates, old-photo/hidden/deleted access и token revocation.

Examples в коллекции — **иллюстрации формы**, не recorded run и не live secret. Token example redacted; numeric IDs/timestamps и aggregate counts illustrative. При ручном сохранении нового Example удалять password/PAT/cookie/контакты/пути. Для validation tests проверяются key names, не жёсткие русские translations.

Некорректный HTTP/response останавливает смысловой сценарий assertion failure; не заменять ожидаемый код фактическим ради зелёного отчёта. При каскаде failures повторить **весь folder с начала** после устранения причины, чтобы не переиспользовать неверные IDs. Промежуточное состояние можно очистить только captured owner/admin commands, не migrate:fresh.

## 5. Отдельные `Examples`

### `Session CSRF`

Запускать **последовательно только этот nested folder** на одном host/origin, cookies enabled и no bearer:

1. `GET /sanctum/csrf-cookie` →204, реальный cookie jar; script URL-decodes `XSRF-TOKEN`.
2. Login с cookie, но **без CSRF header** →419. Middleware не выключается, token не подделывается.
3. Login правильными cookies + `X-XSRF-TOKEN` →200, own UserResource **без bearer**; CSRF перечитывается после rotation.
4. Me confirms principal, cookie logout204, subsequent me401.
5. Повторный csrf bootstrap, registration unique generated alias с confirmation →201/session user role=user, me, logout.

Cookie examples не экспортируют session/XSRF values и не сливаются с `Exam flow`. Не ожидать419 от pure bearer stateless mutation; не «исправлять»419 отключением CSRF. Отдельный token-with-Origin example проверяет явный stateless route с отключённым cookie jar.

### `Manual Auth Profile Recovery`

Все действия выбираются **вручную**, не общий Runner. Includes token with Origin, profile fields/email/current password, password change, generic forgot known/unknown, invalid reset422 и реальный reset по email link. `new_password/reset_token/manual_token` пусты; pre-request отказывает при нужной пустой переменной. Смена email/password меняет credentials и отзывает доступ: после неё получить новый token/reseed только свой local demo по осознанному решению. Forgot может отправить **реальное письмо** настроенным SMTP; API не раскрывает token/link, manual reset берёт его из доверенного inbox. Frontend reset page не поставляется.

### Rate limit негатив

429 не проверяется flood'ом в default flow. Отдельно повторить нужный endpoint в пределах его квоты и зафиксировать429/Retry-After без secrets; затем дать minute window истечь. Default: auth5/min(email+IP), register5/minIP, forgot/reset5/minIP, responses10/minuser, reports5/minuser, contact20/minuser. Даже duplicates/invalid requests могут расходовать квоту. Повтор Runner быстрее минуты может дать429 вместо нужного validation/duplicate code — это не повод увеличивать production limiter ради демонстрации.
