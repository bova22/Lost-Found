# MinskFound: передача backend команде

## 1. Что передано и что не обещано

Backend-only PHP **8.4+** / Laravel **12.71.0** / Sanctum **4.3.3** / MySQL **8.4**. Реальные routes/controllers/requests/services/resources написаны; часть Feature/integration evidence ещё согласуется. Документация и Postman подготовлены **чтением исходников, без выполнения команд/install/HTTP calls**. Это не статус «all tested» и не финальные test counts. Lead владеет implementation contract, validation report, installation/setup scripts, MySQL/runtime integration и packaging.

| Материал | Основной контракт |
|---|---|
| [README](../README.md) | Portable local install, стек, seed и ограничения |
| [API](API.md) | Все routes/fields/query/resources/error codes/status transitions/RBAC |
| [ERD](ERD.md) | 11 domain tables **включая users**, technical schema, FK/index/unique/check |
| [DECISIONS](DECISIONS.md) | Уточнения неоднозначного ТЗ и security/MVP trade-offs |
| [IMPLEMENTATION_CONTRACT](IMPLEMENTATION_CONTRACT.md) | Binding shared interfaces, поддерживает Lead |
| [Postman collection](../postman/MinskFound.postman_collection.json) | `Exam flow` — последовательный stateless two-user Runner; `Examples` отдельно |
| [Blank environment](../postman/local/demo.postman_environment.json) | Safe aliases/settings, **все secrets пустые** |
| [Postman README](../postman/README.md) | Реальный file input, exact folder/run ordering, runtime variables/Examples |

Корневой web route — JSON metadata, `/up` health; `/login`/`/reset-password` — placeholders. Готовые Blade/Vanilla JS страницы, CSS, onboarding, reset screen и пользовательские UX acceptance **не входят в переданный frontend**, потому что frontend здесь не реализован. No Vite/Node build требуется для backend startup.

## 2. Окружение и безопасные aliases

Aliases ровно:

| Пользователь | Роль / сценарий |
|---|---|
| `user1@example.test` | Lost author, target owner первого отклика |
| `user2@example.test` | Found author, responder первого item |
| `moderator@example.test` | Жалобы, hide/restore, audit |
| `admin@example.test` | Полномочия модерации; **не глобальный author bypass** |

Пароль — **ваш локальный DEMO_PASSWORD** из .env/environment, не значение из docs/репозитория. В [примере окружения](../.env.example) APP_KEY/MySQL password/DEMO_PASSWORD пустые; настроить доверенный SMTP и FRONTEND_URL. Seed local/testing only, отказ в production/пустом password. Demo создаёт 32 items + real private GD WebP/history; reference snapshot36 active metro (15+14+7),10 categories,9 districts, **2026-11-06**. Station district пока null. ID получать `/api/reference-data`, не копировать из примеров.

Production session driver database, APP_DEBUG=false, HTTPS/secure cookies, exact allowed origins и правильный public document root. Тестовый SQLite in-memory/private disk fake не равнозначен проверке MySQL/runtime. Migration/seed/fresh/formatter не выполнять параллельно writers или на production database. Роли в user input запрещены; отдельного role-management API нет.

