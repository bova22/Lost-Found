# Решения реализации и осознанные ограничения

Этот документ объясняет **почему выбран такой контракт** и где он уточняет неоднозначное учебное ТЗ. Он не заменяет [API](API.md), [ERD](ERD.md) или обязательный [IMPLEMENTATION_CONTRACT](IMPLEMENTATION_CONTRACT.md). Решения сверены с фактическими исходниками; финальная эксплуатационная проверка — отдельная ответственность Lead.

## ADR-01. Backend-only на PHP 8.4 / Laravel 12 / MySQL 8.4

**Решение.** Нижняя граница PHP — 8.4, зафиксирована в [composer.json](../composer.json); текущий lock — Laravel 12.71.0/Sanctum 4.3.3. MySQL 8.4 — целевой integration runtime. Более раннее обозначение PHP 8.3+ в рабочих исходных договорённостях не является актуальной install-требованием; использовать >=8.4. SQLite — isolated tests, не production database.

**Причина.** Lock-файл транзитивно требует PHP 8.4; обещать совместимость с 8.3 без другого lock и проверки нельзя. DDL использует MySQL CHECK/generated unique markers/FULLTEXT, отличающиеся от SQLite.

**Последствия.** Backend запускается без frontend/Vite/Node build. [Корневой web route](../routes/web.php) отдаёт JSON metadata, `/up` — health; `/login` и `/reset-password` — backend placeholders, **не готовые страницы**. Blade/Vanilla JS UI, адаптивность и экран reset должен подключить frontend-разработчик. Не запускать другой сервер вместо нужного приложения и не выдавать наличие metadata за UI.

## ADR-02. Cookie/session для browser, отдельный expiring token для Postman

**Решение.** Browser использует Sanctum stateful session + настоящую CSRF cookie. `/auth/register` и `/auth/login` подключены к `web`; возвращают собственный UserResource, не bearer. `/auth/token` явно stateless, без session login и stateful middleware даже при Origin; PAT expires через 120 минут, hash в БД. Token auth не OAuth/refresh protocol.

**Причина.** Не хранить browser token в localStorage и не отключать CSRF ради Postman. Разделение режимов позволяет проверять реальную browser protection и чистую stateless авторизацию.

**Последствия.** Postman main flow должен отключить cookie jar и не отправлять Origin/Referer, чтобы сессия не подменила выбранного bearer пользователя. Session-примеры запускаются отдельно. CSRF token URL decode из `XSRF-TOKEN`; после session rotation/419 перечитать. Current logout отзывает только фактический credential; logout-all/password reset/change — все собственные tokens+DB sessions, с remember rotation. Admin не может logout чужой аккаунт через body ID.

## ADR-03. Авторские ограничения сильнее административного удобства

**Решение.** Нет общего `Gate::before(admin)` bypass. Moderator/admin может видеть непубличные карточки/фото и модерировать. Admin может edit/delete чужое item, но **close, source matches/dismiss и update response status требуют реального owner**. Registration только role=user; роль не принимается от клиента.

**Причина.** Матчи и исход поиска относятся к автору, статус отклика — к автору target item. Проверка только elevated role раскрывала бы private business data и меняла волю автора.

**Последствия.** UI берёт permissions как подсказку, сервер проверяет policies при каждом действии. Чужие непубличные card/photo — 404, чтобы не подтверждать их существование; запрет частного действия — 403. Moderator без владения не edit'ит обычное item. Полная матрица — [API](API.md).

## ADR-04. Publish-state — серверная команда, не массовое присваивание

**Решение.** В create/PATCH можно выбрать только draft/published; service default create=published, DB default=draft. Все основные поля обязательны даже в draft, но фото для draft 0–5; published 1–5. Effective PATCH state проверяется целиком, включая итоговый photo count и контакт автора. Hidden восстанавливается только moderation restore с note; closed не открывается заново в MVP. Resolution задаётся отдельным close endpoint, audit timestamps — серверные.

**Причина.** Черновик — режим видимости и отсроченной загрузки фото, а не произвольный неполный объект. Обычный PATCH не должен обходить moderation и unclose constraints. Низкоуровневый безопасный DB default не равен HTTP default.

**Последствия.** Published→draft разрешён owner/admin и скрывает карточку/URL; повторный close policy даёт 403, PATCH current hidden/closed даёт 422. Accepted response не закрывает объявление автоматически. Для «переоткрыть» потребуется отдельное согласованное решение, не frontend отправка status.

## ADR-05. Дубликаты защищены и mutex, и DB unique guards

**Решение.** Item row — общий mutex для interactions/lifecycle; профиль и создание item используют User lock для contact invariants. Responses: generated nullable marker для new/viewed/accepted; reports: marker для open; directed match и favorite — обычные pair unique. Services проверяют конфликт, DB constraint закрывает гонку.

