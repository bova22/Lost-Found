<?php

namespace Database\Seeders;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\ResponseStatus;
use App\Enums\Role;
use App\Models\Category;
use App\Models\District;
use App\Models\Favorite;
use App\Models\Item;
use App\Models\ItemPhoto;
use App\Models\ItemResponse;
use App\Models\MetroStation;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use App\Services\MatchService;
use Carbon\CarbonImmutable;
use Database\Factories\Support\WebpFixture;
use Database\Seeders\Concerns\GuardsDemoEnvironment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

class DemoDataSeeder extends Seeder
{
    use GuardsDemoEnvironment;

    public function run(): void
    {
        $this->assertDemoEnvironment();
        $password = $this->demoPassword();
        if (! function_exists('imagewebp')) {
            throw new RuntimeException('Для демонстрационных фотографий требуется расширение GD с поддержкой WebP.');
        }

        $newFiles = [];
        try {
            DB::transaction(function () use ($password, &$newFiles): void {
                $this->callSilent(ReferenceDataSeeder::class);
                $users = $this->accounts($password);
                $items = $this->items($users, $newFiles);
                $this->interactions($users, $items);

                // All records/photos must exist before refreshing either direction.
                $matcher = app(MatchService::class);
                foreach ($items as $item) {
                    $matcher->refreshAffected($item);
                }
            });
        } catch (Throwable $exception) {
            // Never delete a file unless a post-rollback query confirms it has no DB reference.
            foreach (array_unique($newFiles) as $path) {
                try {
                    if (! ItemPhoto::where('disk', 'item_photos')->where('path', $path)->exists()) {
                        Storage::disk('item_photos')->delete($path);
                    }
                } catch (Throwable) {
                    Log::warning('Не удалось безопасно очистить демонстрационные фотографии после отката.');
                }
            }
            throw $exception;
        }
    }