**Не передавать:** .env, APP_KEY, SMTP/MySQL passwords, PAT, reset/CSRF/session cookies, production dumps или ответы с реальными контактами. Secret type в Postman не заменяет очистку export; перед передачей убедиться, что значения password/*_token/reset/CSRF пустые. Scripts захватывают tokens/IDs только local runtime; не используют environment.set/collectionVariables.set для секретов.

## 3. Frontend integration: правильный режим auth

### Cookie/session (основной browser режим)

1. Один согласованный origin/base_url. `GET /sanctum/csrf-cookie` с `Accept: application/json`, credentials include.
2. Принять реальную cookie jar; URL-decode JS-доступную `XSRF-TOKEN` в header `X-XSRF-TOKEN`. Session cookie HttpOnly, JS не читает.
3. Login/register unsafe POST с cookie+CSRF; response data=own UserResource, **никакого bearer**. Registration password_confirmation required, роль всегда user.
4. Me подтверждает principal; все защищённые unsafe API requests сохраняют credentials и актуальный CSRF. После session regeneration/logout/419 перечитать CSRF, при необходимости повторить bootstrap. Не отключать middleware.
5. Current logout204, logout-all204/смена/reset пароля удаляет весь собственный доступ. Password change/reset response лишь message, дальше заново login.

`SANCTUM_STATEFUL_DOMAINS` — host:port, `CORS_ALLOWED_ORIGINS` — точные schemes/origins; cookie domain/HTTPS должны совпадать. Не смешивать localhost/127.0.0.1. Для отдельного frontend origin согласовать конфигурацию, не wildcard+credentials. Пример fetch и поля — [API](API.md).

### Stateless bearer (Postman/CLI)

`POST /api/auth/token` credentials → `{data:{user,token,token_type:"Bearer",expires_at}}`, TTL **120 минут с выдачи**, hashed DB token. No auto web login, no CSRF; route явно stateless даже при Origin. В основной демонстрации **disable cookie jar**, без Origin/Referer/Cookie, чтобы старый session user не подменил bearer. `401` после expiry/logout/revoke; refresh endpoint отсутствует. Own profile хранит контакты только для владельца, не вкладывать в public resources.

SMTP нужен для реальной доставки recovery; native broker hash/expiry60min/send-throttle60sec. Forgot generic одинаков для existing/unknown email, throttle и mail outage, не возвращает raw token/link. Reset URL ведёт на FRONTEND_URL, reset экран ещё реализует frontend. Не считать fake notification test доказательством SMTP.

## 4. Связь экранов с API

| Экран / действие | Routes и обязанности клиента |
|---|---|
| Справочники / filters | GET reference-data; использовать active IDs/options/limits, не hardcode enums/seed IDs |
| Каталог | GET items; q/type/category/district/metro/date_from/date_to/has_photo/sort/page, filters AND; только published, fixed12/meta+links |
| Карточка | GET item; safe projection/photos/permissions; непубличная другим404; свободный текст экранировать |
| Фото | `/api/photos/{id}`, private/no-store, binary WebP; повторно проверяется текущий parent, не public storage URL |
| Создание / edit | Real multipart photos[]; JSON PATCH без файлов; с файлами POST + `_method=PATCH`; total count after removals1–5 для published |
| Мои объявления | GET me/items?status=..., все own non-deleted states |
| Контакт | Только explicit user click → authenticated чужой published contact; selected method/value, не prefetch каталога |
| Matches | Только source owner GET, ≤20, score/level/reasons/breakdown; dismissal DELETE source+match, directed |
| Отклики | POST message≤1000, только не author; me/responses direction default incoming; target owner PATCH status |
| Избранное | Add200 idempotent/delete204 idempotent; visible list только published; withTrashed removal поддержан |
| Жалобы | POST reason+nullable comment≤1000; одна open на pair, duplicate409; нет общего «мои жалобы» list |
| Модерация | Moderator/admin reports default open/FIFO; required note, resolve+optional hide; restore hidden с note; logs/metrics |
| Профиль | Own fields only; selected channel nonempty, phone safe7–30, telegram без@; реальный email change требует current_password |
| Password | Current/new/confirmation, min8/max72 **bytes**/noNUL/different; revoke allown access, relogin |

Ответы: `{data}`, paginated `{data,meta:{current_page,last_page,per_page,total},links:{first,last,prev,next}}`, safe error `{message,errors:{}}`, **204 empty**. `item` в Response/Report **nullable**: если requester не вправе видеть parent, сохраняются item_id/history и `item=null tombstone`, а не закрытая карточка. Outgoing hidden/closed даёт null для неавтора без moderation; deleted parent даёт null для всех. Incoming history тоже может содержать null после deletion — UI показывает «объявление недоступно», не падает на item.title.

Audit API: `{id,moderator_id,moderator:{id,name},item_id,report_id,action,details,created_at}`. **API details, не DB details_json.** Runtime details содержит before/after/report_status/note; seed history может иметь старые action/keys, UI не должен считать формат закрытым enum. Никаких full moderator/reporter/responder contacts.

## 5. Важные переходы / RBAC