**Причина.** Простой SELECT-before-INSERT без serializing lock/constraint допускает concurrent duplicate. Unique `(item,responder)` навсегда запрещал бы новый отклик после rejection и терял history.

**Последствия.** Самоотклик 403, active duplicate 409; после rejected новый response ID. После report decision новая open report разрешена, если item published. Favorite add/delete idempotent. Same response-status update idempotent 200; повторное решение report не idempotent, 409. Accepted/rejected final. Само-жалоба в текущем MVP не запрещена: ТЗ явно запрещает **самоотклик**, но не такую жалобу; при изменении правила нужно согласовать Request/Service/tests/docs.

## ADR-06. Приватный WebP вместо публичных оригиналов

**Решение.** File MIME+extension+headers+GD decode должны соответствовать JPEG/PNG/WebP; upload ≤5120 KB, ≤6000×6000/20 MP и доступный memory budget. Pixel-only WebP quality 85, длинная сторона ≤1600; EXIF/GPS/ancillary payload удаляются. UUID basename на private `item_photos` disk; JSON только photo ID/URL/dimensions/order/cover, не original path/name. `/api/photos/{id}` на каждом запросе проверяет актуальное parent item.

**Причина.** Public storage URL оставался бы доступным после скрытия/удаления; EXIF может раскрывать GPS/устройство; произвольный path/name опасен. Дополнительный cap **20 MP** строже произведения предельных осей6000×6000 и ограничивает native GD память, включая progressive JPEG. Контроль доступа не должен зависеть от когда-то выданного URL.

**Последствия.** Нет публичного оригинала, storage:link для item photos не нужен. HTTP private,no-store/nosniff; after hide/close чужой URL 404, after delete 404 для всех. GD re-encode не гарантирует автоматическую коррекцию EXIF orientation, и UI не должен обещать отдельную полноразмерную оригинальную фотографию. Cover детерминированный первый remaining photo.

## ADR-07. SQL atomicity + консервативная file compensation

**Решение.** Stage новые files вне retryable DB callback; metadata+matcher в одной transaction. Старый файл удаляется только после commit. Exception сам по себе не доказывает rollback: cleanup нового path только после primary read, подтвердившего отсутствие DB reference. Non-throwing afterCommit/rollback cleanup; при DB/storage uncertainty сохранять файл.

**Причина.** Filesystem не участвует в SQL transaction, afterCommit callback может упасть после реального commit. Наивная компенсация удаляла бы уже опубликованное фото или старое фото после неуспешного PATCH.

**Последствия.** При outage возможно orphan накопление; нужен safe operational cleanup/retention и monitoring, а не рекурсивное удаление storage. Soft-delete сохраняет photo/history; configured retention 30 дней. CLI publication/validation подтверждает Lead. Backend не заявляет distributed transaction с filesystem.

## ADR-08. Окно дат определяется физическим found−lost

**Решение.** Δ=`found.event_date−lost.event_date` ∈[−7,+30], для documents/keys ∈[−7,+60]. Lost source ищет found [−7,+W]; found source ищет lost [−W,+7]. Score в обеих ориентациях пары одинаковый; date score uses absolute difference.

**Причина.** Симметричное «±30» или одинаковое signed окно относительно source ошибочно допустило бы найденную слишком рано вещь или потеряло бы обратный match. Явная физическая ориентация уточняет неоднозначную формулировку.

**Последствия.** `date_difference` в JSON absolute; signed delta/allowed_range находятся в positive date reason detail. Event date — календарная DATE, не UTC instant. Окно расширяется по category slug, не по хардкодному ID.

## ADR-09. Объяснимые баллы, deterministic proxy редких признаков

**Решение.** Формула версии 1.0.0: category30+date20+place15+keywords15+color8+brand7+features5. Place **MAX**, null==null не совпадение. Keywords Jaccard sets после UTF-8 lowercase/ё→е/stopwords/token≥3. Features — common unique distinctive tokens ≥5 вне stop/common words, 1 за токен, cap5; не частоты корпусной статистики. Score clamp100/round2; store≥45, medium≥55, high≥70.

**Причина.** Простая объяснимая формула подходит MVP, позволяет вручную считать и показывать причины. Statistical rarity/ML требуют отдельного корпуса и оценки. Повторение слов не должно накручивать score.

**Последствия.** 50 баллов — possible, не medium, и **не 50% вероятность**. Reasons только положительные features; stable seven-key numeric breakdown всегда. [Ручные labelled fixtures](../tests/Fixtures/matching-pairs.json) — проверка формулы, не доказательство реальной precision/recall.

## ADR-10. Синхронный bounded refresh вместо скрытой async очереди

