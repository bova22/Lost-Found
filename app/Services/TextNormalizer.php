<?php

namespace App\Services;

class TextNormalizer
{
    private readonly array $stopwords;

    private readonly int $minimumLength;

    public function __construct(?array $settings = null)
    {
        $settings ??= config('matching');
        $this->minimumLength = (int) $settings['normalization']['min_token_length'];
        $this->stopwords = array_fill_keys(array_map(
            fn (string $word): string => $this->normalize($word),
            $settings['stopwords'],
        ), true);
    }

    public function normalize(string $text): string
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @return list<string> A sorted set, never a frequency-weighted bag of words. */
    public function tokens(?string $text): array
    {
        $normalized = $this->normalize($text ?? '');

        if ($normalized === '') {
            return [];
        }

        $tokens = [];

        foreach (explode(' ', $normalized) as $token) {
            if (mb_strlen($token, 'UTF-8') >= $this->minimumLength && ! isset($this->stopwords[$token])) {
                $tokens[$token] = $token;
            }
        }

        $tokens = array_values($tokens);
        sort($tokens, SORT_STRING);

        return $tokens;
    }
}
