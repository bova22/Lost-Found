# MinskFound: схема данных и инварианты

Сверено с [доменной миграцией](../database/migrations/2026_11_05_000002_create_domain_tables.php), [users/session/reset миграцией](../database/migrations/0001_01_01_000000_create_users_table.php) и [Sanctum миграцией](../database/migrations/2026_11_05_000001_create_personal_access_tokens_table.php). Основная СУБД — **MySQL 8.4 / InnoDB**; SQLite `:memory:` используется для изолированных PHPUnit tests, не для production search/concurrency.

**11 доменных таблиц здесь включают `users`**: users + 10 предметных таблиц. `users` не нужно считать второй раз как отдельную Laravel-таблицу. Технические таблицы перечислены отдельно. Это описание DDL и поведения исходников, а не утверждение об уже завершённом MySQL-прогоне.

## 1. Доменная ERD

Обозначения: `PK` — primary key; `FK` — настоящий foreign key; `UK` — unique; nullable-комментарии относятся к колонке. Все доменные FK — `RESTRICT ON DELETE`: история не удаляется каскадно. `items.deleted_at` — soft delete.

```mermaid
erDiagram
    users ||--o{ items : authors
    users ||--o{ responses : responds
    users ||--o{ favorites : saves
    users ||--o{ reports : reports
    users o|--o{ reports : decides
    users ||--o{ moderation_logs : moderates
    categories ||--o{ items : categorizes
    districts o|--o{ items : located_in
    districts o|--o{ metro_stations : optional_district
    metro_stations o|--o{ items : near_station
    items ||--o{ item_photos : has_photos
    items ||--o{ matches : source
    items ||--o{ matches : candidate
    items ||--o{ responses : receives
    items ||--o{ favorites : bookmarked
    items ||--o{ reports : receives_reports
    items ||--o{ moderation_logs : audited
    reports o|--o{ moderation_logs : optional_report

    users {
        bigint id PK
        varchar120 name
        varchar254 email UK
        timestamp email_verified_at "nullable"
        varchar255 password "hash only"
        enum role "user moderator admin"
        varchar30 phone "nullable"
        varchar32 telegram "nullable"
        enum preferred_contact "email phone telegram"
        varchar100 remember_token "nullable"
        timestamp created_at
        timestamp updated_at
    }
    categories {
        bigint id PK
        varchar100 name
        varchar100 slug UK
        boolean is_active
        smallint sort_order
        timestamp created_at
        timestamp updated_at
    }
    districts {
        bigint id PK
        varchar100 name
        varchar100 slug UK
        boolean is_active
        smallint sort_order
        timestamp created_at
        timestamp updated_at
    }
    metro_stations {
        bigint id PK
        varchar100 name
        varchar100 slug UK
        varchar32 line
        bigint district_id FK "nullable"
        boolean is_active
        smallint sort_order
        timestamp created_at
        timestamp updated_at
    }
    items {
        bigint id PK
        bigint user_id FK
        bigint category_id FK
        bigint district_id FK "nullable"
        bigint metro_station_id FK "nullable"
        enum type "lost found"
        enum status "draft published closed hidden"
        varchar150 title
        text description "max 5000 chars"
        varchar100 brand "nullable"
        varchar100 color "nullable"
        text distinctive_features "nullable max 1000 chars"
        varchar255 location_text
        date event_date
        time event_time_from "nullable local Minsk"
        time event_time_to "nullable local Minsk"
        decimal10_7 latitude "nullable private"
        decimal10_7 longitude "nullable private"
        enum contact_method "email phone telegram"
        enum resolution "nullable returned owner_found not_found other"
        timestamp published_at "nullable UTC"
        timestamp closed_at "nullable UTC"
        timestamp created_at
        timestamp updated_at
        timestamp deleted_at "nullable soft delete"
    }
    item_photos {
        bigint id PK
        bigint item_id FK
        varchar64 disk "private item_photos"
        varchar255 path "UUID.webp basename"
        varchar64 mime_type "image/webp"
        int size_bytes
        smallint width
        smallint height
        tinyint sort_order
        boolean is_cover
        timestamp created_at
        timestamp updated_at
    }
    matches {
        bigint id PK
        bigint source_item_id FK
        bigint candidate_item_id FK
        decimal5_2 score "0 to 100"
        varchar16 level "high medium possible"
        json reasons_json
        json breakdown
        int date_difference "absolute days unsigned"
        varchar32 algorithm_version
        varchar64 matching_fingerprint "nullable hidden"
        timestamp calculated_at "nullable"
        timestamp dismissed_at "nullable tombstone"
        timestamp created_at
        timestamp updated_at
    }
    responses {
        bigint id PK
        bigint item_id FK
        bigint responder_id FK
        varchar1000 message
        enum status "new viewed accepted rejected"
        tinyint active_marker "generated stored nullable"
        timestamp created_at
        timestamp updated_at
    }
    favorites {
        bigint id PK
        bigint user_id FK
        bigint item_id FK
        timestamp created_at
        timestamp updated_at
    }
    reports {
        bigint id PK
        bigint item_id FK
        bigint reporter_id FK
        enum reason "spam fraud inappropriate personal_data other"
        varchar1000 comment "nullable"
        enum status "open resolved dismissed"
        bigint moderator_id FK "nullable"
        varchar1000 moderator_note "nullable"
        timestamp resolved_at "nullable decision time"
        tinyint open_marker "generated stored nullable"
        timestamp created_at
        timestamp updated_at
    }
    moderation_logs {
        bigint id PK
        bigint moderator_id FK
        bigint item_id FK
        bigint report_id FK "nullable"
        varchar64 action
        json details_json
        timestamp created_at "default current timestamp UTC"
    }
```

