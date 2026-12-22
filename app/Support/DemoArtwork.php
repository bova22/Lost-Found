<?php

namespace App\Support;

use App\Models\Item;
use App\Models\ItemPhoto;
use Ramsey\Uuid\Uuid;

final class DemoArtwork
{
    /** The seed generates rectangles. Only their deterministic UUIDs get illustrated covers. */
    public static function forPhoto(Item $item, ?ItemPhoto $photo): ?string
    {
        if (! $photo || $photo->sort_order != 0) {
            return null;
        }

        foreach (['user1@example.test', 'user2@example.test'] as $email) {
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, "minskfound-demo:{$email}:{$item->title}:0");
            if ($photo->path === $id.'.webp') {
                return self::illustration(mb_strtolower($item->title));
            }
        }

        return null;
    }

    private static function illustration(string $title): ?string
    {
        foreach ([
            'динозавр' => 'dino', 'honda' => 'car', 'кот ' => 'cat', 'ключ' => 'key',
            'бутылка' => 'bottle', 'телефон' => 'phone', 'наушники' => 'buds', 'кошел' => 'wallet',
            'рюкзак' => 'bag', 'шарф' => 'scarf', 'папка' => 'folder', 'кольцо' => 'ring',
            'заяц' => 'bunny', 'медведь' => 'bear', 'зонт' => 'umbrella', 'цепочка' => 'chain',
            'часы' => 'watch', 'билет' => 'id', 'обложка' => 'pass', 'сумка' => 'sport',
            'перчатки' => 'gloves', 'конструктор' => 'blocks',
        ] as $word => $art) {
            if (str_contains($title, $word)) {
                return $art;
            }
        }

        return null;
    }
}