    /** @return array<string, User> */
    private function accounts(string $password): array
    {
        $accounts = [
            ['user1@example.test', 'Анна (демо)', Role::User, '+375 29 100-00-01', 'minskfound_demo1'],
            ['user2@example.test', 'Иван (демо)', Role::User, '+375 29 100-00-02', 'minskfound_demo2'],
            ['moderator@example.test', 'Модератор (демо)', Role::Moderator, null, null],
            ['admin@example.test', 'Администратор (демо)', Role::Admin, null, null],
        ];
        $users = [];
        foreach ($accounts as [$email, $name, $role, $phone, $telegram]) {
            $user = User::firstOrNew(['email' => $email]);
            $hash = $user->exists && Hash::check($password, $user->password)
                ? $user->password : Hash::make($password);
            $user->forceFill([
                'name' => $name, 'email' => $email, 'role' => $role,
                'password' => $hash, 'phone' => $phone, 'telegram' => $telegram,
                'preferred_contact' => ContactMethod::Email,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
            $users[$email] = $user;
        }

        return $users;
    }

    /** @return Collection<int, Item> */
    private function items(array $users, array &$newFiles): Collection
    {
        $categories = Category::all()->keyBy('slug');
        $districts = District::all()->keyBy('slug');
        $stations = MetroStation::all()->keyBy('slug');
        $today = CarbonImmutable::today('Europe/Minsk');
        $items = collect();

        foreach ($this->fixtures() as $index => $fixture) {
            [$type, $category, $title, $features, $brand, $color, $district, $station, $days, $status] = $fixture;
            $owner = $users[$index % 2 === 0 ? 'user1@example.test' : 'user2@example.test'];
            $place = $station !== null ? 'Рядом со станцией метро «'.$stations[$station]->name.'»' : 'Минск, '.$districts[$district]->name.' район';
            $item = Item::withTrashed()->where('user_id', $owner->id)->where('title', $title)->first() ?? new Item;
            $item->forceFill([
                'user_id' => $owner->id,
                'category_id' => $categories[$category]->id,
                'district_id' => $district !== null ? $districts[$district]->id : null,
                'metro_station_id' => $station !== null ? $stations[$station]->id : null,
                'type' => $type,
                'status' => $status,
                'title' => $title,
                'description' => 'Демонстрационное объявление MinskFound. '.$title.'. '.$features.' Дополнительные признаки можно уточнить в личном отклике.',
                'brand' => $brand,
                'color' => $color,
                'distinctive_features' => $features,
                'location_text' => $place,
                'event_date' => $today->subDays($days)->format('Y-m-d'),
                'event_time_from' => $index % 4 === 0 ? '10:00:00' : null,
                'event_time_to' => $index % 4 === 0 ? '12:00:00' : null,
                'latitude' => null,
                'longitude' => null,
                'contact_method' => [ContactMethod::Email, ContactMethod::Phone, ContactMethod::Telegram][$index % 3],
                'published_at' => $status === ItemStatus::Draft ? null : $today->subDays($days)->addHours(13)->utc(),
                'resolution' => $status === ItemStatus::Closed ? ($type === ItemType::Lost ? ItemResolution::Returned : ItemResolution::OwnerFound) : null,
                'closed_at' => $status === ItemStatus::Closed ? $today->subDay()->addHours(18)->utc() : null,
                'deleted_at' => null,
            ])->save();

            if ($status !== ItemStatus::Draft) {
                $photoCount = $index % 6 === 0 ? 2 : 1;
                for ($order = 0; $order < $photoCount; $order++) {
                    // UUIDv5 makes reruns and recreated databases reuse a stable safe basename.
                    $path = Uuid::uuid5(Uuid::NAMESPACE_URL, 'minskfound-demo:'.$owner->email.':'.$title.':'.$order)->toString().'.webp';
                    $photo = ItemPhoto::where('item_id', $item->id)->where('path', $path)->first() ?? new ItemPhoto;
                    if (! Storage::disk('item_photos')->exists($path)) {
                        $newFiles[] = $path;
                        $metadata = WebpFixture::write('item_photos', $path, $index * 3 + $order);
                    } else {
                        $bytes = Storage::disk('item_photos')->get($path);
                        $dimensions = getimagesizefromstring($bytes);
                        if ($dimensions === false || ($dimensions['mime'] ?? null) !== 'image/webp') {
                            throw new RuntimeException('Демонстрационная фотография повреждена; проверьте приватное хранилище.');
                        }
                        $metadata = ['disk' => 'item_photos', 'path' => $path, 'mime_type' => 'image/webp', 'size_bytes' => strlen($bytes), 'width' => $dimensions[0], 'height' => $dimensions[1]];
                    }
                    $photo->forceFill($metadata + ['item_id' => $item->id, 'sort_order' => $order, 'is_cover' => $order === 0])->save();
                }
                $firstId = $item->photos()->value('id');
                $item->photos()->update(['is_cover' => false]);
                $item->photos()->whereKey($firstId)->update(['is_cover' => true]);
            }
            $items->push($item);
        }

        return $items;
    }

    private function interactions(array $users, Collection $items): void
    {
        $first = $users['user1@example.test'];
        $second = $users['user2@example.test'];
        $moderator = $users['moderator@example.test'];
        foreach ([[$second, $items[0]], [$first, $items[1]], [$second, $items[2]]] as [$user, $item]) {
            $favorite = Favorite::where('user_id', $user->id)->where('item_id', $item->id)->first() ?? new Favorite;
            $favorite->forceFill(['user_id' => $user->id, 'item_id' => $item->id])->save();
        }

        foreach ([[0, ResponseStatus::New], [1, ResponseStatus::Viewed], [4, ResponseStatus::Accepted], [6, ResponseStatus::Rejected]] as [$index, $status]) {
            $item = $items[$index];
            $responder = $item->user_id === $first->id ? $second : $first;
            $message = 'Демо: узнаю вещь из объявления «'.$item->title.'»; готов уточнить признаки.';
            $response = ItemResponse::where('item_id', $item->id)->where('responder_id', $responder->id)->where('message', $message)->first() ?? new ItemResponse;
            // Respect unrelated active history if the demo account has subsequently been used.
            $otherActive = ItemResponse::where('item_id', $item->id)->where('responder_id', $responder->id)
                ->whereIn('status', ['new', 'viewed', 'accepted'])->when($response->exists, fn ($query) => $query->where('id', '!=', $response->id))->exists();
            if ($otherActive && $status !== ResponseStatus::Rejected) {
                continue;
            }
            $response->forceFill(['item_id' => $item->id, 'responder_id' => $responder->id, 'message' => $message, 'status' => $status])->save();
        }

        foreach ([[18, ReportStatus::Open, ReportReason::Spam], [22, ReportStatus::Resolved, ReportReason::Inappropriate], [11, ReportStatus::Dismissed, ReportReason::Other]] as [$index, $status, $reason]) {
            $item = $items[$index];
            $reporter = $item->user_id === $first->id ? $second : $first;
            $comment = 'Демонстрационная жалоба: требуется проверка объявления.';
            $report = Report::where('item_id', $item->id)->where('reporter_id', $reporter->id)->where('comment', $comment)->first() ?? new Report;
            $otherOpen = Report::where('item_id', $item->id)->where('reporter_id', $reporter->id)->where('status', 'open')
                ->when($report->exists, fn ($query) => $query->where('id', '!=', $report->id))->exists();
            if ($otherOpen && $status === ReportStatus::Open) {
                continue;
            }
            $report->forceFill([
                'item_id' => $item->id, 'reporter_id' => $reporter->id, 'reason' => $reason,
                'comment' => $comment, 'status' => $status,
                'moderator_id' => $status === ReportStatus::Open ? null : $moderator->id,
                'moderator_note' => $status === ReportStatus::Open ? null : 'Демонстрационная проверка завершена.',
                'resolved_at' => $status === ReportStatus::Open ? null : CarbonImmutable::today('Europe/Minsk')->subDay()->addHours(20)->utc(),
            ])->save();
            if ($status !== ReportStatus::Open) {
                $action = $status === ReportStatus::Resolved ? 'item_hidden' : 'report_dismissed';
                $log = ModerationLog::where('report_id', $report->id)->where('action', $action)->first() ?? new ModerationLog;
                $log->forceFill([
                    'moderator_id' => $moderator->id, 'item_id' => $item->id, 'report_id' => $report->id,
                    'action' => $action,
                    'details_json' => ['from' => 'open', 'to' => $status->value, 'item_from' => 'published', 'item_to' => $item->status->value, 'note' => 'Демонстрационная проверка завершена.'],
                    'created_at' => $report->resolved_at,
                ])->save();
            }
        }
    }

    /** type, category slug, title, features, brand, color, district, station, days ago, status */
    private function fixtures(): array
    {
        $lost = ItemType::Lost;
        $found = ItemType::Found;
        $published = ItemStatus::Published;

        return [
            [$lost, 'keys', 'Связка ключей Honda с красным ремешком', 'Три ключа, красный ремешок и брелок с надписью NF2026.', 'Honda', 'чёрный', 'sovetskiy', 'ploshchad-yakuba-kolasa', 3, $published],
            [$found, 'keys', 'Связка ключей Honda с красным ремешком', 'Три ключа, красный ремешок и брелок с надписью NF2026.', 'Honda', 'чёрный', 'sovetskiy', 'ploshchad-yakuba-kolasa', 2, $published],
            [$lost, 'documents', 'Синяя папка с учебными документами', 'Прозрачный карман, наклейка с изображением совы.', null, 'синий', 'tsentralnyy', 'nemiga', 10, $published],
            [$found, 'documents', 'Студенческий билет в зелёной обложке', 'Обложка без надписей, небольшой залом в правом углу.', null, 'зелёный', 'oktyabrskiy', 'ploshchad-lenina', 5, $published],
            [$lost, 'electronics', 'Телефон Samsung Galaxy A54', 'Матовый синий чехол, наклейка со звёздочкой на задней стороне.', 'Samsung', 'синий', 'pervomayskiy', 'vostok', 4, $published],
            [$found, 'electronics', 'Телефон Samsung Galaxy A54 в синем чехле', 'Матовый синий чехол, наклейка со звёздочкой на задней стороне.', 'Samsung', 'синий', 'pervomayskiy', 'vostok', 3, $published],
            [$lost, 'wallets', 'Чёрный кожаный кошелёк', 'Красная строчка, небольшая металлическая застёжка.', null, 'чёрный', 'pervomayskiy', 'uruche', 7, $published],
            [$found, 'wallets', 'Кошелёк с красной строчкой', 'Красная строчка, небольшая металлическая застёжка.', null, 'чёрный', 'pervomayskiy', 'uruche', 6, $published],
            [$lost, 'bags', 'Серый городской рюкзак', 'Два передних кармана, оранжевый карабин на молнии.', 'Xiaomi', 'серый', 'frunzenskiy', 'sportivnaya', 9, $published],
            [$found, 'bags', 'Красная спортивная сумка', 'Белый логотип и отделение для обуви.', 'Puma', 'красный', 'zavodskoy', 'partizanskaya', 8, $published],
            [$lost, 'clothing', 'Красные зимние перчатки', 'Вязаный узор, чёрные вставки на ладонях.', null, 'красный', 'sovetskiy', 'akademiya-nauk', 8, $published],
            [$found, 'clothing', 'Зелёный шерстяной шарф', 'Длинная бахрома и узор в клетку.', null, 'зелёный', 'moskovskiy', 'grushevka', 4, $published],
            [$lost, 'jewelry', 'Золотистая цепочка с подвеской', 'Подвеска в форме листа, тонкое плетение.', null, 'золотистый', 'tsentralnyy', 'nemiga', 6, $published],
            [$found, 'jewelry', 'Серебристое кольцо с узором', 'Внутри выгравирован маленький цветок.', null, 'серебристый', 'leninskiy', 'kupalovskaya', 5, $published],
            [$lost, 'animals', 'Серый кот с белой грудкой', 'Зелёный ошейник, белая грудка и белая левая лапа.', null, 'серый', 'frunzenskiy', null, 3, $published],
            [$found, 'animals', 'Серый кот в зелёном ошейнике', 'Зелёный ошейник, белая грудка и белая левая лапа.', null, 'серый', 'frunzenskiy', null, 2, $published],
            [$lost, 'toys', 'Плюшевый медведь в синей футболке', 'На футболке вышит якорь, на лапе маленькая заплатка.', null, 'коричневый', 'partizanskiy', 'traktornyy-zavod', 5, $published],
            [$found, 'toys', 'Небольшой набор деталей конструктора', 'Жёлтая коробка с прозрачной крышкой.', 'LEGO', 'жёлтый', 'leninskiy', 'pervomayskaya', 4, $published],
            [$lost, 'other', 'Синий складной зонт', 'Деревянная ручка и светлая полоска по краю.', null, 'синий', 'tsentralnyy', 'ploshchad-pobedy', 6, $published],
            [$found, 'other', 'Металлическая бутылка для воды', 'Чёрная крышка и изображение велосипеда.', null, 'серебристый', 'oktyabrskiy', 'aerodromnaya', 3, $published],
            [$lost, 'keys', 'Ключи от квартиры — возвращены', 'Два ключа на синем кольце, вещь уже возвращена владельцу.', null, 'синий', 'moskovskiy', 'petrovshchina', 20, ItemStatus::Closed],
            [$found, 'wallets', 'Кошелёк — владелец найден', 'Кошелёк с геометрическим тиснением; история закрытого объявления.', null, 'коричневый', 'sovetskiy', 'moskovskaya', 18, ItemStatus::Closed],
            [$lost, 'bags', 'Сумка — демонстрация скрытой публикации', 'Скрыто после демонстрационной модерации, контакты недоступны.', null, 'чёрный', 'frunzenskiy', 'kamennaya-gorka', 12, ItemStatus::Hidden],
            [$found, 'electronics', 'Ноутбук — демонстрация скрытой публикации', 'Скрытый пример не должен появляться в публичном каталоге.', 'Lenovo', 'серый', 'zavodskoy', 'avtozavodskaya', 10, ItemStatus::Hidden],
            [$lost, 'documents', 'Черновик: папка с распечатками', 'Черновик без фотографий, доступен только автору и модерации.', null, null, 'oktyabrskiy', 'vokzalnaya', 2, ItemStatus::Draft],
            [$found, 'jewelry', 'Черновик: наручные часы', 'Неопубликованный пример, фотографии можно добавить позднее.', 'Casio', 'чёрный', 'moskovskiy', 'mikhalovo', 2, ItemStatus::Draft],
            [$lost, 'electronics', 'Белые беспроводные наушники', 'Футляр с небольшой наклейкой в форме молнии.', 'Huawei', 'белый', 'sovetskiy', 'park-chelyuskintsev', 7, $published],
            [$found, 'keys', 'Один ключ с фиолетовым брелоком', 'Брелок в форме звезды, круглая металлическая петля.', null, 'фиолетовый', 'tsentralnyy', 'yubileynaya-ploshchad', 1, $published],
            [$lost, 'documents', 'Обложка с транспортной картой', 'Красная обложка, рядом кармашек для фотографии.', null, 'красный', 'leninskiy', 'proletarskaya', 25, $published],
            [$found, 'jewelry', 'Часы с кожаным коричневым ремешком', 'Светлый циферблат и римские цифры.', 'Casio', 'коричневый', 'moskovskiy', 'malinovka', 8, $published],
            [$found, 'toys', 'Плюшевый заяц с длинными ушами', 'Розовый шарфик, маленькая вышивка на правой лапе.', null, 'белый', 'zavodskoy', 'mogilevskaya', 4, $published],
            [$lost, 'bags', 'Детский рюкзак с динозаврами', 'Зелёный рисунок динозавров и светоотражающая полоска.', null, 'зелёный', 'oktyabrskiy', 'slutskiy-gostinets', 2, $published],
        ];
    }
}
