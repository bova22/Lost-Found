# MinskFound API v1

Контракт серверной части: PHP **8.4+**, Laravel **12.71.0**, Sanctum **4.3.3**, MySQL **8.4**. Версии зависимостей зафиксированы в [composer.lock](../composer.lock), нижняя граница PHP — в [composer.json](../composer.json). Описание сверено с [маршрутами](../routes/api.php), контроллерами, Form Requests, ресурсами, политиками и сервисами; это **не отчёт о выполненном HTTP-прогоне**. Общие договорённости — [IMPLEMENTATION_CONTRACT](IMPLEMENTATION_CONTRACT.md), подготовка клиента и Runner — [TEAM_HANDOFF](TEAM_HANDOFF.md).

## 1. Транспорт, форматы и ошибки

- Пример origin: `http://localhost:8000`; prefix: `/api`. `base_url` в Postman не содержит завершающий `/` и не включает `/api`.
- Отправлять `Accept: application/json`. Для JSON-тел: `Content-Type: application/json`; для загрузки фото — `multipart/form-data`, boundary устанавливает клиент.
- JSON-ключи — английский `snake_case`; сообщения — безопасные русские. Значения пользовательского текста выводить как текст, не как HTML.
- Служебные timestamps хранятся в UTC и выдаются в ISO-8601, например `2026-11-05T10:20:30.000000Z`; клиент показывает их в `Europe/Minsk`. `event_date` — календарная дата `YYYY-MM-DD` **без перевода часового пояса**, `event_time_from/to` — локальное минское время, `HH:mm` на входе или `HH:mm:ss`.
- Все API-ответы не предназначены для публичного кэширования: `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`. Контакты, токены и cookies не сохранять в логах, аналитике и URL.
- Числовые ID — серверные идентификаторы; не рассчитывать на конкретные seed ID. Nullable-поля возвращаются как `null`. Объекты справочников и `author` условны: появляются при загрузке соответствующей связи; стандартная карточка загружает их, `candidate_item` в совпадениях может не содержать `author`.
- Публичные endpoints могут распознать владельца по Sanctum. Если клиент **сам передал некорректный bearer**, они возвращают `401`, а не игнорируют его. Для действительно анонимного просмотра не отправлять bearer и session cookie.

### Envelope

Один объект, результат команды или непагинируемый список:

```json
{"data": {"id": 101}}
```

Пагинируемый список — **12 записей на страницу**, клиент не управляет `per_page`:

```json
{
  "data": [],
  "meta": {"current_page": 1, "last_page": 1, "per_page": 12, "total": 0},
  "links": {
    "first": "http://localhost:8000/api/items?page=1",
    "last": "http://localhost:8000/api/items?page=1",
    "prev": null,
    "next": null
  }
}
```

`meta.total` — размер отфильтрованной выборки, не текущей страницы. Ссылки сохраняют query-параметры; `prev/next` nullable. Совпадения и справочники **не пагинируются** и не имеют `meta/links`. `204 No Content` — действительно **пустое тело**, не `{data:null}`.

Ошибка:

```json
{
  "message": "Проверьте заполненные поля.",
  "errors": {"event_date": ["Дата события не может быть в будущем по времени Минска."]}
}
```

`errors` — объект, в том числе `{}` при отсутствии ошибок конкретных полей. Frontend сопоставляет поля по ключам, не по тексту сообщения. Ошибки не раскрывают stack trace, SQL, пути и секреты даже при `APP_DEBUG=true`.

| HTTP | Значение |
|---|---|
| `200` | Чтение, обновление, idempotent favorite, выдача токена |
| `201` | Регистрация, новое объявление, отклик или жалоба |
| `204` | Logout, logout-all, удаление объявления/favorite, dismissal совпадения |
| `401` | Нет аутентификации; неверные credentials, просроченный/отозванный/некорректный bearer |
| `403` | Запрещённое действие: чужое редактирование, самоотклик, чужие matches, авторские операции без владения |
| `404` | ID отсутствует/soft-deleted либо карточка, фото или объект действия непубличны для этого пользователя |
| `409` | Активный дубликат, недопустимый переход финального состояния, повторное решение жалобы, недоступный выбранный контакт |
| `419` | Реальная CSRF/session mismatch в cookie-режиме; обновить cookie и повторить действие |
| `422` | Поля/файлы/enum/переход публикации невалидны; `errors` содержит ключи |
| `429` | Rate limit; учитывать `Retry-After`, не повторять запрос циклом без задержки |
| `500` | Безопасная общая ошибка; подробности не возвращаются клиенту |

Занятый email при **register** даёт `422`, включая конкурентный unique conflict; profile email-change валидатор также даёт `422`, а его конкурентный unique conflict может дать `409`. Повторное закрытие через policy даёт `403`; owner/admin PATCH закрытой или скрытой карточки достигает сервиса и даёт `422`. Не заменять эти коды одним общим «конфликтом».

## 2. Два независимых режима аутентификации

### 2.1. Browser: настоящая cookie/session + CSRF

