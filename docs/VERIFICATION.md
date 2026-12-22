# Проверки backend MinskFound

Дата проверки: **6 ноября 2026**. Проверялся backend, а не готовый frontend. PHP 8.4.27, Laravel 12.71.0, MySQL 8.4.9, PHPUnit 11.5.57, Newman 6.2.3.

## Подтверждённые результаты

| Проверка | Результат |
|---|---|
| Основной набор Unit/Feature, включая русский язык | **465 тестов, 6463 assertions — PASS**, SQLite `:memory:`; 29,59 с в итоговом прогоне |
| Отдельная интеграция MySQL | **19 тестов, 268 assertions — PASS**; MySQL `minskfound_test`, generated guards, FULLTEXT, два пользователя, файлы, отклики, жалобы, модерация, скрытие/возврат, права и rollback аудита |
| Postman/Newman, папка `Exam flow` | **108 HTTP-запросов, 549 assertions — PASS**, без ошибок; реальные localhost API и MySQL, не mock responses |
| Настоящий cookie/CSRF HTTP | CSRF cookie204 → login безCSRF419 → login сCSRF200 → auth/me200 → logout204 → auth/me401; без browser UI |
| Реальный multipart HTTP | Получение bearer 200 → PNG upload 201 → серверный WebP 200 → close 200 → чужой старый URL 404 → soft delete 204 |
| PHP syntax | **134 PHP-файла — PASS**, проверены `php -l` перед архивированием |
| Composer | Lock обновлён; manifest valid; Composer не сообщил известных security advisories |
| Миграции и seed MySQL | Успешно; 4 demo accounts, 10 категорий, 9 районов, 36 станций, 32 объявления и реальные WebP fixtures |

Основной набор — [phpunit.xml](<../phpunit.xml>) и [тесты](<../tests/>). MySQL-набор — [phpunit.mysql.xml](<../phpunit.mysql.xml>) и [интеграционные сценарии](<../tests/MySQL/BackendIntegrationTest.php>). Размеченный набор алгоритма — [55 вручную рассчитанных пар](<../tests/Fixtures/matching-pairs.json>). Автотесты не заменяют ручную приёмку интерфейса.

Postman доказательство получено из [коллекции](<../postman/MinskFound.postman_collection.json>), папка `Exam flow`. Runtime пароли, токены, cookie и полные HTTP bodies не включены в отчёт или архив. Папка `Examples` — дополнительные сценарии, не часть этого автоматического HTTP-прогона.

## Производительность на 10 000 объявлений

Использован [benchmark command](<../app/Console/Commands/BenchmarkCatalog.php>): отдельная тестовая MySQL база, 10 000 синтетических **published** объявлений с настоящими маленькими WebP-файлами, отдельный временный media root. Перед каждым вариантом один прогрев, затем три измерения. Изменения БД откатились, собственные файлы очищены.

| Laravel HTTP Kernel запрос | Измерения, мс | Максимум, мс |
|---|---|---:|
| Каталог | 35,72 / 35,43 / 34,57 | **35,72** |
| Сочетание фильтров | 18,57 / 18,33 / 18,46 | **18,57** |
| MySQL FULLTEXT | 13,90 / 13,81 / 13,60 | **13,90** |

Локальное требование ≤2 с выполнено, также достигнута ориентировочная цель 500 мс. Это замер обработки Laravel HTTP Kernel на данном компьютере после прогрева, **не SLA**, не измерение от браузера через интернет и не многопользовательский нагрузочный тест.

## Исправления после review

- Вложенное объявление в истории откликов/жалоб проверяет актуальные права: недоступные hidden/closed/deleted данные заменяются `item:null`, сама история сохраняется.
- Удалённое объявление нельзя ложно записать в аудит как скрытое; действие отражает реальный переход.
- Restore проверяет контакт на заблокированном User, чтобы профиль и публикация не расходились.
- Cookie login проверяет credentials и выполняет bcrypt rehash под User mutex; не вызывает небезопасный unlocked `guard->attempt`. Регрессионные [тесты входа](<../tests/Feature/LoginSecurityTest.php>) проходят.
- Общая pagination logs унифицирована, добавлены русские field errors. MySQL соединение явно использует UTC.

## Границы подтверждения

- Frontend/Figma, desktop/mobile страницы, работа с клавиатуры и ручная презентация **не реализованы и не проверялись** в backend scope.
- Broker reset и письмо покрыты native Laravel tests; для **реальной внешней доставки** требуется настроенный SMTP. Production SMTP не подключён, пароли почты не предоставлены.
- Row locks/unique constraints реализованы и проверены на MySQL, но одновременная многопроцессная гонка и production нагрузка отдельно не воспроизводились.
- PHP-синтаксис проверяется перед архивированием. Laravel Pint / PHP-CS-Fixer на данном Windows runner получает ложный `isWritable` результат: style check/автоформатирование не объявляются успешными. Vendor и Windows права не изменялись; это не ошибка API-тестов.
- Локальный PHP dev server слушает только `127.0.0.1`. Для production нужен полноценный web server с root `public`, HTTPS, SMTP, backups и deployment/security review.