**Решение.** Каждая mutation обновляет self, все старые incoming sources и ≤200 новых affected opposite sources. На recalc ≤200 свежих eligible candidates, ≤20 active matches. Транзакции/upsert и directed unique защищают idempotence. Dismissal fingerprint учитывает matching-поля/формулу, не фотографии/контакт/видимость; unchanged pair не воскресает после hide/restore, изменённая может стать новой релевантностью.

**Причина.** MVP получает готовые matches после response без polling/job race. Bound предохраняет от неограниченной синхронной работы. Все **старые** источники нельзя усечь, иначе остаются stale matches после category/date/type changes.

**Последствия.** Match GET recalculate — derived-data side effect, только owner. В большом dataset часть нового discovery требует full rebuild. Не обещать exhaustiveness или фиксированную production latency без benchmark; async queue/ML/geodistance вне MVP. Rebuild/cleanup commands и их безопасный запуск документирует Lead.

## ADR-11. Allowlist ресурсов и safe errors вместо raw models

**Решение.** JSON success `{data}`, pagination `{data,meta,links}` fixed12, errors `{message,errors:{}}`, 204 без body. Public item/response/report projections без full contacts, raw filesystem paths, координат и внутренней generated/fingerprint информации. Response/Report history сохраняет item_id, но item=null tombstone при denied Gate view (hidden/closed для постороннего, soft-deleted для всех), без раскрытия карточки через outgoing history. Audit resource переименовывает DB details_json в API details и moderator={id,name}. Контакт только explicit authenticated `/items/{id}/contact`, не на загрузке каталога. Own profile отдельно. Exception renderer не отдаёт trace даже при debug; operational log не содержит request bodies/password/token/reset URL/contact.

**Причина.** `$model->toArray()` без projection нестабилен и может раскрыть новые private поля. Ошибки debug и неявный contact rendering создают утечки.

**Последствия.** Frontend обрабатывает `errors` по ключам, экранирует свободный текст, не кэширует private данные. `permissions` не substitute серверных policies. Unknown bearer на public endpoint 401, чтобы клиент узнал об expired credentials. Однообразный envelope относится и к moderation logs.

## ADR-12. Demo seed безопасен для local/testing, не production

**Решение.** 4 явных aliases, 10 категорий, 9 районов, 36 operational metro stations, 32 items + real GD WebP/history. Пароль только `DEMO_PASSWORD` из локального environment, непустой, без default; seed отказывается вне local/testing. Метро snapshot 2026-11-06; station→district пока null, не выдуманная геопривязка. Повторный seed использует стабильные fixtures/UUID для demo данных, не destructive migrate:fresh и не общий импорт реальных контактов.

**Причина.** Учебные credentials должны быть локальными и воспроизводимыми, без committed secrets. Непроверенные planned stations/адреса портят filters и manual match explanation.

**Последствия.** `.env`, APP_KEY, SMTP/MySQL password, PAT/CSRF/reset tokens не экспортируются. Runner берёт password в local/current secret value, IDs/tokens только runtime. Seed может восстановить значения своих demo records; не запускать на рабочей пользовательской БД. [Postman environment](../postman/local/demo.postman_environment.json) содержит только пустые secret fields и безопасные aliases/settings.

## ADR-13. Native password broker, реальная SMTP доставка отдельно

**Решение.** Forgot response generic одинаков для known/unknown email, broker throttle/mail failure. Native broker hashes token, отправляет только notification; expiry60 minutes/send-throttle60 seconds. Reset/password change/logout-all revoke access as documented. URL строится из FRONTEND_URL, не отдаётся requester.

**Причина.** Ответ или лог с reset token/link превращал бы recover endpoint в account takeover; разные responses позволяют enumeration. Собственная реализация token broker не нужна.

**Последствия.** Тестовый mail/notification fake не подтверждает live SMTP. Нужно настроить transport и frontend reset page, проверить письмо вручную в доверенном inbox без публикации token. Пароль min8, ≤72 **байта**, без NUL; более строгая complexity policy требует отдельного решения.

## ADR-14. Metrics не являются пилотной статистикой

**Решение.** `/moderation/metrics` — агрегаты текущей БД с явным scope «including local seed data», shares0…1, median seconds либо null. Нет pilot-cohort filtering, accuracy/recall/field trial анализа. Валидатор tests, fixture totals и demo metrics не выдаются за полевой результат.

**Причина.** Seed и ручная демонстрация существенно искажают доли успешных возвратов/ответов. «Фича написана» не означает «полностью проверена».

**Последствия.** Финальные test counts и evidence должны ссылаться на фактический Lead validation report. В документации нет promises all-tested и нет закреплённых промежуточных счётчиков. SMTP, real cookie419, MySQL generated guards/FULLTEXT, binary photo access, Runner и benchmark проверяются отдельно. Перед production нужны acceptance/security/deployment review, dataset/cohort agreement и мониторинг.