[Маршруты регистрации и входа](../routes/api.php) используют `web` middleware; они **не выдают bearer**. `statefulApi()` добавляет Sanctum stateful middleware для разрешённых origins. Cookie-мутации требуют CSRF, bearer не является способом обойти CSRF на `/auth/login` или `/auth/register`.

Последовательность same-origin frontend:

1. `GET /sanctum/csrf-cookie` с `credentials: 'include'` и `Accept: application/json` → `204`; cookie jar принимает `XSRF-TOKEN` и session cookie. Имя сессии зависит от `SESSION_COOKIE`, по умолчанию `minskfound-session`.
2. Прочитать доступную JS cookie `XSRF-TOKEN`, выполнить **URL decode** и отправить её в `X-XSRF-TOKEN`. Session cookie остаётся HttpOnly, её JS не читает.
3. `POST /api/auth/login` или `/register` с cookies + CSRF → собственный UserResource. После ротации сессии перечитывать `XSRF-TOKEN` перед следующей мутацией.
4. `GET /api/auth/me` подтверждает сессию. На защищённые `POST/PATCH/DELETE` передавать cookies и актуальный `X-XSRF-TOKEN`. GET не требует CSRF.
5. Logout инвалидирует текущую сессию и меняет CSRF token; после logout/relogin или `419` повторить шаг 1.

Пример подключения. Действующий клиент находится в `public/frontend/js/api.js`.

```javascript
const csrf = () => {
  const pair = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
  if (!pair) throw new Error('Сначала получите CSRF cookie');
  return decodeURIComponent(pair.slice('XSRF-TOKEN='.length));
};
await fetch('/sanctum/csrf-cookie', {credentials: 'include', headers: {Accept: 'application/json'}});
const response = await fetch('/api/auth/login', {
  method: 'POST', credentials: 'include',
  headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf()},
  body: JSON.stringify({email, password})
});
```

Для отдельного origin согласовать `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` (host с портом), `CORS_ALLOWED_ORIGINS` (точные origins), `SESSION_DOMAIN` и HTTPS/cookie flags в [примере окружения](../.env.example) и [CORS-конфигурации](../config/cors.php). CORS разрешает credentials, но не wildcard origin. Не смешивать `localhost` и `127.0.0.1` в одном cookie-flow. В production использовать HTTPS и `SESSION_SECURE_COOKIE=true`; не отключать CSRF.

### 2.2. Postman/CLI: stateless expiring bearer

`POST /api/auth/token` — отдельный credentials endpoint, явно исключён из Sanctum stateful middleware **даже при Origin**. Он не выполняет web login, не создаёт сессию и не требует CSRF. В normal bearer-flow не отправлять `Origin`, `Referer` и cookies; **выключить cookie jar** для этих запросов, чтобы случайная browser-сессия не подменила пользователя.

```json
{
  "email": "user1@example.test",
  "password": "{{demo_password}}",
  "device_name": "postman-user1"
}
```

```json
{
  "data": {
    "user": {
      "id": 1, "name": "Анна (демо)", "email": "user1@example.test",
      "phone": null, "telegram": null, "preferred_contact": "email", "role": "user",
      "created_at": "2026-11-05T10:20:30.000000Z", "updated_at": "2026-11-05T10:20:30.000000Z"
    },
    "token": "<выдаётся один раз; удалён из примера>",
    "token_type": "Bearer",
    "expires_at": "2026-11-05T12:20:30.000000Z"
  }
}
```

TTL **120 минут с выдачи**, не idle timeout. Plain token нужен только клиенту; в БД Sanctum хранит его hash. `Authorization: Bearer <token>` на последующих запросах. Истечение или отзыв → `401`; получить новый токен credentials-запросом. Клиент не выбирает `role`, `abilities`, `expires_at`, `expires_in` или свой `token` (`422`). Это не OAuth refresh-token flow; refresh endpoint отсутствует.

### 2.3. Auth/Profile endpoints и поля

`?` в таблице означает optional; для PATCH отсутствие поля сохраняет текущее значение, `null` разрешён только явно nullable-полям.

