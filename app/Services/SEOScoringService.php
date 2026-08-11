<?php

namespace App\Services;

class SEOScoringService
{
    public function score(array $content): array
    {
        $analysis = $this->analyze($content);

        return [
            'seo_score' => $analysis['seo_score'],
            'readability_score' => $analysis['readability_score'],
        ];
    }

    public function analyze(array $content): array
    {
        $html = (string) ($content['body'] ?? '');
        $body = trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');
        $words = preg_split('/[^\p{L}\p{N}\'’-]+/u', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);
        $primaryKeyword = mb_strtolower(trim((string) ($content['primary_keyword'] ?? '')));
        $keywordHits = $primaryKeyword !== '' ? substr_count(mb_strtolower($body), $primaryKeyword) : 0;
        $keywordDensity = $wordCount > 0 ? ($keywordHits / $wordCount) * 100 : 0.0;
        $metaTitleLength = mb_strlen(trim((string) ($content['meta_title'] ?? '')));
        $metaDescriptionLength = mb_strlen(trim((string) ($content['meta_description'] ?? '')));
        $hasSubheadings = preg_match('/<h[2-4]\b/i', $html) === 1;
        $faqCount = count((array) ($content['faq'] ?? []));

        $seoScore = 0;
        $seoScore += $metaTitleLength >= 30 && $metaTitleLength <= 60 ? 15 : ($metaTitleLength > 0 ? 7 : 0);
        $seoScore += $metaDescriptionLength >= 120 && $metaDescriptionLength <= 160 ? 15 : ($metaDescriptionLength > 0 ? 7 : 0);
        $seoScore += filled($content['slug'] ?? null) ? 10 : 0;
        $seoScore += $wordCount >= 700 ? 20 : ($wordCount >= 400 ? 14 : ($wordCount >= 200 ? 8 : 2));
        $seoScore += $hasSubheadings ? 10 : 0;
        $seoScore += $faqCount > 0 ? 10 : 0;
        $seoScore += $keywordHits > 0 ? 15 : 0;
        $seoScore += $keywordDensity > 3.5 ? -10 : ($keywordHits > 0 ? 5 : 0);

        $sentenceCount = max(1, preg_match_all('/[.!?]+(?:\s|$)/u', $body));
        $syllableCount = array_sum(array_map(fn (string $word): int => $this->estimateSyllables($word), $words));
        $flesch = $wordCount === 0
            ? 0
            : 206.835 - (1.015 * ($wordCount / $sentenceCount)) - (84.6 * ($syllableCount / $wordCount));
        $readabilityScore = (int) round(max(0, min(100, $flesch)));
        $readabilityScore = min(100, $readabilityScore + ($hasSubheadings ? 5 : 0) + ($faqCount > 0 ? 3 : 0));

        return [
            'seo_score' => max(0, min(100, $seoScore)),
            'readability_score' => $readabilityScore,
            'score_details' => [
                'methodology_version' => 'content-quality-v2',
                'measurement_type' => 'deterministic_on_page_checks',
                'word_count' => $wordCount,
                'sentence_count' => $sentenceCount,
                'keyword_hits' => $keywordHits,
                'keyword_density_percent' => round($keywordDensity, 2),
                'meta_title_length' => $metaTitleLength,
                'meta_description_length' => $metaDescriptionLength,
                'has_subheadings' => $hasSubheadings,
                'faq_count' => $faqCount,
                'limitations' => 'Readability is an English-language estimate. SEO score checks content structure and does not predict rankings.',
            ],
        ];
    }

    private function estimateSyllables(string $word): int
    {
        $word = preg_replace('/[^a-z]/', '', strtolower($word)) ?? '';

        if ($word === '') {
            return 1;
        }

        $word = preg_replace('/e$/', '', $word) ?: $word;
        preg_match_all('/[aeiouy]+/', $word, $matches);

        return max(1, count($matches[0]));
    }
}