Диаграмма показывает состав и cardinality; фактические SQL-типы/unsigned берутся из миграций. Laravel `id/foreignId` — unsigned BIGINT; `sort_order` справочников — unsigned SMALLINT, photo dimensions — unsigned SMALLINT, photo order/markers — unsigned TINYINT, size/date_difference — unsigned INT. Domain timestamps nullable по Laravel `timestamps()`; бизнес-сервисы заполняют их. `moderation_logs` **не имеет `updated_at`**, audit immutable через API.

## 2. Ключи, индексы и ограничения

### Unique constraints

| Таблица | Unique / назначение |
|---|---|
| users | email unique; API/model trim + lowercase; SQLite email NOCASE |
| categories / districts / metro_stations | slug unique |
| item_photos | `(disk,path)` unique; generated server UUID basename |
| matches | `(source_item_id,candidate_item_id)` unique **направленная** пара |
| responses | `(item_id,responder_id,active_marker)` — максимум один active response |
| favorites | `(user_id,item_id)` — idempotent favorite |
| reports | `(item_id,reporter_id,open_marker)` — максимум одна open report |

В MySQL unique индекс допускает несколько строк с `NULL` в marker. Generated stored колонки не передаются клиентом и не пишутся вручную:

```sql
active_marker TINYINT UNSIGNED GENERATED ALWAYS AS (
  CASE WHEN status IN ('new', 'viewed', 'accepted') THEN 1 ELSE NULL END
) STORED;

open_marker TINYINT UNSIGNED GENERATED ALWAYS AS (
  CASE WHEN status = 'open' THEN 1 ELSE NULL END
) STORED;
```

**Accepted остаётся active** и блокирует повторный отклик. Rejected освобождает slot для нового ID, сохраняя историю. Решённая/отклонённая жалоба освобождает open slot. Проверка в сервисе + Item-row mutex даёт безопасный `409`; unique constraint закрывает конкурентную гонку, а не заменяет ownership policy.

### Индексы