| Method / path | Доступ; вход | Успех |
|---|---|---|
| `GET /sanctum/csrf-cookie` | Публичный cookie bootstrap | `204`, cookies, без JSON token |
| `POST /api/auth/register` | Cookie + CSRF; `name`, `email`, `password`, `password_confirmation`, `phone?`, `telegram?`, `preferred_contact?` | `201 data=User`; автоматический session login, роль только `user` |
| `POST /api/auth/login` | Cookie + CSRF; `email`, `password` | `200 data=User`; session login без bearer |
| `POST /api/auth/token` | Stateless; `email`, `password`, `device_name?` | `200 data={user,token,token_type,expires_at}` |
| `GET /api/auth/me` | Любой действующий Sanctum user | `200 data=User`, только собственный профиль |
| `POST /api/auth/logout` | Sanctum; без body | `204`; отзывает **только текущий bearer** либо **текущую cookie-сессию** |
| `POST /api/auth/logout-all` | Sanctum; без body | `204`; все собственные bearer + DB-сессии, ротация remember token |
| `POST /api/auth/forgot-password` | Публичный; `email` | `200 data={message}` одинаково для known/unknown email, broker throttle и отказа SMTP |
| `POST /api/auth/reset-password` | Публичный; `email`, `token`, `password`, `password_confirmation` | `200 data={message}`; отзываются все tokens/sessions, нет auto-login; invalid/expired link → `422 errors.token` |
| `PATCH /api/me/profile` | Sanctum; `name?`, `email?`, `phone?`, `telegram?`, `preferred_contact?`, `current_password?` | `200 data=User`; пароль обязателен при **реальной смене email** |
| `PATCH /api/me/password` | Sanctum; `current_password`, `password`, `password_confirmation` | `200 data={message}`; новый пароль ≠ текущий, отзываются все tokens/sessions/reset links; следующий защищённый запрос → `401` |

Правила auth/profile:

| Поле | Контракт |
|---|---|
| `name` | Непустая строка ≤120 символов; trim |
| `email` | RFC email ≤254; trim + lowercase; unique; при смене очищаются `email_verified_at` и старые broker links |
| Новый `password` | Минимум **8 символов**, максимум **72 байта** (важно для Unicode/bcrypt), **без NUL**, подтверждение совпадает. Не обещается обязательная комбинация букв/цифр |
| Credentials/current password | Непустая строка ≤72 байт; проверяется реальный hash |
| `phone` | Nullable строка 7–30 символов, ≥7 цифр, regex `\A\+?[0-9 ()-]+\z`; не email/URL |
| `telegram` | Nullable username без `@`, `[A-Za-z0-9_]{5,32}` |
| `preferred_contact` | `email` (default), `phone`, `telegram`; выбранный контакт должен быть заполнен |
| `device_name` | Optional, непустая строка ≤100; default `api` |

Нельзя удалить `phone/telegram`, если контакт используется собственным опубликованным non-deleted объявлением (`422`). Сначала изменить способ связи объявления либо закрыть его. `id`, `user_id`, `role`, `email_verified_at`, `remember_token`, audit timestamps запрещены в auth/profile; `remember` запрещён при login/token. Смена пароля через profile запрещена: есть отдельный endpoint.

UserResource: `id`, `name`, `email`, `phone`, `telegram`, `preferred_contact`, `role`, `created_at`, `updated_at`. Он возвращается только владельцу в auth/profile, **не вкладывается в публичное объявление**.

Восстановление пароля использует native Laravel broker: token hashed, срок по [auth-конфигурации](../config/auth.php) — **60 минут**, broker send throttle — **60 секунд**. Raw reset token/link не выдаётся requester и не журналируется. Нужен рабочий SMTP; тесты подменяют notification/mail и не доказывают доставку. URL письма ведёт на `FRONTEND_URL/reset-password?token=...&email=...`; экран восстановления доступен в `resources/views/auth.blade.php`. Для stateful browser `forgot/reset` как другие unsafe API-запросы передавать актуальный CSRF, для stateless клиента без Origin/session — не нужен.

## 3. Справочники

`GET /api/reference-data` → `200 data`:

- `categories`: `[{id,name,slug}]`, только active, порядок `sort_order,id`.
- `districts`: тот же объект.
- `metro_stations`: `[{id,name,slug,line,district_id}]`, `district_id` nullable. В seed станции не привязаны к району; не выводить район автоматически по станции.
- `item_types`, `item_statuses`, `contact_methods`, `resolutions`: `[{value,label}]` с русскими labels.
- `limits`: `timezone`, `per_page`, `title_max_length`, `description_max_length`, `brand_max_length`, `color_max_length`, `distinctive_features_max_length`, `location_text_max_length`, `search_max_length`, `photos`.
- `limits.photos`: `min_published=1`, `max=5`, `max_size_kb=5120`, `max_width=6000`, `max_height=6000`, `max_pixels=20000000`, `thumbnail_max_dimension=1600`, `extensions=[jpeg,jpg,png,webp]`.

Seed: 10 категорий, 9 районов, 36 действующих станций; snapshot `2026-11-06`, 15/14/7 по трём линиям. Источник snapshot указан в [ReferenceDataSeeder](../database/seeders/ReferenceDataSeeder.php). Получать ID через API, а не хардкодить.

## 4. Объявления, каталог и фото

### 4.1. Endpoints

