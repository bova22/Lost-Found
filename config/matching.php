<?php

return [
    'version' => '1.0.0',

    // These are maxima, not probabilities: 30 + 20 + 15 + 15 + 8 + 7 + 5 = 100.
    'weights' => [
        'category' => 30,
        'date' => 20,
        'place' => 15,
        'keywords' => 15,
        'color' => 8,
        'brand' => 7,
        'features' => 5,
    ],

    'thresholds' => [
        'store' => 45,
        'high' => 70,
        'medium' => 55,
    ],

    'limits' => [
        'candidates' => 200,
        'active_matches' => 20,
        'new_affected_sources' => 200,
    ],

    // Physical delta is always found.event_date - lost.event_date, in either direction.
    'date_window' => [
        'found_before_lost_days' => 7,
        'found_after_lost_days' => 30,
        'extended_found_after_lost_days' => 60,
        'extended_category_slugs' => ['documents', 'keys'],
    ],
    'date_bands' => [
        ['max_days' => 1, 'points' => 20],
        ['max_days' => 3, 'points' => 15],
        ['max_days' => 7, 'points' => 10],
        ['max_days' => 30, 'points' => 5],
        ['max_days' => 60, 'points' => 0],
    ],

    // MAX, not a sum: a matching station takes precedence over district and text.
    'place_scores' => [
        'metro_station' => 15,
        'district' => 12,
        'location_text' => 6,
    ],
    'color_scores' => ['exact' => 8, 'group' => 4],
    'brand_scores' => ['exact' => 7, 'substring' => 4],
    'brand_substring_min_length' => 3,

    'color_synonyms' => [
        'black' => ['черный', 'черная', 'черное', 'черные', 'black'],
        'white' => ['белый', 'белая', 'белое', 'белые', 'white'],
        'gray' => ['серый', 'серая', 'серое', 'серые', 'серебристый', 'серебристая', 'gray', 'grey', 'silver'],
        'red' => ['красный', 'красная', 'красное', 'красные', 'бордовый', 'бордовая', 'red', 'burgundy'],
        'orange' => ['оранжевый', 'оранжевая', 'оранжевое', 'оранжевые', 'orange'],
        'yellow' => ['желтый', 'желтая', 'желтое', 'желтые', 'yellow'],
        'green' => ['зеленый', 'зеленая', 'зеленое', 'зеленые', 'green'],
        'blue' => ['синий', 'синяя', 'синее', 'синие', 'голубой', 'голубая', 'blue'],
        'purple' => ['фиолетовый', 'фиолетовая', 'фиолетовое', 'фиолетовые', 'purple', 'violet'],
        'pink' => ['розовый', 'розовая', 'розовое', 'розовые', 'pink'],
        'brown' => ['коричневый', 'коричневая', 'коричневое', 'коричневые', 'brown'],
        'beige' => ['бежевый', 'бежевая', 'бежевое', 'бежевые', 'beige'],
    ],

    'normalization' => ['min_token_length' => 3],
    'stopwords' => [
        'без', 'был', 'была', 'были', 'было', 'быть', 'вам', 'вас', 'ваш', 'ваша', 'ваше',
        'весь', 'все', 'всего', 'всех', 'где', 'для', 'его', 'ему', 'если', 'есть', 'еще',
        'или', 'как', 'когда', 'который', 'которая', 'которое', 'которые', 'мне', 'мной',
        'мой', 'моя', 'мое', 'может', 'над', 'наш', 'наша', 'наше', 'него', 'нее', 'нет',
        'них', 'она', 'они', 'оно', 'под', 'при', 'про', 'сам', 'себя', 'свой', 'свою',
        'так', 'также', 'там', 'тем', 'того', 'тоже', 'только', 'тот', 'уже', 'чем',
        'что', 'чтобы', 'эта', 'эти', 'это', 'этот', 'этого',
        'потерян', 'потеряна', 'потеряно', 'потерял', 'потеряла', 'потеряли',
        'найден', 'найдена', 'найдено', 'нашел', 'нашла', 'нашли',
        'and', 'are', 'but', 'for', 'from', 'has', 'have', 'her', 'his', 'its', 'not',
        'that', 'the', 'their', 'there', 'these', 'this', 'was', 'were', 'with', 'you',
        'your', 'lost', 'found',
    ],

    // Deterministic rare-feature proxy: unique common tokens >= 5 characters,
    // excluding ordinary item/color/description words; one point each, capped at five.
    'features' => [
        'min_token_length' => 5,
        'points_per_token' => 1,
        'max_points' => 5,
        'common_words' => [
            'предмет', 'предмета', 'предметы', 'вещь', 'вещи', 'цвет', 'цвета', 'цветом',
            'размер', 'размера', 'обычный', 'обычная', 'обычное', 'большой', 'большая',
            'маленький', 'маленькая', 'новый', 'новая', 'старый', 'старая',
            'черный', 'черная', 'черное', 'черные', 'белый', 'белая', 'белое', 'белые',
            'серый', 'серая', 'серебристый', 'серебристая', 'красный', 'красная',
            'бордовый', 'бордовая', 'оранжевый', 'оранжевая', 'желтый', 'желтая',
            'зеленый', 'зеленая', 'синий', 'синяя', 'голубой', 'голубая',
            'фиолетовый', 'фиолетовая', 'розовый', 'розовая', 'коричневый', 'коричневая',
            'бежевый', 'бежевая', 'black', 'white', 'silver', 'green', 'yellow',
            'orange', 'purple', 'violet', 'brown', 'beige', 'color', 'colour', 'thing',
            'small', 'large', 'обыкновенный', 'особенности', 'особенность',
        ],
    ],
];