| Таблица | Дополнительные индексы |
|---|---|
| users | role |
| categories, districts | `(is_active,sort_order)` |
| metro_stations | `(is_active,sort_order)`, `(line,sort_order)` и FK district |
| items | `items_catalog_index(status,type,published_at)`; `items_category_status_type_index(category_id,status,type)`; `items_district_event_date_index(district_id,event_date)`; `items_metro_event_date_index(metro_station_id,event_date)`; `items_owner_status_created_index(user_id,status,created_at)`; `items_matching_window_index(category_id,status,type,event_date)`; deleted_at; FK indexes |
| item_photos | `item_photos_order_index(item_id,sort_order,id)` |
| matches | `matches_source_score_index(source_item_id,score)`; `matches_active_source_index(source_item_id,dismissed_at,score)`; `matches_candidate_index(candidate_item_id,dismissed_at)` |
| responses | `responses_incoming_index(item_id,status,created_at)`; `responses_outgoing_index(responder_id,status,created_at)` |
| favorites | `favorites_owner_created_index(user_id,created_at)` |
| reports | `reports_status_created_index(status,created_at)`; `reports_item_status_index(item_id,status)`; `reports_reporter_created_index(reporter_id,created_at)`; moderator FK |
| moderation_logs | `(moderator_id,created_at)`, `(item_id,created_at)`, created_at; report FK |

**MySQL-only** `items_search_fulltext(title,description,brand,distinctive_features)` — FULLTEXT natural language search. Color отдельно LIKE; shorter token fallback не эквивалентен полной индексации. В SQLite FULLTEXT не создаётся; Unicode LIKE fallback относится только к tests. Планы выполнения и latency на MySQL отдельно проверяет Lead; индекс в DDL не является измерением быстродействия.

### DB CHECK / test guards

[Доменная миграция](../database/migrations/2026_11_05_000002_create_domain_tables.php) добавляет MySQL CHECK; в SQLite эквивалентные INSERT/UPDATE triggers, так как SQLite не поддерживает ALTER ADD CHECK:

| Constraint | Инвариант |
|---|---|
| items_location_required | district_id не null **или** metro_station_id не null |
| items_time_order | Если оба времени есть, event_time_to ≥ event_time_from |
| items_latitude_range / items_longitude_range | Nullable coordinates в −90…90 / −180…180 |
| items_description_length / items_features_length | description ≤5000 chars; nullable features ≤1000 chars |
| item_photos_dimensions | width/height 1…1600, size_bytes >0 для **сохранённого** WebP |
| matches_score_range / matches_not_self | score 0…100, source != candidate |
| responses_message_length / reports_comment_length | ≤1000 chars |

Зависимые от пользователя/времени правила — в Form Requests **и** сервисах: не future event_date по Europe/Minsk, существующие active справочники, 1–5 фото для публикации, заполненный выбранный контакт автора, ownership, transitions. DB CHECK не может безопасно заменить всё это. DB default `items.status=draft` — низкоуровневый безопасный default; HTTP ItemService **default published** при отсутствии status, поэтому требует фото.

## 3. Время, статусы и ресурсы

- Служебные timestamps UTC; API ISO-8601; presentation Europe/Minsk.
- `event_date` — DATE; локальные time поля отдельно. Не преобразовывать событие через midnight UTC. Latitude/longitude private, matcher MVP их не использует.
- PHP enum casts: Role, ItemType, ItemStatus, ContactMethod, ItemResolution, ResponseStatus, ReportStatus, ReportReason. `matches.level` и `moderation_logs.action` — строки, не DB enum.
- Soft delete item сохраняет ItemResponse/Report history, favorites, photo metadata и audit. Related historical item у responses/reports/logs использует `withTrashed`, но ResponseResource/ReportResource повторно проверяет Gate view: **item=null tombstone**, если requester не вправе видеть hidden/closed/deleted parent; item_id/message/reason/status/history остаются. После soft delete вложенный item=null для всех. Live catalogue/matcher не включает его.
- [ItemMatch](../app/Models/ItemMatch.php) соответствует таблице `matches`; класс `Match` нельзя использовать как имя модели в PHP. [ItemResponse](../app/Models/ItemResponse.php) соответствует `responses`.
- `User` hidden защищает email/phone/telegram/preferred_contact/verified/password/remember fields при общих сериализациях; own [UserResource](../app/Http/Resources/UserResource.php) раскрывает только профиль владельца.
- [ItemResource](../app/Http/Resources/ItemResource.php) использует allowlist: не возвращает private coordinates, raw ownership/contact/path поля. Наличие колонки в ERD **не означает**, что её можно отправлять/получать в API. Полный контракт ресурсов — [API](API.md).
- `matching_fingerprint`, `active_marker`, `open_marker` — внутренние, не API поля. Directed dismissal tombstone сохраняется при неизменённых matching inputs; реальное изменение matching inputs может сбросить dismissal.

