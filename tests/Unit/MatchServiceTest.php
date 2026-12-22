<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Item;
use App\Services\MatchService;
use App\Services\TextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchServiceTest extends TestCase
{
    private array $settings;

    private TextNormalizer $normalizer;

    private MatchService $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = require dirname(__DIR__, 2).'/config/matching.php';
        $this->normalizer = new TextNormalizer($this->settings);
        $this->matcher = new MatchService($this->normalizer, $this->settings);
    }

    #[DataProvider('manuallyScoredPairs')]
    public function test_manually_scored_pair_and_inverse_orientation(array $defaults, array $pair): void
    {
        $source = $this->item(array_replace($defaults, ['id' => 101, 'type' => 'lost'], $pair['source']));
        $candidate = $this->item(array_replace($defaults, ['id' => 202, 'type' => 'found'], $pair['candidate']));
        $actual = $this->matcher->score($source, $candidate);
        $expected = $pair['expected'];

        self::assertSame($expected['eligible'], $actual['eligible'], $pair['manual_calculation']);
        self::assertSame((float) $expected['score'], $actual['score'], $pair['manual_calculation']);
        self::assertSame($expected['level'], $actual['level']);
        self::assertSame($expected['date_difference'], $actual['date_difference']);
        self::assertSame(array_map(fn ($points): float => (float) $points, $expected['breakdown']), $actual['breakdown']);
        self::assertSame($expected['reason_features'], array_column($actual['reasons'], 'feature'));
        self::assertSame($actual, $this->matcher->score($candidate, $source), 'Physical direction must be symmetric');
        self::assertSame($actual, $this->matcher->score($source, $candidate), 'Reason order/evidence must be stable');
        self::assertSame($actual['score'], round(array_sum($actual['breakdown']), 2));

        foreach ($actual['reasons'] as $reason) {
            self::assertSame(['feature', 'label', 'points', 'detail'], array_keys($reason));
            self::assertNotEmpty($reason['label']);
            self::assertIsArray($reason['detail']);
            self::assertGreaterThan(0, $reason['points']);
            self::assertSame($actual['breakdown'][$reason['feature']], $reason['points']);
        }
    }

    public static function manuallyScoredPairs(): iterable
    {
        $fixtures = self::fixtures();

        foreach ($fixtures['pairs'] as $pair) {
            yield $pair['id'].' — '.$pair['label'] => [$fixtures['defaults'], $pair];
        }
    }

    public function test_fixture_corpus_is_labelled_and_contains_at_least_twenty_manual_scores(): void
    {
        $fixtures = self::fixtures();
        self::assertGreaterThanOrEqual(20, count($fixtures['pairs']));
        self::assertSame($this->settings['version'], $fixtures['algorithm_version']);
        self::assertCount(count($fixtures['pairs']), array_unique(array_column($fixtures['pairs'], 'id')));

        foreach ($fixtures['pairs'] as $pair) {
            self::assertNotEmpty($pair['label']);
            self::assertNotEmpty($pair['manual_calculation']);
            self::assertSame(
                ['category', 'date', 'place', 'keywords', 'color', 'brand', 'features'],
                array_keys($pair['expected']['breakdown']),
            );
        }
    }

    public function test_exact_configuration_is_a_hundred_point_formula_with_contract_boundaries(): void
    {
        self::assertSame('1.0.0', $this->settings['version']);
        self::assertSame(100, array_sum($this->settings['weights']));
        self::assertSame(['store' => 45, 'high' => 70, 'medium' => 55], $this->settings['thresholds']);
        self::assertSame(200, $this->settings['limits']['candidates']);
        self::assertSame(200, $this->settings['limits']['new_affected_sources']);
        self::assertSame(20, $this->settings['limits']['active_matches']);
        self::assertSame(['documents', 'keys'], $this->settings['date_window']['extended_category_slugs']);
        self::assertSame(7, $this->settings['date_window']['found_before_lost_days']);
        self::assertSame(30, $this->settings['date_window']['found_after_lost_days']);
        self::assertSame(60, $this->settings['date_window']['extended_found_after_lost_days']);
        self::assertSame(['metro_station' => 15, 'district' => 12, 'location_text' => 6], $this->settings['place_scores']);
        self::assertSame(['exact' => 8, 'group' => 4], $this->settings['color_scores']);
        self::assertSame(['exact' => 7, 'substring' => 4], $this->settings['brand_scores']);
    }

    public function test_normalization_handles_utf8_yo_punctuation_and_whitespace(): void
    {
        $text = "  ЧЁРНЫЙ\tРЮКЗАК — найден у м. Площадь!\n ";
        self::assertSame('черный рюкзак найден у м площадь', $this->normalizer->normalize($text));
        self::assertSame(['площадь', 'рюкзак', 'черный'], $this->normalizer->tokens($text));
        self::assertSame('', $this->normalizer->normalize(' — !!! '));
    }

    public function test_tokens_are_unique_sorted_strings_with_stopwords_and_minimum_three_characters(): void
    {
        self::assertSame(
            ['12345', 'брелок', 'черный'],
            $this->normalizer->tokens('ЧЁРНЫЙ черный, and И найден Брелок! 12 12345'),
        );
        self::assertSame([], $this->normalizer->tokens(null));
        self::assertSame([], $this->normalizer->tokens('я и вы это THE found'));
        self::assertSame(['кот'], $this->normalizer->tokens('ко кот кот'));
    }

    public function test_feature_length_five_is_inclusive_and_stopwords_never_become_features(): void
    {
        $defaults = self::fixtures()['defaults'];
        $source = $this->item(array_replace($defaults, ['id' => 101, 'type' => 'lost', 'distinctive_features' => 'сколы']));
        $candidate = $this->item(array_replace($defaults, ['id' => 202, 'type' => 'found', 'distinctive_features' => 'сколы']));
        self::assertSame(1.0, $this->matcher->score($source, $candidate)['breakdown']['features']);

        $source->distinctive_features = 'потерян найден новый черный';
        $candidate->distinctive_features = 'потерян найден новый черный';
        $result = $this->matcher->score($source, $candidate);
        self::assertSame(0.0, $result['breakdown']['features']);
        self::assertSame(['новый', 'черный'], $result['reasons'][2]['detail']['common_tokens']);
    }

    public function test_scoring_ignores_ownership_contacts_times_coordinates_and_service_timestamps(): void
    {
        $defaults = self::fixtures()['defaults'];
        $source = $this->item(array_replace($defaults, ['id' => 101, 'type' => 'lost']));
        $candidate = $this->item(array_replace($defaults, ['id' => 202, 'type' => 'found']));
        $expected = $this->matcher->score($source, $candidate);
        $source->forceFill([
            'user_id' => 999, 'contact_method' => 'phone', 'event_time_from' => '10:00:00',
            'event_time_to' => '18:00:00', 'latitude' => 53.9, 'longitude' => 27.56,
            'published_at' => '2025-03-01T12:00:00Z', 'updated_at' => '2025-03-02T12:00:00Z',
        ]);
        self::assertSame($expected, $this->matcher->score($source, $candidate));
    }

    public function test_missing_event_date_is_ineligible_without_fabricated_evidence(): void
    {
        $defaults = self::fixtures()['defaults'];
        $source = $this->item(array_replace($defaults, ['id' => 101, 'type' => 'lost', 'event_date' => null]));
        $candidate = $this->item(array_replace($defaults, ['id' => 202, 'type' => 'found']));
        $result = $this->matcher->score($source, $candidate);
        self::assertFalse($result['eligible']);
        self::assertSame(0.0, $result['score']);
        self::assertNull($result['date_difference']);
        self::assertSame([], $result['reasons']);
    }

    private static function fixtures(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/matching-pairs.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function item(array $attributes): Item
    {
        $slug = $attributes['category_slug'];
        unset($attributes['category_slug']);
        $item = new Item;
        // Eloquent otherwise resolves a connection only to discover the date format.
        // This keeps these formula tests database/application independent.
        $item->setDateFormat('Y-m-d H:i:s');
        $item->forceFill($attributes);
        $category = new Category;
        $category->forceFill(['id' => $attributes['category_id'], 'slug' => $slug, 'name' => 'Категория']);
        $item->setRelation('category', $category);

        return $item;
    }
}