- Draft/published edit только owner/admin; create default published, DB default draft. Даже draft требует основные поля, district ИЛИ metro, календарную nonfuture дату и заполненный selected contact автора.
- Published требует1–5 **итоговых** photo uploads; MIME+extension+decode, ≤5MB, каждая ось≤6000 и **pixel cap20 MP**, output≤1600. Memory guard может дать422 раньшеdecode.
- Published→draft разрешён; обычный PATCH hidden/closed не публикует. Owner close draft/published с resolution, повтор close403, closed PATCH422, closed final в MVP. Hidden→published только moderation restore+note; restore serializes с User-row contact updates.
- Admin/moderator видит non-deleted непубличные card/photo. Moderator без владения не edit; admin edit/delete может, **close/matches/dismiss/response status только настоящий author target/source**.
- Response new→viewed/accepted/rejected; viewed→accepted/rejected; accepted/rejected final; same status owner idempotent200. Самоотклик403; new/viewed/accepted duplicate409; rejected разрешает новый response ID. Accept не закрывает item.
- Report open→resolved/dismissed только модерация; required moderator_note. Dismiss+hide422; repeat final decision409. Resolved+hide закрывает прежний публичный photoURL. Новая report после decision разрешена на published item.
- Registration occupied email422, включая DB race; profile occupied email обычная validation422, concurrency unique catch может409. Не переписывать expected code произвольно.
- Deleted card/photo404 для всех; related response/report history остаётся nullable tombstone. Favorite add/repeat200/remove/repeat204 на existing item; deleted item removal204 благодаря withTrashed, неизвестный ID404.

## 6. Matcher для UI и объяснения на защите

Version1.0.0, eligible one category/opposite types/both published/non-deleted. **Физическая** found−lost delta [−7,+30], для documents/keys [−7,+60]; reverse found source инвертирует окно, обе ориентации score одинаковы. `date_difference` absolute days, signed detail в reasons.

Баллы category30+date20+place15+keywords15+color8+brand7+features5; place MAX, не sum; UTF8 lowercase/ё→е/stopwords/token sets; Jaccard15; deterministic distinctive-token rare proxy cap5. ≥45 store, ≥55 medium, ≥70 high; **50=possible**, не вероятность. Reasons только положительные contributions; stable seven-key numeric breakdown. До200 fresh candidates/20 active; mutation refresh self+all old sources+≤200 new sources в transaction. При больших данных нужна full rebuild operational validation, не promise exhaustive matching.

Dismissed A→B не скрывает B→A. Unchanged matching fingerprint сохраняется при recalc/hide/restore; изменение matching-полей/формулы может дать новую релевантность. Фото/контакт/visibility/time-of-day сами по себе не сбрасывают dismissal. Закрытие/скрытие/soft-delete invalidates active pairs обеих ориентаций. Manual fixtures подтверждают формулу, не field precision/recall. Metrics scoped текущая БД включая demo seed, shares0…1; не pilot/SLA.

## 7. Точный демонстрационный Runner

**Root folder name: `Exam flow`.** Root `Examples` **не включать**. One iteration, normal order, fresh rate window, actual real local file, distinct tokens user1/user2. Данные готовятся без hardcoded IDs и delete касается только run-created items.

1. Reference — initializes unique run_id, safe yesterday date, captures category/district/metro by slug, public pagination, bad enum/date negatives.
2. Auth — issues4 independent expiring bearer credentials; own me, noauth401, wrong credentials401, invalid bearer public401, mass-assignment422.
3. Items — creates user1 lost/user2 found with identical controlled matching fields + real photo bytes; public projection/binary photo/explicit contact; JSON PATCH time; spoofed multipart photo replacement+old404; invalid published no-photo/future date/real text upload422; foreign edit403; full query metadata.
4. Matches — both owners see100-point controlled pair, source nonowner403, wrongsource404, directed dismiss204/recalc unchanged, other orientation persists. **100 points is not100% accuracy.**
5. Responses — own403, user2 first201/dup409, incoming/outgoing isolation, responder403, validation422, owner viewed→rejected, newID201→accepted, final/active duplicate409, reverse user1→found, guest401.
6. Favorites — idempotent add/list/delete/repeat/re-add; later hidden list excludes target.
7. Reports — lost open201/dup409/reason422/guest401; found report for dismissed branch.
8. Moderation — user403, moderatorqueue, invalid dismiss+hide422, resolve+hide200; public card/photo404, owner hidden readable but PATCHpublished422; favorite hidden excluded; restore200/photo200; final redecision409; founddismissed→newreport201→admindismiss; logs/metrics; admin close/matches foreign403.
9. Lifecycle — owner returned/owner_found close, old public URLs404, own closed resource, emptymatches, no unclose422/reclose403/newresponseclosed404; soft-delete both, ownerdeletedphoto404; favorite removalwithTrashed204; nullable outgoing history and safe aggregate metrics.
10. Revocation — current logout204, revokedme/public401, logout-all204/revokedme401, elevated current logout204; runtime captures cleaned.