| Method / path | Доступ / результат |
|---|---|
| `GET /api/items` | Публичный каталог; только `published`, non-deleted; пагинация |
| `GET /api/items/{item}` | Published — всем; draft/hidden/closed — owner/moderator/admin; остальным `404` |
| `GET /api/photos/{photo}` | Те же текущие правила видимости родителя; binary WebP, не JSON; deleted/missing файл → `404` |
| `GET /api/me/items` | Sanctum; все свои non-deleted состояния; пагинация |
| `POST /api/items` | Sanctum; `201 data=Item`; автор берётся из authenticated user |
| `PATCH /api/items/{item}` | Owner/admin; draft/published; `200 data=Item`; ordinary PATCH не открывает hidden/closed |
| `DELETE /api/items/{item}` | Owner/admin; soft delete; `204`; история/фото физически сразу не уничтожаются |
| `POST /api/items/{item}/close` | **Только owner**, состояние draft/published; `resolution`; `200 data=Item` |
| `GET /api/items/{item}/contact` | Sanctum + published + **не своё**; explicit action; `200 data={contact_method,value}` |

`contact.value` — только выбранный канал владельца: email, phone или telegram без `@`; это не весь профиль и не masked value. Собственные контакты читать через `/auth/me`. Hidden/closed/deleted contact → `404`; собственный published contact → `403`; удалённый/пустой выбранный контакт → `409`. Отклик не является обязательным условием показа контакта. Автоматически не вызывать endpoint на каждой карточке.

### 4.2. Query catalog

Все указанные фильтры соединяются **AND**; пустые nullable-поля не фильтруют. Query ничего не мутирует.

| Query | Значение / default |
|---|---|
| `q` | Nullable текст ≤200, trim; поиск title/description/brand/distinctive_features + color |
| `type` | `lost`, `found`, `all` (default `all`) |
| `category_id`, `district_id`, `metro_station_id` | Nullable существующий integer ID; фильтры могут ссылаться на inactive исторические справочники |
| `date_from`, `date_to` | Nullable `YYYY-MM-DD`, включительные границы **event_date**, `date_from ≤ date_to` |
| `has_photo` | Nullable `0`/`1` в URL; JSON boolean в тестовом входе также допустим. `0` не расширяет выборку на draft |
| `sort` | `newest` (default), `oldest`, `relevance` |
| `page` | Integer 1…1 000 000; размер страницы fixed 12 |

`newest`: `published_at DESC,id DESC`; `oldest`: `published_at ASC,id ASC`. MySQL `relevance`: FULLTEXT natural language score DESC, затем newest; color и короткие tokens (<4 chars) имеют LIKE fallback, relevance может быть нулевым. Без q/доступной FULLTEXT сортировки `relevance` фактически newest. SQLite LIKE — только изолированный test harness, не равнозначный production search. `%` и `_` экранированы, SQL values bind-параметризованы. `search_relevance` не публикуется в ItemResource.

`GET /api/me/items?status=hidden&page=1`: `status` optional/nullable `draft|published|closed|hidden`, default все свои; сортировка `created_at DESC,id DESC`; тот же envelope. У каталога **нет** поддерживаемого `status=hidden` для открытия непубличных записей.

### 4.3. Поля create/PATCH

Все обязательные поля обязательны и для draft: draft отличается только возможностью не иметь фото. PATCH проверяет **результирующее состояние**, а не только переданные поля.

| Поле | POST | PATCH / ограничения |
|---|---|---|
| `type` | Обязательно | `lost|found`; при изменении пересчитываются обе стороны matches |
| `status` | Optional, **default published** в ItemService | Только `draft|published`; текущее hidden/closed не редактируется обычным PATCH |
| `category_id` | Обязательно | Integer active category |
| `district_id` | Nullable | Active district; **district ИЛИ metro обязательно** |
| `metro_station_id` | Nullable | Active station; оба location ID разрешены, автоматической согласованности станции/района нет |
| `title` | Обязательно | Непустая строка ≤150, trim |
| `description` | Обязательно | Непустая строка ≤5000 |
| `brand`, `color` | Nullable | Строки ≤100, trim |
| `distinctive_features` | Nullable | Строка ≤1000; не публиковать секретный полный номер документа |
| `location_text` | Обязательно | Непустая строка ≤255, trim |
| `event_date` | Обязательно | `YYYY-MM-DD`, не позже сегодняшнего дня **Europe/Minsk** |
| `event_time_from`, `event_time_to` | Nullable | `HH:mm`/`HH:mm:ss`; когда оба есть, to ≥ from в пределах одного дня |
| `latitude`, `longitude` | Nullable | Numeric −90…90 / −180…180; сохраняются, но **не возвращаются в ItemResource и не участвуют в matcher** |
| `contact_method` | Обязательно | `email|phone|telegram`; выбранный контакт уже заполнен в профиле **автора** |
| `photos[]` | Optional uploads | Draft: 0–5; published: 1–5 **после добавления/удаления** |
| `remove_photo_ids[]` | Запрещено | Только PATCH: unique positive integer IDs своих photos, ≤5; duplicate/чужой ID → `422` |

Запрещены клиентские `id`, `user_id`, `role`, `is_admin`, `published_at`, `closed_at`, `resolution`, `deleted_at`, `created_at`, `updated_at`, `disk`, `path`, `is_cover`, `sort_order` (`422`, даже если передан null). На close разрешён только `resolution=returned|owner_found|not_found|other`, status/timestamps/photos и ownership задаёт сервер. Результат не жёстко привязан к lost/found, но для UI рекомендуется lost→returned, found→owner_found.

