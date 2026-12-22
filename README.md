# Lost&Found / MinskFound

Единый проект поиска потерянных и найденных вещей в Минске: интерфейс HTML/CSS/Vanilla JS и Laravel API работают на одном origin. Интерфейс открыт по `/`, API — по `/api`, фото хранятся на приватном диске.

## Показ на защите

[Пошаговый сценарий и таблица требований](docs/DEFENSE.md) · [Интерфейс и маршруты](docs/FRONTEND.md) · [API](docs/API.md)

На подготовленном компьютере из каталога проекта запустите `.\scripts\Run-Demo.ps1` и откройте [http://127.0.0.1:8001](http://127.0.0.1:8001/). Нужны PHP 8.4 с PDO SQLite, установленные зависимости Composer и локальные `APP_KEY` и `DEMO_PASSWORD`. При первой установке для показа достаточно выполнить `.\scripts\Setup.ps1` и задать `DEMO_PASSWORD` в `.env`.

При каждом запуске создаётся отдельный каталог `storage/demo` с новой вложенной папкой для базы, сессий, логов и фотографий. Скрипт проверяет изоляцию до заполнения учебными данными. Для локального показа SMTP заменён хранилищем в памяти. Всё остаётся на компьютере. Подготовка основной MySQL описана ниже.

### Что показать преподавателю

- [Схема метро](http://127.0.0.1:8001/metro) показывает количество открытых объявлений на трёх линиях. Выбор станции сохраняется в ссылке и переносится в форму публикации.
- [Совпадения](http://127.0.0.1:8001/matches) доступны автору объявления. Кнопка «Сравнить» открывает обе фотографии, характеристики и разбор баллов.
- [Отклики](http://127.0.0.1:8001/responses) видны участникам. Принятие отклика оставляет объявление открытым. Возврат подтверждает автор после передачи вещи.

## Требования

- Windows 10/11 или другая система с PHP **8.4+**, Composer **2** и MySQL **8.0+** (рекомендуется MySQL 8.4).
- PHP extensions: `fileinfo`, `gd`, `intl`, `mbstring`, `pdo_mysql`; для тестов — `pdo_sqlite`.
- Node.js не нужен: фронтенд запускается напрямую без Vite/npm сборки.

## Запуск на Windows

Откройте PowerShell в `D:\lost-found`.

1. Создайте отдельную базу MySQL и пользователя. Не указывайте production базу:

```sql
CREATE DATABASE minskfound CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'minskfound'@'localhost' IDENTIFIED BY 'ЗАДАЙТЕ_СВОЙ_ПАРОЛЬ';
GRANT ALL PRIVILEGES ON minskfound.* TO 'minskfound'@'localhost';
```

2. Установите зависимости и создайте приватную локальную конфигурацию:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
.\scripts\Setup.ps1
```

Скрипт запускает `composer install`, создаёт `.env` из `.env.example`, генерирует `APP_KEY`, если он пуст, но не запускает миграции и не удаляет базу.

3. Откройте `.env` и задайте `DB_HOST=127.0.0.1`, `DB_PORT`, `DB_DATABASE=minskfound`, `DB_USERNAME`, `DB_PASSWORD` и уникальный локальный `DEMO_PASSWORD`. Для первого локального запуска оставьте `APP_URL=http://localhost:8000`, `FRONTEND_URL=http://localhost:8000` и настройки cookie из примера.

4. Создайте таблицы и учебные объявления:

```powershell
php artisan migrate
php artisan db:seed
```

Seed разрешён только в local/testing и требует непустой `DEMO_PASSWORD`. Он создаёт демонстрационные аккаунты, справочники и тестовые объявления. Не запускайте его в базе с реальными пользователями.

5. Запустите сайт:

```powershell
.\scripts\Run-Backend.ps1
```

Откройте **http://localhost:8000**. Используйте один hostname (`localhost`) для сайта и сессии, не переключайтесь между `localhost` и `127.0.0.1`. Для остановки нажмите Ctrl+C.

Если PHP/Composer уже есть в `PATH`, setup использует их. Если команды недоступны, установите PHP 8.4 с расширениями и Composer 2, добавьте PHP в `PATH` либо передайте их расположение скрипту: `Setup.ps1 -PhpPath ... -ComposerPath ...`. Запуск: `Run-Backend.ps1 -PhpPath ...`.

## Демонстрационные учётные записи

| Email | Роль |
|---|---|
| `user1@example.test` | Пользователь 1 |
| `user2@example.test` | Пользователь 2 |
| `moderator@example.test` | Модератор |
| `admin@example.test` | Администратор |

Пароль задаётся локально через `DEMO_PASSWORD` перед заполнением базы. Пароль не хранится в проекте и не публикуется в документации.

## Структура

- `app/`, `routes/`, `database/`, `config/` — Laravel backend и API.
- `public/frontend/` — стили, локальная графика и JavaScript. `resources/views` содержит наследуемые шаблоны Blade, `routes/web.php` определяет адреса страниц.
- `docs/API.md` — контракт API, `docs/IMPLEMENTATION_CONTRACT.md` — модели и правила домена.
- `postman/` — коллекция для отдельного API-прогона.

Сессия входа работает через Laravel Sanctum и CSRF. Публичный каталог не раскрывает контакты и файловые пути. Контакт открывается отдельным авторизованным действием. Для опубликованного объявления нужна фотография JPG/PNG/WebP до 5 МБ; сервер пересохраняет её в WebP на приватном диске. Экран восстановления пароля использует API и ссылку из письма; для реальной доставки писем настройте SMTP.

## Установка на другом компьютере

Установите перечисленные PHP/MySQL требования, создайте отдельную пустую базу, выполните `composer install` (или `scripts/Setup.ps1` в Windows), скопируйте `.env.example` в `.env`, задайте DB credentials, уникальный `DEMO_PASSWORD`, затем выполните:

```powershell
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve --host=127.0.0.1 --port=8000
```

При запуске вне Windows через `artisan serve` Laravel сам обслуживает файлы из `public/`. Для production веб-сервер должен использовать `public/` как document root, HTTPS и безопасные cookie. Реальная доставка сброса пароля требует настройки SMTP. Не копируйте `.env` между компьютерами и не меняйте уже используемый `APP_KEY` без необходимости.

## Проверки

Текущая версия прошла **486 тестов PHPUnit и 6 865 проверок** с SQLite в памяти. Команда для данного компьютера — `php -d extension=pdo_sqlite vendor/bin/phpunit`. Если расширение уже включено, достаточно `php vendor/bin/phpunit`. Подробности [проверки веб-страниц](docs/FRONTEND.md) и [отдельный исторический отчёт по API](docs/VERIFICATION.md).

В рабочей папке историю показывает `git log --oneline`. ZIP исходников исключает локальные настройки, базу, загруженные фото, зависимости и служебную папку Git.