[Collection](../postman/MinskFound.postman_collection.json) содержит глобальные status/envelope/Content-Type/private/privacy/TTL/capture assertions. [Environment](../postman/local/demo.postman_environment.json) default `photo_path=postman/assets/sample.png`, demo asset предоставляет Lead; optional **photoPath** alias для собственного реального localfile. Не строка UUID вместоbytes. [Text negative fixture](../postman/fixtures/not-an-image.txt) — существующий invalid upload, не file-not-found симуляция. Exact Newman folder/workdir инструкция — [Postman README](../postman/README.md).

Postman Desktop выбрать только Exam flow и local environment. Cookie Session CSRF folder отдельно: realbootstrap204→loginбезheader419→correctcookie200→me→logout204→me401→freshbootstrap→registersession201. Password recovery/profile примеры ручные с explicit blank-secrets filling; SMTP live отдельно. Не flood429 в main run; default quotas auth5/min/email+IP, register/reset5/minIP, response10/minuser, report5/minuser, contact20/minuser; duplicates тоже расходуют квоту. Слишком быстрый повтор может нарушить ожидаемые negatives, не увеличивать лимит ради зелёного run.

## 8. Acceptance/evidence checklist для Lead

Ниже **план валидации**, а не галочки выполненного результата. Публиковать статус и counts только после фактического финального прогона. Промежуточные Unit/schema pass не закреплены как конечные.

| Область | Что нужно подтвердить / не подменять |
|---|---|
| Environment | PHP8.4 CLI+web, Composer lock/platform, MySQL8.4, GD WebP, extensions, safe .env template без credentials |
| Install | Чистая nonproduction БД, миграции/seed повторяемые, реальные private media, frontend placeholders честно описаны |
| Schema | MySQL FK/restrict/CHECK/generated unique markers/FULLTEXT/indexes, production collation; SQLite suite этого не заменяет |
| Unit/Feature | Final tests с фактическими counters, random-order regressions, factories/fixture/manual scores, no real filesystem/SMTP leakage |
| Real HTTP auth | Stateless token noSetCookie дажеOrigin, UTC expiry, cookie jar real419+session200, allaccess revocation, generic reset/no enumeration |
| Item/media | bytes upload/strictMIME/20MP/rollback/cover, spoofedPATCH, hidden/closed/deletedURLchecks, owner/moderator visibility, no EXIF/path leaks |
| Interactions/RBAC | own403, active409/rejected retry, direction/privacytombstones, reportstates/dismissnohide/restoreUsermutex, admin scopedno bypass |
| API contract | data/meta/full4links/errors/204empty, audit details projection, safe exceptions even debug, rate429/Retry-After separately |
| Runner | JSON/schema/script syntax, selectedfolder Exam flow, imported disableCookie profile actual behavior, real samplefile, normal oneiteration, no exported secret responses |
| Benchmark | MySQL production FULLTEXT/matching timing on described data/conditions; actual measured numbers, not inferred SLA |
| Packaging | Exclude .env/secrets/tokens/privatehostpaths/productiondump/vendorchanges; setup-script usage verifiedbyLead |
| Frontend/SMTP | Explicit pending UI/reset screen and mail transport/inbox check; notificationfake не proofdelivery |

Documentation teammate не исполнял команды, не мигрировал/seed'ил, не установил зависимости/runner, не выполнял HTTP и не форматировал чужой code tree. Lead выполняет финальный diff/integration review, validation report и setup-script reference updates. Scope этой передачи — README, API/ERD/DECISIONS/TEAM_HANDOFF и Postman; **IMPLEMENTATION_CONTRACT/validation/setup scripts не редактировались**.

## 9. Дальнейшие работы вне MVP

- Frontend Blade/Vanilla JS integration и escaping/CSRF UX; reset screen, registration form without role field.
- Подтверждённая live SMTP доставка/HTTPS deployment/monitoring/backups DB+private media.
- Full-dataset rebuild/retention cleanup operational schedule с safe/dry-run procedure и evidence; часть infrastructure publishing ещё принадлежит Lead.
- Pilot cohort agreement, реальные usability/matching precision/recall измерения отдельно от seed aggregates.
- При необходимости async matcher, geodistance, чат, unclose/role-management API — отдельный контракт/schema/tests/security review, не скрытые additions в handoff.