## 4. Фото и граница БД/файловой системы

[PhotoService](../app/Services/PhotoService.php) сохраняет только пересозданный WebP на private disk, UUID basename, без original name/EXIF/GPS. На upload максимум 5 MB и 6000×6000/20 MP; сохранённая длинная сторона ≤1600. Metadata в `item_photos` не даёт клиенту прямого файлового доступа: каждый `/api/photos/{id}` проверяет актуального parent item, permission и safe basename.

Файловая система не участвует в SQL transaction. [ItemService](../app/Services/ItemService.php) использует staged files + compensation:

1. Decode/re-encode/сохранить новые UUID files вне retryable SQL callback.
2. Lock Item/User, проверить итоговые count/contact/ownership, записать metadata и обновить matches внутри transaction.
3. После успешного commit удалить старые unreferenced paths non-throwing callback.
4. При ошибке/rollback удалять новый path **только после успешного primary DB read, подтвердившего отсутствие ссылки**. Исключение afterCommit не доказывает rollback; при неизвестности файл сохраняется.
5. Soft delete не unlink'ит фото; configured retention — 30 дней. Administrative cleanup/rebuild команды и их финальный dry-run/интеграционный статус подтверждаются Lead, см. [handoff](TEAM_HANDOFF.md).

Побочный эффект консервативной compensation: при временной недоступности DB/storage возможны orphan files, которые нужно безопасно убрать operational cleanup. Не выполнять рекурсивное удаление storage «для исправления» и не связывать private item-photos с public storage. Backup БД и private photos должен быть согласован по времени; metadata без файла даёт `404`, не утечку пути.

## 5. Технические Laravel / Sanctum таблицы

`users` уже присутствует в доменной ERD. Технические таблицы создают [users миграция](../database/migrations/0001_01_01_000000_create_users_table.php), [cache миграция](../database/migrations/0001_01_01_000001_create_cache_table.php), [jobs миграция](../database/migrations/0001_01_01_000002_create_jobs_table.php), [Sanctum миграция](../database/migrations/2026_11_05_000001_create_personal_access_tokens_table.php); `migrations` ведёт сам migrator.

```mermaid
erDiagram
    users ||..o{ sessions : logical_user_id
    users ||..o{ password_reset_tokens : logical_email
    users ||..o{ personal_access_tokens : morph_principal

    users {
        bigint id PK
        varchar254 email UK
    }
    password_reset_tokens {
        varchar255 email PK
        varchar255 token "hashed reset token"
        timestamp created_at "nullable"
    }
    sessions {
        varchar255 id PK
        bigint user_id "nullable index no FK"
        varchar45 ip_address "nullable"
        text user_agent "nullable"
        longtext payload
        int last_activity "index Unix timestamp"
    }
    personal_access_tokens {
        bigint id PK
        varchar255 tokenable_type "morph index"
        bigint tokenable_id "morph index"
        varchar255 name
        varchar64 token UK "hash only"
        text abilities "nullable"
        timestamp last_used_at "nullable"
        timestamp expires_at "nullable index"
        timestamp created_at
        timestamp updated_at
    }
    cache {
        varchar255 key PK
        mediumtext value
        int expiration "index"
    }
    cache_locks {
        varchar255 key PK
        varchar255 owner
        int expiration "index"
    }
    jobs {
        bigint id PK
        varchar255 queue "index"
        longtext payload
        tinyint attempts
        int reserved_at "nullable"
        int available_at
        int created_at
    }
    job_batches {
        varchar255 id PK
        varchar255 name
        int total_jobs
        int pending_jobs
        int failed_jobs
        longtext failed_job_ids
        mediumtext options "nullable"
        int cancelled_at "nullable"
        int created_at
        int finished_at "nullable"
    }
    failed_jobs {
        bigint id PK
        varchar255 uuid UK
        text connection
        text queue
        longtext payload
        longtext exception
        timestamp failed_at
    }
    migrations {
        int id PK
        varchar255 migration
        int batch
    }
```

