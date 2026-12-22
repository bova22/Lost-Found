<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\District;
use App\Models\MetroStation;
use Database\Seeders\Concerns\GuardsDemoEnvironment;
use Illuminate\Database\Seeder;

class ReferenceDataSeeder extends Seeder
{
    use GuardsDemoEnvironment;

    // Operational stations only, not planned extensions. Confirmed by Lead against
    // https://metropoliten.by/sxema-linii/ ; snapshot: 2026-11-06, 36 stations (15 + 14 + 7).
    public const METRO_SNAPSHOT_DATE = '2026-11-06';

    public const CATEGORIES = [
        'documents' => 'Документы',
        'keys' => 'Ключи',
        'electronics' => 'Электроника',
        'wallets' => 'Кошельки и деньги',
        'bags' => 'Сумки и рюкзаки',
        'clothing' => 'Одежда и обувь',
        'jewelry' => 'Украшения и часы',
        'animals' => 'Животные',
        'toys' => 'Игрушки',
        'other' => 'Другое',
    ];

    public const DISTRICTS = [
        'tsentralnyy' => 'Центральный',
        'sovetskiy' => 'Советский',
        'pervomayskiy' => 'Первомайский',
        'partizanskiy' => 'Партизанский',
        'zavodskoy' => 'Заводской',
        'leninskiy' => 'Ленинский',
        'oktyabrskiy' => 'Октябрьский',
        'moskovskiy' => 'Московский',
        'frunzenskiy' => 'Фрунзенский',
    ];

    public const METRO_STATIONS = [
        ['malinovka', 'Малиновка', 'moskovskaya'],
        ['petrovshchina', 'Петровщина', 'moskovskaya'],
        ['mikhalovo', 'Михалово', 'moskovskaya'],
        ['grushevka', 'Грушевка', 'moskovskaya'],
        ['institut-kultury', 'Институт культуры', 'moskovskaya'],
        ['ploshchad-lenina', 'Площадь Ленина', 'moskovskaya'],
        ['oktyabrskaya', 'Октябрьская', 'moskovskaya'],
        ['ploshchad-pobedy', 'Площадь Победы', 'moskovskaya'],
        ['ploshchad-yakuba-kolasa', 'Площадь Якуба Коласа', 'moskovskaya'],
        ['akademiya-nauk', 'Академия наук', 'moskovskaya'],
        ['park-chelyuskintsev', 'Парк Челюскинцев', 'moskovskaya'],
        ['moskovskaya', 'Московская', 'moskovskaya'],
        ['vostok', 'Восток', 'moskovskaya'],
        ['borisovskiy-trakt', 'Борисовский тракт', 'moskovskaya'],
        ['uruche', 'Уручье', 'moskovskaya'],
        ['kamennaya-gorka', 'Каменная Горка', 'avtozavodskaya'],
        ['kuntsevshchina', 'Кунцевщина', 'avtozavodskaya'],
        ['sportivnaya', 'Спортивная', 'avtozavodskaya'],
        ['pushkinskaya', 'Пушкинская', 'avtozavodskaya'],
        ['molodezhnaya', 'Молодёжная', 'avtozavodskaya'],
        ['frunzenskaya', 'Фрунзенская', 'avtozavodskaya'],
        ['nemiga', 'Немига', 'avtozavodskaya'],
        ['kupalovskaya', 'Купаловская', 'avtozavodskaya'],
        ['pervomayskaya', 'Первомайская', 'avtozavodskaya'],
        ['proletarskaya', 'Пролетарская', 'avtozavodskaya'],
        ['traktornyy-zavod', 'Тракторный завод', 'avtozavodskaya'],
        ['partizanskaya', 'Партизанская', 'avtozavodskaya'],
        ['avtozavodskaya', 'Автозаводская', 'avtozavodskaya'],
        ['mogilevskaya', 'Могилёвская', 'avtozavodskaya'],
        ['yubileynaya-ploshchad', 'Юбилейная площадь', 'zelenoluzhskaya'],
        ['ploshchad-frantishka-bogushevicha', 'Площадь Франтишка Богушевича', 'zelenoluzhskaya'],
        ['vokzalnaya', 'Вокзальная', 'zelenoluzhskaya'],
        ['kovalskaya-sloboda', 'Ковальская Слобода', 'zelenoluzhskaya'],
        ['aerodromnaya', 'Аэродромная', 'zelenoluzhskaya'],
        ['nemorshanskiy-sad', 'Неморшанский сад', 'zelenoluzhskaya'],
        ['slutskiy-gostinets', 'Слуцкий Гостинец', 'zelenoluzhskaya'],
    ];

    public function run(): void
    {
        $this->assertDemoEnvironment();

        foreach (self::CATEGORIES as $slug => $name) {
            Category::updateOrCreate(['slug' => $slug], [
                'name' => $name, 'is_active' => true, 'sort_order' => array_search($slug, array_keys(self::CATEGORIES), true),
            ]);
        }
        foreach (self::DISTRICTS as $slug => $name) {
            District::updateOrCreate(['slug' => $slug], [
                'name' => $name, 'is_active' => true, 'sort_order' => array_search($slug, array_keys(self::DISTRICTS), true),
            ]);
        }
        foreach (self::METRO_STATIONS as $order => [$slug, $name, $line]) {
            MetroStation::updateOrCreate(['slug' => $slug], [
                'name' => $name, 'line' => $line, 'district_id' => null, 'is_active' => true, 'sort_order' => $order,
            ]);
        }
    }
}