JSON-create draft (ID справочников подставляется из reference-data):

```json
{
  "type": "lost", "status": "draft", "category_id": 2, "district_id": 2,
  "title": "Ключи Honda", "description": "Три ключа с красным ремешком.",
  "location_text": "Рядом со станцией метро", "event_date": "2026-11-05",
  "contact_method": "email", "brand": "Honda", "color": "чёрный",
  "distinctive_features": "Карабин со звёздочкой"
}
```

Загрузка: `POST /api/items` с text form-data указанными полями и file `photos[]`. **Настоящий multipart PATCH PHP не разбирает надёжно**: для обновления с файлами отправлять `POST /api/items/{item}` и form-data `_method=PATCH`, `photos[]`, `remove_photo_ids[]`. JSON `PATCH` без файлов допустим. Не задавать multipart Content-Type вручную. В Postman file `src={{photo_path}}` должен указывать на **реальный** локальный JPEG/PNG/WebP (optional local alias `photoPath`); default `postman/assets/sample.png` — согласованный demo asset Lead. Строка пути не является фото и не принимается как JSON upload.

### 4.4. ItemResource и медиа

Пример стандартной карточки, не обещание seed ID/permissions для всех ролей:

```json
{
  "data": {
    "id": 101, "type": "lost", "status": "published", "title": "Ключи Honda",
    "description": "Три ключа с красным ремешком.", "brand": "Honda", "color": "чёрный",
    "distinctive_features": "Карабин со звёздочкой", "event_date": "2026-11-05",
    "event_time_from": "10:00:00", "event_time_to": "12:00:00",
    "location_text": "Рядом со станцией метро", "contact_method": "email", "resolution": null,
    "published_at": "2026-11-05T10:20:30.000000Z", "closed_at": null,
    "created_at": "2026-11-05T10:20:30.000000Z", "updated_at": "2026-11-05T10:20:30.000000Z",
    "author": {"id": 1, "name": "Анна (демо)"},
    "category": {"id": 2, "name": "Ключи", "slug": "keys"},
    "district": {"id": 2, "name": "Советский", "slug": "sovetskiy"},
    "metro_station": null,
    "photos": [{"id": 201, "url": "http://localhost:8000/api/photos/201", "width": 800, "height": 600, "sort_order": 0, "is_cover": true}],
    "permissions": {"is_owner": false, "can_edit": false, "can_delete": false, "can_close": false, "can_view_matches": false, "can_respond": true, "can_reveal_contact": true}
  }
}
```

Дополнительно `metro_station` при наличии: `{id,name,slug,line}`. `author`/responder/reporter содержат **только id/name**. Нет `user_id`, отдельных raw location ID, `latitude`, `longitude`, email/phone/telegram, full user, `disk`, `path`, original filename или EXIF. `permissions` — UI-подсказки; право всё равно проверяет сервер, состояние может измениться между запросами.

Фото: ≤5120 KB каждое, MIME **и** расширение jpeg/jpg/png/webp должны соответствовать декодируемому изображению; dimensions 1…6000 по каждой оси и ≤20 MP. Дополнительный memory-budget guard может отклонить большой файл (`422`). GD пересоздаёт pixel-only WebP quality 85, удаляя EXIF/GPS/ancillary payload, пропорционально уменьшает до ≤1600 px по длинной стороне; отдельного публичного оригинала нет. Server UUID basename, private disk `item_photos`; клиент получает только numeric photo URL.