Пунктирные связи **логические**, не FK constraints:

- `sessions.user_id` nullable indexed, без constrained FK в стандартной Laravel migration. Production использует DB sessions; password/reset/logout-all удаляет все строки своего user_id и отзывает tokens. Current logout не выходит за текущий credential.
- `password_reset_tokens.email` — primary broker key, не users FK. Broker token **hashed**, действителен 60 минут по [auth config](../config/auth.php); email change/password change очищают pending links.
- `personal_access_tokens` — Sanctum polymorphic morph, не FK на users; API выдаёт только пользователю, срок 120 минут с серверным `expires_at`. Plain token не хранится; `abilities=['*']` не bypass'ит policies.
- Default local cache — file, queue — sync, но стандартные cache/jobs таблицы подготовлены для инфраструктурных drivers. Их наличие не означает обязательный worker или реализованную async очередь matching.
- `payload/exception` технических таблиц могут содержать чувствительные operational данные; API их не отдаёт. Не экспортировать production DB dump вместе с демо-материалами.

## 6. Seed и тестовая граница

[ReferenceDataSeeder](../database/seeders/ReferenceDataSeeder.php): категории 10, районы 9, active metro stations **36** (15 Московская /14 Автозаводская /7 Зеленолужская), snapshot **2026-11-06**; station district nullable и в seed null. [DemoDataSeeder](../database/seeders/DemoDataSeeder.php) создаёт 32 domain items, включая явную lost/found пару, draft/closed/hidden, реальные GD WebP и interaction history. Изменённый demo dataset может содержать больше записей после пользовательских действий; seed не является destructive reset существующей БД.

Accounts: `user1@example.test`, `user2@example.test`, `moderator@example.test`, `admin@example.test`; пароль берётся **только из локального `DEMO_PASSWORD`**, нет default, нет пароля в handoff/Postman export. Seed разрешён лишь local/testing и отказывается при пустом password или production environment.

[DatabaseTest](../tests/Feature/DatabaseTest.php) проверяет schema guards/factories/seed в isolated SQLite, [TestCase](../tests/TestCase.php) подменяет private disk. Это полезно для воспроизводимости, но не доказывает MySQL CHECK/generated columns/FULLTEXT/query plan/concurrency/runtime MIME на выбранном deployment. Финальные счётчики, команды и результаты принадлежат Lead validation report; этот документ их не придумывает.

## Дополнение к веб-части

Таблица `feedback_messages` не требует аккаунта и не имеет внешних ключей. Обращение хранит адрес, который посетитель явно ввёл для ответа. Чтение доступно только администратору.

| Столбец | Тип и ограничения |
|---|---|
| `id` | Первичный ключ, BIGINT, автоинкремент |
| `name` | VARCHAR(120), обязательно |
| `email` | VARCHAR(254), проверка адреса в FormRequest |
| `topic` | VARCHAR(32), одно из question, problem, idea |
| `message` | TEXT, от 10 до 2000 символов |
| `created_at`, `updated_at` | Служебные метки времени Laravel, UTC |

Миграция [create_feedback_messages_table](../database/migrations/2026_12_20_000001_create_feedback_messages_table.php).