`GET /api/photos/{photo}` → `Content-Type: image/webp`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`. **Нет подписанного бессрочного public URL и нет нужды в storage:link для item photos**. Каждый запрос заново проверяет parent: после hide/close URL становится `404` для постороннего, после delete — `404` для всех. Owner/moderator/admin видит существующие непубличные фото. При PATCH first remaining photo становится cover, порядок `sort_order,id`; нельзя выбрать произвольный disk/path/cover.

### 4.5. Переходы Item

| Из | Действие | В | Кто / особенности |
|---|---|---|---|
| Нет | POST status=draft | draft | Любой user; 0–5 фото, остальные поля обязательны |
| Нет | POST без status / published | published | Любой user; 1–5 фото, заполненный выбранный контакт |
| draft | PATCH status=published | published | Owner/admin; финальное состояние валидно, published_at устанавливает сервер |
| published | PATCH status=draft | draft | Owner/admin; published_at очищается, карточка/фото перестают быть публичными |
| draft/published | PATCH полей | То же | Owner/admin; sync match refresh в той же DB transaction |
| draft/published | POST close + resolution | closed | **Owner**, closed_at серверный; closed не открывается повторно в MVP |
| published | Resolve report + hide_item=true | hidden | Moderator/admin; audit + refresh обеих сторон matches |
| hidden | POST moderation restore + note | published | Moderator/admin; обязательные фото/контакт автора; matcher refresh |
| Любое non-deleted | DELETE | soft-deleted | Owner/admin; публичные данные закрыты, история сохранена |

Owner не может сам обойти hidden через PATCH; admin также не переоткрывает closed или hidden этим путём. Прямого endpoint «скрыть по ID без жалобы», unclose, account-delete или edit-role нет.

## 5. Объяснимые совпадения

| Method / path | Доступ / результат |
|---|---|
| `GET /api/items/{item}/matches` | Только **source owner**, не общий moderator/admin bypass; синхронно recalculate; `200 data=[Match]`, максимум 20 active |
| `DELETE /api/items/{item}/matches/{match}` | Source owner; match обязан принадлежать данному source, иначе `404`; `204`, dismissal направленной пары |

Формат Match: `id`, `source_item_id`, `candidate_item_id`, `candidate_item` (публичная Item projection), `score` number, `level=high|medium|possible`, `reasons` array, `breakdown` object, `date_difference` integer **absolute days**, `algorithm_version`, `calculated_at` ISO UTC. `matching_fingerprint` и `dismissed_at` не возвращаются.

Пример evidence (сокращена только карточка кандидата, её поля описаны выше):

```json
{
  "score": 65,
  "level": "medium",
  "date_difference": 1,
  "algorithm_version": "1.0.0",
  "reasons": [
    {"feature": "category", "label": "Одинаковая категория", "points": 30, "detail": {"category_id": 2}},
    {"feature": "date", "label": "Близкие даты события", "points": 20, "detail": {"difference_days": 1, "found_minus_lost_days": 1, "allowed_range": [-7,60]}},
    {"feature": "place", "label": "Совпадает станция метро", "points": 15, "detail": {"basis": "metro_station", "metro_station_id": 9}}
  ],
  "breakdown": {"category": 30, "date": 20, "place": 15, "keywords": 0, "color": 0, "brand": 0, "features": 0}
}
```

Версия формулы [matching-конфигурации](../config/matching.php) — `1.0.0`. Score — **баллы, не вероятность**:

| Признак | Правило |
|---|---|
| Eligibility | Оба published/non-deleted, разные IDs, opposite type, одна category |
| Date window | Физическая Δ=`found.event_date − lost.event_date` в **[−7,+30]**, для slugs `documents`,`keys` **[−7,+60]**. Для found source candidate lost окно инвертируется: [−W,+7]. Обе ориентации пары получают одинаковый score |
| Category | 30 |
| Date | Absolute 0–1 days:20; 2–3:15; 4–7:10; 8–30:5; 31–60:0 |
| Place | **MAX**, не сумма: одна non-null metro 15, иначе district 12, иначе общие location tokens 6; null==null не даёт баллы |
| Keywords | `15 × |intersection| / |union|` token sets title+description+distinctive_features; пустая union=0; округление 2 decimals |
| Color | Exact normalized nonempty 8, одна configured synonym-group 4, иначе 0 |
| Brand | Exact normalized nonempty 7, substring при длине обоих ≥3 chars 4, иначе 0 |
| Features | Общие unique distinctive tokens длиной ≥5 вне stop/common words: 1 каждый, cap 5; это deterministic proxy, не corpus rarity/ML |

Нормализация UTF-8 lowercase, ё→е, punctuation/whitespace cleanup, unique sorted tokens ≥3 символов, stopwords. Итог clamp 0…100, round 2 decimals; сохранять ≥45; high ≥70, medium ≥55, possible 45…54.99. **50 = possible**, не medium. `reasons` содержит только положительные contributions; `breakdown` всегда семь числовых ключей `category,date,place,keywords,color,brand,features`.

На source рассматриваются максимум 200 свежих eligible candidates (`published_at DESC,id DESC`); итог `score DESC,date_difference ASC,candidate.published_at DESC,candidate.id DESC`, максимум 20 **undismissed**. Пары directed unique: dismissal source A→B не скрывает B→A. Неизменённый matching fingerprint сохраняет dismissal при recalc/hide/restore; реальные изменения matching-полей/формулы могут вернуть новую релевантность. Фото, контакты, статус и служебные timestamps сами по себе не сбрасывают dismissal.

Create/update/close/delete/moderation синхронно обновляют self, **все ранее связанные source IDs** и максимум 200 новых affected sources. Hidden/closed/deleted убирает активные пары в обеих ориентациях. Для большего массива нужен административный full rebuild; наличие CLI и интеграционную проверку подтверждает Lead, см. [handoff](TEAM_HANDOFF.md). Endpoint GET может вернуть `[]` для собственных непубликуемых source, не запуская публичное раскрытие.

## 6. Отклики

| Method / path | Доступ / вход / результат |
|---|---|
| `POST /api/items/{item}/responses` | Любой authenticated **не owner** на published item; `message` required string ≤1000; `201 data=Response` |
| `GET /api/me/responses` | Sanctum; `direction=incoming|outgoing` default incoming, `status=new|viewed|accepted|rejected` optional, `page≥1`; пагинация 12 |
| `PATCH /api/responses/{response}` | **Только owner целевого item**, не responder/admin bypass; body `status`; `200 data=Response` |

ResponseResource: `id`, `item_id`, `item` (**Item|null**, Gate-authorized projection), `responder={id,name}`, `message`, `status`, `created_at`, `updated_at`. `item_id/responder_id/user_id/status` запрещены на create; `item_id/responder_id/message` запрещены на update. Нельзя редактировать message после отправки.

- incoming сортируется `created_at DESC,id DESC`, только отклики к своим item; outgoing — только собственные отклики. Фильтры AND.
- History сохраняет `item_id`, message/status и timestamps даже после soft delete. **Вложенный `item=null` tombstone**, если Gate view запрещает requester видеть родителя: hidden/closed для неавтора без moderation, deleted для всех. Участие в отклике само по себе не даёт права читать непубличную карточку. UI должен обрабатывать null, не обращаться без проверки к item.title. Новый отклик на непубличную карточку → `404`.
- Самоотклик → `403`. Если у той же пары `(item,responder)` есть `new/viewed/accepted` → `409`, включая accepted; DB generated unique guard защищает от гонок.
- После **rejected** разрешён новый отклик с новым ID; старый не переписывается.
- Обновление отклика на soft-deleted item → `404`; закрытие/скрытие не даёт responder права менять status.

| Из | Разрешено |
|---|---|
| new | viewed, accepted, rejected |
| viewed | accepted, rejected |
| accepted | Финальное; другой status → `409` |
| rejected | Финальное; другой status → `409` |
| То же значение | Idempotent `200` для уполномоченного owner |

Accept **не закрывает item автоматически** и не означает подтверждённую передачу вещи. Owner закрывает отдельной командой с resolution.

## 7. Избранное

| Method / path | Контракт |
|---|---|
| `POST /api/items/{item}/favorite` | Sanctum + published; без body; `200 data={item_id,is_favorite:true}`; повтор `200`, одна запись |
| `DELETE /api/items/{item}/favorite` | Sanctum; `204`, повтор `204`; route withTrashed позволяет удалить свой favorite после soft delete item |
| `GET /api/me/favorites` | Sanctum; `page≥1`, fixed 12; только текущие published/non-deleted Item resources, порядок `published_at DESC,id DESC` |

Favorite может быть и на собственный published item; он не даёт дополнительных прав. Hidden/closed item пропадает из списка, но запись favorite сохраняется до удаления и вновь видна после restore. Неизвестный item ID на DELETE всё равно `404` из route binding — idempotence относится к существующему (включая soft-deleted) item.

## 8. Жалобы, модерация и аудит

### 8.1. Создание жалобы

`POST /api/items/{item}/reports` — Sanctum + published, `201 data=Report`:

```json
{"reason": "personal_data", "comment": "На фото видны лишние персональные данные."}
```

`reason` required: `spam|fraud|inappropriate|personal_data|other`; `comment` nullable string ≤1000. Server устанавливает item/reporter/status=open. `item_id`, `reporter_id`, `moderator_id`, `moderator_note`, `status`, `resolved_at` запрещены. Одна **open** жалоба на `(item,reporter)`; повтор `409`. После resolved/dismissed можно создать новую жалобу, если item вновь/всё ещё published. В текущей реализации само-жалоба не запрещена (это не самоотклик); отдельного «мои жалобы» endpoint нет.

ReportResource: `id`, `item_id`, `item` (**Item|null**, Gate view проверяется заново), `reporter={id,name}`, `reason`, `comment`, `status`, `moderator_id` nullable, `moderator_note` nullable, `resolved_at` nullable ISO, `created_at`. Не возвращает `open_marker`/full reporter contacts; недоступный parent остаётся `item=null` tombstone, включая удалённый item даже для модератора. Создатель получает собственный результат create; общий список только модерации.

### 8.2. Moderation endpoints

Все `/api/moderation/*` требуют Sanctum + роль **moderator или admin**; user → `403`, guest → `401`.

| Method / path | Вход / результат |
|---|---|
| `GET /api/moderation/reports` | `status=open|resolved|dismissed` optional, default **open**, `page≥1`; FIFO `created_at ASC,id ASC`; pagination 12 |
| `PATCH /api/moderation/reports/{report}` | `status=resolved|dismissed`, `moderator_note` required string ≤1000, `hide_item?` boolean; `200 data=Report` |
| `POST /api/moderation/items/{item}/restore` | `note` required string ≤1000; только hidden→published, иначе `409`; `200 data=Item` |
| `GET /api/moderation/logs` | `page≥1`, reverse chronology `created_at DESC,id DESC`; pagination 12 |
| `GET /api/moderation/metrics` | Safe aggregate object, без пользовательских контактов/credentials |

Жалоба меняется только **open→resolved/dismissed**, повторное решение (даже тем же status) → `409`; это не idempotent response-status update. `dismissed + hide_item=true` → `422 errors.hide_item`; resolved может быть без скрытия. Скрытие только published/уже hidden non-deleted item, для closed/draft с hide → `409`. Жалобу на впоследствии soft-deleted item можно завершить ради истории; такая команда не возвращает его в публичный доступ. `resolved_at` ставится и при dismissed, означает время решения.

Restore проверяет наличие фото и заполненного выбранного контакта **автора под User-row mutex** (`422 errors.item` при отсутствии); closed/soft-deleted не восстанавливается этим endpoint. Moderation audit неизменяемый через API: `{id,moderator_id,moderator:{id,name},item_id,report_id,action,details,created_at}`. [ModerationLogResource](../app/Http/Resources/ModerationLogResource.php) отображает DB `details_json` в API **`details`**, timestamps ISO UTC, без raw model/full moderator contacts. Runtime actions: `report_resolved`, `report_dismissed`, `report_resolved_item_hidden`, `item_restored`; `details` включает `item_status_before`, `item_status_after`, `report_status` для report decision и `note`. Seed-history может иметь прежние demo actions `item_hidden` и ключи `from/to/item_from/item_to`, поэтому UI не должен считать enum actions закрытым списком или требовать одну схему details у всех старых записей.

### 8.3. Metrics: значения, не результаты пилота

| Key | Точное значение |
|---|---|
| `published_lost`, `published_found`, `published_total` | Текущие published/non-deleted items |
| `items_with_matches`, `match_share` | Published items с активной undismissed парой score≥45 и published candidate; share = count / published_total, 0 при пустой базе |
| `items_with_responses`, `response_share` | Published items с хотя бы одним откликом **любого status**, включая rejected; count / published_total |
| `returned_count`, `owner_found_count` | Non-deleted closed items соответствующей resolution |
| `median_first_response_seconds` | Медиана nonnegative секунд от published_at до первого response; все non-deleted items с обоими timestamps, **не только текущие published**; null если нет данных |
| `reports_total`, `confirmed_report_share` | Все report records (история включена); resolved / reports_total, 0 при отсутствии; dismissed не подтверждённые |
| `scope` | Явное предупреждение: текущая БД, **включая demo seed**, без pilot cohort filtering |

Shares округляются до 4 decimals; не проценты 0…100. Metrics не являются оценкой accuracy/recall алгоритма, SLA сервиса или доказательством успешного полевого пилота. После изменения matching-полей окончательность aggregate зависит от завершённого refresh/rebuild. Не переносить seed-метрики в отчёт о реальных пользователях.

## 9. RBAC сводка

Moderator/admin наследуют обычные authenticated возможности, но **нет global Gate bypass** авторских ограничений.

| Действие | Guest | User не автор | Owner | Moderator не автор | Admin не автор |
|---|---|---|---|---|---|
| Public catalog / published card / photo | Да | Да | Да | Да | Да |
| Непубличная card/photo | Нет (`404`) | Нет (`404`) | Да | Да | Да |
| Create item / свой profile | Нет | Да | Да | Да | Да |
| Update draft/published / delete item | Нет | Нет | Да | Нет | Да |
| Close item | Нет | Нет | Да (draft/published) | Нет | **Нет** |
| Source matches / dismiss | Нет | Нет | Да | **Нет** | **Нет** |
| Respond / reveal contact | Нет | Да (published) | **Нет** (самоотклик/свой contact) | Да (published) | Да (published) |
| Update response status | Нет | Нет | Да, если автор target item | Нет, если не автор target | Нет, если не автор target |
| Favorite / report published item | Нет | Да | Да | Да | Да |
| Moderation reports/logs/metrics/restore | Нет | Нет | Нет без роли | Да | Да |

Для собственных profile/items/responses/favorites используется authenticated user ID, не query/body user_id. Не добавлять frontend-селектор role в регистрацию.

## 10. Rate limits и проверки клиента

Конфигурация [minskfound](../config/minskfound.php) и [rate limiter](../app/Providers/AppServiceProvider.php):

| Действие | Default / ключ |
|---|---|
| Login + token (общий limiter) | 5/min на normalized email + IP |
| Register | 5/min на IP |
| Forgot + reset (общий limiter) | 5/min на IP |
| Create response | 10/min на authenticated user |
| Create report | 5/min на authenticated user |
| Reveal contact | 20/min на authenticated user |

Некорректные/дублирующие попытки тоже могут расходовать квоту. Runner рассчитан на одну свежую итерацию; между повторами учитывать minute window/Retry-After. Негатив `429` лучше запускать отдельно, не добавлять flood в основной demo-flow.

[Postman collection](../postman/MinskFound.postman_collection.json) содержит реальные body/query, runtime variable capture, status/envelope/privacy/Content-Type assertions, двухпользовательские ownership checks и отрицательные сценарии. [Пустое environment](../postman/local/demo.postman_environment.json) не содержит password/PAT/CSRF/reset secrets. Token values и IDs захватываются локально на время Collection Runner; `demo_password` вводится из локального .env в local/current secret value, **не экспортируется**. Как подключить реальный `photoPath`, cookie-flow и ручное восстановление, см. [Postman README](../postman/README.md).
